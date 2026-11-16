<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 6, palier 6, PR 6 : les coupons. Un code par formation en vente, un pourcentage, une date de fin et un nombre
 * d'utilisations ; la ligne d'un achat garde le prix d'origine et le coupon qui l'a réduit.
 */
final class Version20261116300000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les coupons des formations en vente.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE listing_coupon (id BINARY(16) NOT NULL, listing_id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, code VARCHAR(32) NOT NULL, percent SMALLINT NOT NULL, ends_at BIGINT DEFAULT NULL, max_uses INT DEFAULT NULL, uses INT NOT NULL DEFAULT 0, created_at BIGINT NOT NULL, PRIMARY KEY (id), UNIQUE INDEX uniq_listing_coupon_code (listing_id, code), INDEX idx_listing_coupon_workspace (workspace_id), CONSTRAINT fk_listing_coupon_listing FOREIGN KEY (listing_id) REFERENCES listing (id) ON DELETE CASCADE, CONSTRAINT fk_listing_coupon_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE purchase_item ADD list_price INT DEFAULT NULL, ADD coupon_id BINARY(16) DEFAULT NULL, ADD CONSTRAINT fk_purchase_item_coupon FOREIGN KEY (coupon_id) REFERENCES listing_coupon (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE purchase_item DROP FOREIGN KEY fk_purchase_item_coupon');
        $this->addSql('ALTER TABLE purchase_item DROP list_price, DROP coupon_id');
        $this->addSql('DROP TABLE listing_coupon');
    }
}
