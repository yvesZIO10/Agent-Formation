<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 6, palier 1 : la vidéo envoyée par un créateur. Les morceaux reçus et
 * leur empreinte au fil de l'envoi, puis ce que le préparateur en a fait : ses
 * hauteurs, sa clé chiffrée, ses essais.
 */
final class Version20261112140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les vidéos des formations : empreinte, préparation, clé.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_file ADD received INT DEFAULT 0 NOT NULL, ADD hash_state LONGTEXT DEFAULT NULL, ADD sha256 VARCHAR(64) DEFAULT NULL, ADD output JSON DEFAULT NULL, ADD hls_key LONGTEXT DEFAULT NULL, ADD attempts INT DEFAULT 0 NOT NULL, ADD failure_reason VARCHAR(300) DEFAULT NULL, ADD updated_at DATETIME DEFAULT NULL');
        // The files already there were changed last when they were sent.
        $this->addSql('UPDATE course_file SET updated_at = created_at, received = CASE WHEN status = \'ready\' THEN CEIL(size / 8388608) ELSE 0 END');
        $this->addSql('ALTER TABLE course_file CHANGE received received INT NOT NULL, CHANGE attempts attempts INT NOT NULL, CHANGE updated_at updated_at DATETIME NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_file DROP received, DROP hash_state, DROP sha256, DROP output, DROP hls_key, DROP attempts, DROP failure_reason, DROP updated_at');
    }
}
