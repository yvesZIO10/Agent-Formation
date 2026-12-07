<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 12, PR 12.3: Adds `execution_target` (`workstation` | `cloud`) on `training_request`
 * and `conversation`, plus optional `cloud_session_id` FK on `training_request`.
 */
final class Version20261207221500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add execution_target and cloud_session_id for Cloud Capture Web routing (Lot 12, PR 12.3).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE training_request
                ADD COLUMN execution_target VARCHAR(16) NOT NULL DEFAULT 'workstation',
                ADD COLUMN cloud_session_id BINARY(16) DEFAULT NULL,
                ADD INDEX IDX_TR_EXECUTION_TARGET (workspace_id, execution_target),
                ADD CONSTRAINT FK_TR_CLOUD_SESSION FOREIGN KEY (cloud_session_id)
                    REFERENCES cloud_browser_session (id) ON DELETE SET NULL
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE conversation
                ADD COLUMN execution_target VARCHAR(16) NOT NULL DEFAULT 'workstation'
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation DROP COLUMN execution_target');
        $this->addSql(<<<'SQL'
            ALTER TABLE training_request
                DROP FOREIGN KEY FK_TR_CLOUD_SESSION,
                DROP INDEX IDX_TR_EXECUTION_TARGET,
                DROP COLUMN cloud_session_id,
                DROP COLUMN execution_target
        SQL);
    }
}
