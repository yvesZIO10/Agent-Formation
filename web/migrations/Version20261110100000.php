<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 5, D : le titre court d'une demande sans conversation. */
final class Version20261110100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Titre court des demandes.";
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE training_request ADD title VARCHAR(80) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE training_request DROP title');
    }
}
