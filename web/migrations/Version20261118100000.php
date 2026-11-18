<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 7, PR 1 : l'index de l'assistant des apprenants. Les fragments des formations publiées (une étape d'un tuto
 * avec son temps, un passage d'une leçon texte, la présentation d'une formation) et leur vecteur : la source dont
 * l'index Qdrant se reconstruit. Et où en est chaque formation, sans clé étrangère : une formation supprimée y
 * reste le temps que ses points quittent l'index.
 */
final class Version20261118100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Les fragments de l'assistant des apprenants et l'état de leur index.";
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE knowledge_chunk (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    course_id BINARY(16) NOT NULL,
    lesson_id BINARY(16) DEFAULT NULL,
    kind VARCHAR(16) NOT NULL,
    position INT NOT NULL,
    label VARCHAR(512) NOT NULL,
    body TEXT NOT NULL,
    start_ms INT DEFAULT NULL,
    end_ms INT DEFAULT NULL,
    language VARCHAR(16) NOT NULL,
    hash CHAR(64) NOT NULL,
    embedding MEDIUMBLOB DEFAULT NULL,
    indexed TINYINT(1) DEFAULT 0 NOT NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_knowledge_chunk_workspace (workspace_id),
    INDEX idx_knowledge_chunk_course (course_id, position),
    INDEX idx_knowledge_chunk_lesson (lesson_id),
    INDEX idx_knowledge_chunk_pending (indexed),
    PRIMARY KEY (id),
    CONSTRAINT fk_knowledge_chunk_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT fk_knowledge_chunk_course FOREIGN KEY (course_id) REFERENCES course (id) ON DELETE CASCADE,
    CONSTRAINT fk_knowledge_chunk_lesson FOREIGN KEY (lesson_id) REFERENCES lesson (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
        $this->addSql(<<<'SQL'
CREATE TABLE knowledge_course (
    course_id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    indexed_at DATETIME NOT NULL,
    checked_at DATETIME NOT NULL,
    INDEX idx_knowledge_course_checked (checked_at),
    PRIMARY KEY (course_id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE knowledge_course');
        $this->addSql('DROP TABLE knowledge_chunk');
    }
}
