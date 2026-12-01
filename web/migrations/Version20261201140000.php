<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Collaborative comments (`kb_sop_comment`) anchored on quoted passages of a SOP document,
 * with threaded replies and resolve/reopen workflow.
 */
final class Version20261201140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create kb_sop_comment table for collaborative SOP comments and threaded replies';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS kb_sop_comment (
                id BINARY(16) NOT NULL,
                item_id BINARY(16) NOT NULL,
                workspace_id BINARY(16) NOT NULL,
                parent_id BINARY(16) DEFAULT NULL,
                user_id BINARY(16) NOT NULL,
                quote TEXT DEFAULT NULL,
                body TEXT NOT NULL,
                resolved TINYINT(1) NOT NULL DEFAULT 0,
                resolved_by BINARY(16) DEFAULT NULL,
                resolved_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                INDEX idx_kb_sop_comment_item (item_id, created_at),
                INDEX idx_kb_sop_comment_parent (parent_id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS kb_sop_comment');
    }
}
