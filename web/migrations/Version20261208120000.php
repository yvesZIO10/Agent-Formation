<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 17, PR 17.2: Per-session `max_minutes` ceiling on `live_voice` so short live surfaces
 * like AI Oral Roleplay (<= 5 min) enforce their hard duration cap server-side.
 */
final class Version20261208120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add max_minutes column to live_voice for per-session duration ceilings (Lot 17 PR 17.2)';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE live_voice ADD max_minutes INT DEFAULT 180 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE live_voice DROP COLUMN max_minutes');
    }
}
