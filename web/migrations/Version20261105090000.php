<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 2, étape 6 : les actions interdites à l'agent, par entreprise et par logiciel. */
final class Version20261105090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Actions interdites à l\'agent.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE agent_forbidden_actions (software VARCHAR(16) NOT NULL, actions JSON NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, INDEX IDX_B794364E82D40A1F (workspace_id), UNIQUE INDEX UNIQ_B794364E82D40A1F77D068CF (workspace_id, software), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE agent_forbidden_actions ADD CONSTRAINT FK_B794364E82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE agent_forbidden_actions');
    }
}
