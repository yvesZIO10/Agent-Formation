<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A picture imported with a document keeps the process it came for, and is read by those who read it. No foreign
 * key: the picture of a restricted process that is deleted must not open to everyone.
 */
final class Version20261225120000 extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE kb_item ADD sop_id BINARY(16) DEFAULT NULL');
        // Those already imported: known by the title the import gives, and by the oldest process that shows them.
        $this->addSql(<<<'SQL'
            UPDATE kb_item picture INNER JOIN (
                SELECT i.id, MIN(s.id) AS sop_id FROM kb_item i INNER JOIN kb_item s ON s.workspace_id = i.workspace_id AND s.kind = 'sop'
                    AND CONCAT_WS(' ', s.extracted_text, s.draft_text, s.draft_deck, s.published_deck) LIKE CONCAT('%', BIN_TO_UUID(i.id), '%')
                WHERE i.kind = 'image' AND i.title REGEXP ' — image [0-9]+$' GROUP BY i.id
            ) shown ON shown.id = picture.id SET picture.sop_id = shown.sop_id
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE kb_item DROP sop_id');
    }
}
