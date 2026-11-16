<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 6, palier 6 : les remboursements. Une demande par ligne d'achat, son motif, la décision du super-admin et
 * son motif, la référence du remboursement chez Paystack.
 */
final class Version20261116400000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les remboursements de la place de marché.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE purchase_refund (id BINARY(16) NOT NULL, purchase_item_id BINARY(16) NOT NULL, status VARCHAR(16) NOT NULL, reason TEXT NOT NULL, refusal VARCHAR(500) DEFAULT NULL, decided_at BIGINT DEFAULT NULL, decided_by VARCHAR(255) DEFAULT NULL, paystack_refund_id VARCHAR(64) DEFAULT NULL, created_at BIGINT NOT NULL, PRIMARY KEY (id), UNIQUE INDEX uniq_purchase_refund_item (purchase_item_id), INDEX idx_purchase_refund_status (status, created_at), INDEX idx_purchase_refund_paystack (paystack_refund_id), CONSTRAINT fk_purchase_refund_item FOREIGN KEY (purchase_item_id) REFERENCES purchase_item (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE purchase_refund');
    }
}
