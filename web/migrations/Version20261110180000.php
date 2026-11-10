<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Des PC indépendants (décision du 10/11) : un poste appartient à la personne
 * qui l'a appairé, et ne prend que ses demandes à elle.
 */
final class Version20261110180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'PC indépendants : le poste et son code d\'appairage gardent leur auteur.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE workstation ADD user_id BINARY(16) DEFAULT NULL, ADD INDEX IDX_CDF3D910A76ED395 (user_id)');
        $this->addSql('ALTER TABLE workstation ADD CONSTRAINT FK_CDF3D910A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE workstation_pairing_code ADD user_id BINARY(16) DEFAULT NULL, ADD INDEX IDX_628581ACA76ED395 (user_id)');
        $this->addSql('ALTER TABLE workstation_pairing_code ADD CONSTRAINT FK_628581ACA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE workstation DROP FOREIGN KEY FK_CDF3D910A76ED395');
        $this->addSql('ALTER TABLE workstation DROP INDEX IDX_CDF3D910A76ED395, DROP user_id');
        $this->addSql('ALTER TABLE workstation_pairing_code DROP FOREIGN KEY FK_628581ACA76ED395');
        $this->addSql('ALTER TABLE workstation_pairing_code DROP INDEX IDX_628581ACA76ED395, DROP user_id');
    }
}
