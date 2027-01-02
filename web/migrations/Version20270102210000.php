<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** A plan can limit its Creator seats alone (décision du 02/01/2027): the free plan is tried by one creator. */
final class Version20270102210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add creator_cap to plan and plan_snapshot';
    }

    public function up(Schema $schema): void
    {
        foreach (['plan', 'plan_snapshot'] as $table) {
            $this->addSql("ALTER TABLE {$table} ADD COLUMN creator_cap INT DEFAULT NULL");
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['plan', 'plan_snapshot'] as $table) {
            $this->addSql("ALTER TABLE {$table} DROP COLUMN creator_cap");
        }
    }
}
