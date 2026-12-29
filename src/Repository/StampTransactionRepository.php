<?php

namespace App\Repository;

use App\Entity\Business;
use App\Entity\Customer;
use App\Entity\LoyaltyCard;
use App\Entity\StampTransaction;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Repositorio Doctrine para la entidad `StampTransaction`.
 *
 * Encapsula el historial filtrado por negocio/periodo/tipo/programa, los resúmenes por día
 * (Movimientos y Analíticas) y la regla "1 sello por día".
 *
 * Rendimiento (2026-12-27): todo lo que es "del negocio" filtra por `s.business`
 * (copia desnormalizada de `loyaltyCard.business`) para usar `idx_tx_business_created
 * (business_id, created_at)`; lo que es "de una tarjeta" usa `idx_tx_card_created
 * (loyalty_card_id, created_at)`. Los totales por día se calculan con `GROUP BY` en SQL y
 * solo se hidratan los movimientos que se van a mostrar.
 *
 * Búsqueda por cliente: el optimizador no puede estimar qué tan selectivo es un
 * `LIKE '%texto%'` y, con rangos de fechas cortos, recorría todos los movimientos del rango
 * para luego filtrar por cliente (medido: ~470 ms). Por eso primero se resuelven los ids de
 * las tarjetas que coinciden (`findCardIdsMatchingSearch`, ~20 ms) y se filtra con
 * `loyalty_card_id IN (...)` sobre `idx_tx_card_created` (~20 ms). Si la búsqueda es muy
 * amplia (más de `SEARCH_CARD_IDS_LIMIT` tarjetas) se usa el JOIN normal, que entonces sí conviene.
 *
 * @extends ServiceEntityRepository<StampTransaction>
 */
