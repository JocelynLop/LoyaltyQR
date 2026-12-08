<?php

namespace App\Repository;

use App\Entity\Business;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;

/**
 * Repositorio Doctrine para la entidad `Business`.
 *
 * Implementa `PasswordUpgraderInterface` para que Symfony pueda re-hashear
 * automáticamente las contraseñas de los negocios cuando cambie el algoritmo
 * o el costo criptográfico recomendado.
 *
 * @extends ServiceEntityRepository<Business>
 */
class BusinessRepository extends ServiceEntityRepository implements PasswordUpgraderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Business::class);
    }

    /**
     * Actualiza (re-hashea) automáticamente la contraseña de un negocio autenticado.
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof Business) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', $user::class));
        }

        $user->setPassword($newHashedPassword);
        $this->getEntityManager()->persist($user);
        $this->getEntityManager()->flush();
    }

    /** Busca un negocio por usuario (identificador de login) sin distinguir mayúsculas/minúsculas. */
    public function findOneByUsernameCaseInsensitive(string $username): ?Business
    {
        $clean = trim($username);
        if ($clean === '') {
            return null;
        }

        return $this->createQueryBuilder('b')
            ->andWhere('LOWER(b.username) = :username')
            ->setParameter('username', mb_strtolower($clean))
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** Busca un negocio por correo de contacto sin distinguir mayúsculas/minúsculas (admin, búsquedas). */
    public function findOneByEmailCaseInsensitive(string $email): ?Business
    {
        $clean = trim($email);
        if ($clean === '') {
            return null;
        }

        return $this->createQueryBuilder('b')
            ->andWhere('LOWER(b.email) = :email')
            ->setParameter('email', mb_strtolower($clean))
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
