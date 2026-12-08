<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 15, PR 15.1: External DemoBox MCP Server (`mcp_token` table with SHA-256 hashed
 * workspace-scoped bearer tokens and explicit scopes `read` / `draft`).
 */
final class Version20261208063000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add mcp_token table for DemoBox external MCP server (Lot 15, PR 15.1)';
    }

    public function up(Schema $schema): void
    {
        $exists = $this->connection->fetchOne("SHOW TABLES LIKE 'mcp_token'");
        if ($exists === false) {
            $this->addSql(<<<'SQL'
                CREATE TABLE mcp_token (
                    id BINARY(16) NOT NULL,
                    workspace_id BINARY(16) NOT NULL,
                    label VARCHAR(120) NOT NULL,
                    token_hash VARCHAR(64) NOT NULL,
                    token_prefix VARCHAR(20) NOT NULL,
                    scopes JSON NOT NULL,
                    created_by_id BINARY(16) DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    last_used_at DATETIME DEFAULT NULL,
                    revoked_at DATETIME DEFAULT NULL,
                    PRIMARY KEY (id),
                    UNIQUE INDEX uniq_mcp_token_hash (token_hash),
                    INDEX idx_mcp_token_workspace (workspace_id),
                    CONSTRAINT fk_mcp_token_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    CONSTRAINT fk_mcp_token_created_by FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE SET NULL
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
            SQL);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS mcp_token');
    }
}
