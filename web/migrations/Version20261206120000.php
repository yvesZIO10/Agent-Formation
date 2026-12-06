<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Costs and credits (crédit unifié, PR 2): what the founder sets on each line of cost (a cost he typed, a margin,
 * a price frozen in credits) and the journal of every change.
 */
final class Version20261206120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'credit_rate, credit_rate_change';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE credit_rate (
            line_key VARCHAR(160) NOT NULL PRIMARY KEY,
            cost_usd DECIMAL(24,12) DEFAULT NULL,
            cost_checked_at DATETIME DEFAULT NULL,
            margin DECIMAL(10,4) DEFAULT NULL,
            frozen_credits DECIMAL(24,8) DEFAULT NULL
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
        $this->addSql('CREATE TABLE credit_rate_change (
            id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL PRIMARY KEY,
            line_key VARCHAR(160) NOT NULL,
            user_id BINARY(16) DEFAULT NULL,
            field VARCHAR(32) NOT NULL,
            before_value VARCHAR(64) DEFAULT NULL,
            after_value VARCHAR(64) DEFAULT NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_credit_rate_change_created (created_at)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE credit_rate_change');
        $this->addSql('DROP TABLE credit_rate');
    }
}
