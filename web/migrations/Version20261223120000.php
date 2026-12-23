<?php

declare(strict_types=1);

namespace Migrations;

use Assistant\Application\SlideDeck;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The design of a presentation leaves its text for a column of its own: draft, published text and each version.
 * A design that can no longer be read is kept as it is, nothing is thrown away.
 */
final class Version20261223120000 extends AbstractMigration
{
    /** @var array<string, array<string, string>> table => text column => design column */
    private const COLUMNS = [
        'kb_item' => ['draft_text' => 'draft_deck', 'extracted_text' => 'published_deck'],
        'kb_item_version' => ['content_markdown' => 'deck'],
    ];

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE kb_item ADD draft_deck MEDIUMTEXT DEFAULT NULL AFTER draft_text, ADD published_deck MEDIUMTEXT DEFAULT NULL AFTER draft_deck');
        $this->addSql('ALTER TABLE kb_item_version ADD deck MEDIUMTEXT DEFAULT NULL AFTER content_markdown');
    }

    public function postUp(Schema $schema): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $text => $deck) {
                $only = $table === 'kb_item' ? "kind = 'sop' AND " : '';
                $ids = $this->connection->fetchFirstColumn("SELECT id FROM $table WHERE {$only}$deck IS NULL AND $text LIKE '%<!-- slides-deck:v1%'");
                foreach ($ids as $id) {
                    [$markdown, $design] = SlideDeck::split((string) $this->connection->fetchOne("SELECT $text FROM $table WHERE id = ?", [$id], [ParameterType::BINARY]));
                    if ($design === null) {
                        continue;
                    }
                    $this->connection->executeStatement(
                        "UPDATE $table SET $text = ?, $deck = ? WHERE id = ?",
                        [$markdown, $design, $id],
                        [ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY],
                    );
                    if ($text === 'extracted_text') {
                        // Its passages hold pieces of the design: « Synchroniser » or the next publication reads it again.
                        $this->connection->executeStatement("UPDATE kb_item SET rag_status = 'pending' WHERE id = ?", [$id], [ParameterType::BINARY]);
                    }
                }
            }
        }
    }

    public function preDown(Schema $schema): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $text => $deck) {
                $this->connection->executeStatement("UPDATE $table SET $text = CONCAT(COALESCE($text, ''), '\n\n<!-- slides-deck:v1\n', $deck, '\n-->\n') WHERE $deck IS NOT NULL");
            }
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE kb_item_version DROP deck');
        $this->addSql('ALTER TABLE kb_item DROP draft_deck, DROP published_deck');
    }
}
