<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Unified company credit pool:
 * - Adds workspace-level `default_learner_cap` on `workspace_credit` so companies can cap all learners at once.
 * - Zeroes out `learner_credits` on subscription plans and snapshots: learner seats grant platform access,
 *   while all AI/voice usage draws from the company credit pool under company-controlled caps.
 */
final class Version20261214120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add default_learner_cap to workspace_credit and zero learner_credits on plans';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE workspace_credit ADD default_learner_cap DECIMAL(20, 6) DEFAULT NULL');
        $this->addSql("UPDATE plan SET learner_credits = 0 WHERE billing_cycle != 'one-time'");
        $this->addSql("UPDATE plan_snapshot SET learner_credits = 0 WHERE billing_cycle != 'one-time'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE workspace_credit DROP default_learner_cap');
    }
}
