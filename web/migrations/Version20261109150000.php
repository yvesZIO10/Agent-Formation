<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 5, A : les pistes de voix off d'une vidéo. */
final class Version20261109150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Voix off des vidéos.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE media_asset ADD narration JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE media_asset DROP narration');
    }
}
