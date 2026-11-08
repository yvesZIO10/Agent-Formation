<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 3 : le modèle que le créateur choisit pour un fil. */
final class Version20261106140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Modèle choisi par fil.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation ADD model VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation DROP model');
    }
}
