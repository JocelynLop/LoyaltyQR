<?php

namespace App\Repository;

use App\Entity\AdminUser;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;

/**
 * Repositorio Doctrine para la entidad `AdminUser`.
 *
 * @extends ServiceEntityRepository<AdminUser>
 */
class AdminUserRepository extends ServiceEntityRepository implements PasswordUpgraderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AdminUser::class);
    }

    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof AdminUser) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', $user::class));
        }

        $user->setPassword($newHashedPassword);
        $this->getEntityManager()->persist($user);
        $this->getEntityManager()->flush();
    }

    /** Busca un administrador por correo sin distinguir mayúsculas/minúsculas. */
    public function findOneByEmailCaseInsensitive(string $email): ?AdminUser
    {
        $clean = trim($email);
        if ($clean === '') {
            return null;
        }

        return $this->createQueryBuilder('a')
            ->andWhere('LOWER(a.email) = :email')
            ->setParameter('email', mb_strtolower($clean))
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
