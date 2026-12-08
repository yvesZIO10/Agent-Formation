<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 14, PR 14.3: Workspace SSO configuration (`workspace_sso_config`),
 * SCIM 2.0 hashed bearer tokens (`scim_token`), and automatic onboarding rules C3 (`onboarding_rule`).
 */
final class Version20261208043000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create workspace_sso_config, scim_token, and onboarding_rule tables (Lot 14 PR 14.3).';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('workspace_sso_config')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE workspace_sso_config (
                    id BINARY(16) NOT NULL,
                    workspace_id BINARY(16) NOT NULL,
                    provider VARCHAR(24) NOT NULL DEFAULT 'microsoft',
                    enabled TINYINT(1) NOT NULL DEFAULT 0,
                    tenant_id VARCHAR(128) DEFAULT NULL,
                    allowed_domains JSON NOT NULL,
                    enforce_sso TINYINT(1) NOT NULL DEFAULT 0,
                    default_role VARCHAR(16) NOT NULL DEFAULT 'learner',
                    updated_by_id BINARY(16) DEFAULT NULL,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    UNIQUE INDEX UNIQ_WS_SSO_CONFIG (workspace_id),
                    CONSTRAINT FK_WS_SSO_WS FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    CONSTRAINT FK_WS_SSO_USER FOREIGN KEY (updated_by_id) REFERENCES `user` (id) ON DELETE SET NULL
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);
        }

        if (!$schema->hasTable('scim_token')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE scim_token (
                    id BINARY(16) NOT NULL,
                    workspace_id BINARY(16) NOT NULL,
                    label VARCHAR(120) NOT NULL,
                    token_hash CHAR(64) NOT NULL,
                    token_prefix VARCHAR(20) NOT NULL,
                    created_by_id BINARY(16) DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    last_used_at DATETIME DEFAULT NULL,
                    revoked_at DATETIME DEFAULT NULL,
                    PRIMARY KEY (id),
                    UNIQUE INDEX UNIQ_SCIM_TOKEN_HASH (token_hash),
                    INDEX IDX_SCIM_TOKEN_WS (workspace_id, revoked_at),
                    CONSTRAINT FK_SCIM_TOKEN_WS FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    CONSTRAINT FK_SCIM_TOKEN_USER FOREIGN KEY (created_by_id) REFERENCES `user` (id) ON DELETE SET NULL
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);
        }

        if (!$schema->hasTable('onboarding_rule')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE onboarding_rule (
                    id BINARY(16) NOT NULL,
                    workspace_id BINARY(16) NOT NULL,
                    team_id BINARY(16) DEFAULT NULL,
                    item_kind VARCHAR(16) NOT NULL,
                    item_id BINARY(16) NOT NULL,
                    due_days INT DEFAULT NULL,
                    active TINYINT(1) NOT NULL DEFAULT 1,
                    created_by_id BINARY(16) DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    INDEX IDX_ONBOARDING_RULE_WS (workspace_id, team_id, active),
                    CONSTRAINT FK_ONBOARDING_RULE_WS FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    CONSTRAINT FK_ONBOARDING_RULE_TEAM FOREIGN KEY (team_id) REFERENCES team (id) ON DELETE CASCADE,
                    CONSTRAINT FK_ONBOARDING_RULE_USER FOREIGN KEY (created_by_id) REFERENCES `user` (id) ON DELETE SET NULL
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['onboarding_rule', 'scim_token', 'workspace_sso_config'] as $table) {
            if ($schema->hasTable($table)) {
                $this->addSql("DROP TABLE {$table}");
            }
        }
    }
}
