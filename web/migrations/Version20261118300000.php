<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 7, PR 3 : les questions sans réponse, remontées au créateur. Le sens de chaque question (pour regrouper les
 * questions proches), ce que le créateur en a fait (un tuto demandé, ou écartée), par qui et quand ; et le choix de
 * l'entreprise de montrer, ou non, qui les a posées.
 */
final class Version20261118300000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Les questions sans réponse de l'assistant, remontées au créateur.";
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE learner_question ADD embedding MEDIUMBLOB DEFAULT NULL, ADD handled VARCHAR(16) DEFAULT NULL, '
            . 'ADD handled_at DATETIME DEFAULT NULL, ADD handled_by_id BINARY(16) DEFAULT NULL, '
            . 'ADD INDEX idx_learner_question_handled_by (handled_by_id), '
            . 'ADD CONSTRAINT fk_learner_question_handled_by FOREIGN KEY (handled_by_id) REFERENCES user (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE workspace ADD assistant_show_names TINYINT(1) DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE workspace DROP assistant_show_names');
        $this->addSql('ALTER TABLE learner_question DROP FOREIGN KEY fk_learner_question_handled_by');
        $this->addSql('ALTER TABLE learner_question DROP INDEX idx_learner_question_handled_by, DROP embedding, DROP handled, DROP handled_at, DROP handled_by_id');
    }
}
