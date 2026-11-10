<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Les minutes par créateur et les minutes en plus, comme les limites par
 * siège et les crédits d'usage de Claude Team (décision du 10/11) :
 * - `member_usage` : les minutes de chaque personne sur la période de 30
 *   jours, ses minutes en plus du mois et son plafond ;
 * - `usage_credit` : les minutes en plus achetées d'avance, valables 12 mois ;
 * - `workspace_usage` : l'activation et le plafond mensuel de l'entreprise ;
 * - le prix de la minute en plus sur le plan.
 */
final class Version20261110200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Minutes par créateur, minutes en plus et plafonds de dépense.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plan ADD extra_minute_price INT DEFAULT NULL');
        $this->addSql('ALTER TABLE plan_snapshot ADD extra_minute_price INT DEFAULT NULL');
        $this->addSql('ALTER TABLE `order` ADD minutes INT DEFAULT 0 NOT NULL');
        $this->addSql('CREATE TABLE member_usage (workspace_id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, video_seconds BIGINT DEFAULT 0 NOT NULL, window_end DATETIME DEFAULT NULL, credit_seconds BIGINT DEFAULT 0 NOT NULL, credit_month CHAR(7) DEFAULT NULL, credit_limit_seconds BIGINT DEFAULT NULL, PRIMARY KEY (workspace_id, user_id), CONSTRAINT FK_MEMBER_USAGE_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE, CONSTRAINT FK_MEMBER_USAGE_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE usage_credit (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, order_id BINARY(16) DEFAULT NULL, seconds BIGINT NOT NULL, remaining BIGINT NOT NULL, expires_at DATETIME NOT NULL, created_at DATETIME NOT NULL, PRIMARY KEY (id), INDEX IDX_USAGE_CREDIT_OPEN (workspace_id, expires_at), CONSTRAINT FK_USAGE_CREDIT_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE workspace_usage ADD credits_enabled TINYINT(1) DEFAULT 0 NOT NULL, ADD credit_limit_seconds BIGINT DEFAULT NULL, ADD credit_seconds BIGINT DEFAULT 0 NOT NULL, ADD credit_month CHAR(7) DEFAULT NULL');
        $this->addSql("UPDATE plan SET extra_minute_price = 100 WHERE title LIKE 'PROVISOIRE%'");
        $this->addSql("UPDATE plan_snapshot SET extra_minute_price = 100 WHERE title LIKE 'PROVISOIRE%'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plan DROP extra_minute_price');
        $this->addSql('ALTER TABLE plan_snapshot DROP extra_minute_price');
        $this->addSql('ALTER TABLE `order` DROP minutes');
        $this->addSql('DROP TABLE member_usage');
        $this->addSql('DROP TABLE usage_credit');
        $this->addSql('ALTER TABLE workspace_usage DROP credits_enabled, DROP credit_limit_seconds, DROP credit_seconds, DROP credit_month');
    }
}
