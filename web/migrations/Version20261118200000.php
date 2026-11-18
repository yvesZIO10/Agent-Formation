<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 7, PR 2 : les questions posées à l'assistant des apprenants. La question, la réponse et les sources citées
 * (fragments, leçons, temps dans la vidéo), le statut (répondue, sans réponse, en échec), le modèle, les jetons et le
 * coût. Le canal (web, plus tard Teams) et la langue attendent les fonctions C4 et C5 ; la leçon lue, C6.
 */
final class Version20261118200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Les questions posées à l'assistant des apprenants.";
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE learner_question (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    user_id BINARY(16) NOT NULL,
    course_id BINARY(16) DEFAULT NULL,
    lesson_id BINARY(16) DEFAULT NULL,
    follows_id BINARY(16) DEFAULT NULL,
    question TEXT NOT NULL,
    answer MEDIUMTEXT DEFAULT NULL,
    sources JSON NOT NULL,
    status VARCHAR(16) NOT NULL,
    model VARCHAR(64) DEFAULT NULL,
    input_tokens INT DEFAULT 0 NOT NULL,
    output_tokens INT DEFAULT 0 NOT NULL,
    cost_micro_usd INT DEFAULT 0 NOT NULL,
    channel VARCHAR(16) DEFAULT 'web' NOT NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_learner_question_user (user_id, created_at),
    INDEX idx_learner_question_workspace (workspace_id, status, created_at),
    INDEX idx_learner_question_course (course_id),
    INDEX idx_learner_question_lesson (lesson_id),
    INDEX idx_learner_question_follows (follows_id),
    PRIMARY KEY (id),
    CONSTRAINT fk_learner_question_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT fk_learner_question_user FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE,
    CONSTRAINT fk_learner_question_course FOREIGN KEY (course_id) REFERENCES course (id) ON DELETE SET NULL,
    CONSTRAINT fk_learner_question_lesson FOREIGN KEY (lesson_id) REFERENCES lesson (id) ON DELETE SET NULL,
    CONSTRAINT fk_learner_question_follows FOREIGN KEY (follows_id) REFERENCES learner_question (id) ON DELETE SET NULL
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE learner_question');
    }
}
