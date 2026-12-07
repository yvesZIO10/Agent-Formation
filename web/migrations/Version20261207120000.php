<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Crédit unifié, PR 4b: the cap of credits the owner sets for a member, over the 30 days of the plan's credits. */
final class Version20261207120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Credit caps per member';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE member_credit_cap (workspace_id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, cap DECIMAL(18,6) NOT NULL, PRIMARY KEY (workspace_id, user_id), CONSTRAINT FK_MEMBER_CREDIT_CAP_WORKSPACE FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE, CONSTRAINT FK_MEMBER_CREDIT_CAP_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE member_credit_cap');
    }
}
