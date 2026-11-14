<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 6, palier 4, PR 1 : les parcours, des formations dans un ordre. */
final class Version20261115100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les parcours et leurs formations.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE learning_path (title VARCHAR(120) NOT NULL, description LONGTEXT DEFAULT NULL, ordered TINYINT DEFAULT 0 NOT NULL, status VARCHAR(20) NOT NULL, published_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, created_by_id BINARY(16) DEFAULT NULL, INDEX IDX_4D04C79782D40A1F7B00651C (workspace_id, status), INDEX IDX_4D04C79782D40A1F (workspace_id), INDEX IDX_4D04C797B03A8386 (created_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE learning_path_item (position INT NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, path_id BINARY(16) NOT NULL, course_id BINARY(16) NOT NULL, UNIQUE INDEX UNIQ_885CE12ED96C566B591CC992 (path_id, course_id), INDEX IDX_885CE12E82D40A1F (workspace_id), INDEX IDX_885CE12ED96C566B (path_id), INDEX IDX_885CE12E591CC992 (course_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE learning_path ADD CONSTRAINT FK_4D04C79782D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE learning_path ADD CONSTRAINT FK_4D04C797B03A8386 FOREIGN KEY (created_by_id) REFERENCES user (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE learning_path_item ADD CONSTRAINT FK_885CE12E82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE learning_path_item ADD CONSTRAINT FK_885CE12ED96C566B FOREIGN KEY (path_id) REFERENCES learning_path (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE learning_path_item ADD CONSTRAINT FK_885CE12E591CC992 FOREIGN KEY (course_id) REFERENCES course (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE learning_path_item');
        $this->addSql('DROP TABLE learning_path');
    }
}
