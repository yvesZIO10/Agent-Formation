<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Le fichier d'exemple d'une demande (décision du 11/11) : un fichier joint au
 * fil par le créateur, que l'agent choisit quand la page demande un fichier.
 */
final class Version20261111090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Le fichier d\'exemple d\'une demande de tuto.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE training_request ADD sample_attachment_id BINARY(16) DEFAULT NULL, ADD INDEX IDX_E6A91F9136512496 (sample_attachment_id)');
        $this->addSql('ALTER TABLE training_request ADD CONSTRAINT FK_E6A91F9136512496 FOREIGN KEY (sample_attachment_id) REFERENCES conversation_attachment (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE training_request DROP FOREIGN KEY FK_E6A91F9136512496');
        $this->addSql('ALTER TABLE training_request DROP INDEX IDX_E6A91F9136512496, DROP sample_attachment_id');
    }
}
