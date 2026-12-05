<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261130202838 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE UNIQUE INDEX UNIQ_81398E091AE26361 ON customer (qr_token)');
        $this->addSql('ALTER TABLE loyalty_card DROP FOREIGN KEY `FK_EAB8BCBD9395C3F3`');
        $this->addSql('ALTER TABLE loyalty_card ADD card_token VARCHAR(64) NOT NULL, ADD program_id INT NOT NULL');
        $this->addSql('ALTER TABLE loyalty_card ADD CONSTRAINT FK_EAB8BCBD9395C3F3 FOREIGN KEY (customer_id) REFERENCES customer (id)');
        $this->addSql('ALTER TABLE loyalty_card ADD CONSTRAINT FK_EAB8BCBD3EB8070A FOREIGN KEY (program_id) REFERENCES reward_program (id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_EAB8BCBD670350FD ON loyalty_card (card_token)');
        $this->addSql('CREATE INDEX IDX_EAB8BCBD3EB8070A ON loyalty_card (program_id)');
        $this->addSql('ALTER TABLE reward_program ADD qr_token VARCHAR(64) DEFAULT NULL');
        $this->addSql('UPDATE reward_program SET qr_token = MD5(CONCAT(id, \'-\', UUID())) WHERE qr_token IS NULL OR qr_token = \'\'');
        $this->addSql('ALTER TABLE reward_program MODIFY qr_token VARCHAR(64) NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_785A8A7C1AE26361 ON reward_program (qr_token)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP INDEX UNIQ_81398E091AE26361 ON customer');
        $this->addSql('ALTER TABLE loyalty_card DROP FOREIGN KEY FK_EAB8BCBD9395C3F3');
        $this->addSql('ALTER TABLE loyalty_card DROP FOREIGN KEY FK_EAB8BCBD3EB8070A');
        $this->addSql('DROP INDEX UNIQ_EAB8BCBD670350FD ON loyalty_card');
        $this->addSql('DROP INDEX IDX_EAB8BCBD3EB8070A ON loyalty_card');
        $this->addSql('ALTER TABLE loyalty_card DROP card_token, DROP program_id');
        $this->addSql('ALTER TABLE loyalty_card ADD CONSTRAINT `FK_EAB8BCBD9395C3F3` FOREIGN KEY (customer_id) REFERENCES reward_program (id)');
        $this->addSql('DROP INDEX UNIQ_785A8A7C1AE26361 ON reward_program');
        $this->addSql('ALTER TABLE reward_program DROP qr_token');
    }
}
