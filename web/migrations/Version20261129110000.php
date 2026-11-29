<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Mode Webinaire — Scène document (PDF / lien web / hybride) & programmation réelle (Lot 2) :
 * - `webinar.webinar_config_json` : pages extraites du deck PDF + scripts éditables par slide +
 *   durée Q&A + règles de récurrence hebdomadaire (jours, heure, jours fériés).
 */
final class Version20261129110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute webinar_config_json sur webinar pour les scripts slide-par-slide et la programmation récurrente.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE webinar
                ADD webinar_config_json JSON DEFAULT NULL AFTER live_demo_config_json
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE webinar DROP webinar_config_json');
    }
}
