<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261207162022 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'business.primary_color nullable: el admin ya no lo fija al crear un negocio';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE business CHANGE primary_color primary_color VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE business CHANGE primary_color primary_color VARCHAR(255) NOT NULL');
    }
}
