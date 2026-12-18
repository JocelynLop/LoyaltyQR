<?php

namespace App\Repository;

use App\Entity\Plan;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Plan>
 */
class PlanRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Plan::class);
    }

    /** @return Plan[] Todos los planes (incluye retirados), para el panel admin. */
    public function findAllOrderedByCost(): array
    {
        return $this->createQueryBuilder('p')
            ->orderBy('p.active', 'DESC')
            ->addOrderBy('p.monthlyCost', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
