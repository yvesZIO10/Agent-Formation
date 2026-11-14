<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 6, palier 4, PR 2 : les attributions, qui les a reçues, et la cloche. */
final class Version20261115200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les attributions, leurs avis, et les notifications de la cloche.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE assignment (target VARCHAR(10) NOT NULL, due_on DATE DEFAULT NULL, mandatory TINYINT NOT NULL, created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, course_id BINARY(16) DEFAULT NULL, path_id BINARY(16) DEFAULT NULL, user_id BINARY(16) DEFAULT NULL, team_id BINARY(16) DEFAULT NULL, assigned_by_id BINARY(16) DEFAULT NULL, INDEX IDX_30C544BA82D40A1F8B8E8428 (workspace_id, created_at), INDEX IDX_30C544BA82D40A1F (workspace_id), INDEX IDX_30C544BA591CC992 (course_id), INDEX IDX_30C544BAD96C566B (path_id), INDEX IDX_30C544BAA76ED395 (user_id), INDEX IDX_30C544BA296CD8AE (team_id), INDEX IDX_30C544BA6E6F1246 (assigned_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE assignment_notice (created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, assignment_id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, UNIQUE INDEX UNIQ_702C65DFD19302F8A76ED395 (assignment_id, user_id), INDEX IDX_702C65DF82D40A1F (workspace_id), INDEX IDX_702C65DFD19302F8 (assignment_id), INDEX IDX_702C65DFA76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE assignment ADD CONSTRAINT FK_30C544BA82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE assignment ADD CONSTRAINT FK_30C544BA591CC992 FOREIGN KEY (course_id) REFERENCES course (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE assignment ADD CONSTRAINT FK_30C544BAD96C566B FOREIGN KEY (path_id) REFERENCES learning_path (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE assignment ADD CONSTRAINT FK_30C544BAA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE assignment ADD CONSTRAINT FK_30C544BA296CD8AE FOREIGN KEY (team_id) REFERENCES team (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE assignment ADD CONSTRAINT FK_30C544BA6E6F1246 FOREIGN KEY (assigned_by_id) REFERENCES user (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE assignment_notice ADD CONSTRAINT FK_702C65DF82D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE assignment_notice ADD CONSTRAINT FK_702C65DFD19302F8 FOREIGN KEY (assignment_id) REFERENCES assignment (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE assignment_notice ADD CONSTRAINT FK_702C65DFA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        // The bell (Notifications::addTo), written but never created until now.
        $this->addSql('CREATE TABLE IF NOT EXISTS notification (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, kind VARCHAR(32) NOT NULL, title VARCHAR(255) NOT NULL, body VARCHAR(500) DEFAULT NULL, href VARCHAR(512) NOT NULL, created_at BIGINT NOT NULL, read_at BIGINT DEFAULT NULL, INDEX idx_notification_recipient (user_id, workspace_id, created_at), INDEX IDX_BF5476CA82D40A1F (workspace_id), PRIMARY KEY (id), CONSTRAINT fk_notification_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE, CONSTRAINT fk_notification_user FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE assignment_notice');
        $this->addSql('DROP TABLE assignment');
        $this->addSql('DROP TABLE notification');
    }
}
