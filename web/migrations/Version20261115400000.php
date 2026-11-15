<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 6, palier 4, PR 4 : les relances, leur réglage par entreprise et l'historique de chaque envoi. */
final class Version20261115400000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les relances des attributions obligatoires.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE reminder_rule (workspace_id BINARY(16) NOT NULL, enabled TINYINT NOT NULL, days_before VARCHAR(64) NOT NULL, days_after VARCHAR(64) NOT NULL, subject_before VARCHAR(255) NOT NULL, body_before TEXT NOT NULL, subject_after VARCHAR(255) NOT NULL, body_after TEXT NOT NULL, last_run_on DATE DEFAULT NULL, updated_at BIGINT NOT NULL, PRIMARY KEY (workspace_id), CONSTRAINT fk_reminder_rule_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE reminder_log (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, name VARCHAR(255) NOT NULL, email VARCHAR(255) NOT NULL, item_kind VARCHAR(6) NOT NULL, item_id BINARY(16) NOT NULL, title VARCHAR(255) NOT NULL, due_on DATE NOT NULL, moment VARCHAR(6) NOT NULL, days SMALLINT NOT NULL, sent_at BIGINT NOT NULL, failed TINYINT NOT NULL, PRIMARY KEY (id), UNIQUE INDEX uniq_reminder_log_once (user_id, item_id, due_on, moment, days), INDEX idx_reminder_log_workspace (workspace_id, sent_at), CONSTRAINT fk_reminder_log_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE, CONSTRAINT fk_reminder_log_user FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE reminder_log');
        $this->addSql('DROP TABLE reminder_rule');
    }
}
