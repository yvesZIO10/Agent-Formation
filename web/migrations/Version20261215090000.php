<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Step 1 — Modular Video Vision Engine (Astra 6.3 / OpenRouter / Claude):
 * - Creates `video_vision_job` for asynchronous, crash-recoverable video analysis jobs
 *   (supports OpenAI Responses API `video_read` server & client modes + persistent background polling).
 * - Widens `conversation_attachment.size` to BIGINT so chat multipart uploads support videos up to 2 GB+.
 */
final class Version20261215090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create video_vision_job table and widen conversation_attachment.size to BIGINT';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation_attachment MODIFY size BIGINT NOT NULL');
        $this->addSql(<<<'SQL'
            CREATE TABLE video_vision_job (
                id BINARY(16) NOT NULL,
                workspace_id BINARY(16) NOT NULL,
                conversation_id BINARY(16) NOT NULL,
                attachment_id BINARY(16) NOT NULL,
                requested_by_id BINARY(16) DEFAULT NULL,
                mode VARCHAR(24) NOT NULL,
                provider VARCHAR(24) NOT NULL,
                model VARCHAR(120) NOT NULL,
                execution VARCHAR(16) NOT NULL,
                persistent TINYINT NOT NULL,
                instructions LONGTEXT DEFAULT NULL,
                status VARCHAR(24) NOT NULL,
                provider_file_id VARCHAR(160) DEFAULT NULL,
                provider_response_id VARCHAR(160) DEFAULT NULL,
                progress_label VARCHAR(200) DEFAULT NULL,
                duration_ms INT DEFAULT NULL,
                facts_json JSON DEFAULT NULL,
                result_json LONGTEXT DEFAULT NULL,
                result_markdown LONGTEXT DEFAULT NULL,
                asset_id BINARY(16) DEFAULT NULL,
                error LONGTEXT DEFAULT NULL,
                credits_charged NUMERIC(14, 6) NOT NULL,
                attempts SMALLINT NOT NULL,
                created_at DATETIME NOT NULL,
                started_at DATETIME DEFAULT NULL,
                completed_at DATETIME DEFAULT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                INDEX IDX_1C1C7F1882D40A1F (workspace_id),
                INDEX IDX_1C1C7F189AC0396 (conversation_id),
                INDEX IDX_1C1C7F18464E68B (attachment_id),
                INDEX IDX_1C1C7F184DA1E751 (requested_by_id),
                INDEX idx_vvj_status_updated (status, updated_at),
                CONSTRAINT fk_vvj_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                CONSTRAINT fk_vvj_conversation FOREIGN KEY (conversation_id) REFERENCES conversation (id) ON DELETE CASCADE,
                CONSTRAINT fk_vvj_attachment FOREIGN KEY (attachment_id) REFERENCES conversation_attachment (id) ON DELETE CASCADE,
                CONSTRAINT fk_vvj_requested_by FOREIGN KEY (requested_by_id) REFERENCES user (id) ON DELETE SET NULL
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE video_vision_job');
        $this->addSql('ALTER TABLE conversation_attachment MODIFY size INT NOT NULL');
    }
}
