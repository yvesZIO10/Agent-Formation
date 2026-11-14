<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 6, palier 3, PR 3 : les essais des quiz. */
final class Version20261114200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les essais des quiz, avec leur note et leur correction.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE quiz_attempt (started_at DATETIME NOT NULL, deadline_at DATETIME DEFAULT NULL, submitted_at DATETIME DEFAULT NULL, answers JSON DEFAULT NULL, correction JSON DEFAULT NULL, score_percent SMALLINT DEFAULT NULL, passed TINYINT DEFAULT NULL, late TINYINT NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, quiz_id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, INDEX IDX_AB6AFC6853CD175A76ED395 (quiz_id, user_id), INDEX IDX_AB6AFC682D40A1F (workspace_id), INDEX IDX_AB6AFC6853CD175 (quiz_id), INDEX IDX_AB6AFC6A76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE quiz_attempt ADD CONSTRAINT FK_AB6AFC682D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE quiz_attempt ADD CONSTRAINT FK_AB6AFC6853CD175 FOREIGN KEY (quiz_id) REFERENCES quiz (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE quiz_attempt ADD CONSTRAINT FK_AB6AFC6A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE quiz_attempt');
    }
}
