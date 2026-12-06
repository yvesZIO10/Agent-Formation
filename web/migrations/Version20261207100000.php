<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The end of the minutes (crédit unifié, PR 3c). The minutes in advance still valid become credits at their value:
 * minutes × the price of a minute in advance of the company's plan × the one rate of « Coûts et crédits » (credits a
 * dollar ÷ francs a dollar). Then the minutes go: the counters, the minutes in advance, and the two fields of a plan.
 */
final class Version20261207100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Minutes converted into credits, then removed';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TEMPORARY TABLE minutes_converted AS
            SELECT uc.workspace_id, SUM(uc.remaining) / 60 * ps.extra_minute_price
                * (SELECT JSON_EXTRACT(o.value, '$.per_usd') / JSON_EXTRACT(o.value, '$.fcfa_per_usd') FROM `option` o WHERE o.`key` = 'credits') AS credits
            FROM usage_credit uc
            JOIN workspace w ON w.id = uc.workspace_id
            JOIN subscription s ON s.id = w.subscription_id
            JOIN plan_snapshot ps ON ps.id = s.plan_id
            WHERE uc.remaining > 0 AND uc.expires_at > NOW() AND ps.extra_minute_price IS NOT NULL
            GROUP BY uc.workspace_id, ps.extra_minute_price");
        $this->addSql('INSERT IGNORE INTO workspace_credit (workspace_id) SELECT workspace_id FROM minutes_converted WHERE credits > 0');
        $this->addSql('UPDATE workspace_credit c JOIN minutes_converted m ON m.workspace_id = c.workspace_id SET c.credits = c.credits + m.credits WHERE m.credits > 0');
        $this->addSql("INSERT INTO credit_entry (id, workspace_id, user_id, kind, reference, amount, created_at)
            SELECT UUID_TO_BIN(UUID()), workspace_id, NULL, 'conversion', 'minutes', credits, NOW() FROM minutes_converted WHERE credits > 0");
        $this->addSql('DROP TEMPORARY TABLE minutes_converted');

        $this->addSql('DROP TABLE usage_credit');
        $this->addSql('DROP TABLE member_usage');
        $this->addSql('ALTER TABLE workspace_usage DROP video_seconds, DROP window_end, DROP credits_enabled, DROP credit_limit_seconds, DROP credit_seconds, DROP credit_month');
        foreach (['plan', 'plan_snapshot'] as $table) {
            $this->addSql("ALTER TABLE $table DROP extra_minute_price, DROP video_minutes_cap");
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['plan', 'plan_snapshot'] as $table) {
            $this->addSql("ALTER TABLE $table ADD extra_minute_price INT DEFAULT NULL, ADD video_minutes_cap INT DEFAULT NULL");
        }
        $this->addSql('ALTER TABLE workspace_usage ADD video_seconds BIGINT DEFAULT 0 NOT NULL, ADD window_end DATETIME DEFAULT NULL, ADD credits_enabled TINYINT(1) DEFAULT 0 NOT NULL, ADD credit_limit_seconds BIGINT DEFAULT NULL, ADD credit_seconds BIGINT DEFAULT 0 NOT NULL, ADD credit_month CHAR(7) DEFAULT NULL');
        $this->addSql('CREATE TABLE member_usage (workspace_id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, video_seconds BIGINT DEFAULT 0 NOT NULL, window_end DATETIME DEFAULT NULL, credit_seconds BIGINT DEFAULT 0 NOT NULL, credit_month CHAR(7) DEFAULT NULL, credit_limit_seconds BIGINT DEFAULT NULL, PRIMARY KEY (workspace_id, user_id), CONSTRAINT FK_MEMBER_USAGE_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE, CONSTRAINT FK_MEMBER_USAGE_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE usage_credit (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, order_id BINARY(16) DEFAULT NULL, seconds BIGINT NOT NULL, remaining BIGINT NOT NULL, expires_at DATETIME NOT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id), INDEX IDX_USAGE_CREDIT_OPEN (workspace_id, expires_at), CONSTRAINT FK_USAGE_CREDIT_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
    }
}
