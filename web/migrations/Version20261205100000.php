<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The connectors in the creator's chat (05/12): who connected each tool, and for each call who made it,
 * from which conversation, and what it cost.
 */
final class Version20261205100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Connected-by on composio_connection; user, conversation and cost on composio_action_log';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE composio_connection ADD COLUMN connected_by BINARY(16) DEFAULT NULL AFTER account_label');
        $this->addSql('ALTER TABLE composio_action_log ADD COLUMN user_id BINARY(16) DEFAULT NULL AFTER webinar_id, ADD COLUMN conversation_id BINARY(16) DEFAULT NULL AFTER user_id, ADD COLUMN cost_micro_usd INT UNSIGNED NOT NULL DEFAULT 0 AFTER duration_ms');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE composio_action_log DROP COLUMN cost_micro_usd, DROP COLUMN conversation_id, DROP COLUMN user_id');
        $this->addSql('ALTER TABLE composio_connection DROP COLUMN connected_by');
    }
}
