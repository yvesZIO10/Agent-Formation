<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** The quality the creator chose for the films of a thread: `standard` or `advanced`. */
final class Version20261227210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add film_quality to conversation';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE conversation ADD COLUMN film_quality VARCHAR(12) DEFAULT 'standard' NOT NULL AFTER target_duration_s");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation DROP COLUMN film_quality');
    }
}
