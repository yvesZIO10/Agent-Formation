<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Adds organization business roles (org_role, org_role_member),
 * granular SOP access control (kb_sop_access), and live collaborative
 * editing presence & revision tracking (kb_sop_presence, kb_item.draft_rev).
 */
final class Version20261130120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Organization business roles (@mentions), granular SOP access rules, and collaborative editing sync/presence';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS org_role (
            id BINARY(16) NOT NULL,
            workspace_id BINARY(16) NOT NULL,
            name VARCHAR(80) NOT NULL,
            slug VARCHAR(80) NOT NULL,
            color VARCHAR(24) NOT NULL DEFAULT \'orange\',
            description VARCHAR(255) DEFAULT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_org_role_ws_slug (workspace_id, slug),
            KEY idx_org_role_ws (workspace_id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');

        $this->addSql('CREATE TABLE IF NOT EXISTS org_role_member (
            role_id BINARY(16) NOT NULL,
            user_id BINARY(16) NOT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (role_id, user_id),
            KEY idx_org_role_member_user (user_id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');

        $this->addSql('CREATE TABLE IF NOT EXISTS kb_sop_access (
            id BINARY(16) NOT NULL,
            kb_item_id BINARY(16) NOT NULL,
            workspace_id BINARY(16) NOT NULL,
            grantee_type VARCHAR(16) NOT NULL,
            grantee_id BINARY(16) DEFAULT NULL,
            level VARCHAR(16) NOT NULL DEFAULT \'read\',
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY idx_kb_sop_access_item (kb_item_id),
            KEY idx_kb_sop_access_ws (workspace_id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');

        $this->addSql('CREATE TABLE IF NOT EXISTS kb_sop_presence (
            kb_item_id BINARY(16) NOT NULL,
            user_id BINARY(16) NOT NULL,
            user_name VARCHAR(120) NOT NULL,
            mode VARCHAR(16) NOT NULL DEFAULT \'read\',
            last_seen_at DATETIME NOT NULL,
            PRIMARY KEY (kb_item_id, user_id),
            KEY idx_kb_sop_presence_seen (kb_item_id, last_seen_at)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');

        $this->addSql('ALTER TABLE kb_item
            ADD COLUMN draft_rev INT NOT NULL DEFAULT 1,
            ADD COLUMN draft_updated_by VARCHAR(120) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE kb_item DROP COLUMN draft_rev, DROP COLUMN draft_updated_by');
        $this->addSql('DROP TABLE IF EXISTS kb_sop_presence');
        $this->addSql('DROP TABLE IF EXISTS kb_sop_access');
        $this->addSql('DROP TABLE IF EXISTS org_role_member');
        $this->addSql('DROP TABLE IF EXISTS org_role');
    }
}
