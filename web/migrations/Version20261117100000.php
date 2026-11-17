<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 6, palier 7, PR 2 : la modération du super-admin. Un visiteur sans compte signale une formation de la vitrine
 * (décidé le 17/11), d'où un signalement sans personne ; un geste du super-admin est marqué « la plateforme ».
 */
final class Version20261117100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les signalements anonymes de la vitrine et les gestes de la plateforme.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE content_report MODIFY user_id BINARY(16) DEFAULT NULL, ADD INDEX idx_content_report_pending (resolved_at, created_at)');
        $this->addSql('ALTER TABLE moderation_log ADD by_platform TINYINT(1) NOT NULL DEFAULT 0, ADD INDEX idx_moderation_log_created (created_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE moderation_log DROP INDEX idx_moderation_log_created, DROP by_platform');
        $this->addSql('DELETE FROM content_report WHERE user_id IS NULL');
        $this->addSql('ALTER TABLE content_report DROP INDEX idx_content_report_pending, MODIFY user_id BINARY(16) NOT NULL');
    }
}
