<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 6, palier 6, PR 1 : mettre une formation en vente. La fiche de vente d'une formation, validée par le
 * super-admin, et les catégories de la place de marché, communes à toutes les entreprises.
 */
final class Version20261116000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les fiches de vente et les catégories de la place de marché.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE market_category (id BINARY(16) NOT NULL, parent_id BINARY(16) DEFAULT NULL, name VARCHAR(80) NOT NULL, position INT NOT NULL DEFAULT 0, created_at BIGINT NOT NULL, PRIMARY KEY (id), INDEX idx_market_category_parent (parent_id), CONSTRAINT fk_market_category_parent FOREIGN KEY (parent_id) REFERENCES market_category (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE listing (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, course_id BINARY(16) NOT NULL, price INT DEFAULT NULL, pitch TEXT DEFAULT NULL, market_category_id BINARY(16) DEFAULT NULL, preview_lessons JSON NOT NULL, community_open TINYINT(1) NOT NULL DEFAULT 0, status VARCHAR(16) NOT NULL, reason VARCHAR(500) DEFAULT NULL, submitted_at BIGINT DEFAULT NULL, decided_at BIGINT DEFAULT NULL, decided_by VARCHAR(255) DEFAULT NULL, created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL, PRIMARY KEY (id), UNIQUE INDEX uniq_listing_course (course_id), INDEX idx_listing_status (status, submitted_at), INDEX idx_listing_workspace (workspace_id), CONSTRAINT fk_listing_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE, CONSTRAINT fk_listing_course FOREIGN KEY (course_id) REFERENCES course (id) ON DELETE CASCADE, CONSTRAINT fk_listing_category FOREIGN KEY (market_category_id) REFERENCES market_category (id) ON DELETE SET NULL) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE listing');
        $this->addSql('DROP TABLE market_category');
    }
}
