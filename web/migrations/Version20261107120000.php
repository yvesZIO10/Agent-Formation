<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 3, étape 3 : les versions du scénario d'une demande, gardées pour le canevas. */
final class Version20261107120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Versions du scénario.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE training_request_scenario (number INT NOT NULL, scenario JSON NOT NULL, source VARCHAR(16) NOT NULL, rehearsal VARCHAR(16) NOT NULL, created_at DATETIME NOT NULL, id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, training_request_id BINARY(16) NOT NULL, author_id BINARY(16) DEFAULT NULL, UNIQUE INDEX UNIQ_7ADE9660F8C002C396901F54 (training_request_id, number), INDEX IDX_7ADE966082D40A1F (workspace_id), INDEX IDX_7ADE9660F8C002C3 (training_request_id), INDEX IDX_7ADE9660F675F31B (author_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE training_request_scenario ADD CONSTRAINT FK_7ADE966082D40A1F FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE training_request_scenario ADD CONSTRAINT FK_7ADE9660F8C002C3 FOREIGN KEY (training_request_id) REFERENCES training_request (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE training_request_scenario ADD CONSTRAINT FK_7ADE9660F675F31B FOREIGN KEY (author_id) REFERENCES user (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE training_request ADD current_scenario_id BINARY(16) DEFAULT NULL');
        $this->addSql('ALTER TABLE training_request ADD CONSTRAINT FK_E6A91F915E9AE206 FOREIGN KEY (current_scenario_id) REFERENCES training_request_scenario (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_E6A91F915E9AE206 ON training_request (current_scenario_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE training_request DROP FOREIGN KEY FK_E6A91F915E9AE206');
        $this->addSql('DROP INDEX IDX_E6A91F915E9AE206 ON training_request');
        $this->addSql('ALTER TABLE training_request DROP current_scenario_id');
        $this->addSql('ALTER TABLE training_request_scenario DROP FOREIGN KEY FK_7ADE966082D40A1F');
        $this->addSql('ALTER TABLE training_request_scenario DROP FOREIGN KEY FK_7ADE9660F8C002C3');
        $this->addSql('ALTER TABLE training_request_scenario DROP FOREIGN KEY FK_7ADE9660F675F31B');
        $this->addSql('DROP TABLE training_request_scenario');
    }
}
