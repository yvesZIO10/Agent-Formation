<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 5, C : le montage avec la voix off, attendu, fait ou manqué. */
final class Version20261109190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Montage des vidéos avec la voix off.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE media_asset ADD montage VARCHAR(16) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE media_asset DROP montage');
    }
}
