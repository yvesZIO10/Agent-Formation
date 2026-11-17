<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 6, palier 6, PR 5 : les revenus et les reversements. Le compte où une entreprise reçoit ses ventes (un
 * destinataire Paystack : sa référence et les quatre derniers chiffres seulement), et les virements Paystack
 * Transfers de chaque échéance, auxquels les lignes de vente se rattachent.
 */
final class Version20261117000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les comptes de reversement et les reversements de la place de marché.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE payout_account (workspace_id BINARY(16) NOT NULL, recipient_code VARCHAR(64) NOT NULL, kind VARCHAR(16) NOT NULL, bank_code VARCHAR(32) NOT NULL, bank_name VARCHAR(120) NOT NULL, holder VARCHAR(120) NOT NULL, last4 VARCHAR(4) NOT NULL, updated_by VARCHAR(255) DEFAULT NULL, created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL, PRIMARY KEY (workspace_id), CONSTRAINT fk_payout_account_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE payout (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, period VARCHAR(16) NOT NULL, amount INT NOT NULL, status VARCHAR(16) NOT NULL, reference VARCHAR(64) NOT NULL, attempts SMALLINT NOT NULL DEFAULT 1, transfer_code VARCHAR(64) DEFAULT NULL, recipient VARCHAR(160) DEFAULT NULL, failure VARCHAR(255) DEFAULT NULL, created_at BIGINT NOT NULL, sent_at BIGINT DEFAULT NULL, settled_at BIGINT DEFAULT NULL, PRIMARY KEY (id), UNIQUE INDEX uniq_payout_reference (reference), UNIQUE INDEX uniq_payout_period (workspace_id, period), INDEX idx_payout_status (status, created_at), CONSTRAINT fk_payout_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE purchase_item ADD payout_id BINARY(16) DEFAULT NULL, ADD INDEX idx_purchase_item_payout (payout_id), ADD CONSTRAINT fk_purchase_item_payout FOREIGN KEY (payout_id) REFERENCES payout (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE purchase_item DROP FOREIGN KEY fk_purchase_item_payout');
        $this->addSql('ALTER TABLE purchase_item DROP INDEX idx_purchase_item_payout, DROP payout_id');
        $this->addSql('DROP TABLE payout');
        $this->addSql('DROP TABLE payout_account');
    }
}
