<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 6, palier 2 : une personne inscrite à une formation, et la dernière leçon qu'elle a ouverte. */
final class Version20261112200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les inscriptions aux formations.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE enrollment (started_at DATETIME NOT NULL, completed_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, course_id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, last_lesson_id BINARY(16) DEFAULT NULL, UNIQUE INDEX UNIQ_DBDCD7E1591CC992A76ED395 (course_id, user_id), INDEX IDX_DBDCD7E182D40A1F (workspace_id), INDEX IDX_DBDCD7E1591CC992 (course_id), INDEX IDX_DBDCD7E1A76ED395 (user_id), INDEX IDX_DBDCD7E1DA37DE90 (last_lesson_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE enrollment ADD CONSTRAINT FK_DBDCD7E182D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE enrollment ADD CONSTRAINT FK_DBDCD7E1591CC992 FOREIGN KEY (course_id) REFERENCES course (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE enrollment ADD CONSTRAINT FK_DBDCD7E1A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE enrollment ADD CONSTRAINT FK_DBDCD7E1DA37DE90 FOREIGN KEY (last_lesson_id) REFERENCES lesson (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE enrollment');
    }
}
