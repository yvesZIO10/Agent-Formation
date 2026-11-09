<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 4, A : la vidéo d'un enregistrement, envoyée par parties puis préparée en HLS. */
final class Version20261109070000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Vidéos des enregistrements.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE media_asset (status VARCHAR(16) NOT NULL, upload_id VARCHAR(255) DEFAULT NULL, size BIGINT NOT NULL, sha256 VARCHAR(64) NOT NULL, duration_ms INT NOT NULL, chapters JSON NOT NULL, output JSON NOT NULL, hls_key LONGTEXT DEFAULT NULL, attempts SMALLINT NOT NULL, failure_reason VARCHAR(500) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, ready_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, training_request_id BINARY(16) NOT NULL, agent_run_id BINARY(16) NOT NULL, training_request_scenario_id BINARY(16) DEFAULT NULL, UNIQUE INDEX UNIQ_1DB69EEDDA04A9E2 (agent_run_id), INDEX IDX_1DB69EED7B00651C43625D9F (status, updated_at), INDEX IDX_1DB69EED82D40A1F (workspace_id), INDEX IDX_1DB69EEDF8C002C3 (training_request_id), INDEX IDX_1DB69EED68E6DC25 (training_request_scenario_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE media_asset ADD CONSTRAINT FK_1DB69EED82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE media_asset ADD CONSTRAINT FK_1DB69EEDF8C002C3 FOREIGN KEY (training_request_id) REFERENCES training_request (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE media_asset ADD CONSTRAINT FK_1DB69EEDDA04A9E2 FOREIGN KEY (agent_run_id) REFERENCES agent_run (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE media_asset ADD CONSTRAINT FK_1DB69EED68E6DC25 FOREIGN KEY (training_request_scenario_id) REFERENCES training_request_scenario (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE media_asset DROP FOREIGN KEY FK_1DB69EED82D40A1F');
        $this->addSql('ALTER TABLE media_asset DROP FOREIGN KEY FK_1DB69EEDF8C002C3');
        $this->addSql('ALTER TABLE media_asset DROP FOREIGN KEY FK_1DB69EEDDA04A9E2');
        $this->addSql('ALTER TABLE media_asset DROP FOREIGN KEY FK_1DB69EED68E6DC25');
        $this->addSql('DROP TABLE media_asset');
    }
}
