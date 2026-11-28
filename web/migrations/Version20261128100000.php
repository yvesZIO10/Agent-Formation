<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Agents de démo IA (Palier 1) : persona multilingue, plan de démo, URL produit,
 * questions de qualification, liens intelligents, dossier Base de connaissances,
 * scoring & résumé IA par lead et suivi du funnel public.
 */
final class Version20261128100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute les colonnes Agent de démo IA sur webinar/webinar_registration et la table webinar_funnel_event.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
ALTER TABLE webinar
    ADD agent_name VARCHAR(80) DEFAULT 'Aria' NOT NULL,
    ADD language VARCHAR(16) DEFAULT 'fr' NOT NULL,
    ADD product_url VARCHAR(500) DEFAULT NULL,
    ADD demo_plan TEXT DEFAULT NULL,
    ADD qualification_questions_json JSON DEFAULT NULL,
    ADD smart_links_json JSON DEFAULT NULL,
    ADD hot_score_threshold TINYINT UNSIGNED DEFAULT 70 NOT NULL,
    ADD kb_folder_id BINARY(16) DEFAULT NULL,
    ADD embed_config_json JSON DEFAULT NULL,
    ADD INDEX IDX_WEBINAR_KB_FOLDER (kb_folder_id),
    ADD CONSTRAINT FK_WEBINAR_KB_FOLDER FOREIGN KEY (kb_folder_id) REFERENCES kb_folder (id) ON DELETE SET NULL
SQL);

        $this->addSql(<<<'SQL'
ALTER TABLE webinar_registration
    ADD qualification_score TINYINT UNSIGNED DEFAULT NULL,
    ADD qualification_tier VARCHAR(16) DEFAULT NULL,
    ADD qualification_answers_json JSON DEFAULT NULL,
    ADD ai_summary_json JSON DEFAULT NULL,
    ADD shared_links_json JSON DEFAULT NULL,
    ADD recording_url VARCHAR(512) DEFAULT NULL
SQL);

        $this->addSql(<<<'SQL'
CREATE TABLE webinar_funnel_event (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    webinar_id BINARY(16) NOT NULL,
    registration_id BINARY(16) DEFAULT NULL,
    visitor_hash CHAR(32) NOT NULL,
    event_type VARCHAR(32) NOT NULL,
    meta_json JSON DEFAULT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY(id),
    INDEX IDX_WEBINAR_FUNNEL_EVENT (webinar_id, event_type, created_at),
    INDEX IDX_WEBINAR_FUNNEL_VISITOR (webinar_id, visitor_hash, event_type),
    CONSTRAINT FK_WEBINAR_FUNNEL_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT FK_WEBINAR_FUNNEL_WEBINAR FOREIGN KEY (webinar_id) REFERENCES webinar (id) ON DELETE CASCADE,
    CONSTRAINT FK_WEBINAR_FUNNEL_REG FOREIGN KEY (registration_id) REFERENCES webinar_registration (id) ON DELETE SET NULL
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE webinar_funnel_event');

        $this->addSql(<<<'SQL'
ALTER TABLE webinar_registration
    DROP recording_url,
    DROP shared_links_json,
    DROP ai_summary_json,
    DROP qualification_answers_json,
    DROP qualification_tier,
    DROP qualification_score
SQL);

        $this->addSql(<<<'SQL'
ALTER TABLE webinar
    DROP FOREIGN KEY FK_WEBINAR_KB_FOLDER,
    DROP INDEX IDX_WEBINAR_KB_FOLDER,
    DROP embed_config_json,
    DROP kb_folder_id,
    DROP hot_score_threshold,
    DROP smart_links_json,
    DROP qualification_questions_json,
    DROP demo_plan,
    DROP product_url,
    DROP language,
    DROP agent_name
SQL);
    }
}
