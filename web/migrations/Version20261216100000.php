<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Adds structured per-plan JSON configuration (`modules`, `capabilities`, `quotas`, `models`)
 * to `plan` and `plan_snapshot`, preserving full backward compatibility with `tier` and `feature_flags`.
 */
final class Version20261216100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add structured config JSON column to plan and plan_snapshot tables';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plan ADD config JSON DEFAULT NULL AFTER feature_flags');
        $this->addSql('ALTER TABLE plan_snapshot ADD config JSON DEFAULT NULL AFTER feature_flags');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plan_snapshot DROP COLUMN config');
        $this->addSql('ALTER TABLE plan DROP COLUMN config');
    }
}
