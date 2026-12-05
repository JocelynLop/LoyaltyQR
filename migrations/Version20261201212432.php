<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261201212432 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE business ADD secondary_color VARCHAR(20) DEFAULT NULL, ADD card_style VARCHAR(30) DEFAULT \'gradient\' NOT NULL, ADD stamp_icon VARCHAR(30) DEFAULT \'check\' NOT NULL, ADD stamp_shape VARCHAR(20) DEFAULT \'circle\' NOT NULL, ADD card_subtitle VARCHAR(120) DEFAULT NULL, ADD whatsapp_country_code VARCHAR(6) DEFAULT \'52\' NOT NULL, ADD whatsapp_template LONGTEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE loyalty_card ADD reward_token VARCHAR(64) DEFAULT NULL, ADD created_at DATETIME DEFAULT NULL, ADD last_activity_at DATETIME DEFAULT NULL, ADD last_redeemed_at DATETIME DEFAULT NULL, ADD last_whatsapp_sent_at DATETIME DEFAULT NULL');
        $this->addSql('UPDATE loyalty_card lc SET created_at = COALESCE((SELECT MIN(st.created_at) FROM stamp_transaction st WHERE st.loyalty_card_id = lc.id), NOW()), last_activity_at = COALESCE((SELECT MAX(st.created_at) FROM stamp_transaction st WHERE st.loyalty_card_id = lc.id), NOW())');
        $this->addSql('UPDATE loyalty_card lc INNER JOIN reward_program rp ON rp.id = lc.program_id SET lc.reward_token = MD5(CONCAT(lc.id, \'-\', UUID())) WHERE lc.current_stamps >= rp.required_stamps');
        $this->addSql('ALTER TABLE loyalty_card MODIFY created_at DATETIME NOT NULL, MODIFY last_activity_at DATETIME NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE business DROP secondary_color, DROP card_style, DROP stamp_icon, DROP stamp_shape, DROP card_subtitle, DROP whatsapp_country_code, DROP whatsapp_template');
        $this->addSql('ALTER TABLE loyalty_card DROP reward_token, DROP created_at, DROP last_activity_at, DROP last_redeemed_at, DROP last_whatsapp_sent_at');
    }
}
