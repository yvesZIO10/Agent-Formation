<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Crédit unifié, PR 3d: each live voice, from its opening to its last signal, paid by the minute. */
final class Version20261207110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Live voices measured by the minute';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE live_voice (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, user_id BINARY(16) DEFAULT NULL, model VARCHAR(100) NOT NULL, started_at DATETIME(3) NOT NULL, paid_until DATETIME(3) NOT NULL, ended_at DATETIME(3) DEFAULT NULL, PRIMARY KEY (id), INDEX IDX_LIVE_VOICE_WORKSPACE (workspace_id), CONSTRAINT FK_LIVE_VOICE_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE live_voice');
    }
}
