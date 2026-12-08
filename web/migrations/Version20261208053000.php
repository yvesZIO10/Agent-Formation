<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 14, PR 14.4: Opt-in automatic PII blur setting (`workspace.auto_pii_blur`, default OFF, Enterprise tier).
 */
final class Version20261208053000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add opt-in auto_pii_blur column to workspace table (Lot 14 PR 14.4).';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('workspace')) {
            $table = $schema->getTable('workspace');
            if (!$table->hasColumn('auto_pii_blur')) {
                $this->addSql('ALTER TABLE workspace ADD COLUMN auto_pii_blur TINYINT(1) NOT NULL DEFAULT 0');
            }
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('workspace') && $schema->getTable('workspace')->hasColumn('auto_pii_blur')) {
            $this->addSql('ALTER TABLE workspace DROP COLUMN auto_pii_blur');
        }
    }
}
