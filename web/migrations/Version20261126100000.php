<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 8, PR 1 : suivi de version des logiciels, isolation des vidéos candidates en attente de validation
 * et cycles de rejeu partiel par chapitre (`tutorial_replay`).
 */
final class Version20261126100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute le versionnement logiciel, le statut de revue média et la table tutorial_replay.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE software ADD version VARCHAR(64) DEFAULT NULL, ADD version_updated_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE media_asset ADD software_version VARCHAR(64) DEFAULT NULL, ADD review_status VARCHAR(24) DEFAULT NULL');
        $this->addSql(<<<'SQL'
CREATE TABLE tutorial_replay (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    training_request_id BINARY(16) NOT NULL,
    base_asset_id BINARY(16) NOT NULL,
    candidate_asset_id BINARY(16) DEFAULT NULL,
    requested_by_id BINARY(16) DEFAULT NULL,
    validated_by_id BINARY(16) DEFAULT NULL,
    target_version VARCHAR(64) DEFAULT NULL,
    status VARCHAR(24) NOT NULL,
    changed_steps JSON NOT NULL,
    step_diffs JSON NOT NULL,
    failure_reason VARCHAR(500) DEFAULT NULL,
    validated_at DATETIME DEFAULT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    INDEX IDX_EF3CACFF82D40A1F (workspace_id),
    INDEX IDX_EF3CACFFF8C002C3 (training_request_id),
    INDEX IDX_EF3CACFF4F31BAB9 (base_asset_id),
    INDEX IDX_EF3CACFFA4845B92 (candidate_asset_id),
    INDEX IDX_EF3CACFF4DA1E751 (requested_by_id),
    INDEX IDX_EF3CACFFC69DE5E5 (validated_by_id),
    INDEX idx_tutorial_replay_workspace_status (workspace_id, status),
    PRIMARY KEY (id),
    CONSTRAINT FK_TUTORIAL_REPLAY_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT FK_TUTORIAL_REPLAY_REQUEST FOREIGN KEY (training_request_id) REFERENCES training_request (id) ON DELETE CASCADE,
    CONSTRAINT FK_TUTORIAL_REPLAY_BASE_ASSET FOREIGN KEY (base_asset_id) REFERENCES media_asset (id) ON DELETE CASCADE,
    CONSTRAINT FK_TUTORIAL_REPLAY_CANDIDATE_ASSET FOREIGN KEY (candidate_asset_id) REFERENCES media_asset (id) ON DELETE SET NULL,
    CONSTRAINT FK_TUTORIAL_REPLAY_REQUESTED_BY FOREIGN KEY (requested_by_id) REFERENCES user (id) ON DELETE SET NULL,
    CONSTRAINT FK_TUTORIAL_REPLAY_VALIDATED_BY FOREIGN KEY (validated_by_id) REFERENCES user (id) ON DELETE SET NULL
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE tutorial_replay');
        $this->addSql('ALTER TABLE media_asset DROP software_version, DROP review_status');
        $this->addSql('ALTER TABLE software DROP version, DROP version_updated_at');
    }
}
