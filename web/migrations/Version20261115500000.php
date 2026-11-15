<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Lot 6, palier 4, PR 5 : les attestations, et le modèle de chaque entreprise. */
final class Version20261115500000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Les attestations des formations et des parcours terminés.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE certificate_template (workspace_id BINARY(16) NOT NULL, title VARCHAR(120) NOT NULL, sentence VARCHAR(255) NOT NULL, signer_name VARCHAR(120) NOT NULL, signer_role VARCHAR(120) NOT NULL, updated_at BIGINT NOT NULL, PRIMARY KEY (workspace_id), CONSTRAINT fk_certificate_template_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE certificate (id BINARY(16) NOT NULL, workspace_id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, item_kind VARCHAR(6) NOT NULL, item_id BINARY(16) NOT NULL, code VARCHAR(14) NOT NULL, name VARCHAR(255) NOT NULL, title VARCHAR(255) NOT NULL, completed_on DATE NOT NULL, issued_at BIGINT NOT NULL, template JSON NOT NULL, pdf VARCHAR(8) NOT NULL, attempts SMALLINT NOT NULL DEFAULT 0, updated_at DATETIME NOT NULL, revoked_at BIGINT DEFAULT NULL, revoked_by VARCHAR(255) DEFAULT NULL, revoked_reason VARCHAR(500) DEFAULT NULL, PRIMARY KEY (id), UNIQUE INDEX uniq_certificate_code (code), UNIQUE INDEX uniq_certificate_once (user_id, item_kind, item_id), INDEX idx_certificate_workspace (workspace_id, issued_at), INDEX idx_certificate_pdf (pdf, updated_at), CONSTRAINT fk_certificate_workspace FOREIGN KEY (workspace_id) REFERENCES workspace (id) ON DELETE CASCADE, CONSTRAINT fk_certificate_user FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE certificate');
        $this->addSql('DROP TABLE certificate_template');
    }
}
