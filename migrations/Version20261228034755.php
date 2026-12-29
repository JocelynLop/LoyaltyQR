<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Optimización de consultas para negocios con muchos clientes (2026-12-27).
 *
 * 1. `stamp_transaction.business_id`: copia desnormalizada del negocio de la tarjeta. Permite que
 *    Movimientos, Analíticas y los KPIs del Resumen filtren por negocio + fecha con un índice, sin
 *    unir todas las tarjetas del negocio. Se rellena desde `loyalty_card` ANTES de volverla
 *    NOT NULL, así que la migración es segura con datos existentes. A partir de aquí la asigna
 *    `StampTransaction::setLoyaltyCard()` automáticamente.
 * 2. Índices compuestos:
 *    - `idx_tx_business_created (business_id, created_at)`  → movimientos del negocio por periodo.
 *    - `idx_tx_card_created (loyalty_card_id, created_at)`  → primer/último movimiento de una
 *      tarjeta, "¿ya selló hoy?", inactivos.
 *    - `idx_card_business_customer (business_id, customer_id)` → clientes distintos del negocio
 *      (límite del plan, lista de Clientes, panel de suscripciones).
 *
 * Los índices se crean antes que la FK para que MySQL no genere un índice automático extra.
 * En tablas grandes, `ALTER TABLE` + `UPDATE` pueden tardar (en la prueba de carga con 549,000
 * movimientos fueron unos segundos): conviene correrla en horario de poco uso.
 */
final class Version20261228034755 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Optimización: business_id en stamp_transaction (rellenado desde loyalty_card) e índices compuestos por negocio/tarjeta + fecha.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX idx_card_business_customer ON loyalty_card (business_id, customer_id)');

        // Columna nullable → rellenar desde la tarjeta → NOT NULL (seguro con datos existentes).
        $this->addSql('ALTER TABLE stamp_transaction ADD business_id INT DEFAULT NULL');
        $this->addSql('UPDATE stamp_transaction s INNER JOIN loyalty_card lc ON lc.id = s.loyalty_card_id SET s.business_id = lc.business_id');
        $this->addSql('ALTER TABLE stamp_transaction MODIFY business_id INT NOT NULL');

        $this->addSql('CREATE INDEX IDX_D8DFF769A89DB457 ON stamp_transaction (business_id)');
        $this->addSql('CREATE INDEX idx_tx_business_created ON stamp_transaction (business_id, created_at)');
        $this->addSql('CREATE INDEX idx_tx_card_created ON stamp_transaction (loyalty_card_id, created_at)');
        $this->addSql('ALTER TABLE stamp_transaction ADD CONSTRAINT FK_D8DFF769A89DB457 FOREIGN KEY (business_id) REFERENCES business (id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stamp_transaction DROP FOREIGN KEY FK_D8DFF769A89DB457');
        $this->addSql('DROP INDEX idx_tx_business_created ON stamp_transaction');
        $this->addSql('DROP INDEX idx_tx_card_created ON stamp_transaction');
        $this->addSql('DROP INDEX IDX_D8DFF769A89DB457 ON stamp_transaction');
        $this->addSql('ALTER TABLE stamp_transaction DROP business_id');
        $this->addSql('DROP INDEX idx_card_business_customer ON loyalty_card');
    }
}
