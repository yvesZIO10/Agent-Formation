<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 6, palier 1 : la bibliothèque. Les logiciels et les catégories de
 * l'entreprise, et la leçon : un tuto rangé, brouillon tant qu'il n'est pas
 * publié, qui pointe la vidéo publiée.
 */
final class Version20261111180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'La bibliothèque : logiciels, catégories et leçons.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE software (kind VARCHAR(20) NOT NULL, name VARCHAR(120) NOT NULL, created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, UNIQUE INDEX UNIQ_77D068CF82D40A1F3BC4BCD95E237E06 (workspace_id, kind, name), INDEX IDX_77D068CF82D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE category (name VARCHAR(80) NOT NULL, position INT NOT NULL, created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, UNIQUE INDEX UNIQ_64C19C182D40A1F5E237E06 (workspace_id, name), INDEX IDX_64C19C182D40A1F (workspace_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE lesson (title VARCHAR(120) NOT NULL, description LONGTEXT DEFAULT NULL, status VARCHAR(20) NOT NULL, published_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, training_request_id BINARY(16) NOT NULL, media_asset_id BINARY(16) NOT NULL, software_id BINARY(16) DEFAULT NULL, category_id BINARY(16) DEFAULT NULL, published_by_id BINARY(16) DEFAULT NULL, UNIQUE INDEX UNIQ_F87474F3F8C002C3 (training_request_id), INDEX IDX_F87474F382D40A1F7B00651C (workspace_id, status), INDEX IDX_F87474F382D40A1F (workspace_id), INDEX IDX_F87474F3ABB37F3 (media_asset_id), INDEX IDX_F87474F3D7452741 (software_id), INDEX IDX_F87474F312469DE2 (category_id), INDEX IDX_F87474F35B075477 (published_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE software ADD CONSTRAINT FK_77D068CF82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE category ADD CONSTRAINT FK_64C19C182D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE lesson ADD CONSTRAINT FK_F87474F382D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE lesson ADD CONSTRAINT FK_F87474F3F8C002C3 FOREIGN KEY (training_request_id) REFERENCES training_request (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE lesson ADD CONSTRAINT FK_F87474F3ABB37F3 FOREIGN KEY (media_asset_id) REFERENCES media_asset (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE lesson ADD CONSTRAINT FK_F87474F3D7452741 FOREIGN KEY (software_id) REFERENCES software (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE lesson ADD CONSTRAINT FK_F87474F312469DE2 FOREIGN KEY (category_id) REFERENCES category (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE lesson ADD CONSTRAINT FK_F87474F35B075477 FOREIGN KEY (published_by_id) REFERENCES user (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE lesson');
        $this->addSql('DROP TABLE category');
        $this->addSql('DROP TABLE software');
    }
}
