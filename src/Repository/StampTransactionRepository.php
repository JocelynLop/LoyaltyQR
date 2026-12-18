<?php

namespace App\Repository;

use App\Entity\Business;
use App\Entity\Customer;
use App\Entity\LoyaltyCard;
use App\Entity\StampTransaction;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Repositorio Doctrine para la entidad `StampTransaction`.
 *
 * Encapsula consultas de historial filtrado por negocio/periodo/tipo/programa
 * y la verificación de límite diario para programas con regla "1 sello por día".
 *
 * @extends ServiceEntityRepository<StampTransaction>
 */
class StampTransactionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, StampTransaction::class);
    }

    /**
     * Obtiene las transacciones de un negocio aplicando filtros opcionales.
     *
     * Realiza `INNER JOIN` con `loyaltyCard`, `customer` y `program` para evitar
     * consultas N+1 al renderizar la tabla de movimientos y sus resúmenes diarios.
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

    private function buildFilteredQuery(
        Business $business,
        ?\DateTimeImmutable $start,
        ?\DateTimeImmutable $end,
        ?string $type,
        ?int $programId,
        ?string $search,
    ) {
        $qb = $this->createQueryBuilder('s')
            ->innerJoin('s.loyaltyCard', 'lc')
            ->innerJoin('lc.customer', 'c')
            ->innerJoin('lc.program', 'p')
            ->addSelect('lc', 'c', 'p')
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
            $qb->andWhere('LOWER(c.name) LIKE :search OR LOWER(c.email) LIKE :search OR c.phone LIKE :searchRaw')
                ->setParameter('search', '%' . mb_strtolower($search) . '%')
                ->setParameter('searchRaw', '%' . $search . '%');
        }

        return $qb;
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
        $tomorrowStart = $todayStart->modify('+1 day');

        $count = (int) $this->createQueryBuilder('s')
            ->select('COUNT(s.id)')
            ->andWhere('s.loyaltyCard = :card')
            ->andWhere('s.type = :type')
            ->andWhere('s.createdAt >= :start')
            ->andWhere('s.createdAt < :end')
            ->setParameter('card', $card)
            ->setParameter('type', 'earn')
            ->setParameter('start', $todayStart)
            ->setParameter('end', $tomorrowStart)
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }

    /**
     * Devuelve por cada cliente del negocio las fechas mínima y máxima de sus transacciones
     * (sellos o canjes), en una sola consulta agregada para clasificar antigüedad de visitas
     * sin provocar consultas N+1.
     *
     * @return array<int, array{firstTxAt: \DateTimeImmutable, lastTxAt: \DateTimeImmutable}>
     */
    public function findActivityBoundsByCustomerForBusiness(Business $business): array
    {
        $rows = $this->createQueryBuilder('s')
            ->select('IDENTITY(lc.customer) AS customerId, MIN(s.createdAt) AS firstTxAt, MAX(s.createdAt) AS lastTxAt')
            ->innerJoin('s.loyaltyCard', 'lc')
            ->andWhere('lc.business = :business')
            ->setParameter('business', $business)
            ->groupBy('lc.customer')
            ->getQuery()
            ->getArrayResult();

        $bounds = [];
        foreach ($rows as $row) {
            if (empty($row['customerId']) || empty($row['firstTxAt']) || empty($row['lastTxAt'])) {
                continue;
            }
            $customerId = (int) $row['customerId'];
            $bounds[$customerId] = [
                'firstTxAt' => $row['firstTxAt'] instanceof \DateTimeImmutable
                    ? $row['firstTxAt']
                    : new \DateTimeImmutable((string) $row['firstTxAt']),
                'lastTxAt' => $row['lastTxAt'] instanceof \DateTimeImmutable
                    ? $row['lastTxAt']
                    : new \DateTimeImmutable((string) $row['lastTxAt']),
            ];
        }

        return $bounds;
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
            ->andWhere('lc.business = :business')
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
}
