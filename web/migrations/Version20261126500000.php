<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 10, PR 4 — Links LMS lessons (`lesson.type = 'webinar'`) to company webinars
 * so live webinars and their chaptered Q&A replays live directly inside E-Learning courses.
 */
final class Version20261126500000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add webinar_id column and index on lesson table for webinar LMS lessons (Lot 10 PR 4)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE lesson ADD webinar_id VARCHAR(36) DEFAULT NULL, ADD INDEX idx_lesson_webinar (webinar_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE lesson DROP INDEX idx_lesson_webinar, DROP COLUMN webinar_id');
    }
}
