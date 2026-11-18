<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 7, PR 3 : le groupe de chaque question sans réponse, choisi par Haiku (le même besoin, dit autrement). Le
 * groupe est l'identifiant de sa première question ; une question pas encore rangée n'en a pas.
 */
final class Version20261118350000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Le groupe de chaque question sans réponse.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE learner_question ADD group_id BINARY(16) DEFAULT NULL, ADD INDEX idx_learner_question_group (group_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE learner_question DROP INDEX idx_learner_question_group, DROP group_id');
    }
}
