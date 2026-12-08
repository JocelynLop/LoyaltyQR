<?php

namespace App\Repository;

use App\Entity\CustomerLinkRequest;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CustomerLinkRequest>
 */
class CustomerLinkRequestRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CustomerLinkRequest::class);
    }

    public function findOneValidByCode(string $code): ?CustomerLinkRequest
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.code = :code')
            ->andWhere('r.usedAt IS NULL')
            ->andWhere('r.expiresAt > :now')
            ->setParameter('code', $code)
            ->setParameter('now', new \DateTimeImmutable())
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
