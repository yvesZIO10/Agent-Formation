<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 3 : les dossiers du créateur, pour ranger ses fils. */
final class Version20261106150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Dossiers de conversations.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE conversation_folder (name VARCHAR(100) NOT NULL, created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, owner_id BINARY(16) NOT NULL, INDEX IDX_DE6EB30D82D40A1F7E3C61F9 (workspace_id, owner_id), INDEX IDX_DE6EB30D82D40A1F (workspace_id), INDEX IDX_DE6EB30D7E3C61F9 (owner_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE conversation_folder ADD CONSTRAINT FK_DE6EB30D82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE conversation_folder ADD CONSTRAINT FK_DE6EB30D7E3C61F9 FOREIGN KEY (owner_id) REFERENCES user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE conversation ADD folder_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE conversation ADD CONSTRAINT FK_8A8E26E9162CB942 FOREIGN KEY (folder_id) REFERENCES conversation_folder (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_8A8E26E9162CB942 ON conversation (folder_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation DROP FOREIGN KEY FK_8A8E26E9162CB942');
        $this->addSql('DROP INDEX IDX_8A8E26E9162CB942 ON conversation');
        $this->addSql('ALTER TABLE conversation DROP folder_id');
        $this->addSql('DROP TABLE conversation_folder');
    }
}
