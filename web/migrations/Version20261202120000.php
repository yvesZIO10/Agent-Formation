<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Adds workspace Brand Kit storage (`workspace.brand_kit`) and conversation video format
 * preferences (`conversation.aspect_ratio`, `conversation.target_duration_s`).
 */
final class Version20261202120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add brand_kit JSON column to workspace and aspect_ratio/target_duration_s to conversation';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE workspace
                ADD COLUMN brand_kit JSON DEFAULT NULL AFTER appearance
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE conversation
                ADD COLUMN aspect_ratio VARCHAR(12) DEFAULT NULL AFTER creation_mode,
                ADD COLUMN target_duration_s INT DEFAULT NULL AFTER aspect_ratio
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE conversation
                DROP COLUMN target_duration_s,
                DROP COLUMN aspect_ratio
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE workspace
                DROP COLUMN brand_kit
        SQL);
    }
}
