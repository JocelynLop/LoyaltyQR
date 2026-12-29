<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Util\PhoneNumber;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Teléfonos a 10 dígitos sin código de país (2026-12-28). Solo datos, no cambia el esquema.
 *
 * Desde esta versión el sistema es solo para México y guarda los teléfonos (WhatsApp de
 * clientes y del negocio) SIEMPRE con 10 dígitos, sin código de país (`App\Util\PhoneNumber`). Esta
 * migración limpia lo que ya estaba guardado de otra forma:
 * - `customer.phone`: `52XXXXXXXXXX` / `521XXXXXXXXXX` pasan a `XXXXXXXXXX`. Si ese número de
 *   10 dígitos ya lo tiene OTRO cliente (la misma persona registrada dos veces, con y sin código de país),
 *   no se toca: la columna es UNIQUE y fusionar cuentas es una decisión manual. Esos casos se
 *   listan en la salida de la migración.
 * - `business.whatsapp`: se quita formato y código de país si el resultado tiene 10 dígitos.
 *
 * Lo que no se puede normalizar se deja igual; la búsqueda por teléfono conserva el valor tal
 * cual como respaldo (`CustomerRepository::phoneLookupCandidates`), así nadie pierde el acceso.
 * `down()` no hace nada: no se sabe qué código de país tenía cada número originalmente.
 */
final class Version20261228220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Normaliza customer.phone y business.whatsapp a 10 dígitos sin código de país (México).';
    }

    public function up(Schema $schema): void
    {
        $customers = $this->connection->fetchAllAssociative('SELECT id, phone FROM customer');
        $taken = [];
        foreach ($customers as $row) {
            $taken[(string) $row['phone']] = (int) $row['id'];
        }

        foreach ($customers as $row) {
            $phone = (string) $row['phone'];
            $normalized = PhoneNumber::normalize($phone);
            if ($normalized === null || $normalized === $phone) {
                continue;
            }

            if (isset($taken[$normalized])) {
                $this->write(sprintf(
                    '  ! customer #%d (%s) no se normalizó: %s ya pertenece al customer #%d (revisar a mano).',
                    $row['id'],
                    $phone,
                    $normalized,
                    $taken[$normalized],
                ));
                continue;
            }

            unset($taken[$phone]);
            $taken[$normalized] = (int) $row['id'];
            $this->addSql('UPDATE customer SET phone = :phone WHERE id = :id', ['phone' => $normalized, 'id' => $row['id']]);
        }

        foreach ($this->connection->fetchAllAssociative('SELECT id, whatsapp FROM business WHERE whatsapp IS NOT NULL') as $row) {
            $normalized = PhoneNumber::normalize((string) $row['whatsapp']);
            if ($normalized !== null && $normalized !== $row['whatsapp']) {
                $this->addSql('UPDATE business SET whatsapp = :whatsapp WHERE id = :id', ['whatsapp' => $normalized, 'id' => $row['id']]);
            }
        }

        // Para que Doctrine no avise "sin SQL" cuando ya todo estaba en 10 dígitos.
        $this->addSql('SELECT 1');
    }

    public function down(Schema $schema): void
    {
        // Sin reversa: no se sabe con qué código de país estaba guardado cada número.
    }
}
