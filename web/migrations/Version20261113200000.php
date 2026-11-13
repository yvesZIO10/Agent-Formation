<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 6, palier 2 : les notes personnelles sur une leçon, au moment de la vidéo. */
final class Version20261113200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les notes personnelles des leçons.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE lesson_note (body LONGTEXT NOT NULL, at_ms INT DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, lesson_id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, INDEX IDX_F6CC3C70A76ED395CDF80196 (user_id, lesson_id), INDEX IDX_F6CC3C7082D40A1F (workspace_id), INDEX IDX_F6CC3C70CDF80196 (lesson_id), INDEX IDX_F6CC3C70A76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE lesson_note ADD CONSTRAINT FK_F6CC3C7082D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE lesson_note ADD CONSTRAINT FK_F6CC3C70CDF80196 FOREIGN KEY (lesson_id) REFERENCES lesson (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE lesson_note ADD CONSTRAINT FK_F6CC3C70A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE lesson_note');
    }
}
