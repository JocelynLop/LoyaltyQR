<?php

namespace App\Repository;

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

//    /**
//     * @return RewardProgram[] Returns an array of RewardProgram objects
//     */
//    public function findByExampleField($value): array
//    {
//        return $this->createQueryBuilder('r')
//            ->andWhere('r.exampleField = :val')
//            ->setParameter('val', $value)
//            ->orderBy('r.id', 'ASC')
//            ->setMaxResults(10)
//            ->getQuery()
//            ->getResult()
//        ;
//    }

//    public function findOneBySomeField($value): ?RewardProgram
//    {
//        return $this->createQueryBuilder('r')
//            ->andWhere('r.exampleField = :val')
//            ->setParameter('val', $value)
//            ->getQuery()
//            ->getOneOrNullResult()
//        ;
//    }
}
