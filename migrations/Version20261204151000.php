<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204151000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add password column to customer table for customer authentication and identity protection';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE customer ADD password VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE customer DROP password');
    }
}
