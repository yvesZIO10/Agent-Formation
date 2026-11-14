<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 6, palier 4, PR 3 : un essai de plus sur un quiz, accordé par qui suit la personne. */
final class Version20261115300000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les essais de quiz accordés.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE quiz_attempt_grant (created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, quiz_id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, granted_by_id BINARY(16) DEFAULT NULL, INDEX IDX_4375EBAE853CD175A76ED395 (quiz_id, user_id), INDEX IDX_4375EBAE82D40A1F (workspace_id), INDEX IDX_4375EBAE853CD175 (quiz_id), INDEX IDX_4375EBAEA76ED395 (user_id), INDEX IDX_4375EBAE3151C11F (granted_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE quiz_attempt_grant ADD CONSTRAINT FK_4375EBAE82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE quiz_attempt_grant ADD CONSTRAINT FK_4375EBAE853CD175 FOREIGN KEY (quiz_id) REFERENCES quiz (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE quiz_attempt_grant ADD CONSTRAINT FK_4375EBAEA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE quiz_attempt_grant ADD CONSTRAINT FK_4375EBAE3151C11F FOREIGN KEY (granted_by_id) REFERENCES user (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE quiz_attempt_grant');
    }
}
