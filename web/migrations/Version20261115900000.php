<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 6, palier 5, PR 4 : la modération. Les signalements d'un avis, d'une question ou d'une réponse (et plus tard
 * d'une étape de tuto, C6), et la trace de chaque geste de l'équipe : masquer, rétablir, garder.
 */
final class Version20261115900000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les signalements et la trace de la modération.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE content_report (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, course_id BINARY(16) NOT NULL, kind VARCHAR(16) NOT NULL, item_id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, reason VARCHAR(16) NOT NULL, note TEXT DEFAULT NULL, created_at BIGINT NOT NULL, resolved_at BIGINT DEFAULT NULL, PRIMARY KEY (id), UNIQUE INDEX uniq_content_report_once (kind, item_id, user_id), INDEX idx_content_report_open (workspace_id, resolved_at), CONSTRAINT fk_content_report_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE, CONSTRAINT fk_content_report_course FOREIGN KEY (course_id) REFERENCES course (id) ON DELETE CASCADE, CONSTRAINT fk_content_report_user FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE moderation_log (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, kind VARCHAR(16) NOT NULL, item_id BINARY(16) NOT NULL, action VARCHAR(16) NOT NULL, by_name VARCHAR(255) NOT NULL, reason VARCHAR(500) DEFAULT NULL, created_at BIGINT NOT NULL, PRIMARY KEY (id), INDEX idx_moderation_log_item (kind, item_id, created_at), INDEX idx_moderation_log_workspace (workspace_id), CONSTRAINT fk_moderation_log_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE moderation_log');
        $this->addSql('DROP TABLE content_report');
    }
}
