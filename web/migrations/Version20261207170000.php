<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 11, PR 11.3 : Adds plan tiers (`standard`, `pro`, `enterprise`) and
 * per-plan JSON `feature_flags` overrides on `plan` and `plan_snapshot`.
 */
final class Version20261207170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add tier and feature_flags columns to plan and plan_snapshot';
    }

    public function up(Schema $schema): void
    {
        foreach (['plan', 'plan_snapshot'] as $table) {
            $this->addSql("ALTER TABLE $table ADD tier VARCHAR(24) NOT NULL DEFAULT 'standard', ADD feature_flags JSON DEFAULT NULL");
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['plan', 'plan_snapshot'] as $table) {
            $this->addSql("ALTER TABLE $table DROP feature_flags, DROP tier");
        }
    }
}
