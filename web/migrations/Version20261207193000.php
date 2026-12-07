<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 11, PR 11.4 (C18): Pause / resume state (`needs_code` / `needs_decision`) on `training_request`
 * so a workstation agent pauses cleanly at a specific step and resumes at the exact last validated step.
 */
final class Version20261207193000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add C18 pause/resume columns to training_request for real-time agent intervention';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE training_request'
            . ' ADD pause_kind VARCHAR(24) DEFAULT NULL,'
            . ' ADD pause_resume_status VARCHAR(24) DEFAULT NULL,'
            . ' ADD pause_prompt TEXT DEFAULT NULL,'
            . ' ADD pause_step_index INT DEFAULT NULL,'
            . ' ADD pause_step_label VARCHAR(180) DEFAULT NULL,'
            . ' ADD pause_options JSON DEFAULT NULL,'
            . ' ADD pause_response TEXT DEFAULT NULL,'
            . ' ADD paused_at DATETIME DEFAULT NULL,'
            . ' ADD resumed_at DATETIME DEFAULT NULL'
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE training_request'
            . ' DROP pause_kind,'
            . ' DROP pause_resume_status,'
            . ' DROP pause_prompt,'
            . ' DROP pause_step_index,'
            . ' DROP pause_step_label,'
            . ' DROP pause_options,'
            . ' DROP pause_response,'
            . ' DROP paused_at,'
            . ' DROP resumed_at'
        );
    }
}
