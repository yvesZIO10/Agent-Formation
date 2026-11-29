<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Mode Webinaire Multi-Participant Synchronisé, Q&A Live Upvoté & Rétention par Slide (Lot 3) :
 * - `webinar.broadcast_started_at` : ancre d'horloge serveur pour la diffusion 1-vers-N synchronisée.
 * - `webinar_registration` : `last_seen_at`, `watch_seconds`, `max_slide_seen`, `stayed_for_qa`.
 * - `webinar_question` & `webinar_question_vote` : Q&A live multi-participant avec upvotes,
 *   modération anti-spam IA, fusion des doublons et réponses vocales TTS par prénom.
 */
final class Version20261129120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute webinar_question, webinar_question_vote, broadcast_started_at et les métriques de rétention par slide.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE webinar
                ADD broadcast_started_at DATETIME DEFAULT NULL AFTER starts_at
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE webinar_registration
                ADD last_seen_at DATETIME DEFAULT NULL AFTER left_at,
                ADD watch_seconds INT NOT NULL DEFAULT 0 AFTER last_seen_at,
                ADD max_slide_seen INT NOT NULL DEFAULT 0 AFTER watch_seconds,
                ADD stayed_for_qa TINYINT(1) NOT NULL DEFAULT 0 AFTER max_slide_seen,
                ADD INDEX idx_wreg_webinar_seen (webinar_id, last_seen_at)
        SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE webinar_question (
                id BINARY(16) NOT NULL,
                workspace_id BINARY(16) NOT NULL,
                webinar_id BINARY(16) NOT NULL,
                registration_id BINARY(16) DEFAULT NULL,
                author_name VARCHAR(120) NOT NULL,
                question TEXT NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'pending',
                merged_into_id BINARY(16) DEFAULT NULL,
                upvotes INT NOT NULL DEFAULT 1,
                answer_text TEXT DEFAULT NULL,
                answer_audio_key VARCHAR(255) DEFAULT NULL,
                answered_at DATETIME DEFAULT NULL,
                is_dry_run TINYINT(1) NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                INDEX idx_wq_room (webinar_id, is_dry_run, status, upvotes, created_at),
                INDEX idx_wq_merged (merged_into_id),
                CONSTRAINT fk_wq_webinar FOREIGN KEY (webinar_id) REFERENCES webinar (id) ON DELETE CASCADE,
                CONSTRAINT fk_wq_registration FOREIGN KEY (registration_id) REFERENCES webinar_registration (id) ON DELETE SET NULL
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
        SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE webinar_question_vote (
                id BINARY(16) NOT NULL,
                question_id BINARY(16) NOT NULL,
                registration_id BINARY(16) NOT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_wqv_q_reg (question_id, registration_id),
                CONSTRAINT fk_wqv_question FOREIGN KEY (question_id) REFERENCES webinar_question (id) ON DELETE CASCADE,
                CONSTRAINT fk_wqv_registration FOREIGN KEY (registration_id) REFERENCES webinar_registration (id) ON DELETE CASCADE
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE webinar_question_vote');
        $this->addSql('DROP TABLE webinar_question');
        $this->addSql('ALTER TABLE webinar_registration DROP INDEX idx_wreg_webinar_seen, DROP stayed_for_qa, DROP max_slide_seen, DROP watch_seconds, DROP last_seen_at');
        $this->addSql('ALTER TABLE webinar DROP broadcast_started_at');
    }
}
