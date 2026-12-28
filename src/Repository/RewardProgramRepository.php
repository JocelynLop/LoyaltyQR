<?php

namespace App\Repository;

use App\Entity\Business;
use App\Entity\RewardProgram;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Repositorio Doctrine para la entidad `RewardProgram`.
 *
 * Utiliza los métodos estándar de `ServiceEntityRepository` (`find`, `findBy`, `findOneBy`)
 * para listar los programas de un negocio y resolver el portal público por `qrToken`.
 *
 * @extends ServiceEntityRepository<RewardProgram>
 */
class RewardProgramRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RewardProgram::class);
    }

    /** Cuenta los programas activos (no archivados) de un negocio, para validar `Business::programLimit`. */
    public function countActiveByBusiness(Business $business): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->andWhere('r.business = :business')
            ->andWhere('r.isActive = true')
            ->setParameter('business', $business)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Programas activos de varios negocios en UNA consulta (listado de negocios del admin;
     * antes era una consulta por negocio).
     *
     * @param list<int> $businessIds
     *
     * @return array<int, int> id de negocio => programas activos
     */
    public function countActiveByBusinessIds(array $businessIds): array
    {
        if ($businessIds === []) {
            return [];
        }

        $rows = $this->createQueryBuilder('r')
            ->select('IDENTITY(r.business) AS businessId, COUNT(r.id) AS total')
            ->andWhere('r.business IN (:ids)')
            ->andWhere('r.isActive = true')
            ->setParameter('ids', $businessIds)
            ->groupBy('r.business')
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['businessId']] = (int) $row['total'];
        }

        return $counts;
    }
}
