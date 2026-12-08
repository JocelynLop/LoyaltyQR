<?php

namespace App\Repository;

use App\Entity\PaymentSettings;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PaymentSettings>
 */
class PaymentSettingsRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PaymentSettings::class);
    }

    /** Siempre hay una única fila (`id = 1`); la crea la primera vez que se necesita. */
    public function getOrCreate(): PaymentSettings
    {
        $settings = $this->find(1);
        if ($settings === null) {
            $settings = new PaymentSettings();
            $em = $this->getEntityManager();
            $em->persist($settings);
            $em->flush();
        }

        return $settings;
    }
}
