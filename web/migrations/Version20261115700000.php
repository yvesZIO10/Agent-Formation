<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 6, palier 5, PR 2 : les avis sur une formation, et la réponse de qui la construit. */
final class Version20261115700000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les avis des formations.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE course_review (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, course_id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, rating SMALLINT NOT NULL, body TEXT DEFAULT NULL, reply TEXT DEFAULT NULL, reply_by VARCHAR(255) DEFAULT NULL, replied_at BIGINT DEFAULT NULL, hidden_at BIGINT DEFAULT NULL, created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL, PRIMARY KEY (id), UNIQUE INDEX uniq_course_review_once (course_id, user_id), INDEX idx_course_review_workspace (workspace_id), CONSTRAINT fk_course_review_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE, CONSTRAINT fk_course_review_course FOREIGN KEY (course_id) REFERENCES course (id) ON DELETE CASCADE, CONSTRAINT fk_course_review_user FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE course_review');
    }
}
