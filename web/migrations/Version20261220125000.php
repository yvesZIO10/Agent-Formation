<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220125000 extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX ix_media_sha_workspace ON media_asset (sha256, workspace_id)');
        $this->addSql('CREATE INDEX ix_lpei_unfinished ON learning_path_enrollment_item (workspace_id, course_id, completed_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX ix_lpei_unfinished ON learning_path_enrollment_item');
        $this->addSql('DROP INDEX ix_media_sha_workspace ON media_asset');
    }
}
