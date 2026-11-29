<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Socle unifié Agents Live (Lot 1) :
 * - `webinar.agent_mode` (`sales` | `onboarding` | `webinar`)
 * - `webinar.stage_type` (`live_app` | `pdf_deck` | `hybrid`)
 * - `webinar.visibility` (`public` | `workspace` | `both`)
 * - `webinar.deck_kb_item_id` (FK nullable vers `kb_item` pour les webinaires PDF)
 * - `webinar_registration.completed_steps_json` (suivi des étapes d'onboarding validées)
 */
final class Version20261129100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute agent_mode, stage_type, visibility, deck_kb_item_id sur webinar et completed_steps_json sur webinar_registration.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE webinar
                ADD agent_mode VARCHAR(16) NOT NULL DEFAULT 'sales' AFTER demo_mode,
                ADD stage_type VARCHAR(16) NOT NULL DEFAULT 'live_app' AFTER agent_mode,
                ADD visibility VARCHAR(16) NOT NULL DEFAULT 'public' AFTER stage_type,
                ADD deck_kb_item_id BINARY(16) DEFAULT NULL AFTER kb_item_ids_json,
                ADD INDEX idx_webinar_ws_mode (workspace_id, agent_mode, status),
                ADD CONSTRAINT fk_webinar_deck_kb_item FOREIGN KEY (deck_kb_item_id) REFERENCES kb_item (id) ON DELETE SET NULL
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE webinar_registration
                ADD completed_steps_json JSON DEFAULT NULL AFTER qualification_answers_json
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE webinar_registration DROP completed_steps_json');
        $this->addSql('ALTER TABLE webinar DROP FOREIGN KEY fk_webinar_deck_kb_item, DROP INDEX idx_webinar_ws_mode, DROP deck_kb_item_id, DROP visibility, DROP stage_type, DROP agent_mode');
    }
}
