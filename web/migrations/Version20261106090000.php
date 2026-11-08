<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 3, étape 1 : le fil du créateur, ses messages, ses appels d'outils et ses événements. */
final class Version20261106090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Conversation du créateur.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE conversation (title VARCHAR(200) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, turn_started_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, owner_id BINARY(16) NOT NULL, training_request_id BINARY(16) DEFAULT NULL, INDEX IDX_8A8E26E982D40A1F7E3C61F943625D9F (workspace_id, owner_id, updated_at), INDEX IDX_8A8E26E982D40A1F (workspace_id), INDEX IDX_8A8E26E97E3C61F9 (owner_id), INDEX IDX_8A8E26E9F8C002C3 (training_request_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE conversation_event (seq BIGINT UNSIGNED AUTO_INCREMENT NOT NULL, type VARCHAR(32) NOT NULL, data JSON NOT NULL, created_at DATETIME NOT NULL, workspace_id BINARY(16) NOT NULL, conversation_id BINARY(16) NOT NULL, INDEX IDX_2F78298B9AC0396967ED153 (conversation_id, seq), INDEX IDX_2F78298B82D40A1F (workspace_id), INDEX IDX_2F78298B9AC0396 (conversation_id), PRIMARY KEY (seq)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE conversation_message (position INT NOT NULL, role VARCHAR(16) NOT NULL, content JSON NOT NULL, status VARCHAR(16) NOT NULL, model VARCHAR(64) DEFAULT NULL, input_tokens INT NOT NULL, output_tokens INT NOT NULL, created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, conversation_id BINARY(16) NOT NULL, UNIQUE INDEX UNIQ_2DEB3E759AC0396462CE4F5 (conversation_id, position), INDEX IDX_2DEB3E7582D40A1F (workspace_id), INDEX IDX_2DEB3E759AC0396 (conversation_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE conversation_tool_call (tool_use_id VARCHAR(64) NOT NULL, name VARCHAR(64) NOT NULL, input JSON NOT NULL, status VARCHAR(16) NOT NULL, result JSON DEFAULT NULL, created_at DATETIME NOT NULL, decided_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, conversation_id BINARY(16) NOT NULL, message_id BINARY(16) NOT NULL, decided_by_id BINARY(16) DEFAULT NULL, UNIQUE INDEX UNIQ_A9B31AE537A1329A4F6B0C1 (message_id, tool_use_id), INDEX IDX_A9B31AE82D40A1F (workspace_id), INDEX IDX_A9B31AE9AC0396 (conversation_id), INDEX IDX_A9B31AE537A1329 (message_id), INDEX IDX_A9B31AEE26B496B (decided_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE conversation ADD CONSTRAINT FK_8A8E26E982D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE conversation ADD CONSTRAINT FK_8A8E26E97E3C61F9 FOREIGN KEY (owner_id) REFERENCES user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE conversation ADD CONSTRAINT FK_8A8E26E9F8C002C3 FOREIGN KEY (training_request_id) REFERENCES training_request (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE conversation_event ADD CONSTRAINT FK_2F78298B82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE conversation_event ADD CONSTRAINT FK_2F78298B9AC0396 FOREIGN KEY (conversation_id) REFERENCES conversation (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE conversation_message ADD CONSTRAINT FK_2DEB3E7582D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE conversation_message ADD CONSTRAINT FK_2DEB3E759AC0396 FOREIGN KEY (conversation_id) REFERENCES conversation (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE conversation_tool_call ADD CONSTRAINT FK_A9B31AE82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE conversation_tool_call ADD CONSTRAINT FK_A9B31AE9AC0396 FOREIGN KEY (conversation_id) REFERENCES conversation (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE conversation_tool_call ADD CONSTRAINT FK_A9B31AE537A1329 FOREIGN KEY (message_id) REFERENCES conversation_message (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE conversation_tool_call ADD CONSTRAINT FK_A9B31AEE26B496B FOREIGN KEY (decided_by_id) REFERENCES user (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE conversation_tool_call');
        $this->addSql('DROP TABLE conversation_event');
        $this->addSql('DROP TABLE conversation_message');
        $this->addSql('DROP TABLE conversation');
    }
}
