<?php

declare(strict_types=1);

namespace Migrations\MySql;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Deliberately broken migration, mounted by the CI into a throwaway
 * container (C2-21, US-005): the start of the container must stop here,
 * before anything is served. Never part of the image.
 */
final class Version99991231235959 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'CI only: a migration that cannot succeed, the container must not start.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('SELECT id FROM table_that_does_not_exist_ci_proof');
    }

    public function down(Schema $schema): void
    {
    }
}