class StampTransactionRepository extends ServiceEntityRepository
{
    /** Máximo de tarjetas para filtrar la búsqueda por lista de ids (ver docblock de la clase). */
    private const SEARCH_CARD_IDS_LIMIT = 2000;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, StampTransaction::class);
    }

    /**
     * Obtiene las transacciones de un negocio aplicando filtros opcionales, con tarjeta,
     * cliente y programa precargados (sin N+1 al renderizar). Para periodos largos, pedir
     * solo el rango que se va a mostrar (ver `findDailySummaryForBusiness()`).
     *
     * @param \DateTimeImmutable|null $start     Límite inferior inclusivo (`createdAt >= start`).
     * @param \DateTimeImmutable|null $end       Límite superior exclusivo (`createdAt < end`).
     * @param string|null             $type      Tipo de movimiento (`'earn'` o `'redeem'`).
     * @param int|null                $programId ID del programa para filtrar (si > 0).
     * @param string|null             $search    Texto libre: nombre, correo o teléfono del cliente.
     *
     * @return StampTransaction[]
     */
    public function findByBusinessFiltered(
        Business $business,
        ?\DateTimeImmutable $start = null,
        ?\DateTimeImmutable $end = null,
        ?string $type = null,
        ?int $programId = null,
        ?string $search = null,
    ): array {
        $qb = $this->buildFilteredQuery($business, $start, $end, $type, $programId, $search)
            ->orderBy('s.createdAt', 'DESC')
            ->addOrderBy('s.id', 'DESC');

        return $qb->getQuery()->getResult();
    }

    /**
     * Totales por día de los movimientos del negocio con los mismos filtros que
     * `findByBusinessFiltered()`, calculados en SQL (antes se cargaban todos los movimientos
     * del periodo como entidades para sumarlos en PHP). Días más recientes primero.
     *
     * - `earnCount`/`stampsAdded` cuentan todo lo que no es canje (igual que antes) y
     *   `stampsAdded` suma solo deltas positivos.
     *
     * @return list<array{dateKey: string, totalMovements: int, earnCount: int, stampsAdded: int, redeemCount: int}>
     */
    public function findDailySummaryForBusiness(
        Business $business,
        ?\DateTimeImmutable $start = null,
        ?\DateTimeImmutable $end = null,
        ?string $type = null,
        ?int $programId = null,
        ?string $search = null,
    ): array {
        $joins = '';
        $where = ['s.business_id = :business'];
        $params = ['business' => (int) $business->getId()];

        if ($start !== null) {
            $where[] = 's.created_at >= :start';
            $params['start'] = $start->format('Y-m-d H:i:s');
        }
        if ($end !== null) {
            $where[] = 's.created_at < :end';
            $params['end'] = $end->format('Y-m-d H:i:s');
        }
        if ($type !== null && in_array($type, ['earn', 'redeem'], true)) {
            $where[] = 's.type = :type';
            $params['type'] = $type;
        }

        $types = [];
        $search = trim((string) $search);
        $searchCardIds = $search !== '' ? $this->findCardIdsMatchingSearch($business, $search) : null;
        if ($searchCardIds === []) {
            return [];
        }
        $joinCustomer = $search !== '' && $searchCardIds === null;

        if (($programId !== null && $programId > 0) || $joinCustomer) {
            // `lc.business_id` redundante a propósito: mismo motivo que en buildFilteredQuery().
            $joins .= ' INNER JOIN loyalty_card lc ON lc.id = s.loyalty_card_id AND lc.business_id = :business';
        }
        if ($programId !== null && $programId > 0) {
            $where[] = 'lc.program_id = :program';
            $params['program'] = $programId;
        }
        if ($searchCardIds !== null) {
            $where[] = 's.loyalty_card_id IN (:cardIds)';
            $params['cardIds'] = $searchCardIds;
            $types['cardIds'] = ArrayParameterType::INTEGER;
        } elseif ($joinCustomer) {
            $joins .= ' INNER JOIN customer c ON c.id = lc.customer_id';
            $where[] = '(c.name LIKE :search OR c.email LIKE :search OR c.phone LIKE :search)';
            $params['search'] = $this->likePattern($search);
        }

        $sql = "SELECT DATE(s.created_at) AS day,
                       COUNT(*) AS total,
                       SUM(s.type <> 'redeem') AS earn_count,
                       SUM(CASE WHEN s.type <> 'redeem' THEN GREATEST(0, s.stamps_delta) ELSE 0 END) AS stamps_added,
                       SUM(s.type = 'redeem') AS redeem_count
                FROM stamp_transaction s{$joins}
                WHERE " . implode(' AND ', $where) . '
                GROUP BY day
                ORDER BY day DESC';

        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative($sql, $params, $types);

        return array_map(static fn (array $r): array => [
            'dateKey' => (string) $r['day'],
            'totalMovements' => (int) $r['total'],
            'earnCount' => (int) $r['earn_count'],
            'stampsAdded' => (int) $r['stamps_added'],
            'redeemCount' => (int) $r['redeem_count'],
        ], $rows);
    }

    /** Movimientos del negocio en `[start, end)` (KPI "Movimientos hoy" del Resumen). */
    public function countForBusinessBetween(Business $business, \DateTimeImmutable $start, \DateTimeImmutable $end): int
    {
        return (int) $this->createQueryBuilder('s')
            ->select('COUNT(s.id)')
            ->andWhere('s.business = :business')
            ->andWhere('s.createdAt >= :start')
            ->andWhere('s.createdAt < :end')
            ->setParameter('business', $business)
            ->setParameter('start', $start)
            ->setParameter('end', $end)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * De una lista de tarjetas, cuáles ya recibieron un sello (`earn`) en `[start, end)`.
     * Sustituye a llamar `hasEarnedStampToday()` tarjeta por tarjeta en el Resumen (N+1).
     *
     * @param list<int> $cardIds
     *
     * @return list<int> ids de tarjeta selladas en el rango
     */
    public function findCardIdsWithEarnBetween(array $cardIds, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        if ($cardIds === []) {
            return [];
        }

        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            "SELECT DISTINCT s.loyalty_card_id FROM stamp_transaction s
             WHERE s.loyalty_card_id IN (:ids) AND s.type = 'earn' AND s.created_at >= :start AND s.created_at < :end",
            ['ids' => $cardIds, 'start' => $start->format('Y-m-d H:i:s'), 'end' => $end->format('Y-m-d H:i:s')],
            ['ids' => ArrayParameterType::INTEGER],
        );

        return array_map('intval', $ids);
    }

    /**
     * Comprueba si una tarjeta ya recibió al menos un sello (`type = 'earn'`) en la fecha de referencia.
     *
     * Se utiliza para reflejar el estado "Sellada hoy (1/día)" en el panel y bloquear
     * sellos adicionales cuando el programa tiene activa la regla `oneStampPerDay`.
     */
    public function hasEarnedStampToday(LoyaltyCard $card, \DateTimeImmutable $reference): bool
    {
        $todayStart = $reference->setTime(0, 0, 0);

        return $this->findCardIdsWithEarnBetween([(int) $card->getId()], $todayStart, $todayStart->modify('+1 day')) !== [];
    }

    /**
     * Devuelve las fechas mínima y máxima de transacciones de un cliente concreto dentro de un negocio.
     *
     * @return array{firstTxAt: \DateTimeImmutable, lastTxAt: \DateTimeImmutable}|null
     */
    public function findActivityBoundsForBusinessAndCustomer(Business $business, Customer $customer): ?array
    {
        $row = $this->createQueryBuilder('s')
            ->select('MIN(s.createdAt) AS firstTxAt, MAX(s.createdAt) AS lastTxAt')
            ->innerJoin('s.loyaltyCard', 'lc')
            ->andWhere('s.business = :business')
            ->andWhere('lc.customer = :customer')
            ->setParameter('business', $business)
            ->setParameter('customer', $customer)
            ->getQuery()
            ->getOneOrNullResult();

        if (!$row || empty($row['firstTxAt']) || empty($row['lastTxAt'])) {
            return null;
        }

        return [
            'firstTxAt' => $row['firstTxAt'] instanceof \DateTimeImmutable
                ? $row['firstTxAt']
                : new \DateTimeImmutable((string) $row['firstTxAt']),
            'lastTxAt' => $row['lastTxAt'] instanceof \DateTimeImmutable
                ? $row['lastTxAt']
                : new \DateTimeImmutable((string) $row['lastTxAt']),
        ];
    }

    /**
     * Totales por día de un periodo para Analíticas (sellos otorgados y canjes), en SQL.
     *
     * @return array<string, array{stamps: int, redeems: int}> `Y-m-d` => totales
     */
    public function findDailyStampAndRedeemTotals(Business $business, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $totals = [];
        foreach ($this->findDailySummaryForBusiness($business, $start, $end) as $day) {
            $totals[$day['dateKey']] = ['stamps' => $day['stampsAdded'], 'redeems' => $day['redeemCount']];
        }

        return $totals;
    }

    private function buildFilteredQuery(
        Business $business,
        ?\DateTimeImmutable $start,
        ?\DateTimeImmutable $end,
        ?string $type,
        ?int $programId,
        ?string $search,
    ): QueryBuilder {
        $qb = $this->createQueryBuilder('s')
            ->innerJoin('s.loyaltyCard', 'lc')
            ->innerJoin('lc.customer', 'c')
            ->innerJoin('lc.program', 'p')
            ->addSelect('lc', 'c', 'p')
            // `s.business` permite usar idx_tx_business_created. `lc.business` es redundante (una
            // tarjeta siempre es del negocio del movimiento) pero le da al optimizador un filtro
            // selectivo del lado de la tarjeta: con búsqueda por cliente, sin él arrancaba por los
            // programas de TODOS los negocios (medido: 209 ms → 133 ms con 20,000 clientes).
            ->andWhere('s.business = :business')
            ->andWhere('lc.business = :business')
            ->setParameter('business', $business);

        if ($start !== null) {
            $qb->andWhere('s.createdAt >= :start')
                ->setParameter('start', $start);
        }

        if ($end !== null) {
            $qb->andWhere('s.createdAt < :end')
                ->setParameter('end', $end);
        }

        if ($type !== null && in_array($type, ['earn', 'redeem'], true)) {
            $qb->andWhere('s.type = :type')
                ->setParameter('type', $type);
        }

        if ($programId !== null && $programId > 0) {
            $qb->andWhere('p.id = :programId')
                ->setParameter('programId', $programId);
        }

        $search = trim((string) $search);
        if ($search !== '') {
            $cardIds = $this->findCardIdsMatchingSearch($business, $search);
            if ($cardIds === []) {
                $qb->andWhere('1 = 0');
            } elseif ($cardIds !== null) {
                $qb->andWhere('lc.id IN (:searchCardIds)')
                    ->setParameter('searchCardIds', $cardIds, ArrayParameterType::INTEGER);
            } else {
                $qb->andWhere('c.name LIKE :search OR c.email LIKE :search OR c.phone LIKE :search')
                    ->setParameter('search', $this->likePattern($search));
            }
        }

        return $qb;
    }
    /**
     * Ids de las tarjetas del negocio cuyo cliente coincide con la búsqueda (nombre, correo o
     * teléfono). `null` si coinciden más de `SEARCH_CARD_IDS_LIMIT` (búsqueda muy amplia: ahí
     * conviene el JOIN normal). Las columnas usan collation `utf8mb4_general_ci` (ignora
     * mayúsculas), así que no hace falta LOWER().
     *
     * @return list<int>|null
     */
    private function findCardIdsMatchingSearch(Business $business, string $search): ?array
    {
        $limit = self::SEARCH_CARD_IDS_LIMIT + 1;
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            "SELECT lc.id FROM loyalty_card lc INNER JOIN customer c ON c.id = lc.customer_id
             WHERE lc.business_id = :business AND (c.name LIKE :search OR c.email LIKE :search OR c.phone LIKE :search)
             LIMIT {$limit}",
            ['business' => (int) $business->getId(), 'search' => $this->likePattern($search)],
        );

        return count($ids) > self::SEARCH_CARD_IDS_LIMIT ? null : array_map('intval', $ids);
    }

    /** `%texto%` para LIKE, escapando los comodines que escriba el usuario. */
    private function likePattern(string $search): string
    {
        return '%' . addcslashes($search, '%_\\') . '%';
    }
}
