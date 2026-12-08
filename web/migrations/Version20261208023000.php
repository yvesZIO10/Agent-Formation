<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 14, PR 14.1: Course versioning (`course_version`, Minor/Major), automatic
 * Delta Recertification (`delta_assignment` with DB-level idempotency), C16 freshness
 * fields on `course`, and immutable versioned proofs (`v1` + `v2`) on `certificate`.
 */
final class Version20261208023000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add course_version, delta_assignment, course version/freshness fields and versioned certificates (Lot 14, PR 14.1).';
    }

    public function up(Schema $schema): void
    {
        $course = $schema->getTable('course');
        if (!$course->hasColumn('current_version')) {
            $this->addSql('ALTER TABLE course ADD COLUMN current_version INT NOT NULL DEFAULT 1, ADD COLUMN current_minor INT NOT NULL DEFAULT 0, ADD COLUMN last_versioned_at DATETIME DEFAULT NULL');
        }

        if (!$schema->hasTable('course_version')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE course_version (
                    id BINARY(16) NOT NULL,
                    workspace_id BINARY(16) NOT NULL,
                    course_id BINARY(16) NOT NULL,
                    version_number INT NOT NULL,
                    minor_number INT NOT NULL DEFAULT 0,
                    kind VARCHAR(12) NOT NULL DEFAULT 'initial',
                    changelog TEXT DEFAULT NULL,
                    changed_lesson_ids JSON NOT NULL,
                    published_by_id BINARY(16) DEFAULT NULL,
                    published_at DATETIME NOT NULL,
                    created_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    UNIQUE INDEX UNIQ_COURSE_VERSION_NUM (course_id, version_number, minor_number),
                    INDEX IDX_COURSE_VERSION_WS_COURSE (workspace_id, course_id, published_at),
                    CONSTRAINT FK_COURSE_VERSION_WS FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    CONSTRAINT FK_COURSE_VERSION_COURSE FOREIGN KEY (course_id) REFERENCES course (id) ON DELETE CASCADE,
                    CONSTRAINT FK_COURSE_VERSION_USER FOREIGN KEY (published_by_id) REFERENCES user (id) ON DELETE SET NULL
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
            SQL);
        }

        if (!$schema->hasTable('delta_assignment')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE delta_assignment (
                    id BINARY(16) NOT NULL,
                    workspace_id BINARY(16) NOT NULL,
                    course_id BINARY(16) NOT NULL,
                    course_version_id BINARY(16) NOT NULL,
                    user_id BINARY(16) NOT NULL,
                    from_version INT NOT NULL DEFAULT 1,
                    to_version INT NOT NULL DEFAULT 2,
                    lesson_ids JSON NOT NULL,
                    status VARCHAR(16) NOT NULL DEFAULT 'pending',
                    due_at DATETIME DEFAULT NULL,
                    assigned_at DATETIME NOT NULL,
                    completed_at DATETIME DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    UNIQUE INDEX UNIQ_DELTA_IDEMPOTENT (course_version_id, user_id),
                    INDEX IDX_DELTA_WS_USER_STATUS (workspace_id, user_id, status),
                    INDEX IDX_DELTA_COURSE_USER (course_id, user_id, status),
                    CONSTRAINT FK_DELTA_WS FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                    CONSTRAINT FK_DELTA_COURSE FOREIGN KEY (course_id) REFERENCES course (id) ON DELETE CASCADE,
                    CONSTRAINT FK_DELTA_VERSION FOREIGN KEY (course_version_id) REFERENCES course_version (id) ON DELETE CASCADE,
                    CONSTRAINT FK_DELTA_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
            SQL);
        }

        // Allow immutable versioned certificates (v1 stays valid forever when v2 is earned).
        $cert = $schema->getTable('certificate');
        if (!$cert->hasColumn('version_number')) {
            $this->addSql('ALTER TABLE certificate ADD COLUMN version_number INT NOT NULL DEFAULT 1, ADD COLUMN course_version_id BINARY(16) DEFAULT NULL');
        }
        if ($cert->hasIndex('uniq_certificate_once')) {
            $this->addSql('ALTER TABLE certificate DROP INDEX uniq_certificate_once, ADD UNIQUE INDEX uniq_certificate_once_version (user_id, item_kind, item_id, version_number)');
        } elseif (!$cert->hasIndex('uniq_certificate_once_version')) {
            $this->addSql('ALTER TABLE certificate ADD UNIQUE INDEX uniq_certificate_once_version (user_id, item_kind, item_id, version_number)');
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE certificate DROP INDEX uniq_certificate_once_version, ADD UNIQUE INDEX uniq_certificate_once (user_id, item_kind, item_id)');
        $this->addSql('ALTER TABLE certificate DROP COLUMN course_version_id, DROP COLUMN version_number');
        $this->addSql('DROP TABLE delta_assignment');
        $this->addSql('DROP TABLE course_version');
        $this->addSql('ALTER TABLE course DROP COLUMN last_versioned_at, DROP COLUMN current_minor, DROP COLUMN current_version');
    }
}
