<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 11, PR 11.1 : Native TOTP two-factor authentication (RFC 6238) with
 * encrypted secrets, replay-step tracking, and hashed single-use recovery codes.
 */
final class Version20261207150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add user_totp and user_totp_recovery_code tables for native 2FA TOTP';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE user_totp (
            user_id BINARY(16) NOT NULL PRIMARY KEY,
            secret_enc TEXT DEFAULT NULL,
            pending_secret_enc TEXT DEFAULT NULL,
            enabled TINYINT(1) NOT NULL DEFAULT 0,
            enabled_at DATETIME DEFAULT NULL,
            last_used_step BIGINT DEFAULT NULL,
            updated_at DATETIME NOT NULL,
            CONSTRAINT FK_USER_TOTP_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');

        $this->addSql('CREATE TABLE user_totp_recovery_code (
            id BINARY(16) NOT NULL PRIMARY KEY,
            user_id BINARY(16) NOT NULL,
            code_hash CHAR(64) NOT NULL,
            used_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_user_totp_recovery_user (user_id, used_at),
            CONSTRAINT FK_USER_TOTP_RECOVERY_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE user_totp_recovery_code');
        $this->addSql('DROP TABLE user_totp');
    }
}
