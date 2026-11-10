<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Tout logiciel (10/11) : le logiciel d'une demande, nommé librement par le créateur, ou son emplacement. */
final class Version20261110120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Logiciel libre des demandes.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE training_request ADD application VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE training_request DROP application');
    }
}
