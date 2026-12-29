<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Los comprobantes de pago salen de `public/uploads/payment_proofs/` a `var/uploads/payment_proofs/`
 * (ya no son públicos). En la BD pasa de guardarse la URL pública a solo el nombre de archivo.
 *
 * ⚠️ Al desplegar, mover también los archivos físicos:
 *    public/uploads/payment_proofs/*  →  var/uploads/payment_proofs/
 */
final class Version20261227233509 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Comprobantes de pago fuera de public/: payment_proof_path guarda solo el nombre de archivo.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE business SET payment_proof_path = SUBSTRING_INDEX(payment_proof_path, '/', -1) WHERE payment_proof_path LIKE '/uploads/payment_proofs/%'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE business SET payment_proof_path = CONCAT('/uploads/payment_proofs/', payment_proof_path) WHERE payment_proof_path IS NOT NULL AND payment_proof_path NOT LIKE '/%'");
    }
}
