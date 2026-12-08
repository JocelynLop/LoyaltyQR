<?php

namespace App\Repository;

use App\Entity\Customer;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Customer>
 */
class CustomerRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Customer::class);
    }

    public function findOneByPhone(string $phone): ?Customer
    {
        $clean = trim($phone);
        if ($clean === '') {
            return null;
        }

        return $this->findOneBy(['phone' => $clean]);
    }

    public function findOneByEmailCaseInsensitive(string $email): ?Customer
    {
        $clean = trim($email);
        if ($clean === '') {
            return null;
        }

        return $this->createQueryBuilder('c')
            ->andWhere('LOWER(c.email) = :email')
            ->setParameter('email', mb_strtolower($clean))
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** Busca por teléfono o, si no coincide, por correo (identificador único de acceso del cliente). */
    public function findOneByIdentifier(string $identifier): ?Customer
    {
        $clean = trim($identifier);
        if ($clean === '') {
            return null;
        }

        return $this->findOneByPhone($clean) ?? $this->findOneByEmailCaseInsensitive($clean);
    }
}
