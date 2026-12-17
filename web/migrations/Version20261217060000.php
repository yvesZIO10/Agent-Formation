<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Adds Chrome Agent grouped-tab pilotage tables (`chrome_agent_session` and `chrome_agent_command`)
 * allowing creators to let the DemoBox agent pilot their own Chrome browser inside a dedicated
 * orange "DemoBox" tab group (zero Cloudflare/SSO friction, strict per-user & workspace isolation).
 */
final class Version20261217060000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create chrome_agent_session and chrome_agent_command tables for local Chrome grouped-tab agent bridge';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'CREATE TABLE chrome_agent_session ('
            . ' id BINARY(16) NOT NULL,'
            . ' workspace_id BINARY(16) NOT NULL,'
            . ' user_id BINARY(16) NOT NULL,'
            . ' label VARCHAR(120) DEFAULT NULL,'
            . ' status VARCHAR(24) NOT NULL DEFAULT \'online\','
            . ' tab_group_title VARCHAR(64) NOT NULL DEFAULT \'DemoBox\','
            . ' active_tabs_json JSON DEFAULT NULL,'
            . ' extension_version VARCHAR(32) DEFAULT NULL,'
            . ' last_seen_at DATETIME NOT NULL,'
            . ' created_at DATETIME NOT NULL,'
            . ' updated_at DATETIME DEFAULT NULL,'
            . ' PRIMARY KEY(id),'
            . ' UNIQUE INDEX UNIQ_CAS_WORKSPACE_USER (workspace_id, user_id),'
            . ' INDEX IDX_CAS_LAST_SEEN (last_seen_at),'
            . ' INDEX IDX_A9C080D2A76ED395 (user_id),'
            . ' CONSTRAINT FK_CAS_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,'
            . ' CONSTRAINT FK_CAS_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE'
            . ') DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB'
        );

        $this->addSql(
            'CREATE TABLE chrome_agent_command ('
            . ' id BINARY(16) NOT NULL,'
            . ' workspace_id BINARY(16) NOT NULL,'
            . ' session_id BINARY(16) NOT NULL,'
            . ' user_id BINARY(16) NOT NULL,'
            . ' action VARCHAR(40) NOT NULL,'
            . ' payload_json JSON DEFAULT NULL,'
            . ' status VARCHAR(24) NOT NULL DEFAULT \'pending\','
            . ' result_json JSON DEFAULT NULL,'
            . ' error VARCHAR(512) DEFAULT NULL,'
            . ' created_at DATETIME NOT NULL,'
            . ' started_at DATETIME DEFAULT NULL,'
            . ' completed_at DATETIME DEFAULT NULL,'
            . ' PRIMARY KEY(id),'
            . ' INDEX IDX_CAC_SESSION_STATUS_CREATED (session_id, status, created_at),'
            . ' INDEX IDX_CAC_WORKSPACE_USER_CREATED (workspace_id, user_id, created_at),'
            . ' INDEX IDX_F74EBFD2A76ED395 (user_id),'
            . ' CONSTRAINT FK_CAC_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,'
            . ' CONSTRAINT FK_CAC_SESSION FOREIGN KEY (session_id) REFERENCES chrome_agent_session (id) ON DELETE CASCADE,'
            . ' CONSTRAINT FK_CAC_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE'
            . ') DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB'
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE chrome_agent_command');
        $this->addSql('DROP TABLE chrome_agent_session');
    }
}
