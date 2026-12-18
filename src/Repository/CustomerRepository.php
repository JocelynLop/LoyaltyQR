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

        $found = $this->findOneBy(['phone' => $clean]);
        if ($found !== null) {
            return $found;
        }

        if (!str_contains($clean, '@')) {
            $digits = preg_replace('/\D+/', '', $clean) ?? '';
            if ($digits !== '' && $digits !== $clean) {
                return $this->findOneBy(['phone' => $digits]);
            }
        }

        return null;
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

    /**
     * Busca un cliente por correo o teléfono y verifica que el nombre proporcionado
     * coincida con el registrado (ignorando mayúsculas, tildes y espacios repetidos).
     */
    public function findOneByNameAndIdentifier(string $name, string $identifier): ?Customer
    {
        $normalizedInput = $this->normalizeNameForComparison($name);
        if ($normalizedInput === '') {
            return null;
        }

        $customer = $this->findOneByIdentifier($identifier);
        if ($customer === null) {
            return null;
        }

        $storedName = $this->normalizeNameForComparison((string) $customer->getName());
        if ($storedName === '' || $storedName !== $normalizedInput) {
            return null;
        }

        return $customer;
    }

    private function normalizeNameForComparison(string $name): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($name)) ?? '';
        $lower = mb_strtolower($collapsed, 'UTF-8');

        return strtr($lower, [
            'á' => 'a',
            'à' => 'a',
            'ä' => 'a',
            'â' => 'a',
            'é' => 'e',
            'è' => 'e',
            'ë' => 'e',
            'ê' => 'e',
            'í' => 'i',
            'ì' => 'i',
            'ï' => 'i',
            'î' => 'i',
            'ó' => 'o',
            'ò' => 'o',
            'ö' => 'o',
            'ô' => 'o',
            'ú' => 'u',
            'ù' => 'u',
            'ü' => 'u',
            'û' => 'u',
            'ñ' => 'n',
        ]);
    }
}
