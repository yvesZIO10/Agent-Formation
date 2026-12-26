<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * What the agent does while its creator is away: what they asked it to say or to do later, and the moment they are told
 * of what a work came to.
 */
final class Version20261224100000 extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE conversation_schedule (kind VARCHAR(16) NOT NULL, text LONGTEXT NOT NULL, rule JSON NOT NULL, timezone VARCHAR(64) NOT NULL, next_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, conversation_id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, INDEX IDX_BA76AEEB7F4D6CA4 (next_at), INDEX IDX_BA76AEEB82D40A1F (workspace_id), INDEX IDX_BA76AEEB9AC0396 (conversation_id), INDEX IDX_BA76AEEBA76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE conversation_schedule ADD CONSTRAINT FK_BA76AEEB82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE, ADD CONSTRAINT FK_BA76AEEB9AC0396 FOREIGN KEY (conversation_id) REFERENCES conversation (id) ON DELETE CASCADE, ADD CONSTRAINT FK_BA76AEEBA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE conversation_work ADD notify_at DATETIME DEFAULT NULL');
        $this->addSql('CREATE INDEX IDX_84310B9C94BD90 ON conversation_work (notify_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IDX_84310B9C94BD90 ON conversation_work');
        $this->addSql('ALTER TABLE conversation_work DROP notify_at');
        $this->addSql('DROP TABLE conversation_schedule');
    }
}
