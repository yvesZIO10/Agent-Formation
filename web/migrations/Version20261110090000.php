<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 5, D : le logo de l'entreprise, pour le guide et l'écran de titre. */
final class Version20261110090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Logo de l'entreprise.";
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE workspace ADD logo_key VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE workspace DROP logo_key');
    }
}
