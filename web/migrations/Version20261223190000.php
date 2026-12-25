<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The sandbox of the agent gets the real files of a thread and gives back the ones it makes; a part of a work can be
 * given to another agent, in a thread of its own.
 */
final class Version20261223190000 extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation_attachment ADD provider_file_id VARCHAR(128) DEFAULT NULL, ADD provider_file_until DATETIME DEFAULT NULL, ADD produced_as VARCHAR(128) DEFAULT NULL');
        // The provider keeps an idle sandbox for thirty days: the date it gives is only the one of its next pause.
        $this->addSql('ALTER TABLE conversation DROP container_expires_at, ADD browser_session VARCHAR(64) DEFAULT NULL, ADD delegated_by_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE conversation ADD CONSTRAINT FK_8A8E26E9AF3D6FA0 FOREIGN KEY (delegated_by_id) REFERENCES conversation_tool_call (id) ON DELETE CASCADE');
        $this->addSql('CREATE INDEX IDX_8A8E26E9AF3D6FA0 ON conversation (delegated_by_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM conversation WHERE delegated_by_id IS NOT NULL');
        $this->addSql('ALTER TABLE conversation DROP FOREIGN KEY FK_8A8E26E9AF3D6FA0');
        $this->addSql('DROP INDEX IDX_8A8E26E9AF3D6FA0 ON conversation');
        $this->addSql('ALTER TABLE conversation DROP delegated_by_id, DROP browser_session, ADD container_expires_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE conversation_attachment DROP provider_file_id, DROP provider_file_until, DROP produced_as');
    }
}
