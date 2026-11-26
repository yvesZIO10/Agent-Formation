<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 10, PR 1 : socle Webinaire Live, tunnel d'inscription, connexions MCP Composio
 * et sélecteur des 3 modes de création (Tuto logiciel / Capsule vidéo / Webinaire live) sur `conversation`.
 */
final class Version20261126400000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Crée les tables webinar*, composio* et ajoute creation_mode sur conversation (Lot 10).';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation ADD creation_mode VARCHAR(16) DEFAULT NULL');

        $this->addSql(<<<'SQL'
CREATE TABLE webinar (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    created_by BINARY(16) DEFAULT NULL,
    slug VARCHAR(120) NOT NULL,
    title VARCHAR(160) NOT NULL,
    subtitle VARCHAR(260) DEFAULT NULL,
    description TEXT DEFAULT NULL,
    status VARCHAR(20) DEFAULT 'draft' NOT NULL,
    schedule_mode VARCHAR(20) DEFAULT 'fixed' NOT NULL,
    starts_at DATETIME DEFAULT NULL,
    duration_min SMALLINT DEFAULT 30 NOT NULL,
    timezone VARCHAR(64) DEFAULT 'Europe/Paris' NOT NULL,
    max_seats INT DEFAULT NULL,
    voice VARCHAR(32) DEFAULT 'brise' NOT NULL,
    presenter_instructions TEXT DEFAULT NULL,
    cta_json JSON DEFAULT NULL,
    mcp_policy_json JSON DEFAULT NULL,
    replay_json JSON DEFAULT NULL,
    course_id BINARY(16) DEFAULT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY(id),
    UNIQUE INDEX UNIQ_WEBINAR_SLUG (slug),
    INDEX IDX_WEBINAR_WORKSPACE_STATUS (workspace_id, status, updated_at),
    CONSTRAINT FK_WEBINAR_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT FK_WEBINAR_CREATOR FOREIGN KEY (created_by) REFERENCES user (id) ON DELETE SET NULL,
    CONSTRAINT FK_WEBINAR_COURSE FOREIGN KEY (course_id) REFERENCES course (id) ON DELETE SET NULL
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);

        $this->addSql(<<<'SQL'
CREATE TABLE webinar_slide (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    webinar_id BINARY(16) NOT NULL,
    position SMALLINT DEFAULT 0 NOT NULL,
    kind VARCHAR(24) DEFAULT 'slide' NOT NULL,
    title VARCHAR(160) NOT NULL,
    content_json JSON NOT NULL,
    speaker_notes TEXT DEFAULT NULL,
    media_asset_id BINARY(16) DEFAULT NULL,
    duration_sec SMALLINT DEFAULT 120 NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY(id),
    INDEX IDX_WEBINAR_SLIDE_ORDER (webinar_id, position),
    CONSTRAINT FK_WEBINAR_SLIDE_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT FK_WEBINAR_SLIDE_WEBINAR FOREIGN KEY (webinar_id) REFERENCES webinar (id) ON DELETE CASCADE,
    CONSTRAINT FK_WEBINAR_SLIDE_MEDIA FOREIGN KEY (media_asset_id) REFERENCES media_asset (id) ON DELETE SET NULL
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);

        $this->addSql(<<<'SQL'
CREATE TABLE webinar_registration (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    webinar_id BINARY(16) NOT NULL,
    user_id BINARY(16) DEFAULT NULL,
    email VARCHAR(255) NOT NULL,
    first_name VARCHAR(120) DEFAULT '' NOT NULL,
    last_name VARCHAR(120) DEFAULT '' NOT NULL,
    company_name VARCHAR(160) DEFAULT NULL,
    access_token_hash CHAR(64) NOT NULL,
    source VARCHAR(32) DEFAULT 'public' NOT NULL,
    reminder_mask TINYINT UNSIGNED DEFAULT 0 NOT NULL,
    registered_at DATETIME NOT NULL,
    attended_at DATETIME DEFAULT NULL,
    left_at DATETIME DEFAULT NULL,
    cta_clicked_at DATETIME DEFAULT NULL,
    PRIMARY KEY(id),
    UNIQUE INDEX UNIQ_WEBINAR_REG_EMAIL (webinar_id, email),
    INDEX IDX_WEBINAR_REG_DATE (webinar_id, registered_at),
    INDEX IDX_WEBINAR_REG_TOKEN (access_token_hash),
    CONSTRAINT FK_WEBINAR_REG_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT FK_WEBINAR_REG_WEBINAR FOREIGN KEY (webinar_id) REFERENCES webinar (id) ON DELETE CASCADE,
    CONSTRAINT FK_WEBINAR_REG_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);

        $this->addSql(<<<'SQL'
CREATE TABLE webinar_live_turn (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    webinar_id BINARY(16) NOT NULL,
    registration_id BINARY(16) DEFAULT NULL,
    kind VARCHAR(24) NOT NULL,
    slide_position SMALLINT DEFAULT NULL,
    author_name VARCHAR(160) DEFAULT NULL,
    content TEXT NOT NULL,
    meta_json JSON DEFAULT NULL,
    is_dry_run TINYINT(1) DEFAULT 0 NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY(id),
    INDEX IDX_WEBINAR_TURN_TIMELINE (webinar_id, created_at),
    CONSTRAINT FK_WEBINAR_TURN_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT FK_WEBINAR_TURN_WEBINAR FOREIGN KEY (webinar_id) REFERENCES webinar (id) ON DELETE CASCADE,
    CONSTRAINT FK_WEBINAR_TURN_REG FOREIGN KEY (registration_id) REFERENCES webinar_registration (id) ON DELETE SET NULL
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);

        $this->addSql(<<<'SQL'
CREATE TABLE webinar_poll_vote (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    webinar_id BINARY(16) NOT NULL,
    slide_id BINARY(16) NOT NULL,
    registration_id BINARY(16) NOT NULL,
    option_index TINYINT UNSIGNED NOT NULL,
    voted_at DATETIME NOT NULL,
    PRIMARY KEY(id),
    UNIQUE INDEX UNIQ_WEBINAR_POLL_VOTE (slide_id, registration_id),
    CONSTRAINT FK_WEBINAR_VOTE_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT FK_WEBINAR_VOTE_WEBINAR FOREIGN KEY (webinar_id) REFERENCES webinar (id) ON DELETE CASCADE,
    CONSTRAINT FK_WEBINAR_VOTE_SLIDE FOREIGN KEY (slide_id) REFERENCES webinar_slide (id) ON DELETE CASCADE,
    CONSTRAINT FK_WEBINAR_VOTE_REG FOREIGN KEY (registration_id) REFERENCES webinar_registration (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);

        $this->addSql(<<<'SQL'
CREATE TABLE composio_connection (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    toolkit VARCHAR(64) NOT NULL,
    connected_account_id VARCHAR(128) DEFAULT NULL,
    status VARCHAR(24) DEFAULT 'pending' NOT NULL,
    account_label VARCHAR(160) DEFAULT NULL,
    meta_json JSON DEFAULT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY(id),
    UNIQUE INDEX UNIQ_COMPOSIO_WS_TOOLKIT (workspace_id, toolkit),
    CONSTRAINT FK_COMPOSIO_CONN_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);

        $this->addSql(<<<'SQL'
CREATE TABLE composio_action_log (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    webinar_id BINARY(16) DEFAULT NULL,
    trigger_kind VARCHAR(24) NOT NULL,
    toolkit VARCHAR(64) NOT NULL,
    tool_name VARCHAR(128) NOT NULL,
    status VARCHAR(16) NOT NULL,
    duration_ms INT DEFAULT NULL,
    error_message VARCHAR(500) DEFAULT NULL,
    payload_summary JSON DEFAULT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY(id),
    INDEX IDX_COMPOSIO_LOG_WS (workspace_id, created_at),
    INDEX IDX_COMPOSIO_LOG_WEBINAR (webinar_id, created_at),
    CONSTRAINT FK_COMPOSIO_LOG_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT FK_COMPOSIO_LOG_WEBINAR FOREIGN KEY (webinar_id) REFERENCES webinar (id) ON DELETE SET NULL
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE composio_action_log');
        $this->addSql('DROP TABLE composio_connection');
        $this->addSql('DROP TABLE webinar_poll_vote');
        $this->addSql('DROP TABLE webinar_live_turn');
        $this->addSql('DROP TABLE webinar_registration');
        $this->addSql('DROP TABLE webinar_slide');
        $this->addSql('DROP TABLE webinar');
        $this->addSql('ALTER TABLE conversation DROP creation_mode');
    }
}
