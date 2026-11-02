<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Version de départ, générée depuis les entités pour MySQL 8.4. Les tables de
 * limitation de débit, d'effacement RGPD et d'audit n'ont pas d'entité : elles
 * sont écrites à la main à la fin de cette version.
 */
final class Version20261101000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Schéma de départ du socle Agent-Formation.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE `option` (created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, `key` VARCHAR(255) NOT NULL, value LONGTEXT DEFAULT NULL, UNIQUE INDEX UNIQ_5A8600B04E645A7E (`key`), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE coupon (status SMALLINT NOT NULL, discount_type VARCHAR(255) NOT NULL, billing_cycle VARCHAR(255) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, starts_at DATETIME DEFAULT NULL, expires_at DATETIME DEFAULT NULL, deleted_at DATETIME DEFAULT NULL, redemption_count INT DEFAULT 0 NOT NULL, id BINARY(16) NOT NULL, title VARCHAR(255) NOT NULL, code VARCHAR(255) NOT NULL, cycle_count INT DEFAULT NULL, max_redemption_count INT DEFAULT NULL, amount INT NOT NULL, plan_id BINARY(16) DEFAULT NULL, UNIQUE INDEX UNIQ_64BF3F0277153098 (code), INDEX IDX_64BF3F02E899029B (plan_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE `order` (currency_code VARCHAR(3) NOT NULL, status VARCHAR(20) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, tax_lines JSON DEFAULT NULL, payment_authorization LONGTEXT DEFAULT NULL, payment_authorization_email VARCHAR(255) DEFAULT NULL, id BINARY(16) NOT NULL, trial_period_days INT DEFAULT NULL, payment_gateway VARCHAR(255) DEFAULT NULL, external_id VARCHAR(255) DEFAULT NULL, workspace_id BINARY(16) NOT NULL, plan_snapshot_id BINARY(16) NOT NULL, coupon_id BINARY(16) DEFAULT NULL, INDEX IDX_F52993987B00651C (status), UNIQUE INDEX UNIQ_ORDER_PAYMENT_PROOF (payment_gateway, external_id), INDEX IDX_F529939882D40A1F (workspace_id), INDEX IDX_F52993988F80E135 (plan_snapshot_id), INDEX IDX_F529939866C5951B (coupon_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE payment_webhook_event (gateway VARCHAR(32) NOT NULL, event_id VARCHAR(255) NOT NULL COLLATE `utf8mb4_bin`, received_at DATETIME NOT NULL, PRIMARY KEY (gateway, event_id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE plan (billing_cycle VARCHAR(255) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, status SMALLINT NOT NULL, id BINARY(16) NOT NULL, title VARCHAR(255) NOT NULL, description LONGTEXT DEFAULT NULL, icon LONGTEXT DEFAULT NULL, feature_list LONGTEXT DEFAULT NULL, price INT NOT NULL, member_cap INT DEFAULT NULL, storage_cap_bytes BIGINT DEFAULT NULL, video_minutes_cap INT DEFAULT NULL, superiority SMALLINT NOT NULL, is_featured TINYINT NOT NULL, snapshot_id BINARY(16) DEFAULT NULL, UNIQUE INDEX UNIQ_DD5A5B7D7B39395E (snapshot_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE plan_snapshot (billing_cycle VARCHAR(255) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, title VARCHAR(255) NOT NULL, description LONGTEXT DEFAULT NULL, icon LONGTEXT DEFAULT NULL, feature_list LONGTEXT DEFAULT NULL, price INT NOT NULL, member_cap INT DEFAULT NULL, storage_cap_bytes BIGINT DEFAULT NULL, video_minutes_cap INT DEFAULT NULL, plan_id BINARY(16) DEFAULT NULL, INDEX IDX_2228224FE899029B (plan_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE subscription (created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, canceled_at DATETIME DEFAULT NULL, cancel_at DATETIME DEFAULT NULL, ended_at DATETIME DEFAULT NULL, renew_at DATETIME DEFAULT NULL, payment_failed_at DATETIME DEFAULT NULL, paid_until DATETIME DEFAULT NULL, reminder_sent_for DATETIME DEFAULT NULL, payment_authorization LONGTEXT DEFAULT NULL, payment_authorization_email VARCHAR(255) DEFAULT NULL, renewal_reference VARCHAR(100) DEFAULT NULL, renewal_attempts INT DEFAULT 0 NOT NULL, renewal_attempted_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, trial_period_days INT DEFAULT NULL, payment_gateway VARCHAR(255) DEFAULT NULL, external_id VARCHAR(255) DEFAULT NULL, order_id BINARY(16) DEFAULT NULL, plan_id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, UNIQUE INDEX UNIQ_A3C664D38D9F6D38 (order_id), UNIQUE INDEX UNIQ_A3C664D3DB7D3959F75D7B0 (payment_gateway, external_id), UNIQUE INDEX UNIQ_SUBSCRIPTION_RENEWAL_REFERENCE (renewal_reference), INDEX IDX_A3C664D3E899029B (plan_id), INDEX IDX_A3C664D382D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE file (created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, storage VARCHAR(255) NOT NULL, object_key VARCHAR(255) NOT NULL, url LONGTEXT DEFAULT NULL, size BIGINT NOT NULL, meta JSON DEFAULT NULL, discr VARCHAR(255) NOT NULL, is_vectorized TINYINT DEFAULT NULL, width INT DEFAULT NULL, height INT DEFAULT NULL, blur_hash VARCHAR(255) DEFAULT NULL, workspace_id BINARY(16) NOT NULL, INDEX IDX_8C9F361082D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE federated_identity (provider VARCHAR(32) NOT NULL, subject VARCHAR(255) NOT NULL COLLATE `utf8mb4_bin`, email_at_link VARCHAR(320) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, user_id BINARY(16) NOT NULL, UNIQUE INDEX federated_identity_user_provider_uniq (user_id, provider), INDEX IDX_31D5D2B0A76ED395 (user_id), PRIMARY KEY (provider, subject)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE oauth_transaction (state_hash VARCHAR(64) NOT NULL, provider VARCHAR(32) NOT NULL, code_verifier VARCHAR(128) NOT NULL, nonce VARCHAR(128) DEFAULT NULL, browser_binding_hash VARCHAR(64) NOT NULL, intent VARCHAR(32) NOT NULL, created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, link_user_id BINARY(16) DEFAULT NULL, INDEX oauth_transaction_expires_idx (expires_at), INDEX IDX_2E16A97ADA088960 (link_user_id), PRIMARY KEY (state_hash)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql(<<<'SQL'
CREATE TABLE user (role SMALLINT NOT NULL, account_origin VARCHAR(255) DEFAULT 'local' NOT NULL, country_code VARCHAR(255) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, last_seen_at DATETIME DEFAULT NULL, status SMALLINT NOT NULL, recovery_token_expires_at DATETIME DEFAULT NULL, lock_version INT DEFAULT 1 NOT NULL, session_version INT DEFAULT 1 NOT NULL, erased_at DATETIME DEFAULT NULL, preferences JSON DEFAULT NULL, id BINARY(16) NOT NULL, email VARCHAR(255) DEFAULT NULL, password_hash VARCHAR(255) DEFAULT NULL, first_name VARCHAR(255) NOT NULL, last_name VARCHAR(255) NOT NULL, phone_number VARCHAR(30) DEFAULT NULL, language VARCHAR(5) NOT NULL, api_key_hash VARCHAR(255) DEFAULT NULL, api_key_mask VARCHAR(255) DEFAULT NULL, ip VARCHAR(255) DEFAULT NULL, city_name VARCHAR(255) DEFAULT NULL, recovery_token VARCHAR(255) DEFAULT NULL, is_email_verified TINYINT DEFAULT NULL, email_verification_token VARCHAR(255) DEFAULT NULL, workspace_cap INT DEFAULT NULL, current_workspace_id BINARY(16) DEFAULT NULL, UNIQUE INDEX UNIQ_8D93D649E7927C74 (email), UNIQUE INDEX UNIQ_8D93D649848473FE (api_key_hash), INDEX IDX_8D93D649A9D1C132 (first_name), INDEX IDX_8D93D649C808BA5A (last_name), INDEX IDX_8D93D6497D65B4C4 (current_workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4
SQL);
        $this->addSql(<<<'SQL'
CREATE TABLE workspace (is_trialed TINYINT DEFAULT 0 NOT NULL, is_on_free_plan TINYINT DEFAULT 0 NOT NULL, authz_version INT DEFAULT 1 NOT NULL, kind VARCHAR(16) DEFAULT 'shared' NOT NULL, kind_review_required TINYINT DEFAULT 0 NOT NULL, address JSON DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, name VARCHAR(255) NOT NULL, owner_id BINARY(16) DEFAULT NULL, subscription_id BINARY(16) DEFAULT NULL, UNIQUE INDEX UNIQ_8D9400199A1887DC (subscription_id), INDEX IDX_8D9400197E3C61F9 (owner_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4
SQL);
        $this->addSql('CREATE TABLE workspace_invitation (role VARCHAR(16) NOT NULL, token_hash VARCHAR(64) NOT NULL, expires_at DATETIME NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, email VARCHAR(255) NOT NULL, workspace_id BINARY(16) DEFAULT NULL, UNIQUE INDEX UNIQ_18AAE8ADB3BC57DA (token_hash), UNIQUE INDEX UNIQ_18AAE8ADE7927C7482D40A1F (email, workspace_id), INDEX IDX_18AAE8AD82D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE team (created_at DATETIME NOT NULL, updated_at DATETIME DEFAULT NULL, id BINARY(16) NOT NULL, name VARCHAR(255) NOT NULL, workspace_id BINARY(16) NOT NULL, UNIQUE INDEX UNIQ_TEAM_NAME (workspace_id, name), INDEX IDX_C4E0A61F82D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE team_membership (origin VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, team_id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, UNIQUE INDEX UNIQ_TEAM_MEMBERSHIP_USER (team_id, user_id), INDEX IDX_B826A040296CD8AE (team_id), INDEX IDX_B826A04082D40A1F (workspace_id), INDEX IDX_B826A040A76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE workspace_membership (role VARCHAR(16) NOT NULL, origin VARCHAR(16) NOT NULL, status VARCHAR(16) NOT NULL, authz_version INT DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, UNIQUE INDEX UNIQ_WORKSPACE_MEMBERSHIP_USER (workspace_id, user_id), INDEX IDX_6F485B8A82D40A1F (workspace_id), INDEX IDX_6F485B8AA76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE coupon ADD CONSTRAINT FK_64BF3F02E899029B FOREIGN KEY (plan_id) REFERENCES plan (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE `order` ADD CONSTRAINT FK_F529939882D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE `order` ADD CONSTRAINT FK_F52993988F80E135 FOREIGN KEY (plan_snapshot_id) REFERENCES plan_snapshot (id)');
        $this->addSql('ALTER TABLE `order` ADD CONSTRAINT FK_F529939866C5951B FOREIGN KEY (coupon_id) REFERENCES coupon (id)');
        $this->addSql('ALTER TABLE plan ADD CONSTRAINT FK_DD5A5B7D7B39395E FOREIGN KEY (snapshot_id) REFERENCES plan_snapshot (id)');
        $this->addSql('ALTER TABLE plan_snapshot ADD CONSTRAINT FK_2228224FE899029B FOREIGN KEY (plan_id) REFERENCES plan (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE subscription ADD CONSTRAINT FK_A3C664D38D9F6D38 FOREIGN KEY (order_id) REFERENCES `order` (id)');
        $this->addSql('ALTER TABLE subscription ADD CONSTRAINT FK_A3C664D3E899029B FOREIGN KEY (plan_id) REFERENCES plan_snapshot (id)');
        $this->addSql('ALTER TABLE subscription ADD CONSTRAINT FK_A3C664D382D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id)');
        $this->addSql('ALTER TABLE file ADD CONSTRAINT FK_8C9F361082D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        // Quota counters, written by conditional UPDATEs only (QuotaService). Members and bytes are stock, seconds are per window.
        $this->addSql('CREATE TABLE workspace_usage (workspace_id BINARY(16) NOT NULL, members INT DEFAULT 0 NOT NULL, storage_bytes BIGINT DEFAULT 0 NOT NULL, video_seconds BIGINT DEFAULT 0 NOT NULL, window_end DATETIME DEFAULT NULL, PRIMARY KEY (workspace_id), CONSTRAINT FK_WORKSPACE_USAGE_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE federated_identity ADD CONSTRAINT FK_31D5D2B0A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE oauth_transaction ADD CONSTRAINT FK_2E16A97ADA088960 FOREIGN KEY (link_user_id) REFERENCES user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE user ADD CONSTRAINT FK_8D93D6497D65B4C4 FOREIGN KEY (current_workspace_id) REFERENCES workspace (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE workspace ADD CONSTRAINT FK_8D9400197E3C61F9 FOREIGN KEY (owner_id) REFERENCES user (id)');
        $this->addSql('ALTER TABLE workspace ADD CONSTRAINT FK_8D9400199A1887DC FOREIGN KEY (subscription_id) REFERENCES subscription (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE team ADD CONSTRAINT FK_C4E0A61F82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE team_membership ADD CONSTRAINT FK_B826A040296CD8AE FOREIGN KEY (team_id) REFERENCES team (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE team_membership ADD CONSTRAINT FK_B826A04082D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE team_membership ADD CONSTRAINT FK_B826A040A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE workspace_invitation ADD CONSTRAINT FK_18AAE8AD82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id)');
        $this->addSql('ALTER TABLE workspace_membership ADD CONSTRAINT FK_6F485B8A82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE workspace_membership ADD CONSTRAINT FK_6F485B8AA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        $this->addSql(<<<'SQL'
CREATE TABLE security_rate_limit (
    key_hash CHAR(64) NOT NULL,
    attempts INT UNSIGNED NOT NULL,
    window_expires_at BIGINT NOT NULL,
    INDEX IDX_SECURITY_RATE_LIMIT_EXPIRY (window_expires_at),
    PRIMARY KEY (key_hash)
) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
SQL);
        $this->addSql(<<<'SQL'
CREATE TABLE privacy_erasure_request (
    id BINARY(16) NOT NULL,
    user_id BINARY(16) DEFAULT NULL,
    subject_digest VARCHAR(64) NOT NULL,
    status VARCHAR(32) NOT NULL,
    policy_version VARCHAR(64) DEFAULT NULL,
    preview JSON NOT NULL,
    counters JSON NOT NULL,
    failure_code VARCHAR(64) DEFAULT NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    completed_at DATETIME DEFAULT NULL,
    lock_version INT NOT NULL DEFAULT 1,
    UNIQUE INDEX UNIQ_PRIVACY_ERASURE_SUBJECT (subject_digest),
    INDEX IDX_PRIVACY_ERASURE_STATUS (status, updated_at),
    INDEX IDX_PRIVACY_ERASURE_USER (user_id),
    PRIMARY KEY (id)
) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
SQL);
        $this->addSql(<<<'SQL'
CREATE TABLE privacy_erasure_outbox (
    id BINARY(16) NOT NULL,
    request_id BINARY(16) NOT NULL,
    step VARCHAR(64) NOT NULL,
    sequence_no INT NOT NULL,
    status VARCHAR(24) NOT NULL,
    attempts INT NOT NULL DEFAULT 0,
    available_at DATETIME NOT NULL,
    locked_at DATETIME DEFAULT NULL,
    completed_at DATETIME DEFAULT NULL,
    error_code VARCHAR(64) DEFAULT NULL,
    UNIQUE INDEX UNIQ_PRIVACY_ERASURE_STEP (request_id, step),
    INDEX IDX_PRIVACY_ERASURE_OUTBOX (status, available_at, sequence_no),
    PRIMARY KEY (id),
    CONSTRAINT FK_PRIVACY_ERASURE_OUTBOX_REQUEST FOREIGN KEY (request_id)
        REFERENCES privacy_erasure_request (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
SQL);
        $this->addSql(<<<'SQL'
CREATE TABLE privacy_erasure_asset (
    id BINARY(16) NOT NULL,
    request_id BINARY(16) NOT NULL,
    kind VARCHAR(24) NOT NULL,
    target_id VARCHAR(36) NOT NULL,
    storage VARCHAR(255) DEFAULT NULL,
    object_key VARCHAR(255) DEFAULT NULL,
    status VARCHAR(24) NOT NULL,
    completed_at DATETIME DEFAULT NULL,
    UNIQUE INDEX UNIQ_PRIVACY_ERASURE_ASSET (request_id, kind, target_id),
    INDEX IDX_PRIVACY_ERASURE_ASSET_STATUS (request_id, kind, status),
    PRIMARY KEY (id),
    CONSTRAINT FK_PRIVACY_ERASURE_ASSET_REQUEST FOREIGN KEY (request_id)
        REFERENCES privacy_erasure_request (id) ON DELETE CASCADE
) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
SQL);
        $this->addSql(<<<'SQL'
CREATE TABLE privacy_legal_hold (
    id BINARY(16) NOT NULL,
    subject_digest VARCHAR(64) NOT NULL,
    reason_code VARCHAR(64) NOT NULL,
    policy_version VARCHAR(64) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    decided_at DATETIME NOT NULL,
    expires_at DATETIME DEFAULT NULL,
    released_at DATETIME DEFAULT NULL,
    INDEX IDX_PRIVACY_LEGAL_HOLD_SUBJECT (subject_digest, is_active),
    PRIMARY KEY (id)
) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
SQL);
        $this->addSql(<<<'SQL'
CREATE TABLE security_audit_head (
    id TINYINT UNSIGNED NOT NULL,
    last_hash CHAR(64) NOT NULL,
    updated_at VARCHAR(27) NOT NULL,
    PRIMARY KEY (id),
    CONSTRAINT CHK_SECURITY_AUDIT_HEAD_ID CHECK (id = 1)
) DEFAULT CHARACTER SET ascii COLLATE `ascii_bin` ENGINE = InnoDB
SQL);
        $this->addSql(<<<'SQL'
INSERT INTO security_audit_head (id, last_hash, updated_at) VALUES (1, REPEAT('0', 64), '1970-01-01T00:00:00.000000Z')
SQL);
        $this->addSql(<<<'SQL'
CREATE TABLE security_audit_log (
    sequence_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_id CHAR(32) NOT NULL,
    occurred_at VARCHAR(27) NOT NULL,
    event_type VARCHAR(80) NOT NULL,
    outcome VARCHAR(24) NOT NULL,
    actor_type VARCHAR(32) NOT NULL,
    actor_ref CHAR(64) DEFAULT NULL,
    subject_type VARCHAR(64) NOT NULL,
    subject_ref CHAR(64) DEFAULT NULL,
    workspace_ref CHAR(64) DEFAULT NULL,
    metadata JSON NOT NULL,
    build_sha VARCHAR(64) NOT NULL,
    key_version INT UNSIGNED NOT NULL,
    previous_hash CHAR(64) NOT NULL,
    entry_hash CHAR(64) NOT NULL,
    UNIQUE INDEX UNIQ_SECURITY_AUDIT_EVENT (event_id),
    UNIQUE INDEX UNIQ_SECURITY_AUDIT_HASH (entry_hash),
    INDEX IDX_SECURITY_AUDIT_TIME (occurred_at),
    INDEX IDX_SECURITY_AUDIT_TYPE (event_type, occurred_at),
    INDEX IDX_SECURITY_AUDIT_WORKSPACE (workspace_ref, occurred_at),
    PRIMARY KEY (sequence_id)
) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_bin` ENGINE = InnoDB
SQL);
        $this->addSql(<<<'SQL'
CREATE TRIGGER security_audit_log_no_update
BEFORE UPDATE ON security_audit_log
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'security audit log is append-only'
SQL);
        $this->addSql(<<<'SQL'
CREATE TRIGGER security_audit_log_no_delete
BEFORE DELETE ON security_audit_log
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'security audit log is append-only'
SQL);

        // Example plans, to be replaced in the back office: neither the
        // prices nor the quotas are decided.
        foreach (
            [
                ['11111111000040008000000000000001', '22222222000040008000000000000001', 'Essentiel', 25000, 10, 10, 60, 1],
                ['11111111000040008000000000000002', '22222222000040008000000000000002', 'Equipe', 75000, 50, 50, 300, 2],
                ['11111111000040008000000000000003', '22222222000040008000000000000003', 'Entreprise', 200000, 250, 200, 1200, 3],
            ] as [$plan, $snapshot, $title, $price, $members, $gigabytes, $minutes, $rank]
        ) {
            $columns = "title, description, price, billing_cycle, member_cap, storage_cap_bytes, video_minutes_cap, created_at";
            $values = sprintf(
                "'PROVISOIRE - %s', 'Plan exemple provisoire : prix et quotas non decides.', %d, 'monthly', %d, %d, %d, NOW()",
                $title,
                $price,
                $members,
                $gigabytes * 1073741824,
                $minutes,
            );
            $this->addSql("INSERT INTO plan (id, status, superiority, is_featured, $columns) VALUES (UNHEX('$plan'), 1, $rank, 0, $values)");
            $this->addSql("INSERT INTO plan_snapshot (id, plan_id, $columns) VALUES (UNHEX('$snapshot'), UNHEX('$plan'), $values)");
            $this->addSql("UPDATE plan SET snapshot_id = UNHEX('$snapshot') WHERE id = UNHEX('$plan')");
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('SET FOREIGN_KEY_CHECKS = 0');
        $this->addSql('DROP TABLE `option`');
        $this->addSql('DROP TABLE coupon');
        $this->addSql('DROP TABLE `order`');
        $this->addSql('DROP TABLE payment_webhook_event');
        $this->addSql('DROP TABLE plan');
        $this->addSql('DROP TABLE plan_snapshot');
        $this->addSql('DROP TABLE subscription');
        $this->addSql('DROP TABLE file');
        $this->addSql('DROP TABLE workspace_usage');
        $this->addSql('DROP TABLE federated_identity');
        $this->addSql('DROP TABLE oauth_transaction');
        $this->addSql('DROP TABLE user');
        $this->addSql('DROP TABLE workspace');
        $this->addSql('DROP TABLE team_membership');
        $this->addSql('DROP TABLE team');
        $this->addSql('DROP TABLE workspace_invitation');
        $this->addSql('DROP TABLE workspace_membership');
        $this->addSql('DROP TABLE security_rate_limit');
        $this->addSql('DROP TABLE privacy_erasure_asset');
        $this->addSql('DROP TABLE privacy_erasure_outbox');
        $this->addSql('DROP TABLE privacy_erasure_request');
        $this->addSql('DROP TABLE privacy_legal_hold');
        $this->addSql('DROP TABLE security_audit_head');
        $this->addSql('DROP TABLE security_audit_log');
        $this->addSql('SET FOREIGN_KEY_CHECKS = 1');
    }
}
