<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 6, palier 7, PR 5 : l'apparence de l'espace des salariés. La couleur d'accent de l'entreprise et son mot
 * d'accueil ; son logo, déjà là, prend la place de celui de la plateforme en haut du menu.
 */
final class Version20261117400000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "La couleur et le mot d'accueil de l'espace d'une entreprise.";
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE workspace ADD appearance JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE workspace DROP appearance');
    }
}
