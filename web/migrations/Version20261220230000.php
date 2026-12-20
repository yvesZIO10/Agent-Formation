<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Cloudflare R2 multipart UploadId values exceed 255 characters (~300-500 chars).
 * Widen course_file.upload_id and media_asset.upload_id to LONGTEXT so real R2
 * multipart uploads succeed without MySQL 1406 truncation errors.
 */
final class Version20261220230000 extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_file CHANGE upload_id upload_id LONGTEXT DEFAULT NULL');
        $this->addSql('ALTER TABLE media_asset CHANGE upload_id upload_id LONGTEXT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE media_asset CHANGE upload_id upload_id VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE course_file CHANGE upload_id upload_id VARCHAR(255) DEFAULT NULL');
    }
}
