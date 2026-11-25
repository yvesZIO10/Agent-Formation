<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * PR 3 (HyperFrames 2D) : une leçon 2D est rendue sur le serveur sans exécution sur un poste ;
 * son media_asset n'a donc pas d'agent_run_id.
 */
final class Version20261123120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Autorise les vidéos 2D rendues sur le serveur sans exécution d'agent poste.";
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE media_asset MODIFY agent_run_id BINARY(16) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE media_asset MODIFY agent_run_id BINARY(16) NOT NULL');
    }
}
