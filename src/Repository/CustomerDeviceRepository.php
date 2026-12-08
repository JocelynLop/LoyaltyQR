<?php

namespace App\Repository;

use App\Entity\CustomerDevice;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CustomerDevice>
 */
class CustomerDeviceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CustomerDevice::class);
    }

    public function findOneBySelector(string $selector): ?CustomerDevice
    {
        return $this->findOneBy(['selector' => $selector]);
    }
}
