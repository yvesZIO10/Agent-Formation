<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220101000 extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE learning_path ADD revision INT NOT NULL DEFAULT 1');
        $this->addSql(<<<'SQL'
            CREATE TABLE learning_path_enrollment (
                workspace_id BINARY(16) NOT NULL,
                path_id BINARY(16) NOT NULL,
                user_id BINARY(16) NOT NULL,
                version_number INT NOT NULL,
                title VARCHAR(120) NOT NULL,
                description TEXT NULL,
                ordered TINYINT NOT NULL,
                started_at DATETIME NOT NULL,
                PRIMARY KEY (path_id, user_id),
                INDEX ix_lpe_user (workspace_id, user_id),
                CONSTRAINT fk_lpe_workspace FOREIGN KEY (workspace_id) REFERENCES workspace(id) ON DELETE CASCADE,
                CONSTRAINT fk_lpe_user FOREIGN KEY (user_id) REFERENCES user(id) ON DELETE CASCADE,
                CONSTRAINT fk_lpe_path FOREIGN KEY (path_id) REFERENCES learning_path(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            SQL);
        // No cascading FK to a course: withdrawal must not shorten a signed-up person's programme.
        $this->addSql(<<<'SQL'
            CREATE TABLE learning_path_enrollment_item (
                workspace_id BINARY(16) NOT NULL,
                path_id BINARY(16) NOT NULL,
                user_id BINARY(16) NOT NULL,
                course_id BINARY(16) NOT NULL,
                position INT NOT NULL,
                title VARCHAR(120) NOT NULL,
                subtitle VARCHAR(200) NULL,
                course_version INT NOT NULL,
                course_minor INT NOT NULL,
                duration_ms BIGINT UNSIGNED NOT NULL,
                lesson_ids JSON NOT NULL,
                done INT UNSIGNED NOT NULL DEFAULT 0,
                completed_at DATETIME NULL,
                PRIMARY KEY (path_id, user_id, course_id),
                INDEX ix_lpei_course (workspace_id, user_id, course_id),
                CONSTRAINT fk_lpei_enrollment FOREIGN KEY (path_id, user_id)
                    REFERENCES learning_path_enrollment(path_id, user_id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            SQL);
        // There is no history of previous compositions. Preserve the programme visible at migration.
        $this->addSql(<<<'SQL'
            INSERT INTO learning_path_enrollment
                (workspace_id, path_id, user_id, version_number, title, description, ordered, started_at)
            SELECT p.workspace_id, p.id, u.user_id, p.revision, p.title, p.description, p.ordered, MIN(u.started_at)
            FROM learning_path p
            JOIN learning_path_item i ON i.path_id=p.id AND i.workspace_id=p.workspace_id
            JOIN course c ON c.id=i.course_id AND c.workspace_id=p.workspace_id AND c.status IN ('published', 'archived')
            JOIN enrollment u ON u.course_id=i.course_id AND u.workspace_id=p.workspace_id
            JOIN workspace w ON w.id=p.workspace_id
            WHERE p.status='published' AND (w.owner_id=u.user_id OR EXISTS (
                SELECT 1 FROM workspace_membership m WHERE m.workspace_id=w.id
                AND m.user_id=u.user_id AND m.status='active'))
            GROUP BY p.id, u.user_id
            SQL);
        // Assignments may predate an enrollment when a prerequisite is still closed.
        $this->addSql(<<<'SQL'
            INSERT INTO learning_path_enrollment
                (workspace_id, path_id, user_id, version_number, title, description, ordered, started_at)
            SELECT p.workspace_id, p.id, n.user_id, p.revision, p.title, p.description, p.ordered, MIN(n.created_at)
            FROM learning_path p
            JOIN workspace w ON w.id=p.workspace_id
            JOIN assignment a ON a.workspace_id=p.workspace_id AND a.path_id=p.id
            JOIN assignment_notice n ON n.workspace_id=p.workspace_id AND n.assignment_id=a.id
            LEFT JOIN learning_path_enrollment e ON e.path_id=p.id AND e.user_id=n.user_id
            WHERE p.status='published' AND e.path_id IS NULL AND (w.owner_id=n.user_id OR EXISTS (
                SELECT 1 FROM workspace_membership m WHERE m.workspace_id=w.id
                AND m.user_id=n.user_id AND m.status='active'))
            GROUP BY p.id, n.user_id
            SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO learning_path_enrollment_item
                (workspace_id, path_id, user_id, course_id, position, title, subtitle, course_version, course_minor,
                 duration_ms, lesson_ids, done, completed_at)
            SELECT e.workspace_id, e.path_id, e.user_id, c.id, i.position, c.title, c.subtitle, c.current_version, c.current_minor,
                   SUM(COALESCE(f.duration_ms, 0) + COALESCE(m.duration_ms, 0)),
                   IF(COUNT(l.id)=0, JSON_ARRAY(), JSON_ARRAYAGG(BIN_TO_UUID(l.id))),
                   COUNT(lp.completed_at), IF(COUNT(l.id)>0 AND COUNT(l.id)=COUNT(lp.completed_at), MAX(lp.completed_at), NULL)
            FROM learning_path_enrollment e
            JOIN learning_path_item i ON i.path_id=e.path_id AND i.workspace_id=e.workspace_id
            JOIN course c ON c.id=i.course_id AND c.workspace_id=e.workspace_id
                AND (c.status='published' OR (c.status='archived' AND EXISTS (
                    SELECT 1 FROM enrollment own WHERE own.course_id=c.id AND own.user_id=e.user_id AND own.workspace_id=e.workspace_id)))
            LEFT JOIN (course_section s INNER JOIN lesson l ON l.course_section_id=s.id AND l.workspace_id=s.workspace_id)
                ON s.course_id=c.id AND s.workspace_id=e.workspace_id
            LEFT JOIN course_file f ON f.id=l.course_file_id AND f.workspace_id=e.workspace_id
            LEFT JOIN media_asset m ON m.id=l.media_asset_id AND m.workspace_id=e.workspace_id
            LEFT JOIN lesson_progress lp ON lp.lesson_id=l.id AND lp.user_id=e.user_id AND lp.workspace_id=e.workspace_id
            GROUP BY e.workspace_id, e.path_id, e.user_id, c.id, i.position
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE learning_path_enrollment_item');
        $this->addSql('DROP TABLE learning_path_enrollment');
        $this->addSql('ALTER TABLE learning_path DROP revision');
    }
}
