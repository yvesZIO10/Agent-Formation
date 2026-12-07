<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 13, PR 13.1: Adds `simulation_manifest` JSON column on `media_asset`
 * for auto-generated DemoBox Mirror N1 interactive simulations (and Lot 8 regeneration).
 */
final class Version20261207232000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add simulation_manifest JSON column on media_asset for DemoBox Mirror N1 (Lot 13, PR 13.1).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE media_asset ADD COLUMN simulation_manifest JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE media_asset DROP COLUMN simulation_manifest');
    }
}
