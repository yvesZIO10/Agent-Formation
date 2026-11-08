<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 3 : les modèles de la plateforme, Claude en direct et ceux du catalogue d'OpenRouter. */
final class Version20261106180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Catalogue des modèles.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE ai_model (provider VARCHAR(16) NOT NULL, model_key VARCHAR(191) NOT NULL, type VARCHAR(16) NOT NULL, name VARCHAR(200) NOT NULL, label VARCHAR(200) DEFAULT NULL, description LONGTEXT DEFAULT NULL, facts JSON NOT NULL, efforts JSON NOT NULL, default_effort VARCHAR(16) DEFAULT NULL, enabled TINYINT NOT NULL, plans JSON DEFAULT NULL, position INT NOT NULL, created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, UNIQUE INDEX UNIQ_8B22499C92C4739CDF53C156 (provider, model_key), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE conversation CHANGE model model VARCHAR(191) DEFAULT NULL, ADD effort VARCHAR(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE conversation_message CHANGE model model VARCHAR(191) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE ai_model');
        $this->addSql('ALTER TABLE conversation CHANGE model model VARCHAR(64) DEFAULT NULL, DROP effort');
        $this->addSql('ALTER TABLE conversation_message CHANGE model model VARCHAR(64) DEFAULT NULL');
    }
}
