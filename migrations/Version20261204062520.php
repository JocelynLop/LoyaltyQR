<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261204062520 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE customer ADD business_id INT DEFAULT NULL');
        $this->addSql('UPDATE customer c SET c.business_id = (SELECT lc.business_id FROM loyalty_card lc WHERE lc.customer_id = c.id ORDER BY lc.id ASC LIMIT 1)');
        $this->addSql('INSERT INTO customer (business_id, name, phone, email, qr_token) SELECT DISTINCT lc.business_id, c.name, c.phone, c.email, MD5(CONCAT(c.id, \'-\', lc.business_id, \'-\', UUID())) FROM loyalty_card lc INNER JOIN customer c ON c.id = lc.customer_id WHERE c.business_id IS NOT NULL AND lc.business_id <> c.business_id');
        $this->addSql('UPDATE loyalty_card lc INNER JOIN customer orig ON orig.id = lc.customer_id INNER JOIN customer dup ON dup.business_id = lc.business_id AND dup.email = orig.email AND dup.id <> orig.id SET lc.customer_id = dup.id WHERE orig.business_id <> lc.business_id');
        $this->addSql('DELETE FROM customer WHERE business_id IS NULL');
        $this->addSql('ALTER TABLE customer MODIFY business_id INT NOT NULL');
        $this->addSql('ALTER TABLE customer ADD CONSTRAINT FK_81398E09A89DB457 FOREIGN KEY (business_id) REFERENCES business (id)');
        $this->addSql('CREATE INDEX IDX_81398E09A89DB457 ON customer (business_id)');
        $this->addSql('ALTER TABLE reward_program ADD one_stamp_per_day TINYINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE customer DROP FOREIGN KEY FK_81398E09A89DB457');
        $this->addSql('DROP INDEX IDX_81398E09A89DB457 ON customer');
        $this->addSql('ALTER TABLE customer DROP business_id');
        $this->addSql('ALTER TABLE reward_program DROP one_stamp_per_day');
    }
}
