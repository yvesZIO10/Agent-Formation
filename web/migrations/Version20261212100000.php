<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** A document of the canvas is shown as a page or as slides. */
final class Version20261212100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the layout (document or slides) of the conversation documents';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE conversation_document ADD layout VARCHAR(16) DEFAULT 'document' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation_document DROP layout');
    }
}
