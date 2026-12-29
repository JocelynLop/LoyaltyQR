<?php

namespace App\Repository;

use App\Entity\Customer;
use App\Util\PhoneNumber;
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

    /**
     * Busca por teléfono. Lo escrito se normaliza a 10 dígitos sin código de país (`PhoneNumber`), así
     * `+52 229 123 4567`, `229-123-4567` y `2291234567` encuentran al mismo cliente.
     * `phoneLookupCandidates()` conserva además el valor tal cual por si existe algún registro
     * antiguo guardado antes de esa regla.
     */
    public function findOneByPhone(string $phone): ?Customer
    {
        $candidates = self::phoneLookupCandidates($phone);
        if ($candidates === []) {
            return null;
        }

        return $this->createQueryBuilder('c')
            ->andWhere('c.phone IN (:phones)')
            ->setParameter('phones', $candidates)
            // Si hubiera un registro antiguo con código de país junto al de 10 dígitos, gana el de 10.
            ->orderBy('LENGTH(c.phone)', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Valores de `customer.phone` con los que se busca un teléfono escrito por alguien:
     * su forma normalizada de 10 dígitos y, como respaldo, el texto/dígitos tal cual.
     * Vacío si es un correo o no trae dígitos.
     *
     * @return list<string>
     */
    public static function phoneLookupCandidates(string $raw): array
    {
        $clean = trim($raw);
        if ($clean === '' || str_contains($clean, '@')) {
            return [];
        }

        $digits = preg_replace('/\D+/', '', $clean) ?? '';
        if ($digits === '') {
            return [];
        }

        return array_values(array_unique(array_filter([PhoneNumber::normalize($digits), $digits, $clean])));
    }

    /** Busca un cliente por correo sin distinguir mayúsculas/minúsculas. */
    public function findOneByEmailCaseInsensitive(string $email): ?Customer
    {
        $clean = trim($email);
        if ($clean === '') {
            return null;
        }

        return $this->createQueryBuilder('c')
        // Sin LOWER(): la collation de la columna (`*_ci`) ya compara sin distinguir mayúsculas,
        // y así se usa su índice UNIQUE en vez de recorrer la tabla.
            ->andWhere('c.email = :email')
            ->setParameter('email', $clean)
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
        if ($customer === null || !$this->nameMatches($customer, $name)) {
            return null;
        }

        return $customer;
    }

    /**
     * ¿El nombre escrito coincide con el registrado? (ignora mayúsculas, tildes y espacios
     * repetidos). Única regla de "prueba de identidad" del cliente: la usan `/acceso` y el
     * portal del QR (`/p/{token}`) cuando el WhatsApp ya existe.
     */
    public function nameMatches(Customer $customer, string $name): bool
    {
        $input = $this->normalizeNameForComparison($name);
        $stored = $this->normalizeNameForComparison((string) $customer->getName());

        return $input !== '' && $stored !== '' && $input === $stored;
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
