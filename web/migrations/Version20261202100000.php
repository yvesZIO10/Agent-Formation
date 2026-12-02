<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Enriches `conversation_folder` with Claude-Projects-style workspace fields:
 * optional description, custom instructions, linked Knowledge Base context items, and pin state.
 */
final class Version20261202100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add description, instructions, kb_item_ids_json, and pinned_at to conversation_folder';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE conversation_folder
                ADD COLUMN description TEXT DEFAULT NULL AFTER name,
                ADD COLUMN instructions TEXT DEFAULT NULL AFTER description,
                ADD COLUMN kb_item_ids_json JSON DEFAULT NULL AFTER instructions,
                ADD COLUMN pinned_at DATETIME DEFAULT NULL AFTER kb_item_ids_json
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE conversation_folder
                DROP COLUMN pinned_at,
                DROP COLUMN kb_item_ids_json,
                DROP COLUMN instructions,
                DROP COLUMN description
        SQL);
    }
}
