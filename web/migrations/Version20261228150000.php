<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** The model each fragment was read with: the back office can change it, and two models never mix in a search. */
final class Version20261228150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add embedding_model to knowledge_chunk and kb_chunk';
    }

    public function up(Schema $schema): void
    {
        foreach (['knowledge_chunk', 'kb_chunk'] as $table) {
            $this->addSql("ALTER TABLE {$table} ADD COLUMN embedding_model VARCHAR(64) DEFAULT NULL AFTER embedding, ADD INDEX idx_{$table}_model (embedding_model)");
            $this->addSql("UPDATE {$table} SET embedding_model = 'text-embedding-3-small' WHERE embedding IS NOT NULL");
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['knowledge_chunk', 'kb_chunk'] as $table) {
            $this->addSql("ALTER TABLE {$table} DROP INDEX idx_{$table}_model, DROP COLUMN embedding_model");
        }
    }
}
