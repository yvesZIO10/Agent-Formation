<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 7, PR 4 : ce que l'assistant lit des fichiers des formations. Le texte d'un PDF page par page ou d'un fichier
 * Word, ou la transcription d'une vidéo ou d'un son envoyés avec ses temps ; lu une seule fois par fichier, ce qu'il
 * a coûté, ou pourquoi il n'a pas pu l'être.
 */
final class Version20261118400000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Le texte des fichiers des formations, pour l'assistant des apprenants.";
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE knowledge_file (
    file_id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    kind VARCHAR(16) NOT NULL,
    status VARCHAR(16) NOT NULL,
    content JSON NOT NULL,
    language VARCHAR(16) DEFAULT NULL,
    reason VARCHAR(255) DEFAULT NULL,
    cost_micro_usd INT DEFAULT 0 NOT NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_knowledge_file_workspace (workspace_id),
    PRIMARY KEY (file_id),
    CONSTRAINT fk_knowledge_file_file FOREIGN KEY (file_id) REFERENCES course_file (id) ON DELETE CASCADE,
    CONSTRAINT fk_knowledge_file_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE knowledge_file');
    }
}
