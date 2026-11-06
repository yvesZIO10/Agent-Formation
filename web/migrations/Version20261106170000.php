<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 3 : épingler, titre du créateur, bouton d'arrêt, avis sur une réponse. */
final class Version20261106170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Interactions de la conversation.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation ADD pinned_at DATETIME DEFAULT NULL, ADD title_by_user TINYINT DEFAULT 0 NOT NULL, ADD stop_requested_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE conversation_message ADD feedback VARCHAR(8) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation DROP pinned_at, DROP title_by_user, DROP stop_requested_at');
        $this->addSql('ALTER TABLE conversation_message DROP feedback');
    }
}
