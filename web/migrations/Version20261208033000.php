<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 14, PR 14.2: Course review schedules (`review_due_at`, `review_interval_days`)
 * and immutable formal approval workflow (`course_approval`, `course.approval_status`).
 */
final class Version20261208033000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add course review schedule & approval status columns and immutable course_approval table (Lot 14 PR 14.2).';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('course')) {
            $course = $schema->getTable('course');
            if (!$course->hasColumn('review_due_at')) {
                $this->addSql('ALTER TABLE course ADD COLUMN review_due_at DATETIME DEFAULT NULL');
            }
            if (!$course->hasColumn('review_interval_days')) {
                $this->addSql('ALTER TABLE course ADD COLUMN review_interval_days INT DEFAULT NULL');
            }
            if (!$course->hasColumn('approval_status')) {
                $this->addSql("ALTER TABLE course ADD COLUMN approval_status VARCHAR(24) NOT NULL DEFAULT 'none'");
            }
            if (!$course->hasColumn('approved_at')) {
                $this->addSql('ALTER TABLE course ADD COLUMN approved_at DATETIME DEFAULT NULL');
            }
            if (!$course->hasColumn('approved_by_id')) {
                $this->addSql('ALTER TABLE course ADD COLUMN approved_by_id BINARY(16) DEFAULT NULL');
                $this->addSql(
                    'ALTER TABLE course ADD CONSTRAINT FK_COURSE_APPROVED_BY '
                    . 'FOREIGN KEY (approved_by_id) REFERENCES `user` (id) ON DELETE SET NULL'
                );
            }
        }

        if (!$schema->hasTable('course_approval')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE course_approval (
                    id BINARY(16) NOT NULL,
                    workspace_id BINARY(16) NOT NULL,
                    course_id BINARY(16) NOT NULL,
                    version_number INT NOT NULL DEFAULT 1,
                    status VARCHAR(24) NOT NULL DEFAULT 'pending',
                    requested_by_id BINARY(16) DEFAULT NULL,
                    requested_at DATETIME NOT NULL,
                    request_note TEXT DEFAULT NULL,
                    decided_by_id BINARY(16) DEFAULT NULL,
                    decided_at DATETIME DEFAULT NULL,
                    decision_note TEXT DEFAULT NULL,
                    PRIMARY KEY (id),
                    INDEX IDX_COURSE_APPROVAL_COURSE (workspace_id, course_id, requested_at),
                    INDEX IDX_COURSE_APPROVAL_STATUS (workspace_id, status),
                    CONSTRAINT FK_COURSE_APPROVAL_WS FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    CONSTRAINT FK_COURSE_APPROVAL_COURSE FOREIGN KEY (course_id) REFERENCES course (id) ON DELETE CASCADE,
                    CONSTRAINT FK_COURSE_APPROVAL_REQ_BY FOREIGN KEY (requested_by_id) REFERENCES `user` (id) ON DELETE SET NULL,
                    CONSTRAINT FK_COURSE_APPROVAL_DEC_BY FOREIGN KEY (decided_by_id) REFERENCES `user` (id) ON DELETE SET NULL
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('course_approval')) {
            $this->addSql('DROP TABLE course_approval');
        }
        if ($schema->hasTable('course')) {
            $course = $schema->getTable('course');
            if ($course->hasForeignKey('FK_COURSE_APPROVED_BY')) {
                $this->addSql('ALTER TABLE course DROP FOREIGN KEY FK_COURSE_APPROVED_BY');
            }
            foreach (['approved_by_id', 'approved_at', 'approval_status', 'review_interval_days', 'review_due_at'] as $col) {
                if ($course->hasColumn($col)) {
                    $this->addSql("ALTER TABLE course DROP COLUMN {$col}");
                }
            }
        }
    }
}
