<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 9, PR 3 : connecteur xAPI (Tin Can) 1.0.3 vers LRS externe par entreprise
 * (`xapi_config` pour les paramètres chiffrés et `xapi_outbox` pour la file asynchrone avec backoff).
 */
final class Version20261126300000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Crée les tables xapi_config et xapi_outbox pour le connecteur xAPI / LRS.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE xapi_config (
    workspace_id BINARY(16) NOT NULL,
    enabled TINYINT(1) DEFAULT 0 NOT NULL,
    endpoint VARCHAR(512) DEFAULT '' NOT NULL,
    auth_type VARCHAR(16) DEFAULT 'basic' NOT NULL,
    auth_username VARCHAR(255) DEFAULT NULL,
    auth_secret_encrypted TEXT DEFAULT NULL,
    last_tested_at DATETIME DEFAULT NULL,
    last_test_ok TINYINT(1) DEFAULT NULL,
    last_test_error VARCHAR(500) DEFAULT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY(workspace_id),
    CONSTRAINT FK_XAPI_CONFIG_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);

        $this->addSql(<<<'SQL'
CREATE TABLE xapi_outbox (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    statement_id CHAR(36) NOT NULL,
    verb VARCHAR(32) NOT NULL,
    activity_name VARCHAR(255) NOT NULL,
    actor_name VARCHAR(255) NOT NULL,
    payload JSON NOT NULL,
    status VARCHAR(16) DEFAULT 'pending' NOT NULL,
    attempts SMALLINT DEFAULT 0 NOT NULL,
    next_retry_at DATETIME NOT NULL,
    sent_at DATETIME DEFAULT NULL,
    http_status SMALLINT DEFAULT NULL,
    last_error VARCHAR(500) DEFAULT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY(id),
    UNIQUE INDEX UNIQ_XAPI_OUTBOX_STATEMENT (statement_id),
    INDEX IDX_XAPI_OUTBOX_DUE (status, next_retry_at),
    INDEX IDX_XAPI_OUTBOX_WORKSPACE (workspace_id, created_at),
    CONSTRAINT FK_XAPI_OUTBOX_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE xapi_outbox');
        $this->addSql('DROP TABLE xapi_config');
    }
}
