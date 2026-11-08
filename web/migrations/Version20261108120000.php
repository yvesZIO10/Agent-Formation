<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 3, étape 4 : le dépôt temporaire chiffré des aperçus d'une répétition. */
final class Version20261108120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Aperçus du scénario.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE scenario_preview (step INT NOT NULL, sha256 VARCHAR(64) NOT NULL, created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, agent_run_id BINARY(16) NOT NULL, training_request_scenario_id BINARY(16) DEFAULT NULL, file_id BINARY(16) NOT NULL, UNIQUE INDEX UNIQ_A643EF3093CB796C (file_id), INDEX IDX_A643EF308B8E8428 (created_at), UNIQUE INDEX UNIQ_A643EF30DA04A9E243B9FE3C (agent_run_id, step), INDEX IDX_A643EF3082D40A1F (workspace_id), INDEX IDX_A643EF30DA04A9E2 (agent_run_id), INDEX IDX_A643EF3068E6DC25 (training_request_scenario_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE scenario_preview ADD CONSTRAINT FK_A643EF3082D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE scenario_preview ADD CONSTRAINT FK_A643EF30DA04A9E2 FOREIGN KEY (agent_run_id) REFERENCES agent_run (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE scenario_preview ADD CONSTRAINT FK_A643EF3068E6DC25 FOREIGN KEY (training_request_scenario_id) REFERENCES training_request_scenario (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE scenario_preview ADD CONSTRAINT FK_A643EF3093CB796C FOREIGN KEY (file_id) REFERENCES file (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE scenario_preview DROP FOREIGN KEY FK_A643EF3082D40A1F');
        $this->addSql('ALTER TABLE scenario_preview DROP FOREIGN KEY FK_A643EF30DA04A9E2');
        $this->addSql('ALTER TABLE scenario_preview DROP FOREIGN KEY FK_A643EF3068E6DC25');
        $this->addSql('ALTER TABLE scenario_preview DROP FOREIGN KEY FK_A643EF3093CB796C');
        $this->addSql('DROP TABLE scenario_preview');
    }
}
