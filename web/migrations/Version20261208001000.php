<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 13, PR 13.2: Adds `simulation_pass_percent` on `lesson` and creates
 * `simulation_attempt` for DemoBox Mirror Niveau 1 interactive simulations.
 */
final class Version20261208001000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add simulation_pass_percent on lesson and simulation_attempt table (Lot 13, PR 13.2).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE lesson ADD COLUMN simulation_pass_percent SMALLINT DEFAULT NULL');

        $this->addSql(<<<'SQL'
            CREATE TABLE simulation_attempt (
                id BINARY(16) NOT NULL,
                workspace_id BINARY(16) NOT NULL,
                lesson_id BINARY(16) NOT NULL,
                user_id BINARY(16) NOT NULL,
                mode VARCHAR(16) NOT NULL DEFAULT 'evaluation',
                steps_total INT NOT NULL DEFAULT 0,
                steps_correct INT NOT NULL DEFAULT 0,
                mistakes INT NOT NULL DEFAULT 0,
                hints_used INT NOT NULL DEFAULT 0,
                score_percent SMALLINT NOT NULL DEFAULT 0,
                passed TINYINT(1) NOT NULL DEFAULT 0,
                completed_at DATETIME NOT NULL,
                created_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                INDEX IDX_SIM_ATTEMPT_WS_USER_LESSON (workspace_id, user_id, lesson_id),
                INDEX IDX_SIM_ATTEMPT_LESSON_PASSED (lesson_id, user_id, passed),
                CONSTRAINT FK_SIM_ATTEMPT_WS FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE,
                CONSTRAINT FK_SIM_ATTEMPT_LESSON FOREIGN KEY (lesson_id) REFERENCES lesson (id) ON DELETE CASCADE,
                CONSTRAINT FK_SIM_ATTEMPT_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE simulation_attempt');
        $this->addSql('ALTER TABLE lesson DROP COLUMN simulation_pass_percent');
    }
}
