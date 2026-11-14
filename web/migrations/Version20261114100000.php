<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 6, palier 3 : le quiz, un type de leçon, et ses questions. */
final class Version20261114100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les quiz des formations et leurs questions.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE quiz (pass_percent SMALLINT NOT NULL, time_limit_s INT DEFAULT NULL, attempts_max SMALLINT DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, lesson_id BINARY(16) NOT NULL, UNIQUE INDEX UNIQ_A412FA92CDF80196 (lesson_id), INDEX IDX_A412FA9282D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE quiz ADD CONSTRAINT FK_A412FA9282D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE quiz ADD CONSTRAINT FK_A412FA92CDF80196 FOREIGN KEY (lesson_id) REFERENCES lesson (id) ON DELETE CASCADE');
        $this->addSql('CREATE TABLE quiz_question (type VARCHAR(20) NOT NULL, prompt LONGTEXT NOT NULL, choices JSON NOT NULL, answers JSON NOT NULL, explanation LONGTEXT NOT NULL, position INT NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, quiz_id BINARY(16) NOT NULL, INDEX IDX_6033B00B82D40A1F (workspace_id), INDEX IDX_6033B00B853CD175 (quiz_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE quiz_question ADD CONSTRAINT FK_6033B00B82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE quiz_question ADD CONSTRAINT FK_6033B00B853CD175 FOREIGN KEY (quiz_id) REFERENCES quiz (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE quiz_question');
        $this->addSql('DROP TABLE quiz');
    }
}
