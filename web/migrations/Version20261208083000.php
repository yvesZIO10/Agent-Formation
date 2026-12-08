<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 16, PR 16.1: In-The-Flow Copilot (`copilot_step_signature` for deterministic URL/window
 * step matching & C6 per-step friction stats, plus `copilot_unanswered_gap` for unanswered queries).
 */
final class Version20261208083000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add copilot_step_signature and copilot_unanswered_gap tables (Lot 16, PR 16.1)';
    }

    public function up(Schema $schema): void
    {
        if ($this->connection->fetchOne("SHOW TABLES LIKE 'copilot_step_signature'") === false) {
            $this->addSql(<<<'SQL'
                CREATE TABLE copilot_step_signature (
                    id BINARY(16) NOT NULL,
                    workspace_id BINARY(16) NOT NULL,
                    training_request_id BINARY(16) DEFAULT NULL,
                    course_id BINARY(16) DEFAULT NULL,
                    step_index INT NOT NULL DEFAULT 1,
                    step_label VARCHAR(255) NOT NULL,
                    instruction TEXT NOT NULL,
                    channel VARCHAR(16) NOT NULL DEFAULT 'web',
                    url_host VARCHAR(191) DEFAULT NULL,
                    url_path_pattern VARCHAR(255) DEFAULT NULL,
                    process_name VARCHAR(120) DEFAULT NULL,
                    window_title_pattern VARCHAR(255) DEFAULT NULL,
                    dom_selector VARCHAR(400) DEFAULT NULL,
                    hits_count INT NOT NULL DEFAULT 0,
                    friction_count INT NOT NULL DEFAULT 0,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    INDEX idx_copilot_sig_ws_channel (workspace_id, channel),
                    INDEX idx_copilot_sig_ws_host (workspace_id, url_host),
                    INDEX idx_copilot_sig_ws_proc (workspace_id, process_name),
                    CONSTRAINT fk_copilot_sig_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
            SQL);
        }

        if ($this->connection->fetchOne("SHOW TABLES LIKE 'copilot_unanswered_gap'") === false) {
            $this->addSql(<<<'SQL'
                CREATE TABLE copilot_unanswered_gap (
                    id BINARY(16) NOT NULL,
                    workspace_id BINARY(16) NOT NULL,
                    user_id BINARY(16) DEFAULT NULL,
                    channel VARCHAR(16) NOT NULL DEFAULT 'web',
                    query_text VARCHAR(500) NOT NULL,
                    url_host VARCHAR(191) DEFAULT NULL,
                    url_path VARCHAR(255) DEFAULT NULL,
                    process_name VARCHAR(120) DEFAULT NULL,
                    window_title VARCHAR(255) DEFAULT NULL,
                    occurrences INT NOT NULL DEFAULT 1,
                    status VARCHAR(16) NOT NULL DEFAULT 'open',
                    created_at DATETIME NOT NULL,
                    last_seen_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    INDEX idx_copilot_gap_ws_status (workspace_id, status),
                    CONSTRAINT fk_copilot_gap_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    CONSTRAINT fk_copilot_gap_user FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
            SQL);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS copilot_unanswered_gap');
        $this->addSql('DROP TABLE IF EXISTS copilot_step_signature');
    }
}
