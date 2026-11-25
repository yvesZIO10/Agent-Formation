<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Retouches du 23/11 : l'aperçu d'une retouche de la vidéo (l'écran de titre, une image avec ses sous-titres), que
 * le préparateur fait en quelques secondes avant le montage.
 */
final class Version20261123100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "L'aperçu des retouches d'une vidéo.";
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE media_asset ADD retouch VARCHAR(16) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE media_asset DROP retouch');
    }
}
