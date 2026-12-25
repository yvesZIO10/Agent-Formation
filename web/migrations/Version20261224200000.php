<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** What holds the agent: the credits one work may take, its emergency stop in a company, and the journal of what it did there. */
final class Version20261224200000 extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation_work ADD credits_limit DOUBLE PRECISION DEFAULT NULL');
        $this->addSql('ALTER TABLE workspace ADD agent_budget INT DEFAULT NULL, ADD agent_stopped_at DATETIME DEFAULT NULL');
        $this->addSql('CREATE TABLE agent_action (tool VARCHAR(64) NOT NULL, subject VARCHAR(255) DEFAULT NULL, status VARCHAR(16) NOT NULL, confirmed TINYINT DEFAULT 0 NOT NULL, created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, user_id BINARY(16) DEFAULT NULL, conversation_id BINARY(16) DEFAULT NULL, INDEX IDX_192BDBB482D40A1F (workspace_id), INDEX IDX_192BDBB4A76ED395 (user_id), INDEX IDX_192BDBB49AC0396 (conversation_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        // It outlives the thread and the person: what was done was done.
        $this->addSql('ALTER TABLE agent_action ADD CONSTRAINT FK_192BDBB482D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE, ADD CONSTRAINT FK_192BDBB4A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL, ADD CONSTRAINT FK_192BDBB49AC0396 FOREIGN KEY (conversation_id) REFERENCES conversation (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE agent_action');
        $this->addSql('ALTER TABLE workspace DROP agent_budget, DROP agent_stopped_at');
        $this->addSql('ALTER TABLE conversation_work DROP credits_limit');
    }
}
