<?php

namespace App\Repository;

use App\Entity\CustomerMagicLink;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CustomerMagicLink>
 */
class CustomerMagicLinkRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CustomerMagicLink::class);
    }

    public function findOneValidByTokenHash(string $tokenHash): ?CustomerMagicLink
    {
        return $this->createQueryBuilder('l')
            ->andWhere('l.tokenHash = :hash')
            ->andWhere('l.usedAt IS NULL')
            ->andWhere('l.expiresAt > :now')
            ->setParameter('hash', $tokenHash)
            ->setParameter('now', new \DateTimeImmutable())
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
