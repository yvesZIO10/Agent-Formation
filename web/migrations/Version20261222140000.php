<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** The real time passed: since when a video is worked on, and when an answer was over. */
final class Version20261222140000 extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE media_asset ADD working_since DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE conversation_message ADD finished_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation_message DROP finished_at');
        $this->addSql('ALTER TABLE media_asset DROP working_since');
    }
}
