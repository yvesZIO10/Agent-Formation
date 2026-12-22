<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220080000 extends AbstractMigration
{
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE film_rgb_export (
                media_id BINARY(16) NOT NULL PRIMARY KEY,
                status VARCHAR(16) NOT NULL,
                revision INT UNSIGNED NOT NULL DEFAULT 0,
                updated_at DATETIME NOT NULL,
                palette JSON NOT NULL,
                pixels JSON DEFAULT NULL,
                size_bytes BIGINT UNSIGNED DEFAULT NULL,
                INDEX idx_rgb_queue(status, updated_at),
                CONSTRAINT fk_rgb_media FOREIGN KEY (media_id) REFERENCES media_asset (id) ON DELETE CASCADE
            ) ENGINE=InnoDB
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE film_rgb_export');
    }
}
