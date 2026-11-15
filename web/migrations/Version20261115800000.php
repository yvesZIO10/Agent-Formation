<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 6, palier 5, PR 3 : le forum de questions d'une formation, et ses réponses. */
final class Version20261115800000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les questions et les réponses des formations.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE course_question (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, course_id BINARY(16) NOT NULL, lesson_id BINARY(16) DEFAULT NULL, at_ms INT DEFAULT NULL, user_id BINARY(16) NOT NULL, title VARCHAR(200) NOT NULL, body TEXT DEFAULT NULL, accepted_answer_id BINARY(16) DEFAULT NULL, hidden_at BIGINT DEFAULT NULL, created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL, PRIMARY KEY (id), INDEX idx_course_question_course (course_id, created_at), INDEX idx_course_question_workspace (workspace_id, accepted_answer_id), CONSTRAINT fk_course_question_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE, CONSTRAINT fk_course_question_course FOREIGN KEY (course_id) REFERENCES course (id) ON DELETE CASCADE, CONSTRAINT fk_course_question_lesson FOREIGN KEY (lesson_id) REFERENCES lesson (id) ON DELETE SET NULL, CONSTRAINT fk_course_question_user FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE course_answer (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, question_id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, body TEXT NOT NULL, hidden_at BIGINT DEFAULT NULL, created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL, PRIMARY KEY (id), INDEX idx_course_answer_question (question_id, created_at), INDEX idx_course_answer_workspace (workspace_id), CONSTRAINT fk_course_answer_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE, CONSTRAINT fk_course_answer_question FOREIGN KEY (question_id) REFERENCES course_question (id) ON DELETE CASCADE, CONSTRAINT fk_course_answer_user FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE course_answer');
        $this->addSql('DROP TABLE course_question');
    }
}
