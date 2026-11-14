<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 6, palier 3, PR 4 : le déblocage progressif, une option de la formation. */
final class Version20261114300000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Le déblocage progressif des leçons, une option de la formation.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course ADD progressive TINYINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course DROP progressive');
    }
}
