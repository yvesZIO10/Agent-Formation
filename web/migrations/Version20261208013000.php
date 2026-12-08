<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 13, PR 13.3: Creates `mirror_sandbox_session` for DemoBox Mirror Niveau 2
 * ephemeral streamed browser sessions (hard 10-minute cap, per-minute credit metering).
 */
final class Version20261208013000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create mirror_sandbox_session table for DemoBox Mirror Niveau 2 (Lot 13, PR 13.3).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE mirror_sandbox_session (
                id BINARY(16) NOT NULL,
                workspace_id BINARY(16) NOT NULL,
                lesson_id BINARY(16) NOT NULL,
                user_id BINARY(16) NOT NULL,
                browser_session_id VARCHAR(64) NOT NULL,
                stream_token VARCHAR(128) NOT NULL,
                target_url VARCHAR(2000) NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'active',
                current_step_index INT NOT NULL DEFAULT 0,
                steps_verified INT NOT NULL DEFAULT 0,
                steps_total INT NOT NULL DEFAULT 0,
                billed_minutes INT NOT NULL DEFAULT 0,
                started_at DATETIME NOT NULL,
                expires_at DATETIME NOT NULL,
                closed_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                INDEX IDX_MIRROR_N2_WS_USER (workspace_id, user_id, status),
                INDEX IDX_MIRROR_N2_LESSON_USER (lesson_id, user_id),
                CONSTRAINT FK_MIRROR_N2_WS FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                CONSTRAINT FK_MIRROR_N2_LESSON FOREIGN KEY (lesson_id) REFERENCES lesson (id) ON DELETE CASCADE,
                CONSTRAINT FK_MIRROR_N2_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE mirror_sandbox_session');
    }
}
