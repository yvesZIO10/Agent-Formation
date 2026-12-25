<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** The credits put aside for an action that was clicked are kept on it: given back even when its process died. */
final class Version20261224210000 extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation_tool_call ADD credits_reserved DOUBLE PRECISION DEFAULT 0 NOT NULL');
        // No action runs while the application restarts: whatever is still aside was left there by a process that died.
        $this->addSql('UPDATE workspace_credit SET allocated = 0 WHERE allocated <> 0');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation_tool_call DROP credits_reserved');
    }
}
