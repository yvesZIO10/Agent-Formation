<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * `webinar.listed` : le webinaire paraît dans la liste publique du site (/webinaires). Seul le super-admin le coche,
 * pour les webinaires de la plateforme ; un webinaire public reste sinon joignable par son seul lien.
 */
final class Version20261205120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute webinar.listed pour la liste publique des webinaires.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE webinar ADD listed TINYINT(1) NOT NULL DEFAULT 0 AFTER visibility');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE webinar DROP listed');
    }
}
