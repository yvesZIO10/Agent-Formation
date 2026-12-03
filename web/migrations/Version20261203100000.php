<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** The film styles a company makes and keeps with the film studio (`workspace.film_styles`). */
final class Version20261203100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add film_styles JSON column to workspace';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE workspace ADD COLUMN film_styles JSON DEFAULT NULL AFTER brand_kit');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE workspace DROP COLUMN film_styles');
    }
}
