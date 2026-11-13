<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 6, palier 2 : où en est une personne dans une leçon, la seconde où reprendre, et quand elle l'a terminée. */
final class Version20261113100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "L'avancement des leçons.";
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE lesson_progress (position_ms INT NOT NULL, reached_ms INT NOT NULL, completed_at DATETIME DEFAULT NULL, updated_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, lesson_id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, UNIQUE INDEX UNIQ_6A46B85FCDF80196A76ED395 (lesson_id, user_id), INDEX IDX_6A46B85F82D40A1F (workspace_id), INDEX IDX_6A46B85FCDF80196 (lesson_id), INDEX IDX_6A46B85FA76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE lesson_progress ADD CONSTRAINT FK_6A46B85F82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE lesson_progress ADD CONSTRAINT FK_6A46B85FCDF80196 FOREIGN KEY (lesson_id) REFERENCES lesson (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE lesson_progress ADD CONSTRAINT FK_6A46B85FA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE lesson_progress');
    }
}
