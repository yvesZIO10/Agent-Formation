<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ajoute la sélection fine de sources de base de connaissances (`kb_item_ids_json`) sur `webinar`
 * afin de restreindre un agent de démo IA à une liste précise de documents/URLs/notes.
 */
final class Version20261128210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute kb_item_ids_json sur webinar pour la sélection précise des sources de connaissances par agent.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE webinar ADD kb_item_ids_json JSON DEFAULT NULL AFTER kb_folder_id');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE webinar DROP kb_item_ids_json');
    }
}
