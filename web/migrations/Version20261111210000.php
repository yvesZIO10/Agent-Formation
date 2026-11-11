<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 6, palier 1 : les formations. La formation avec sa fiche et son état,
 * ses sections, et leurs leçons : un tuto de l'agent, un texte ou un lien.
 */
final class Version20261111210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les formations : formation, sections et leçons.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE course (title VARCHAR(120) NOT NULL, subtitle VARCHAR(200) DEFAULT NULL, description LONGTEXT DEFAULT NULL, objectives JSON NOT NULL, requirements JSON NOT NULL, level VARCHAR(20) NOT NULL, language VARCHAR(10) NOT NULL, status VARCHAR(20) NOT NULL, published_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, software_id BINARY(16) DEFAULT NULL, category_id BINARY(16) DEFAULT NULL, published_by_id BINARY(16) DEFAULT NULL, created_by_id BINARY(16) DEFAULT NULL, INDEX IDX_169E6FB982D40A1F7B00651C (workspace_id, status), INDEX IDX_169E6FB982D40A1F (workspace_id), INDEX IDX_169E6FB9D7452741 (software_id), INDEX IDX_169E6FB912469DE2 (category_id), INDEX IDX_169E6FB95B075477 (published_by_id), INDEX IDX_169E6FB9B03A8386 (created_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE course_section (title VARCHAR(120) NOT NULL, position INT NOT NULL, created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, course_id BINARY(16) NOT NULL, INDEX IDX_25B07F0382D40A1F (workspace_id), INDEX IDX_25B07F03591CC992 (course_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE lesson (type VARCHAR(20) NOT NULL, title VARCHAR(120) NOT NULL, position INT NOT NULL, body LONGTEXT DEFAULT NULL, url VARCHAR(2000) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, course_section_id BINARY(16) NOT NULL, media_asset_id BINARY(16) DEFAULT NULL, INDEX IDX_F87474F382D40A1F (workspace_id), INDEX IDX_F87474F37C1ADF9 (course_section_id), INDEX IDX_F87474F3ABB37F3 (media_asset_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE course ADD CONSTRAINT FK_169E6FB982D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE course ADD CONSTRAINT FK_169E6FB9D7452741 FOREIGN KEY (software_id) REFERENCES software (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE course ADD CONSTRAINT FK_169E6FB912469DE2 FOREIGN KEY (category_id) REFERENCES category (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE course ADD CONSTRAINT FK_169E6FB95B075477 FOREIGN KEY (published_by_id) REFERENCES user (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE course ADD CONSTRAINT FK_169E6FB9B03A8386 FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE course_section ADD CONSTRAINT FK_25B07F0382D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE course_section ADD CONSTRAINT FK_25B07F03591CC992 FOREIGN KEY (course_id) REFERENCES course (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE lesson ADD CONSTRAINT FK_F87474F382D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE lesson ADD CONSTRAINT FK_F87474F37C1ADF9 FOREIGN KEY (course_section_id) REFERENCES course_section (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE lesson ADD CONSTRAINT FK_F87474F3ABB37F3 FOREIGN KEY (media_asset_id) REFERENCES media_asset (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE lesson');
        $this->addSql('DROP TABLE course_section');
        $this->addSql('DROP TABLE course');
    }
}
