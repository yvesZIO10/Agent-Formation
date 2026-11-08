<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 3, étape 4 (D) : les documents du canevas et leurs versions. */
final class Version20261108190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Documents de la conversation.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE conversation_document (title VARCHAR(255) NOT NULL, version INT NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, conversation_id BINARY(16) NOT NULL, INDEX IDX_3827356682D40A1F (workspace_id), INDEX IDX_382735669AC0396 (conversation_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE conversation_document_version (number INT NOT NULL, content LONGTEXT NOT NULL, source VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, document_id BINARY(16) NOT NULL, UNIQUE INDEX UNIQ_AC73D7BEC33F783796901F54 (document_id, number), INDEX IDX_AC73D7BE82D40A1F (workspace_id), INDEX IDX_AC73D7BEC33F7837 (document_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE conversation_document ADD CONSTRAINT FK_3827356682D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE conversation_document ADD CONSTRAINT FK_382735669AC0396 FOREIGN KEY (conversation_id) REFERENCES conversation (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE conversation_document_version ADD CONSTRAINT FK_AC73D7BE82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE conversation_document_version ADD CONSTRAINT FK_AC73D7BEC33F7837 FOREIGN KEY (document_id) REFERENCES conversation_document (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE conversation_document_version DROP FOREIGN KEY FK_AC73D7BEC33F7837');
        $this->addSql('ALTER TABLE conversation_document_version DROP FOREIGN KEY FK_AC73D7BE82D40A1F');
        $this->addSql('ALTER TABLE conversation_document DROP FOREIGN KEY FK_382735669AC0396');
        $this->addSql('ALTER TABLE conversation_document DROP FOREIGN KEY FK_3827356682D40A1F');
        $this->addSql('DROP TABLE conversation_document_version');
        $this->addSql('DROP TABLE conversation_document');
    }
}
