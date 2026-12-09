<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261208182541 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Agrega cover_image_path a business: franja de fotos del estilo de tarjeta "photo".';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE business ADD cover_image_path VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE business DROP cover_image_path');
    }
}
