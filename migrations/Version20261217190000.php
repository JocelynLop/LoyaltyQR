<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Elimina las tablas legadas customer_magic_link y customer_link_request tras simplificar el acceso de clientes.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE customer_link_request DROP FOREIGN KEY FK_482916739395C3F3');
        $this->addSql('ALTER TABLE customer_link_request DROP FOREIGN KEY FK_48291673EC22141A');
        $this->addSql('ALTER TABLE customer_magic_link DROP FOREIGN KEY FK_9689B5449395C3F3');
        $this->addSql('DROP TABLE customer_link_request');
        $this->addSql('DROP TABLE customer_magic_link');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE TABLE customer_link_request (id INT AUTO_INCREMENT NOT NULL, code VARCHAR(10) NOT NULL, created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, used_at DATETIME DEFAULT NULL, customer_id INT NOT NULL, confirmed_by_business_id INT NOT NULL, UNIQUE INDEX UNIQ_4829167377153098 (code), INDEX IDX_482916739395C3F3 (customer_id), INDEX IDX_48291673EC22141A (confirmed_by_business_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE customer_magic_link (id INT AUTO_INCREMENT NOT NULL, token_hash VARCHAR(64) NOT NULL, created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, used_at DATETIME DEFAULT NULL, customer_id INT NOT NULL, UNIQUE INDEX UNIQ_9689B544B3BC57DA (token_hash), INDEX IDX_9689B5449395C3F3 (customer_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE customer_link_request ADD CONSTRAINT FK_482916739395C3F3 FOREIGN KEY (customer_id) REFERENCES customer (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE customer_link_request ADD CONSTRAINT FK_48291673EC22141A FOREIGN KEY (confirmed_by_business_id) REFERENCES business (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE customer_magic_link ADD CONSTRAINT FK_9689B5449395C3F3 FOREIGN KEY (customer_id) REFERENCES customer (id) ON DELETE CASCADE');
    }
}
