<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 2 : postes, codes d'appairage, demandes de tuto, exécutions de l'agent. */
final class Version20261102090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Postes appairés, demandes et exécutions de l\'agent.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE training_request (prompt LONGTEXT NOT NULL, software VARCHAR(16) NOT NULL, url VARCHAR(2048) DEFAULT NULL, status VARCHAR(16) NOT NULL, scenario JSON DEFAULT NULL, failure_reason VARCHAR(500) DEFAULT NULL, created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, requested_by_id BINARY(16) DEFAULT NULL, INDEX IDX_E6A91F9182D40A1F7B00651C (workspace_id, status), INDEX IDX_E6A91F9182D40A1F (workspace_id), INDEX IDX_E6A91F914DA1E751 (requested_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE workstation (status VARCHAR(16) NOT NULL, token_hash VARCHAR(64) NOT NULL, last_seen_at DATETIME DEFAULT NULL, revoked_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, name VARCHAR(255) NOT NULL, workspace_id BINARY(16) NOT NULL, UNIQUE INDEX UNIQ_CDF3D910B3BC57DA (token_hash), INDEX IDX_CDF3D91082D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE agent_run (kind VARCHAR(16) NOT NULL, status VARCHAR(16) NOT NULL, started_at DATETIME NOT NULL, finished_at DATETIME DEFAULT NULL, duration_seconds INT DEFAULT NULL, input_tokens BIGINT DEFAULT 0 NOT NULL, output_tokens BIGINT DEFAULT 0 NOT NULL, cache_read_tokens BIGINT DEFAULT 0 NOT NULL, cache_write_tokens BIGINT DEFAULT 0 NOT NULL, cost_micro_usd BIGINT DEFAULT 0 NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, workstation_id BINARY(16) NOT NULL, training_request_id BINARY(16) NOT NULL, INDEX IDX_AC4401AA82D40A1FD46F4E3 (workspace_id, started_at), INDEX IDX_AC4401AA82D40A1F (workspace_id), INDEX IDX_AC4401AAE29BB7D (workstation_id), INDEX IDX_AC4401AAF8C002C3 (training_request_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE workstation_pairing_code (code_hash VARCHAR(64) NOT NULL, expires_at DATETIME NOT NULL, used_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, name VARCHAR(255) NOT NULL, workspace_id BINARY(16) NOT NULL, UNIQUE INDEX UNIQ_628581ACE7530879 (code_hash), INDEX IDX_628581AC82D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE training_request ADD CONSTRAINT FK_E6A91F9182D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE training_request ADD CONSTRAINT FK_E6A91F914DA1E751 FOREIGN KEY (requested_by_id) REFERENCES user (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE workstation ADD CONSTRAINT FK_CDF3D91082D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE agent_run ADD CONSTRAINT FK_AC4401AA82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE agent_run ADD CONSTRAINT FK_AC4401AAE29BB7D FOREIGN KEY (workstation_id) REFERENCES workstation (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE agent_run ADD CONSTRAINT FK_AC4401AAF8C002C3 FOREIGN KEY (training_request_id) REFERENCES training_request (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE workstation_pairing_code ADD CONSTRAINT FK_628581AC82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE agent_run');
        $this->addSql('DROP TABLE workstation_pairing_code');
        $this->addSql('DROP TABLE workstation');
        $this->addSql('DROP TABLE training_request');
    }
}
