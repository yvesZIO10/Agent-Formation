<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The work of the agent outlives the process that runs it: one row per work, taken up again after a cut. It replaces
 * the two dates of `conversation` that said a turn was running and that a stop was asked.
 */
final class Version20261223150000 extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE conversation_work (origin VARCHAR(16) NOT NULL, start_position INT DEFAULT 0 NOT NULL, status VARCHAR(16) NOT NULL, is_open TINYINT DEFAULT NULL, asked VARCHAR(8) DEFAULT NULL, woken TINYINT DEFAULT 0 NOT NULL, attempts INT DEFAULT 0 NOT NULL, rounds INT DEFAULT 0 NOT NULL, credits_spent DOUBLE PRECISION DEFAULT 0 NOT NULL, available_at DATETIME NOT NULL, created_at DATETIME NOT NULL, finished_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, conversation_id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, UNIQUE INDEX UNIQ_84310B9C9AC03963183AD85 (conversation_id, is_open), INDEX IDX_84310B9C7B00651CE3BD61CE (status, available_at), INDEX IDX_84310B9C82D40A1F (workspace_id), INDEX IDX_84310B9C9AC0396 (conversation_id), INDEX IDX_84310B9CA76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE conversation_work ADD CONSTRAINT FK_84310B9C82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE, ADD CONSTRAINT FK_84310B9C9AC0396 FOREIGN KEY (conversation_id) REFERENCES conversation (id) ON DELETE CASCADE, ADD CONSTRAINT FK_84310B9CA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        // The cards left without a process are looked for every second (ConversationWorks).
        $this->addSql('CREATE INDEX IDX_A9B31AE7B00651C ON conversation_tool_call (status)');
        $this->addSql("ALTER TABLE conversation_message ADD stop_reason VARCHAR(32) DEFAULT NULL, ADD credits DOUBLE PRECISION DEFAULT 0 NOT NULL");
        // A turn cut by this very update: nobody will finish its answer.
        $this->addSql("UPDATE conversation_message SET status = 'failed' WHERE status = 'streaming'");
        // Where the creator is, as their browser says it: « demain 9 h » is theirs, not the server's.
        $this->addSql('ALTER TABLE conversation DROP turn_started_at, DROP stop_requested_at, ADD timezone VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation DROP timezone, ADD turn_started_at DATETIME DEFAULT NULL, ADD stop_requested_at DATETIME DEFAULT NULL');
        $this->addSql('DROP INDEX IDX_A9B31AE7B00651C ON conversation_tool_call');
        $this->addSql('ALTER TABLE conversation_message DROP stop_reason, DROP credits');
        $this->addSql('DROP TABLE conversation_work');
    }
}
