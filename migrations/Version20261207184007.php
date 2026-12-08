<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261207184007 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE customer_device (id INT AUTO_INCREMENT NOT NULL, selector VARCHAR(64) NOT NULL, validator_hash VARCHAR(64) NOT NULL, created_at DATETIME NOT NULL, last_used_at DATETIME DEFAULT NULL, expires_at DATETIME NOT NULL, user_agent VARCHAR(255) DEFAULT NULL, customer_id INT NOT NULL, UNIQUE INDEX UNIQ_B8EA6ADF9692E25D (selector), INDEX IDX_B8EA6ADF9395C3F3 (customer_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE customer_link_request (id INT AUTO_INCREMENT NOT NULL, code VARCHAR(10) NOT NULL, created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, used_at DATETIME DEFAULT NULL, customer_id INT NOT NULL, confirmed_by_business_id INT NOT NULL, UNIQUE INDEX UNIQ_4829167377153098 (code), INDEX IDX_482916739395C3F3 (customer_id), INDEX IDX_48291673EC22141A (confirmed_by_business_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE customer_magic_link (id INT AUTO_INCREMENT NOT NULL, token_hash VARCHAR(64) NOT NULL, created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, used_at DATETIME DEFAULT NULL, customer_id INT NOT NULL, UNIQUE INDEX UNIQ_9689B544B3BC57DA (token_hash), INDEX IDX_9689B5449395C3F3 (customer_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE payment_settings (id INT NOT NULL, bank_name VARCHAR(255) DEFAULT NULL, clabe VARCHAR(60) DEFAULT NULL, account_holder VARCHAR(255) DEFAULT NULL, instructions LONGTEXT DEFAULT NULL, terms_text LONGTEXT DEFAULT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE plan (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(100) NOT NULL, description LONGTEXT DEFAULT NULL, monthly_cost NUMERIC(10, 2) NOT NULL, program_limit INT DEFAULT NULL, customer_limit INT DEFAULT NULL, active TINYINT DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE customer_device ADD CONSTRAINT FK_B8EA6ADF9395C3F3 FOREIGN KEY (customer_id) REFERENCES customer (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE customer_link_request ADD CONSTRAINT FK_482916739395C3F3 FOREIGN KEY (customer_id) REFERENCES customer (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE customer_link_request ADD CONSTRAINT FK_48291673EC22141A FOREIGN KEY (confirmed_by_business_id) REFERENCES business (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE customer_magic_link ADD CONSTRAINT FK_9689B5449395C3F3 FOREIGN KEY (customer_id) REFERENCES customer (id) ON DELETE CASCADE');
        $this->addSql('DROP INDEX UNIQ_IDENTIFIER_EMAIL ON business');
        $this->addSql('ALTER TABLE business ADD username VARCHAR(180) NOT NULL, ADD owner_name VARCHAR(180) DEFAULT NULL, ADD whatsapp VARCHAR(20) NOT NULL, ADD customer_number VARCHAR(20) DEFAULT NULL, ADD ask_email VARCHAR(10) DEFAULT \'optional\' NOT NULL, ADD ask_sex VARCHAR(10) DEFAULT \'off\' NOT NULL, ADD ask_birthdate VARCHAR(10) DEFAULT \'off\' NOT NULL, ADD customer_limit INT DEFAULT NULL, ADD signup_at DATETIME NOT NULL, ADD deactivation_reason LONGTEXT DEFAULT NULL, ADD payment_proof_path VARCHAR(255) DEFAULT NULL, ADD payment_proof_uploaded_at DATETIME DEFAULT NULL, ADD payment_proof_status VARCHAR(10) DEFAULT \'none\' NOT NULL, ADD payment_rejection_reason LONGTEXT DEFAULT NULL, ADD recovery_key_hash VARCHAR(255) DEFAULT NULL, ADD failed_key_attempts INT DEFAULT 0 NOT NULL, ADD account_locked TINYINT DEFAULT 0 NOT NULL, ADD plan_id INT DEFAULT NULL, DROP reset_token_hash, CHANGE email email VARCHAR(180) DEFAULT NULL, CHANGE password password VARCHAR(255) DEFAULT NULL, CHANGE reset_token_expires_at deactivated_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE business ADD CONSTRAINT FK_8D36E38E899029B FOREIGN KEY (plan_id) REFERENCES plan (id) ON DELETE SET NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_BUSINESS_USERNAME ON business (username)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_BUSINESS_CUSTOMER_NUMBER ON business (customer_number)');
        $this->addSql('CREATE INDEX IDX_8D36E38E899029B ON business (plan_id)');
        $this->addSql('ALTER TABLE customer DROP FOREIGN KEY `FK_81398E09A89DB457`');
        $this->addSql('DROP INDEX IDX_81398E09A89DB457 ON customer');
        $this->addSql('DROP INDEX UNIQ_81398E091AE26361 ON customer');
        $this->addSql('ALTER TABLE customer ADD sex VARCHAR(20) DEFAULT NULL, ADD birth_month INT DEFAULT NULL, ADD birth_day INT DEFAULT NULL, ADD registered_at DATETIME NOT NULL, DROP password, DROP qr_token, DROP business_id, DROP reset_token_hash, DROP reset_token_expires_at, CHANGE email email VARCHAR(255) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_CUSTOMER_PHONE ON customer (phone)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_CUSTOMER_EMAIL ON customer (email)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE customer_device DROP FOREIGN KEY FK_B8EA6ADF9395C3F3');
        $this->addSql('ALTER TABLE customer_link_request DROP FOREIGN KEY FK_482916739395C3F3');
        $this->addSql('ALTER TABLE customer_link_request DROP FOREIGN KEY FK_48291673EC22141A');
        $this->addSql('ALTER TABLE customer_magic_link DROP FOREIGN KEY FK_9689B5449395C3F3');
        $this->addSql('DROP TABLE customer_device');
        $this->addSql('DROP TABLE customer_link_request');
        $this->addSql('DROP TABLE customer_magic_link');
        $this->addSql('DROP TABLE payment_settings');
        $this->addSql('DROP TABLE plan');
        $this->addSql('ALTER TABLE business DROP FOREIGN KEY FK_8D36E38E899029B');
        $this->addSql('DROP INDEX UNIQ_BUSINESS_USERNAME ON business');
        $this->addSql('DROP INDEX UNIQ_BUSINESS_CUSTOMER_NUMBER ON business');
        $this->addSql('DROP INDEX IDX_8D36E38E899029B ON business');
        $this->addSql('ALTER TABLE business ADD reset_token_hash VARCHAR(64) DEFAULT NULL, ADD reset_token_expires_at DATETIME DEFAULT NULL, DROP username, DROP owner_name, DROP whatsapp, DROP customer_number, DROP ask_email, DROP ask_sex, DROP ask_birthdate, DROP customer_limit, DROP signup_at, DROP deactivated_at, DROP deactivation_reason, DROP payment_proof_path, DROP payment_proof_uploaded_at, DROP payment_proof_status, DROP payment_rejection_reason, DROP recovery_key_hash, DROP failed_key_attempts, DROP account_locked, DROP plan_id, CHANGE email email VARCHAR(180) NOT NULL, CHANGE password password VARCHAR(255) NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_IDENTIFIER_EMAIL ON business (email)');
        $this->addSql('DROP INDEX UNIQ_CUSTOMER_PHONE ON customer');
        $this->addSql('DROP INDEX UNIQ_CUSTOMER_EMAIL ON customer');
        $this->addSql('ALTER TABLE customer ADD password VARCHAR(255) DEFAULT NULL, ADD qr_token VARCHAR(64) NOT NULL, ADD business_id INT NOT NULL, ADD reset_token_hash VARCHAR(64) DEFAULT NULL, ADD reset_token_expires_at DATETIME DEFAULT NULL, DROP sex, DROP birth_month, DROP birth_day, DROP registered_at, CHANGE email email VARCHAR(255) NOT NULL');
        $this->addSql('ALTER TABLE customer ADD CONSTRAINT `FK_81398E09A89DB457` FOREIGN KEY (business_id) REFERENCES business (id)');
        $this->addSql('CREATE INDEX IDX_81398E09A89DB457 ON customer (business_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_81398E091AE26361 ON customer (qr_token)');
    }
}
