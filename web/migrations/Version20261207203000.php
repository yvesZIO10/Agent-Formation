<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 12, PR 12.1: Encrypted cloud browser sessions (`cloud_browser_session`) for
 * no-install web capture via `demo-browser`, encrypted at rest with WrappedDek
 * (XChaCha20-Poly1305 bound to workspace AAD), 30-day TTL, and 1-click revocation.
 */
final class Version20261207203000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create cloud_browser_session table for encrypted Cloud Capture Web sessions';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'CREATE TABLE cloud_browser_session ('
            . ' id BINARY(16) NOT NULL,'
            . ' workspace_id BINARY(16) NOT NULL,'
            . ' created_by_id BINARY(16) DEFAULT NULL,'
            . ' domain VARCHAR(255) NOT NULL,'
            . ' target_url VARCHAR(2048) NOT NULL,'
            . ' label VARCHAR(120) DEFAULT NULL,'
            . ' status VARCHAR(24) NOT NULL DEFAULT \'connecting\','
            . ' live_browser_session_id VARCHAR(64) DEFAULT NULL,'
            . ' live_stream_token VARCHAR(128) DEFAULT NULL,'
            . ' state_ciphertext LONGBLOB DEFAULT NULL,'
            . ' state_nonce VARBINARY(32) DEFAULT NULL,'
            . ' wrapped_dek VARBINARY(128) DEFAULT NULL,'
            . ' wrapped_dek_nonce VARBINARY(32) DEFAULT NULL,'
            . ' kek_version INT DEFAULT NULL,'
            . ' cookie_count INT NOT NULL DEFAULT 0,'
            . ' expires_at DATETIME DEFAULT NULL,'
            . ' last_used_at DATETIME DEFAULT NULL,'
            . ' revoked_at DATETIME DEFAULT NULL,'
            . ' created_at DATETIME NOT NULL,'
            . ' updated_at DATETIME DEFAULT NULL,'
            . ' PRIMARY KEY(id),'
            . ' INDEX IDX_CBS_WORKSPACE_STATUS (workspace_id, status),'
            . ' INDEX IDX_CBS_WORKSPACE_DOMAIN (workspace_id, domain),'
            . ' CONSTRAINT FK_CBS_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,'
            . ' CONSTRAINT FK_CBS_USER FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE SET NULL'
            . ') DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB'
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE cloud_browser_session');
    }
}
