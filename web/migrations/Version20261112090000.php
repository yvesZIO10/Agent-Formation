<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 6, palier 1 : les fichiers des formations. Le fichier envoyé par un
 * créateur (un audio, un PDF, une pièce jointe), la leçon qui le montre et
 * dit s'il se télécharge, les pièces jointes d'une leçon, et l'image d'une
 * formation.
 */
final class Version20261112090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les fichiers des formations : fichiers, pièces jointes, image.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE course_file (kind VARCHAR(20) NOT NULL, name VARCHAR(200) NOT NULL, mime VARCHAR(120) DEFAULT NULL, size BIGINT NOT NULL, duration_ms INT DEFAULT NULL, status VARCHAR(20) NOT NULL, upload_id VARCHAR(255) DEFAULT NULL, created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, created_by_id BINARY(16) DEFAULT NULL, INDEX IDX_443DEB1682D40A1F7B00651C (workspace_id, status), INDEX IDX_443DEB1682D40A1F (workspace_id), INDEX IDX_443DEB16B03A8386 (created_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE lesson_resource (created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, lesson_id BINARY(16) NOT NULL, course_file_id BINARY(16) NOT NULL, UNIQUE INDEX UNIQ_F4D6BE0FCDF801969B087C80 (lesson_id, course_file_id), INDEX IDX_F4D6BE0F82D40A1F (workspace_id), INDEX IDX_F4D6BE0FCDF80196 (lesson_id), INDEX IDX_F4D6BE0F9B087C80 (course_file_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE course_file ADD CONSTRAINT FK_443DEB1682D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE course_file ADD CONSTRAINT FK_443DEB16B03A8386 FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE lesson ADD downloadable TINYINT NOT NULL, ADD course_file_id BINARY(16) DEFAULT NULL, ADD INDEX IDX_F87474F39B087C80 (course_file_id)');
        $this->addSql('ALTER TABLE lesson ADD CONSTRAINT FK_F87474F39B087C80 FOREIGN KEY (course_file_id) REFERENCES course_file (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE lesson_resource ADD CONSTRAINT FK_F4D6BE0F82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE lesson_resource ADD CONSTRAINT FK_F4D6BE0FCDF80196 FOREIGN KEY (lesson_id) REFERENCES lesson (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE lesson_resource ADD CONSTRAINT FK_F4D6BE0F9B087C80 FOREIGN KEY (course_file_id) REFERENCES course_file (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE course ADD image_key VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course DROP image_key');
        $this->addSql('DROP TABLE lesson_resource');
        $this->addSql('ALTER TABLE lesson DROP FOREIGN KEY FK_F87474F39B087C80');
        $this->addSql('ALTER TABLE lesson DROP INDEX IDX_F87474F39B087C80, DROP course_file_id, DROP downloadable');
        $this->addSql('DROP TABLE course_file');
    }
}
