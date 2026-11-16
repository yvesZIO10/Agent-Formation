<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 6, palier 6, PR 3 : l'achat. Un achat, payé d'un seul coup par Paystack (référence buy-), et ses lignes :
 * une formation chacune, avec son prix, la commission de la plateforme et la part des frais Paystack.
 * Un compte supprimé garde ses achats pour la comptabilité, sans son nom.
 */
final class Version20261116100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les achats de la place de marché et leurs lignes.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE purchase (id BINARY(16) NOT NULL, user_id BINARY(16) DEFAULT NULL, reference VARCHAR(64) NOT NULL, status VARCHAR(16) NOT NULL, total INT NOT NULL, fees INT DEFAULT NULL, channel VARCHAR(32) DEFAULT NULL, paid_at BIGINT DEFAULT NULL, created_at BIGINT NOT NULL, PRIMARY KEY (id), UNIQUE INDEX uniq_purchase_reference (reference), INDEX idx_purchase_user (user_id, status), CONSTRAINT fk_purchase_user FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE purchase_item (id BINARY(16) NOT NULL, purchase_id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, course_id BINARY(16) DEFAULT NULL, listing_id BINARY(16) DEFAULT NULL, title VARCHAR(120) NOT NULL, price INT NOT NULL, commission INT DEFAULT NULL, fee_share INT DEFAULT NULL, created_at BIGINT NOT NULL, PRIMARY KEY (id), INDEX idx_purchase_item_purchase (purchase_id), INDEX idx_purchase_item_course (course_id), INDEX idx_purchase_item_workspace (workspace_id), CONSTRAINT fk_purchase_item_purchase FOREIGN KEY (purchase_id) REFERENCES purchase (id) ON DELETE CASCADE, CONSTRAINT fk_purchase_item_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE, CONSTRAINT fk_purchase_item_course FOREIGN KEY (course_id) REFERENCES course (id) ON DELETE SET NULL, CONSTRAINT fk_purchase_item_listing FOREIGN KEY (listing_id) REFERENCES listing (id) ON DELETE SET NULL) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE purchase_item');
        $this->addSql('DROP TABLE purchase');
    }
}
