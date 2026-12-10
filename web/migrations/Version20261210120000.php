<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Creates the showcase CMS tables:
 * - `cms_article` for Help Centre (`/aide`), Guides (`/guides`) and What's New (`/nouveautes`)
 * - `contact_message` for incoming public `/contact` submissions managed from `/admin/contacts`
 */
final class Version20261210120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create cms_article and contact_message tables for the showcase CMS and Contact inbox';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS cms_article (
                id CHAR(36) NOT NULL,
                section VARCHAR(32) NOT NULL,
                slug VARCHAR(160) NOT NULL,
                title VARCHAR(240) NOT NULL,
                description VARCHAR(500) NOT NULL DEFAULT '',
                content LONGTEXT NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'draft',
                sort_order INT NOT NULL DEFAULT 100,
                published_date VARCHAR(10) NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uniq_cms_article_section_slug (section, slug),
                INDEX idx_cms_article_section_status (section, status, sort_order)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE IF NOT EXISTS contact_message (
                id CHAR(36) NOT NULL,
                topic VARCHAR(32) NOT NULL DEFAULT 'other',
                name VARCHAR(120) NOT NULL,
                company VARCHAR(160) NOT NULL DEFAULT '',
                email VARCHAR(190) NOT NULL,
                phone VARCHAR(40) NOT NULL DEFAULT '',
                team_size VARCHAR(40) NOT NULL DEFAULT '',
                software VARCHAR(160) NOT NULL DEFAULT '',
                message TEXT NOT NULL,
                status VARCHAR(24) NOT NULL DEFAULT 'new',
                admin_notes TEXT NOT NULL,
                replied_at DATETIME NULL DEFAULT NULL,
                last_reply_subject VARCHAR(240) NULL DEFAULT NULL,
                last_reply_body TEXT NULL DEFAULT NULL,
                email_delivered TINYINT(1) NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                INDEX idx_contact_message_status_created (status, created_at)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS cms_article');
        $this->addSql('DROP TABLE IF EXISTS contact_message');
    }
}
