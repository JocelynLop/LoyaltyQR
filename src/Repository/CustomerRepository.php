<?php

namespace App\Repository;

use App\Entity\Business;
use App\Entity\Customer;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Repositorio Doctrine para la entidad `Customer`.
 *
 * Provee búsquedas por correo electrónico (insensible a mayúsculas) o teléfono,
 * tanto acotadas a un negocio específico (aislamiento multi-negocio) como globales
 * (para autenticar y agrupar las cuentas del mismo cliente en `/mi-tarjeta`).
 *
 * @extends ServiceEntityRepository<Customer>
 */
class CustomerRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Customer::class);
    }

    /**
     * Busca un único cliente dentro de un negocio concreto usando correo o teléfono.
     *
     * Se usa en el portal del programa (`/p/{token}`) y en el portal acotado al negocio
     * (`/negocio/{id}/cliente`) para garantizar aislamiento estricto entre comercios.
     */
    public function findOneByBusinessAndEmailOrPhone(Business $business, string $identifier): ?Customer
    {
        $clean = trim($identifier);
        if ($clean === '') {
            return null;
        }

        return $this->createQueryBuilder('c')
            ->andWhere('c.business = :business')
            ->andWhere('LOWER(c.email) = :email OR c.phone = :phone')
            ->setParameter('business', $business)
            ->setParameter('email', mb_strtolower($clean))
            ->setParameter('phone', $clean)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Obtiene todos los registros de cliente en distintos negocios que coincidan con
     * el correo electrónico o teléfono proporcionado, cargando también su `Business`.
     *
     * El controlador valida individualmente la contraseña de cada candidato devuelto
     * antes de otorgar acceso en la sesión global de cliente.
     *
     * @return Customer[]
     */
    public function findAllByEmailOrPhone(string $identifier): array
    {
        $clean = trim($identifier);
        if ($clean === '') {
            return [];
        }

        return $this->createQueryBuilder('c')
            ->innerJoin('c.business', 'b')
            ->addSelect('b')
            ->andWhere('LOWER(c.email) = :email OR c.phone = :phone')
            ->setParameter('email', mb_strtolower($clean))
            ->setParameter('phone', $clean)
            ->orderBy('c.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Busca todas las cuentas de cliente (potencialmente en distintos negocios) que
     * comparten el hash de un mismo token de restablecimiento de contraseña vigente.
     *
     * @return Customer[]
     */
    public function findAllByValidResetTokenHash(string $hash): array
    {
        return $this->createQueryBuilder('c')
            ->innerJoin('c.business', 'b')
            ->addSelect('b')
            ->andWhere('c.resetTokenHash = :hash')
            ->andWhere('c.resetTokenExpiresAt > :now')
            ->setParameter('hash', $hash)
            ->setParameter('now', new \DateTimeImmutable())
            ->getQuery()
            ->getResult();
    }
}
