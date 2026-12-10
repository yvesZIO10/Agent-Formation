<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Enriches existing seeded Help Centre (`/aide`) and What's New (`/nouveautes`) articles
 * with sensible initial rubriques/release types and author metadata (only where empty,
 * never overwriting admin edits).
 */
final class Version20261210160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Populate default categories and author metadata for seeded aide and nouveautes CMS articles';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $aideCategories = [
            'installer-l-agent' => ['Démarrage', 'agent, installation, Windows'],
            'appairer-un-poste' => ['Démarrage', 'appairage, poste, sécurité'],
            'filmer-un-premier-tuto' => ['Capture & Production', 'capture, tutoriel, vidéo'],
            'capture-cloud' => ['Capture & Production', 'cloud, navigateur, SaaS'],
            'publier-une-formation' => ['Formation & Équipes', 'cours, publication, quiz'],
            'inviter-vos-equipes' => ['Formation & Équipes', 'membres, rôles, invitations'],
            'copilote-in-the-flow' => ['IA & Intégrations', 'copilote, IA, assistance'],
            'serveur-mcp' => ['IA & Intégrations', 'MCP, intégration, API'],
        ];

        foreach ($aideCategories as $slug => [$cat, $tags]) {
            $this->addSql(
                "UPDATE cms_article
                 SET category = CASE WHEN category = '' THEN :cat ELSE category END,
                     tags = CASE WHEN tags = '' THEN :tags ELSE tags END,
                     author_name = CASE WHEN author_name = '' THEN 'Équipe DemoBox' ELSE author_name END,
                     author_role = CASE WHEN author_role = '' THEN 'Support & Documentation' ELSE author_role END
                 WHERE section = 'aide' AND slug = :slug",
                ['cat' => $cat, 'tags' => $tags, 'slug' => $slug],
            );
        }

        $nouveautesCategories = [
            '2026-12-08-suite-2027' => ['Nouveauté', 'plateforme, studio, agents live', 1],
            '2026-12-05-site' => ['Amélioration', 'site vitrine, ergonomie', 0],
            '2026-12-03-capsules' => ['Nouveauté', 'capsules, vidéo, voix off', 0],
            '2026-11-26-mise-a-jour-par-chapitre' => ['Amélioration', 'maintenance, chapitres, recertification', 0],
            '2026-11-25-agent-autonome' => ['IA & Voix', 'agent autonome, capture, IA', 0],
            '2026-11-18-assistant-des-apprenants' => ['IA & Voix', 'assistant, apprenants, Q&A', 0],
        ];

        foreach ($nouveautesCategories as $slug => [$cat, $tags, $featured]) {
            $this->addSql(
                "UPDATE cms_article
                 SET category = CASE WHEN category = '' THEN :cat ELSE category END,
                     tags = CASE WHEN tags = '' THEN :tags ELSE tags END,
                     featured = CASE WHEN featured = 0 THEN :featured ELSE featured END,
                     author_name = CASE WHEN author_name = '' THEN 'Équipe DemoBox' ELSE author_name END,
                     author_role = CASE WHEN author_role = '' THEN 'Produit' ELSE author_role END
                 WHERE section = 'nouveautes' AND slug = :slug",
                ['cat' => $cat, 'tags' => $tags, 'featured' => $featured, 'slug' => $slug],
            );
        }
    }

    public function down(Schema $schema): void
    {
        // Non-destructive enrichment migration.
    }
}
