<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220111300 extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX ix_lpei_user ON learning_path_enrollment_item (user_id, workspace_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX ix_lpei_user ON learning_path_enrollment_item');
    }
}
