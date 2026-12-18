<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217054500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Agrega redeem_code y redeem_code_expires_at a loyalty_card para validar canjes con código de 5 minutos enviado por WhatsApp.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE loyalty_card ADD redeem_code VARCHAR(12) DEFAULT NULL, ADD redeem_code_expires_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE loyalty_card DROP redeem_code, DROP redeem_code_expires_at');
    }
}
