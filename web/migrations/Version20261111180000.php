<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 6, palier 1 : la bibliothèque. Les logiciels de l'entreprise, ses
 * catégories sur deux niveaux, et le tuto rangé : un tuto de l'agent avec son
 * titre, sa description et son logiciel, prêt à entrer dans une formation.
 */
final class Version20261111180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'La bibliothèque : logiciels, catégories et tutos rangés.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE software (kind VARCHAR(20) NOT NULL, name VARCHAR(120) NOT NULL, created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, UNIQUE INDEX UNIQ_77D068CF82D40A1F3BC4BCD95E237E06 (workspace_id, kind, name), INDEX IDX_77D068CF82D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE category (name VARCHAR(80) NOT NULL, position INT NOT NULL, created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, parent_id BINARY(16) DEFAULT NULL, INDEX IDX_64C19C182D40A1F (workspace_id), INDEX IDX_64C19C1727ACA70 (parent_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE tutorial (title VARCHAR(120) NOT NULL, description LONGTEXT DEFAULT NULL, archived_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, training_request_id BINARY(16) NOT NULL, software_id BINARY(16) DEFAULT NULL, UNIQUE INDEX UNIQ_C66BFFE9F8C002C3 (training_request_id), INDEX IDX_C66BFFE982D40A1F (workspace_id), INDEX IDX_C66BFFE9D7452741 (software_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE software ADD CONSTRAINT FK_77D068CF82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE category ADD CONSTRAINT FK_64C19C182D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE category ADD CONSTRAINT FK_64C19C1727ACA70 FOREIGN KEY (parent_id) REFERENCES category (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE tutorial ADD CONSTRAINT FK_C66BFFE982D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE tutorial ADD CONSTRAINT FK_C66BFFE9F8C002C3 FOREIGN KEY (training_request_id) REFERENCES training_request (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE tutorial ADD CONSTRAINT FK_C66BFFE9D7452741 FOREIGN KEY (software_id) REFERENCES software (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE tutorial');
        $this->addSql('DROP TABLE category');
        $this->addSql('DROP TABLE software');
    }
}
