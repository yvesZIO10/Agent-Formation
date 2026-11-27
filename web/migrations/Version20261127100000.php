<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Enterprise Knowledge Base & Company Assets:
 * - kb_folder: hierarchical workspace folders (brand kit, procedures, product docs, visuals)
 * - kb_item: documents (PDF, DOCX, TXT, MD, CSV, JSON), crawled URLs, authored notes, and media/visual assets
 * - kb_chunk: extracted RAG passages + cached embeddings synced to Qdrant (`workspace_knowledge`)
 */
final class Version20261127100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create Enterprise Knowledge Base tables (kb_folder, kb_item, kb_chunk)';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
CREATE TABLE kb_folder (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    parent_id BINARY(16) DEFAULT NULL,
    created_by BINARY(16) DEFAULT NULL,
    name VARCHAR(120) NOT NULL,
    description VARCHAR(500) DEFAULT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    INDEX idx_kb_folder_workspace (workspace_id, parent_id, name),
    PRIMARY KEY (id),
    CONSTRAINT fk_kb_folder_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT fk_kb_folder_parent FOREIGN KEY (parent_id) REFERENCES kb_folder (id) ON DELETE CASCADE,
    CONSTRAINT fk_kb_folder_creator FOREIGN KEY (created_by) REFERENCES user (id) ON DELETE SET NULL
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);

        $this->addSql(<<<'SQL'
CREATE TABLE kb_item (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    folder_id BINARY(16) DEFAULT NULL,
    created_by BINARY(16) DEFAULT NULL,
    kind VARCHAR(24) NOT NULL,
    title VARCHAR(255) NOT NULL,
    description TEXT DEFAULT NULL,
    source_url VARCHAR(2048) DEFAULT NULL,
    storage_key VARCHAR(512) DEFAULT NULL,
    original_name VARCHAR(255) DEFAULT NULL,
    mime_type VARCHAR(128) DEFAULT NULL,
    size_bytes BIGINT UNSIGNED DEFAULT 0 NOT NULL,
    width INT DEFAULT NULL,
    height INT DEFAULT NULL,
    extracted_text MEDIUMTEXT DEFAULT NULL,
    tags JSON DEFAULT NULL,
    rag_status VARCHAR(24) DEFAULT 'ready' NOT NULL,
    rag_error VARCHAR(500) DEFAULT NULL,
    chunk_count INT UNSIGNED DEFAULT 0 NOT NULL,
    active TINYINT(1) DEFAULT 1 NOT NULL,
    pinned TINYINT(1) DEFAULT 0 NOT NULL,
    content_hash CHAR(64) DEFAULT NULL,
    synced_at DATETIME DEFAULT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    INDEX idx_kb_item_workspace (workspace_id, folder_id, updated_at),
    INDEX idx_kb_item_kind (workspace_id, kind),
    INDEX idx_kb_item_active (workspace_id, active, pinned),
    PRIMARY KEY (id),
    CONSTRAINT fk_kb_item_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT fk_kb_item_folder FOREIGN KEY (folder_id) REFERENCES kb_folder (id) ON DELETE SET NULL,
    CONSTRAINT fk_kb_item_creator FOREIGN KEY (created_by) REFERENCES user (id) ON DELETE SET NULL
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);

        $this->addSql(<<<'SQL'
CREATE TABLE kb_chunk (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    item_id BINARY(16) NOT NULL,
    position INT NOT NULL,
    label VARCHAR(512) NOT NULL,
    body TEXT NOT NULL,
    page INT DEFAULT NULL,
    hash CHAR(64) NOT NULL,
    embedding MEDIUMBLOB DEFAULT NULL,
    indexed TINYINT(1) DEFAULT 0 NOT NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_kb_chunk_workspace (workspace_id),
    INDEX idx_kb_chunk_item (item_id, position),
    INDEX idx_kb_chunk_pending (workspace_id, indexed),
    PRIMARY KEY (id),
    CONSTRAINT fk_kb_chunk_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT fk_kb_chunk_item FOREIGN KEY (item_id) REFERENCES kb_item (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE kb_chunk');
        $this->addSql('DROP TABLE kb_item');
        $this->addSql('DROP TABLE kb_folder');
    }
}
