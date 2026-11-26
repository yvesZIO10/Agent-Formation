<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 9, PR 1 : télémétrie et supervision temps réel des postes Windows
 * (version de l'agent, OS, état d'exécution, espace disque, dernière erreur, heartbeat).
 */
final class Version20261126200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute les colonnes de télémétrie et supervision temps réel sur workstation.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
ALTER TABLE workstation
    ADD agent_version VARCHAR(32) DEFAULT NULL,
    ADD os_version VARCHAR(120) DEFAULT NULL,
    ADD runtime_state VARCHAR(24) DEFAULT 'idle' NOT NULL,
    ADD disk_free_mb INT DEFAULT NULL,
    ADD last_error VARCHAR(500) DEFAULT NULL,
    ADD telemetry_json JSON DEFAULT NULL,
    ADD last_heartbeat_at DATETIME DEFAULT NULL
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
ALTER TABLE workstation
    DROP agent_version,
    DROP os_version,
    DROP runtime_state,
    DROP disk_free_mb,
    DROP last_error,
    DROP telemetry_json,
    DROP last_heartbeat_at
SQL);
    }
}
