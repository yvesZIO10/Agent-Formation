<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Le guide mis en scène (retours d'essai du 10/11) : le rendu d'une vidéo, ce
 * que le poste a capturé à chaque étape, sa présentation, et le style des
 * guides de l'entreprise.
 */
final class Version20261110140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Guide mis en scène : rendu, captures par étape, présentation, style.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE media_asset ADD render VARCHAR(16) DEFAULT NULL, ADD steps JSON DEFAULT NULL, ADD presentation JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE workspace ADD guide_theme JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE media_asset DROP render, DROP steps, DROP presentation');
        $this->addSql('ALTER TABLE workspace DROP guide_theme');
    }
}
