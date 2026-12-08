<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 16, PR 16.3: Explicit enterprise opt-in for on-demand visual capture in the Windows
 * Learner MSIX Copilot profile (`workspace.copilot_desktop_visual_opt_in`, default OFF).
 */
final class Version20261208100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add workspace.copilot_desktop_visual_opt_in for Lot 16 PR 16.3';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE workspace ADD copilot_desktop_visual_opt_in TINYINT(1) DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE workspace DROP copilot_desktop_visual_opt_in');
    }
}
