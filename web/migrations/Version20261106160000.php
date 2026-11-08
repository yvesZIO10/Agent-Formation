<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 3 : les fichiers déposés dans un fil, de tout format. */
final class Version20261106160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Fichiers joints aux conversations.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE conversation_attachment (name VARCHAR(255) NOT NULL, media_type VARCHAR(127) NOT NULL, kind VARCHAR(16) NOT NULL, size INT NOT NULL, text LONGTEXT DEFAULT NULL, created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, conversation_id BINARY(16) NOT NULL, message_id BINARY(16) DEFAULT NULL, file_id BINARY(16) NOT NULL, INDEX IDX_684385B982D40A1F (workspace_id), INDEX IDX_684385B99AC0396 (conversation_id), INDEX IDX_684385B9537A1329 (message_id), INDEX IDX_684385B993CB796C (file_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE conversation_attachment ADD CONSTRAINT FK_684385B982D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE conversation_attachment ADD CONSTRAINT FK_684385B99AC0396 FOREIGN KEY (conversation_id) REFERENCES conversation (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE conversation_attachment ADD CONSTRAINT FK_684385B9537A1329 FOREIGN KEY (message_id) REFERENCES conversation_message (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE conversation_attachment ADD CONSTRAINT FK_684385B993CB796C FOREIGN KEY (file_id) REFERENCES file (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE conversation_attachment');
    }
}
