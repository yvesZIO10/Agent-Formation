<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Adds composite index (workspace_id, user_id, created_at) on credit_entry
 * to accelerate per-member 30-day credit consumption queries under high concurrency.
 */
final class Version20261208130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add composite index (workspace_id, user_id, created_at) on credit_entry';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX idx_credit_entry_ws_user_at ON credit_entry (workspace_id, user_id, created_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_credit_entry_ws_user_at ON credit_entry');
    }
}
