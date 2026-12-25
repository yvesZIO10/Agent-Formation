<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** A conversation the agent opened for a part of the work of another one, which is told when it is over. */
final class Version20261224160000 extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation ADD opened_from_id BINARY(16) DEFAULT NULL, ADD INDEX IDX_8A8E26E95CB06039 (opened_from_id), ADD CONSTRAINT FK_8A8E26E95CB06039 FOREIGN KEY (opened_from_id) REFERENCES conversation (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation DROP FOREIGN KEY FK_8A8E26E95CB06039, DROP INDEX IDX_8A8E26E95CB06039, DROP opened_from_id');
    }
}
