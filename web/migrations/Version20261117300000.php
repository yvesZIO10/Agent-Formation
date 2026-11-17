<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 6, palier 7, PR 4 : le responsable d'équipe. Une marque posée sur un membre d'une équipe par l'admin ou le
 * propriétaire : il voit le suivi de ses équipes et leur attribue des formations, en gardant son rôle.
 */
final class Version20261117300000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "La marque « responsable » d'un membre d'une équipe.";
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE team_membership ADD is_lead TINYINT(1) DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE team_membership DROP is_lead');
    }
}
