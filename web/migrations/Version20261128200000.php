<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Agents de démo IA (Palier 2 — Architecture dual-mode + hybride) :
 * - Mode explicite (`live_demo`, `slides`, `hybrid`) sur `webinar`
 * - Configuration du pilotage logiciel en direct (`live_demo_config_json`) et sondages rapides live (`live_polls_json`)
 * - Sessions navigateur cloud tracées et isolées (`webinar_browser_session`)
 * - Votes sur les composants sondages embarqués dans les slides riches ou déclenchés en démo live (`webinar_component_poll_vote`)
 */
final class Version20261128200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute demo_mode, live_demo_config_json, live_polls_json et les tables webinar_browser_session / webinar_component_poll_vote.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
ALTER TABLE webinar
    ADD demo_mode VARCHAR(16) DEFAULT 'live_demo' NOT NULL,
    ADD live_demo_config_json JSON DEFAULT NULL,
    ADD live_polls_json JSON DEFAULT NULL
SQL);

        // Preserve existing slide-based webinars cleanly as `slides` or `hybrid` if they already have slides.
        $this->addSql(<<<'SQL'
UPDATE webinar w
SET w.demo_mode = CASE
    WHEN w.product_url IS NOT NULL AND w.product_url <> '' THEN 'hybrid'
    ELSE 'slides'
END
WHERE EXISTS (SELECT 1 FROM webinar_slide s WHERE s.webinar_id = w.id)
SQL);

        $this->addSql(<<<'SQL'
CREATE TABLE webinar_browser_session (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    webinar_id BINARY(16) NOT NULL,
    registration_id BINARY(16) DEFAULT NULL,
    actor_user_id BINARY(16) DEFAULT NULL,
    browser_session_id VARCHAR(64) NOT NULL,
    stream_token VARCHAR(96) NOT NULL,
    target_url VARCHAR(500) NOT NULL,
    current_url VARCHAR(500) DEFAULT NULL,
    status VARCHAR(24) DEFAULT 'active' NOT NULL,
    is_dry_run TINYINT(1) DEFAULT 0 NOT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY(id),
    UNIQUE INDEX UNIQ_WEBINAR_BROWSER_SID (browser_session_id),
    INDEX IDX_WEBINAR_BROWSER_OWNER (webinar_id, registration_id, actor_user_id, status),
    CONSTRAINT FK_WEBINAR_BROWSER_WS FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT FK_WEBINAR_BROWSER_WEBINAR FOREIGN KEY (webinar_id) REFERENCES webinar (id) ON DELETE CASCADE,
    CONSTRAINT FK_WEBINAR_BROWSER_REG FOREIGN KEY (registration_id) REFERENCES webinar_registration (id) ON DELETE SET NULL
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);

        $this->addSql(<<<'SQL'
CREATE TABLE webinar_component_poll_vote (
    id BINARY(16) NOT NULL,
    workspace_id BINARY(16) NOT NULL,
    webinar_id BINARY(16) NOT NULL,
    poll_key VARCHAR(96) NOT NULL,
    registration_id BINARY(16) NOT NULL,
    option_index TINYINT UNSIGNED NOT NULL,
    voted_at DATETIME NOT NULL,
    PRIMARY KEY(id),
    UNIQUE INDEX UNIQ_WEBINAR_COMP_POLL_VOTE (webinar_id, poll_key, registration_id),
    INDEX IDX_WEBINAR_COMP_POLL_LOOKUP (webinar_id, poll_key),
    CONSTRAINT FK_WEBINAR_COMP_VOTE_WS FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
    CONSTRAINT FK_WEBINAR_COMP_VOTE_WEBINAR FOREIGN KEY (webinar_id) REFERENCES webinar (id) ON DELETE CASCADE,
    CONSTRAINT FK_WEBINAR_COMP_VOTE_REG FOREIGN KEY (registration_id) REFERENCES webinar_registration (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE webinar_component_poll_vote');
        $this->addSql('DROP TABLE webinar_browser_session');
        $this->addSql(<<<'SQL'
ALTER TABLE webinar
    DROP live_polls_json,
    DROP live_demo_config_json,
    DROP demo_mode
SQL);
    }
}
