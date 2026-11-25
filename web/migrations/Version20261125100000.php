<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Persiste l'identifiant du conteneur Anthropic `code_execution` d'une conversation
 * afin de conserver les fichiers créés dans `/tmp` entre deux appels d'outils client ou tours.
 */
final class Version20261125100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Ajoute container_id et container_expires_at sur conversation pour réutiliser le conteneur d'exécution de code.";
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation ADD container_id VARCHAR(128) DEFAULT NULL, ADD container_expires_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation DROP container_id, DROP container_expires_at');
    }
}
