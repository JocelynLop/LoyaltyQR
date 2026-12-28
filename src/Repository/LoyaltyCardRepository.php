<?php

namespace App\Repository;

use App\Entity\Business;
use App\Entity\Customer;
use App\Entity\LoyaltyCard;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Repositorio Doctrine para la entidad `LoyaltyCard`.
 *
 * Regla de rendimiento (2026-12-27): ninguna pantalla del panel carga TODAS las tarjetas de un
 * negocio como entidades. Las listas se paginan en SQL y los totales/agrupaciones se calculan
 * con consultas agregadas; solo se hidratan las tarjetas de la página visible. Índices usados:
 * `idx_card_business (business_id)`, `idx_card_business_customer (business_id, customer_id)` y,
 * en `stamp_transaction`, `idx_tx_card_created (loyalty_card_id, created_at)`.
 *
 * @extends ServiceEntityRepository<LoyaltyCard>
 */
class LoyaltyCardRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LoyaltyCard::class);
    }

    /**
     * Clientes distintos (sin duplicar por tener varias tarjetas) con al menos una tarjeta en el
     * negocio. Se resuelve solo con `idx_card_business_customer` (índice cubriente).
     */
    public function countDistinctCustomersForBusiness(Business $business): int
    {
        return (int) $this->createQueryBuilder('lc')
            ->select('COUNT(DISTINCT lc.customer)')
            ->andWhere('lc.business = :business')
            ->setParameter('business', $business)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Igual que `countDistinctCustomersForBusiness()` pero para varios negocios en UNA consulta
     * (listado de suscripciones del admin; antes era una consulta por negocio).
     *
     * @param list<int> $businessIds
     *
     * @return array<int, int> id de negocio => clientes distintos (los negocios sin tarjetas no aparecen)
     */
    public function countDistinctCustomersByBusinessIds(array $businessIds): array
    {
        if ($businessIds === []) {
            return [];
        }

        $rows = $this->createQueryBuilder('lc')
            ->select('IDENTITY(lc.business) AS businessId, COUNT(DISTINCT lc.customer) AS total')
            ->andWhere('lc.business IN (:ids)')
            ->setParameter('ids', $businessIds)
            ->groupBy('lc.business')
            ->getQuery()
            ->getArrayResult();

        return array_column(array_map(static fn (array $r): array => [(int) $r['businessId'], (int) $r['total']], $rows), 1, 0);
    }

    /** Total de tarjetas emitidas por el negocio (KPI del Resumen). */
    public function countForBusiness(Business $business): int
    {
        return $this->count(['business' => $business]);
    }

    /**
     * Tarjetas emitidas por varios negocios en una consulta (listado de negocios del admin).
     *
     * @param list<int> $businessIds
     *
     * @return array<int, int> id de negocio => tarjetas
     */
    public function countByBusinessIds(array $businessIds): array
    {
        if ($businessIds === []) {
            return [];
        }

        $rows = $this->createQueryBuilder('lc')
            ->select('IDENTITY(lc.business) AS businessId, COUNT(lc.id) AS total')
            ->andWhere('lc.business IN (:ids)')
            ->setParameter('ids', $businessIds)
            ->groupBy('lc.business')
            ->getQuery()
            ->getArrayResult();

        return array_column(array_map(static fn (array $r): array => [(int) $r['businessId'], (int) $r['total']], $rows), 1, 0);
    }

    /**
     * Una página de la tabla "Tarjetas de clientes" del Resumen: las más recientes primero
     * (`id DESC`, mismo orden que antes), con cliente y programa precargados. La búsqueda se
     * hace en el servidor (nombre, correo o teléfono del cliente, o título del programa) para
     * encontrar cualquier tarjeta, no solo las de la página.
     *
     * @return array{cards: list<LoyaltyCard>, total: int} `total` = tarjetas que cumplen la búsqueda
     */
    public function findPageForBusiness(Business $business, string $search, int $page, int $perPage): array
    {
        $qb = $this->createQueryBuilder('lc')
            ->innerJoin('lc.customer', 'c')
            ->innerJoin('lc.program', 'p')
            ->andWhere('lc.business = :business')
            ->setParameter('business', $business);

        $search = trim($search);
        if ($search !== '') {
            // Las columnas usan collation `utf8mb4_general_ci` (ignora mayúsculas): sin LOWER().
            $qb->andWhere('c.name LIKE :search OR c.email LIKE :search OR c.phone LIKE :search OR p.title LIKE :search')
                ->setParameter('search', '%' . addcslashes($search, '%_') . '%');
        }

        $total = (int) (clone $qb)->select('COUNT(lc.id)')->getQuery()->getSingleScalarResult();

        $cards = $qb->addSelect('c', 'p')
            ->orderBy('lc.id', 'DESC')
            ->setFirstResult(max(0, ($page - 1) * $perPage))
            ->setMaxResults($perPage)
            ->getQuery()
            ->getResult();

        return ['cards' => $cards, 'total' => $total];
    }

    /**
     * Tarjetas que ya juntaron los sellos de su programa pero no quedaron en `reward_ready` o
     * sin `rewardToken` (auto-sanación del Resumen). Normalmente devuelve 0 filas: antes se
     * revisaban en PHP todas las tarjetas del negocio en cada refresco en vivo.
     *
     * @return list<LoyaltyCard>
     */
    public function findNeedingRewardHealing(Business $business): array
    {
        return $this->createQueryBuilder('lc')
            ->innerJoin('lc.program', 'p')
            ->andWhere('lc.business = :business')
            // Mismo umbral que antes: `max(1, requiredStamps)`.
            ->andWhere('lc.currentStamps >= (CASE WHEN p.requiredStamps < 1 THEN 1 ELSE p.requiredStamps END)')
            ->andWhere("lc.rewardToken IS NULL OR lc.status <> 'reward_ready'")
            ->setParameter('business', $business)
            ->getQuery()
            ->getResult();
    }

    /**
     * Resumen por cliente para la lista "Clientes" (una fila por cliente, sin hidratar
     * entidades): datos de contacto, número de tarjetas, alta de su primera tarjeta y su primer
     * movimiento en el negocio (lo que necesita `CustomerLoyaltyTierService`). El primer
     * movimiento de cada tarjeta sale de `idx_tx_card_created` (una lectura por tarjeta).
     * Orden: más recientes primero (`registered_at DESC`, desempate por id).
     *
     * @return list<array{customerId: int, name: string, phone: string, email: ?string, registeredAt: \DateTimeImmutable, cardCount: int, firstCardAt: \DateTimeImmutable, firstTxAt: ?\DateTimeImmutable}>
     */
    public function findCustomerSummariesForBusiness(Business $business): array
    {
        $sql = <<<'SQL'
            SELECT c.id, c.name, c.phone, c.email, c.registered_at,
                   COUNT(*) AS card_count,
                   MIN(x.created_at) AS first_card_at,
                   MIN(x.first_tx_at) AS first_tx_at
            FROM (
                SELECT lc.customer_id, lc.created_at,
                       (SELECT MIN(s.created_at) FROM stamp_transaction s WHERE s.loyalty_card_id = lc.id) AS first_tx_at
                FROM loyalty_card lc
                WHERE lc.business_id = :business
            ) x
            INNER JOIN customer c ON c.id = x.customer_id
            GROUP BY c.id
            ORDER BY c.registered_at DESC, c.id ASC
            SQL;

        $rows = $this->getEntityManager()->getConnection()
            ->executeQuery($sql, ['business' => $business->getId()])
            ->fetchAllAssociative();

        return array_map(static fn (array $r): array => [
            'customerId' => (int) $r['id'],
            'name' => (string) $r['name'],
            'phone' => (string) $r['phone'],
            'email' => $r['email'],
            'registeredAt' => new \DateTimeImmutable((string) $r['registered_at']),
            'cardCount' => (int) $r['card_count'],
            'firstCardAt' => new \DateTimeImmutable((string) $r['first_card_at']),
            'firstTxAt' => $r['first_tx_at'] !== null ? new \DateTimeImmutable((string) $r['first_tx_at']) : null,
        ], $rows);
    }

    /**
     * Títulos de programa de cada cliente en el negocio, solo para los clientes de la página
     * visible (en orden de alta de sus tarjetas).
     *
     * @param list<int> $customerIds
     *
     * @return array<int, list<string>> id de cliente => títulos
     */
    public function findProgramTitlesByCustomer(Business $business, array $customerIds): array
    {
        if ($customerIds === []) {
            return [];
        }

        $rows = $this->getEntityManager()->getConnection()->executeQuery(
            'SELECT lc.customer_id, p.title FROM loyalty_card lc INNER JOIN reward_program p ON p.id = lc.program_id
             WHERE lc.business_id = :business AND lc.customer_id IN (:ids) ORDER BY lc.id ASC',
            ['business' => $business->getId(), 'ids' => $customerIds],
            ['ids' => ArrayParameterType::INTEGER],
        )->fetchAllAssociative();

        $titles = [];
        foreach ($rows as $row) {
            $titles[(int) $row['customer_id']][] = (string) $row['title'];
        }

        return $titles;
    }

    /**
     * Cuántas tarjetas del negocio llevan al menos `$daysThreshold` días sin actividad (KPI del
     * Resumen y total de la pantalla Inactivos). Misma regla que `findInactivePageForBusiness()`.
     */
    public function countInactiveForBusiness(Business $business, int $daysThreshold, ?int $programId = null): int
    {
        [$innerSql, $params] = $this->inactiveBaseSql($business, $programId);
        $params['cutoff'] = $this->inactiveCutoff($daysThreshold);

        return (int) $this->getEntityManager()->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM ({$innerSql}) x WHERE x.last_used_at <= :cutoff",
            $params,
        );
    }

    /**
     * Una página de tarjetas inactivas (al menos `$daysThreshold` días sin actividad).
     *
     * Cómo calcula la última actividad (igual que antes):
     * 1. `MAX(created_at)` de los movimientos de la tarjeta (`idx_tx_card_created`: una lectura).
     * 2. Si la tarjeta aún no tiene movimientos, usa `lc.last_activity_at`.
     * 3. Filtra las que tengan esa fecha anterior o igual al umbral (`now - daysThreshold`).
     * 4. Ordena de mayor a menor antigüedad en días completos y, a igualdad, por id de tarjeta.
     *
     * @return list<array{card: LoyaltyCard, lastUsedAt: \DateTimeImmutable, daysInactive: int}>
     */
    public function findInactivePageForBusiness(
        Business $business,
        int $daysThreshold,
        ?int $programId,
        int $page,
        int $perPage,
    ): array {
        [$innerSql, $params] = $this->inactiveBaseSql($business, $programId);
        $now = new \DateTimeImmutable();
        $params['cutoff'] = $this->inactiveCutoff($daysThreshold, $now);
        $params['now'] = $now->format('Y-m-d H:i:s');

        $limit = max(1, $perPage);
        $offset = max(0, ($page - 1) * $perPage);
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            "SELECT x.id, x.last_used_at FROM ({$innerSql}) x
             WHERE x.last_used_at <= :cutoff
             ORDER BY TIMESTAMPDIFF(DAY, x.last_used_at, :now) DESC, x.id ASC
             LIMIT {$limit} OFFSET {$offset}",
            $params,
        );

        $cards = $this->findByIdsWithCustomerAndProgram(array_map(static fn (array $r): int => (int) $r['id'], $rows));

        $results = [];
        foreach ($rows as $row) {
            $card = $cards[(int) $row['id']] ?? null;
            if ($card === null) {
                continue;
            }
            $lastUsedAt = new \DateTimeImmutable((string) $row['last_used_at']);
            $results[] = [
                'card' => $card,
                'lastUsedAt' => $lastUsedAt,
                'daysInactive' => $lastUsedAt > $now ? 0 : (int) $lastUsedAt->diff($now)->days,
            ];
        }

        return $results;
    }

    /** Máximo de tarjetas que devuelve el escáner al buscar por correo o teléfono. */
    public const SCAN_IDENTIFIER_MAX_CARDS = 20;

    /**
     * Tarjetas del negocio cuyo cliente coincide por correo o teléfono, de la más reciente a la
     * más antigua (escáner manual de `/dashboard/escanear` cuando el texto no es un token).
     *
     * Devuelve TODAS (hasta `SCAN_IDENTIFIER_MAX_CARDS`): un cliente puede tener una tarjeta por
     * cada programa del negocio. Antes solo se devolvía la más reciente y las demás no se podían
     * sellar desde el escáner sin el QR; ahora, si hay varias, el escáner muestra una lista para
     * elegir (ver `BusinessDashboardController::scan`).
     *
     * Primero resuelve el cliente con los índices UNIQUE de `customer.email`/`customer.phone`
     * (sin LOWER(): la collation ya ignora mayúsculas) y después sus tarjetas con
     * `idx_card_business_customer`. Precarga el programa para pintar la lista sin N+1.
     *
     * @return list<LoyaltyCard>
     */
    public function findByBusinessAndCustomerIdentifier(Business $business, string $identifier): array
    {
        $clean = trim($identifier);
        if ($clean === '') {
            return [];
        }

        // Teléfono normalizado a 10 dígitos sin código de país (+ respaldo tal cual), ver `PhoneNumber`.
        $phones = CustomerRepository::phoneLookupCandidates($clean) ?: [$clean];

        $customerIds = $this->getEntityManager()->createQueryBuilder()
            ->select('c.id')
            ->from(Customer::class, 'c')
            ->andWhere('c.email = :email OR c.phone IN (:phones)')
            ->setParameter('email', $clean)
            ->setParameter('phones', $phones)
            ->getQuery()
            ->getSingleColumnResult();

        if ($customerIds === []) {
            return [];
        }

        return $this->createQueryBuilder('lc')
            ->addSelect('p')
            ->innerJoin('lc.program', 'p')
            ->andWhere('lc.business = :business')
            ->andWhere('lc.customer IN (:customers)')
            ->setParameter('business', $business)
            ->setParameter('customers', $customerIds)
            ->orderBy('lc.id', 'DESC')
            ->setMaxResults(self::SCAN_IDENTIFIER_MAX_CARDS)
            ->getQuery()
            ->getResult();
    }

    /**
     * Tarjetas por id con cliente y programa precargados (para hidratar solo una página).
     *
     * @param list<int> $ids
     *
     * @return array<int, LoyaltyCard> indexado por id
     */
    private function findByIdsWithCustomerAndProgram(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $cards = $this->createQueryBuilder('lc')
            ->addSelect('c', 'p')
            ->innerJoin('lc.customer', 'c')
            ->innerJoin('lc.program', 'p')
            ->andWhere('lc.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();

        $byId = [];
        foreach ($cards as $card) {
            $byId[$card->getId()] = $card;
        }

        return $byId;
    }

    /**
     * SQL base de "última actividad por tarjeta" (subconsulta correlacionada sobre
     * `idx_tx_card_created`: lee solo el último movimiento de cada tarjeta).
     *
     * @return array{0: string, 1: array<string, int>}
     */
    private function inactiveBaseSql(Business $business, ?int $programId): array
    {
        $sql = 'SELECT lc.id, COALESCE((SELECT MAX(s.created_at) FROM stamp_transaction s WHERE s.loyalty_card_id = lc.id), lc.last_activity_at) AS last_used_at
                FROM loyalty_card lc
                WHERE lc.business_id = :business';
        $params = ['business' => (int) $business->getId()];

        if ($programId !== null && $programId > 0) {
            $sql .= ' AND lc.program_id = :program';
            $params['program'] = $programId;
        }

        return [$sql, $params];
    }

    private function inactiveCutoff(int $daysThreshold, ?\DateTimeImmutable $now = null): string
    {
        return ($now ?? new \DateTimeImmutable())
            ->modify(sprintf('-%d days', max(0, $daysThreshold)))
            ->format('Y-m-d H:i:s');
    }
    /**
     * Agregados de tarjetas para `/dashboard/analiticas`, todos en SQL (antes se cargaban todas
     * las tarjetas del negocio con su cliente para sumarlas en PHP).
     *
     * - `totals`: tarjetas emitidas, clientes distintos, premios canjeados (suma histórica de
     *   `redeemed_count`) y tarjetas con premio listo ahora.
     * - `newCardsByDay`: tarjetas creadas por día en `[from, to)` ('Y-m-d' => n).
     * - `topPrograms`: los `$topLimit` programas con más tarjetas; a igual número, el que emitió
     *   su primera tarjeta antes (mismo desempate que el `usort` estable que había).
     * - `sexCounts` / `birthMonthCounts`: valores crudos de los clientes distintos del negocio
     *   (el controlador los traduce a etiquetas).
     *
     * @return array{
     *     totals: array{cards: int, customers: int, redeemed: int, readyNow: int},
     *     newCardsByDay: array<string, int>,
     *     topPrograms: list<array{title: string, count: int}>,
     *     sexCounts: list<array{sex: ?string, total: int}>,
     *     birthMonthCounts: array<int, int>
     * }
     */
    public function findAnalyticsForBusiness(Business $business, \DateTimeImmutable $from, \DateTimeImmutable $to, int $topLimit = 6): array
    {
        $conn = $this->getEntityManager()->getConnection();
        $params = ['business' => (int) $business->getId()];

        $totals = $conn->fetchAssociative(
            "SELECT COUNT(*) AS cards, COUNT(DISTINCT customer_id) AS customers,
                    COALESCE(SUM(redeemed_count), 0) AS redeemed,
                    COALESCE(SUM(status = 'reward_ready'), 0) AS ready_now
             FROM loyalty_card WHERE business_id = :business",
            $params,
        ) ?: [];

        $newCardsByDay = [];
        foreach ($conn->fetchAllAssociative(
            'SELECT DATE(created_at) AS day, COUNT(*) AS total FROM loyalty_card
             WHERE business_id = :business AND created_at >= :from AND created_at < :to
             GROUP BY day',
            $params + ['from' => $from->format('Y-m-d H:i:s'), 'to' => $to->format('Y-m-d H:i:s')],
        ) as $row) {
            $newCardsByDay[(string) $row['day']] = (int) $row['total'];
        }

        $limit = max(1, $topLimit);
        $topPrograms = array_map(
            static fn (array $r): array => ['title' => (string) $r['title'], 'count' => (int) $r['total']],
            $conn->fetchAllAssociative(
                "SELECT p.title, COUNT(*) AS total, MIN(lc.id) AS first_card
                 FROM loyalty_card lc INNER JOIN reward_program p ON p.id = lc.program_id
                 WHERE lc.business_id = :business
                 GROUP BY p.id, p.title
                 ORDER BY total DESC, first_card ASC
                 LIMIT {$limit}",
                $params,
            ),
        );

        $customersSql = 'SELECT DISTINCT customer_id FROM loyalty_card WHERE business_id = :business';
        $sexCounts = array_map(
            static fn (array $r): array => ['sex' => $r['sex'], 'total' => (int) $r['total']],
            $conn->fetchAllAssociative(
                "SELECT c.sex, COUNT(*) AS total FROM customer c WHERE c.id IN ({$customersSql}) GROUP BY c.sex",
                $params,
            ),
        );

        $birthMonthCounts = [];
        foreach ($conn->fetchAllAssociative(
            "SELECT c.birth_month, COUNT(*) AS total FROM customer c
             WHERE c.id IN ({$customersSql}) AND c.birth_month BETWEEN 1 AND 12
             GROUP BY c.birth_month",
            $params,
        ) as $row) {
            $birthMonthCounts[(int) $row['birth_month']] = (int) $row['total'];
        }

        return [
            'totals' => [
                'cards' => (int) ($totals['cards'] ?? 0),
                'customers' => (int) ($totals['customers'] ?? 0),
                'redeemed' => (int) ($totals['redeemed'] ?? 0),
                'readyNow' => (int) ($totals['ready_now'] ?? 0),
            ],
            'newCardsByDay' => $newCardsByDay,
            'topPrograms' => $topPrograms,
            'sexCounts' => $sexCounts,
            'birthMonthCounts' => $birthMonthCounts,
        ];
    }
}
