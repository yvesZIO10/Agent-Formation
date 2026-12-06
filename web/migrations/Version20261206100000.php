<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The unified credit, as in Avatawork (décision du 06/12): the balance of each company, its journal, the credits a
 * plan gives per seat every 30 days (or once, for a pack), and the credits an order buys.
 */
final class Version20261206100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'workspace_credit, credit_entry; creator_credits and learner_credits on plans; credits on orders';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE workspace_credit (
            workspace_id BINARY(16) NOT NULL PRIMARY KEY,
            plan_used DECIMAL(20,6) NOT NULL DEFAULT 0,
            window_end DATETIME DEFAULT NULL,
            credits DECIMAL(20,6) NOT NULL DEFAULT 0,
            allocated DECIMAL(20,6) NOT NULL DEFAULT 0
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
        $this->addSql('CREATE TABLE credit_entry (
            id BINARY(16) NOT NULL PRIMARY KEY,
            workspace_id BINARY(16) NOT NULL,
            user_id BINARY(16) DEFAULT NULL,
            kind VARCHAR(32) NOT NULL,
            reference VARCHAR(64) DEFAULT NULL,
            amount DECIMAL(20,6) NOT NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_credit_entry_workspace (workspace_id, created_at)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
        foreach (['plan', 'plan_snapshot'] as $table) {
            $this->addSql("ALTER TABLE $table ADD COLUMN creator_credits INT NOT NULL DEFAULT 0, ADD COLUMN learner_credits INT NOT NULL DEFAULT 0");
        }
        $this->addSql('ALTER TABLE `order` ADD COLUMN credits DECIMAL(20,6) NOT NULL DEFAULT 0');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `order` DROP COLUMN credits');
        foreach (['plan', 'plan_snapshot'] as $table) {
            $this->addSql("ALTER TABLE $table DROP COLUMN learner_credits, DROP COLUMN creator_credits");
        }
        $this->addSql('DROP TABLE credit_entry');
        $this->addSql('DROP TABLE workspace_credit');
    }
}
