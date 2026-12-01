<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * SOP Process Studio inside the Enterprise Knowledge Base:
 * - Extends `kb_item` with structured SOP metadata, working draft buffer, active published version, and learner visibility toggle
 * - Adds `kb_item_version` for immutable SOP version history (v1, v2, v3...) with changelog & restore support
 * - Adds `kb_sop_message` to persist the hybrid Live Voice + Chat interview thread per SOP
 */
final class Version20261130100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add SOP Process Studio columns on kb_item plus kb_item_version and kb_sop_message tables';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
ALTER TABLE kb_item
    ADD COLUMN sop_meta JSON DEFAULT NULL AFTER tags,
    ADD COLUMN draft_text MEDIUMTEXT DEFAULT NULL AFTER extracted_text,
    ADD COLUMN published_version INT UNSIGNED DEFAULT 0 NOT NULL AFTER chunk_count,
    ADD COLUMN learner_visible TINYINT(1) DEFAULT 0 NOT NULL AFTER pinned,
    ADD INDEX idx_kb_item_learner (workspace_id, kind, learner_visible, published_version)
SQL);

        $this->addSql(<<<'SQL'
CREATE TABLE kb_item_version (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    item_id BINARY(16) NOT NULL,
    version_number INT UNSIGNED NOT NULL,
    status VARCHAR(24) DEFAULT 'published' NOT NULL,
    title VARCHAR(255) NOT NULL,
    content_markdown MEDIUMTEXT NOT NULL,
    sop_meta JSON DEFAULT NULL,
    changelog VARCHAR(500) DEFAULT NULL,
    source VARCHAR(32) DEFAULT 'manual' NOT NULL,
    created_by BINARY(16) DEFAULT NULL,
    created_at DATETIME NOT NULL,
    UNIQUE INDEX uniq_kb_item_version (item_id, version_number),
    INDEX idx_kb_item_version_ws (workspace_id, item_id, version_number),
    PRIMARY KEY (id),
    CONSTRAINT fk_kb_ver_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT fk_kb_ver_item FOREIGN KEY (item_id) REFERENCES kb_item (id) ON DELETE CASCADE,
    CONSTRAINT fk_kb_ver_creator FOREIGN KEY (created_by) REFERENCES user (id) ON DELETE SET NULL
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);

        $this->addSql(<<<'SQL'
CREATE TABLE kb_sop_message (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    item_id BINARY(16) NOT NULL,
    role VARCHAR(16) NOT NULL,
    content MEDIUMTEXT NOT NULL,
    ops_json JSON DEFAULT NULL,
    created_by BINARY(16) DEFAULT NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_kb_sop_msg_item (item_id, created_at),
    PRIMARY KEY (id),
    CONSTRAINT fk_kb_sop_msg_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT fk_kb_sop_msg_item FOREIGN KEY (item_id) REFERENCES kb_item (id) ON DELETE CASCADE,
    CONSTRAINT fk_kb_sop_msg_creator FOREIGN KEY (created_by) REFERENCES user (id) ON DELETE SET NULL
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE kb_sop_message');
        $this->addSql('DROP TABLE kb_item_version');
        $this->addSql(<<<'SQL'
ALTER TABLE kb_item
    DROP INDEX idx_kb_item_learner,
    DROP COLUMN learner_visible,
    DROP COLUMN published_version,
    DROP COLUMN draft_text,
    DROP COLUMN sop_meta
SQL);
    }
}
