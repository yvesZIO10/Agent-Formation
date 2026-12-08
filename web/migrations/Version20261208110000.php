<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 17, PR 17.1: AI Oral Roleplay (`LessonEntity::ROLEPLAY`) tables:
 * - `roleplay_scenario`: persona, context, formative/certifying mode, limits (<=5 min, <=3 attempts),
 *   custom compliance flag (Enterprise), and weighted evaluation rubric (JSON).
 * - `roleplay_attempt`: per-learner attempts, timestamped transcripts, deterministic rubric scores,
 *   and optional trainer manual review.
 */
final class Version20261208110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create roleplay_scenario and roleplay_attempt tables for Lot 17 PR 17.1';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE roleplay_scenario (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    lesson_id BINARY(16) NOT NULL,
    source_sop_id BINARY(16) DEFAULT NULL,
    persona_name VARCHAR(120) NOT NULL,
    persona_role VARCHAR(160) NOT NULL,
    persona_tone VARCHAR(40) DEFAULT 'realistic' NOT NULL,
    scenario_context TEXT NOT NULL,
    learner_objective TEXT NOT NULL,
    mode VARCHAR(20) DEFAULT 'formative' NOT NULL,
    pass_percent SMALLINT DEFAULT 80 NOT NULL,
    max_minutes SMALLINT DEFAULT 5 NOT NULL,
    max_attempts SMALLINT DEFAULT 3 NOT NULL,
    custom_compliance TINYINT(1) DEFAULT 0 NOT NULL,
    rubric JSON NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE INDEX uniq_roleplay_scenario_lesson (lesson_id),
    INDEX idx_roleplay_scenario_workspace (workspace_id),
    PRIMARY KEY (id),
    CONSTRAINT fk_roleplay_scenario_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT fk_roleplay_scenario_lesson FOREIGN KEY (lesson_id) REFERENCES lesson (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);

        $this->addSql(<<<'SQL'
CREATE TABLE roleplay_attempt (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    scenario_id BINARY(16) NOT NULL,
    user_id BINARY(16) NOT NULL,
    status VARCHAR(24) DEFAULT 'in_progress' NOT NULL,
    duration_seconds INT DEFAULT 0 NOT NULL,
    score_percent SMALLINT DEFAULT NULL,
    passed TINYINT(1) DEFAULT NULL,
    transcript JSON DEFAULT NULL,
    evaluation JSON DEFAULT NULL,
    reviewer_id BINARY(16) DEFAULT NULL,
    reviewer_note TEXT DEFAULT NULL,
    reviewed_at DATETIME DEFAULT NULL,
    started_at DATETIME NOT NULL,
    completed_at DATETIME DEFAULT NULL,
    INDEX idx_roleplay_attempt_workspace (workspace_id),
    INDEX idx_roleplay_attempt_scenario_user (scenario_id, user_id),
    PRIMARY KEY (id),
    CONSTRAINT fk_roleplay_attempt_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT fk_roleplay_attempt_scenario FOREIGN KEY (scenario_id) REFERENCES roleplay_scenario (id) ON DELETE CASCADE,
    CONSTRAINT fk_roleplay_attempt_user FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE,
    CONSTRAINT fk_roleplay_attempt_reviewer FOREIGN KEY (reviewer_id) REFERENCES user (id) ON DELETE SET NULL
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE roleplay_attempt');
        $this->addSql('DROP TABLE roleplay_scenario');
    }
}
