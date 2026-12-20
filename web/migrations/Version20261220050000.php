<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220050000 extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        foreach (['webinar_question', 'webinar_live_turn'] as $table) {
            $this->addSql("ALTER TABLE $table ADD rehearsal_id CHAR(32) CHARACTER SET ascii DEFAULT NULL,
                ADD INDEX idx_rehearsal (webinar_id, is_dry_run, rehearsal_id, created_at)");
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['webinar_question', 'webinar_live_turn'] as $table) {
            $this->addSql("ALTER TABLE $table DROP INDEX idx_rehearsal, DROP COLUMN rehearsal_id");
        }
    }
}
