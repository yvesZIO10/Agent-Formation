<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 15, PR 15.2: OAuth 2.1 + PKCE (`S256`) for the external DemoBox MCP Server:
 * - Extends `mcp_token` with `grant_type` (`pat` | `oauth`), `client_name`, and `expires_at`.
 * - Adds `mcp_oauth_client` (RFC 7591 dynamic client registry).
 * - Adds `mcp_oauth_code` (single-use, 5-minute TTL PKCE authorization codes scoped to workspace & user).
 */
final class Version20261208073000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add OAuth 2.1 + PKCE tables and columns for DemoBox MCP server (Lot 15, PR 15.2)';
    }

    public function up(Schema $schema): void
    {
        if ($this->connection->fetchOne("SHOW COLUMNS FROM mcp_token LIKE 'grant_type'") === false) {
            $this->addSql("ALTER TABLE mcp_token ADD COLUMN grant_type VARCHAR(16) NOT NULL DEFAULT 'pat' AFTER scopes");
        }
        if ($this->connection->fetchOne("SHOW COLUMNS FROM mcp_token LIKE 'client_name'") === false) {
            $this->addSql('ALTER TABLE mcp_token ADD COLUMN client_name VARCHAR(120) DEFAULT NULL AFTER grant_type');
        }
        if ($this->connection->fetchOne("SHOW COLUMNS FROM mcp_token LIKE 'expires_at'") === false) {
            $this->addSql('ALTER TABLE mcp_token ADD COLUMN expires_at DATETIME DEFAULT NULL AFTER last_used_at');
        }

        if ($this->connection->fetchOne("SHOW TABLES LIKE 'mcp_oauth_client'") === false) {
            $this->addSql(<<<'SQL'
                CREATE TABLE mcp_oauth_client (
                    id BINARY(16) NOT NULL,
                    client_id VARCHAR(64) NOT NULL,
                    client_name VARCHAR(120) NOT NULL,
                    redirect_uris JSON NOT NULL,
                    created_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    UNIQUE INDEX uniq_mcp_oauth_client_id (client_id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
            SQL);
        }

        if ($this->connection->fetchOne("SHOW TABLES LIKE 'mcp_oauth_code'") === false) {
            $this->addSql(<<<'SQL'
                CREATE TABLE mcp_oauth_code (
                    id BINARY(16) NOT NULL,
                    workspace_id BINARY(16) NOT NULL,
                    user_id BINARY(16) NOT NULL,
                    client_id VARCHAR(64) NOT NULL,
                    client_name VARCHAR(120) NOT NULL,
                    code_hash VARCHAR(64) NOT NULL,
                    redirect_uri VARCHAR(512) NOT NULL,
                    code_challenge VARCHAR(128) NOT NULL,
                    code_challenge_method VARCHAR(10) NOT NULL DEFAULT 'S256',
                    scopes JSON NOT NULL,
                    expires_at DATETIME NOT NULL,
                    used_at DATETIME DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    UNIQUE INDEX uniq_mcp_oauth_code_hash (code_hash),
                    INDEX idx_mcp_oauth_code_workspace (workspace_id),
                    CONSTRAINT fk_mcp_oauth_code_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    CONSTRAINT fk_mcp_oauth_code_user FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
            SQL);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS mcp_oauth_code');
        $this->addSql('DROP TABLE IF EXISTS mcp_oauth_client');
    }
}
