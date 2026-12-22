<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Audit sécurité du 11/12: each live voice keeps the provider's handle of its call, so the server hangs it up itself
 * (at the screen's end, at its cap, when the credit runs out, when the screen goes silent). The index serves the
 * cron's look at the calls still open, each minute, and the one call at a time of a person.
 */
final class Version20261211094500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Live voices keep the provider call to hang it up from the server';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE live_voice ADD provider_call VARCHAR(191) DEFAULT NULL, ADD INDEX IDX_LIVE_VOICE_OPEN (ended_at, user_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE live_voice DROP INDEX IDX_LIVE_VOICE_OPEN, DROP COLUMN provider_call');
    }
}
