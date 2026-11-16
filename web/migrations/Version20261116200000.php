<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 6, palier 6, PR 4 : le panier. Les formations qu'un compte garde pour les payer en une fois ; celui d'un
 * * visiteur reste dans son navigateur et rejoint son compte à la connexion. Le moment de l’ajout est en millisecondes.
 */
final class Version20261116200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Le panier de la place de marché.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE basket_item (user_id BINARY(16) NOT NULL, listing_id BINARY(16) NOT NULL, created_at BIGINT NOT NULL, PRIMARY KEY (user_id, listing_id), INDEX idx_basket_item_listing (listing_id), CONSTRAINT fk_basket_item_user FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE, CONSTRAINT fk_basket_item_listing FOREIGN KEY (listing_id) REFERENCES listing (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE basket_item');
    }
}
