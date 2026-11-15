<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 6, palier 5, PR 1 : les annonces d'une formation. */
final class Version20261115600000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les annonces des formations.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE course_announcement (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, course_id BINARY(16) NOT NULL, author_id BINARY(16) DEFAULT NULL, author_name VARCHAR(255) NOT NULL, title VARCHAR(200) NOT NULL, body TEXT NOT NULL, created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL, PRIMARY KEY (id), INDEX idx_course_announcement_course (course_id, created_at), CONSTRAINT fk_course_announcement_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE, CONSTRAINT fk_course_announcement_course FOREIGN KEY (course_id) REFERENCES course (id) ON DELETE CASCADE, CONSTRAINT fk_course_announcement_author FOREIGN KEY (author_id) REFERENCES user (id) ON DELETE SET NULL) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE course_announcement');
    }
}
