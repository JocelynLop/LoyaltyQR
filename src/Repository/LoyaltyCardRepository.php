<?php

namespace App\Repository;

use App\Entity\Business;
use App\Entity\LoyaltyCard;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Repositorio Doctrine para la entidad `LoyaltyCard`.
 *
 * Incluye la consulta analítica de tarjetas inactivas para alimentar el contador
 * del panel principal y el módulo de reactivación por WhatsApp.
 *
 * @extends ServiceEntityRepository<LoyaltyCard>
 */
class LoyaltyCardRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LoyaltyCard::class);
    }

    /** Clientes distintos (sin duplicar por tener varias tarjetas) con al menos una tarjeta en el negocio. */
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
     * Todas las tarjetas de un negocio con su cliente y programa precargados (evita el
     * problema N+1 al agrupar por cliente en PHP para `CustomerController::list`).
     *
     * @return list<LoyaltyCard>
     */
    public function findAllForBusinessWithCustomerAndProgram(Business $business): array
    {
        return $this->createQueryBuilder('lc')
            ->select('lc', 'customer', 'program')
            ->join('lc.customer', 'customer')
            ->join('lc.program', 'program')
            ->andWhere('lc.business = :business')
            ->setParameter('business', $business)
            ->orderBy('customer.registeredAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Encuentra las tarjetas de un negocio que llevan al menos `$daysThreshold` días sin actividad.
     *
     * Cómo calcula la última actividad:
     * 1. Toma `MAX(t.createdAt)` de las transacciones registradas en `stamp_transaction`.
     * 2. Si la tarjeta aún no tiene transacciones, usa como respaldo `lc.lastActivityAt`.
     * 3. Filtra las tarjetas cuya última fecha de uso sea anterior o igual al umbral (`now - daysThreshold`).
     * 4. Ordena los resultados de mayor a menor antigüedad (`daysInactive DESC`).
     *
     * @return list<array{card: LoyaltyCard, lastUsedAt: \DateTimeImmutable, daysInactive: int}>
     */
    public function findInactiveForBusiness(
        Business $business,
        int $daysThreshold,
        ?int $programId = null,
    ): array {
        // Carga en una sola consulta la tarjeta, cliente, programa y la fecha de su última transacción.
        $qb = $this->createQueryBuilder('lc')
            ->select('lc AS card, MAX(t.createdAt) AS latestTxAt')
            ->innerJoin('lc.customer', 'c')
            ->innerJoin('lc.program', 'p')
            ->leftJoin('lc.transactions', 't')
            ->addSelect('c', 'p')
            ->andWhere('lc.business = :business')
            ->setParameter('business', $business)
            ->groupBy('lc.id');

        // Filtro opcional por un programa de recompensas específico.
        if ($programId !== null && $programId > 0) {
            $qb->andWhere('p.id = :programId')
                ->setParameter('programId', $programId);
        }

        $rows = $qb->getQuery()->getResult();
        $now = new \DateTimeImmutable();
        $cutoff = $now->modify(sprintf('-%d days', max(0, $daysThreshold)));

        $results = [];
        foreach ($rows as $row) {
            /** @var LoyaltyCard $card */
            $card = $row['card'];
            $latestTxRaw = $row['latestTxAt'];

            // Determina la fecha de último uso real (priorizando transacciones sobre lastActivityAt).
            if ($latestTxRaw instanceof \DateTimeImmutable) {
                $lastUsedAt = $latestTxRaw;
            } elseif (is_string($latestTxRaw) && $latestTxRaw !== '') {
                $lastUsedAt = new \DateTimeImmutable($latestTxRaw);
            } else {
                $lastUsedAt = $card->getLastActivityAt();
            }

            if ($lastUsedAt <= $cutoff) {
                $daysInactive = $lastUsedAt > $now ? 0 : (int) $lastUsedAt->diff($now)->days;
                $results[] = [
                    'card' => $card,
                    'lastUsedAt' => $lastUsedAt,
                    'daysInactive' => $daysInactive,
                ];
            }
        }

        // Prioriza arriba los clientes que llevan más tiempo sin visitar el negocio.
        usort($results, static fn (array $a, array $b): int => $b['daysInactive'] <=> $a['daysInactive']);

        return $results;
    }

    /**
     * Busca, en una sola consulta, la tarjeta más reciente del negocio cuyo cliente
     * coincide por correo o teléfono.
     *
     * Usada por el escáner manual (`/dashboard/escanear`) cuando el texto introducido
     * no es un token de tarjeta válido, para evitar cargar todas las tarjetas del
     * negocio y compararlas una por una en PHP.
     */
    public function findOneByBusinessAndCustomerIdentifier(Business $business, string $identifier): ?LoyaltyCard
    {
        $clean = trim($identifier);
        if ($clean === '') {
            return null;
        }

        $digits = str_contains($clean, '@') ? $clean : (preg_replace('/\D+/', '', $clean) ?: $clean);

        return $this->createQueryBuilder('lc')
            ->innerJoin('lc.customer', 'c')
            ->andWhere('lc.business = :business')
            ->andWhere('LOWER(c.email) = :email OR c.phone = :phone OR c.phone = :phoneDigits')
            ->setParameter('business', $business)
            ->setParameter('email', mb_strtolower($clean))
            ->setParameter('phone', $clean)
            ->setParameter('phoneDigits', $digits)
            ->orderBy('lc.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
