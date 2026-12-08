<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 16, PR 16.2: Enterprise domain allowlist for the Chrome/Edge Copilot extension
 * (`workspace.copilot_allowed_domains`) and dedicated scoped Bearer tokens (`copilot_token`)
 * so learners and staff can connect the browser extension securely without exposing cookies.
 */
final class Version20261208090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add workspace.copilot_allowed_domains and copilot_token table for Lot 16 PR 16.2';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE workspace ADD copilot_allowed_domains JSON DEFAULT NULL');

        $this->addSql(<<<'SQL'
CREATE TABLE copilot_token (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    user_id BINARY(16) NOT NULL,
    label VARCHAR(120) NOT NULL,
    token_hash VARCHAR(64) NOT NULL,
    token_prefix VARCHAR(20) NOT NULL,
    created_at DATETIME NOT NULL,
    last_used_at DATETIME DEFAULT NULL,
    revoked_at DATETIME DEFAULT NULL,
    UNIQUE INDEX uniq_copilot_token_hash (token_hash),
    INDEX idx_copilot_token_workspace (workspace_id),
    INDEX idx_copilot_token_user (user_id, workspace_id),
    PRIMARY KEY (id),
    CONSTRAINT fk_copilot_token_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT fk_copilot_token_user FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE copilot_token');
        $this->addSql('ALTER TABLE workspace DROP copilot_allowed_domains');
    }
}
