<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Custom team SOP templates (`kb_sop_template`) so creators can publish reusable
 * process templates available directly from the blank SOP Studio canvas.
 */
final class Version20261201100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create kb_sop_template table for custom workspace SOP templates';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS kb_sop_template (
                id BINARY(16) NOT NULL,
                workspace_id BINARY(16) NOT NULL,
                name VARCHAR(120) NOT NULL,
                subtitle VARCHAR(255) DEFAULT NULL,
                default_tags JSON DEFAULT NULL,
                markdown MEDIUMTEXT NOT NULL,
                created_by BINARY(16) DEFAULT NULL,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                INDEX idx_kb_sop_template_ws (workspace_id, created_at)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS kb_sop_template');
    }
}
