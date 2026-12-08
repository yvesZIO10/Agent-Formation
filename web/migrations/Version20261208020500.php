<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 13, PR 13.3: Adds `step_actions_count` on `mirror_sandbox_session` so hybrid
 * visual step verification requires at least one real learner interaction on the current step.
 */
final class Version20261208020500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add step_actions_count to mirror_sandbox_session (Lot 13, PR 13.3).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mirror_sandbox_session ADD COLUMN step_actions_count INT NOT NULL DEFAULT 0');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mirror_sandbox_session DROP COLUMN step_actions_count');
    }
}
