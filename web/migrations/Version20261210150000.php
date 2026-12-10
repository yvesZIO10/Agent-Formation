<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Adds full editorial & modern SEO metadata to `cms_article` (category/rubrique, tags,
 * cover image + alt, author name/role, featured flag, custom SEO title & keywords),
 * enriches existing seeded guides, and seeds 4 additional B2B editorial guides so `/guides`
 * opens as a complete multi-category publication.
 */
final class Version20261210150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add editorial blog/guide columns (category, tags, cover, author, featured, SEO) to cms_article and seed editorial guides';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $columns = [
            'category' => "VARCHAR(64) NOT NULL DEFAULT ''",
            'tags' => "VARCHAR(500) NOT NULL DEFAULT ''",
            'cover_image' => "VARCHAR(500) NOT NULL DEFAULT ''",
            'cover_alt' => "VARCHAR(240) NOT NULL DEFAULT ''",
            'author_name' => "VARCHAR(120) NOT NULL DEFAULT ''",
            'author_role' => "VARCHAR(120) NOT NULL DEFAULT ''",
            'featured' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'seo_title' => "VARCHAR(160) NOT NULL DEFAULT ''",
            'seo_keywords' => "VARCHAR(400) NOT NULL DEFAULT ''",
        ];

        foreach ($columns as $col => $def) {
            $exists = (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
                ['t' => 'cms_article', 'c' => $col],
            );
            if ($exists === 0) {
                $this->addSql("ALTER TABLE cms_article ADD COLUMN {$col} {$def}");
            }
        }

        // Enrich the two initial seeded guides if they don't have editorial metadata yet.
        $this->addSql(<<<'SQL'
            UPDATE cms_article
            SET category = CASE WHEN category = '' THEN 'Méthode & Formation' ELSE category END,
                tags = CASE WHEN tags = '' THEN 'formation logiciel, méthode, PME, tutoriels' ELSE tags END,
                author_name = CASE WHEN author_name = '' THEN 'Équipe DemoBox' ELSE author_name END,
                author_role = CASE WHEN author_role = '' THEN 'Rédaction & Pédagogie' ELSE author_role END,
                featured = 1,
                seo_keywords = CASE WHEN seo_keywords = '' THEN 'former équipe logiciel métier, tutoriel vidéo entreprise, adoption logiciel PME' ELSE seo_keywords END
            WHERE section = 'guides' AND slug = 'former-ses-equipes-a-un-logiciel'
            SQL);

        $this->addSql(<<<'SQL'
            UPDATE cms_article
            SET category = CASE WHEN category = '' THEN 'Conformité & Qualité' ELSE category END,
                tags = CASE WHEN tags = '' THEN 'maintenance, mise à jour, procédures, recertification' ELSE tags END,
                author_name = CASE WHEN author_name = '' THEN 'Équipe DemoBox' ELSE author_name END,
                author_role = CASE WHEN author_role = '' THEN 'Rédaction & Pédagogie' ELSE author_role END,
                seo_keywords = CASE WHEN seo_keywords = '' THEN 'maintenir tutoriels à jour, documentation vivante, recertification logiciel' ELSE seo_keywords END
            WHERE section = 'guides' AND slug = 'garder-ses-tutos-a-jour'
            SQL);

        // Seed 4 additional publication-grade B2B guides (INSERT IGNORE preserves any existing slugs).
        $now = gmdate('Y-m-d H:i:s');
        $extraGuides = [
            [
                'id' => '019b0a10-0001-7000-8000-000000000101',
                'slug' => 'reussir-onboarding-logiciel-nouveaux-collaborateurs',
                'title' => 'Réussir l’onboarding logiciel de ses nouveaux collaborateurs en 7 jours',
                'description' => 'Comment structurer un parcours d’intégration opérationnel sur vos outils internes sans mobiliser vos managers pendant trois semaines.',
                'category' => 'Onboarding',
                'tags' => 'onboarding, intégration, RH, parcours',
                'author_name' => 'Équipe DemoBox',
                'author_role' => 'Rédaction & Pédagogie',
                'published_date' => '2026-12-08',
                'sort_order' => 10,
                'seo_title' => 'Onboarding logiciel en 7 jours : méthode complète pour PME et ETI',
                'seo_keywords' => 'onboarding logiciel entreprise, intégration collaborateur, parcours formation interne',
                'content' => <<<'MD'
## Pourquoi l’onboarding logiciel échoue souvent

Dans la majorité des entreprises, un nouvel arrivant apprend les outils métier « sur le tas », en regardant un collègue partager son écran pendant une heure. Deux semaines plus tard, les mêmes questions reviennent sur les devis, les notes de frais ou les validations comptables.

Le problème ne vient pas du recrutement : il vient de l’absence d’un **parcours court, rejouable et vérifiable** dès le premier jour.

## Le plan d’intégration en 7 jours

### Jours 1 à 2 — Les 5 gestes vitaux

Ne montrez pas l’ensemble du logiciel. Listez uniquement les cinq tâches que le collaborateur doit exécuter dès sa première semaine :

1. Se connecter, sécuriser son accès et paramétrer son profil.
2. Consulter un dossier client ou fournisseur existant.
3. Saisir sa première opération courante sans erreur de champ obligatoire.
4. Savoir où trouver la procédure écrite en cas de doute.
5. Valider un mini-quiz de 5 questions pour confirmer les acquis.

### Jours 3 à 5 — Mise en pratique guidée

Associez chaque capsule courte (2 à 4 minutes) à un **guide interactif pas à pas**. Le collaborateur reproduit la séquence sur un cas réel ou un bac à sable, à son rythme, sans interrompre le reste de l’équipe.

```mermaid
flowchart LR
    A[Jour 1-2 : Capsules clés] --> B[Jour 3-5 : Pratique guidée]
    B --> C[Jour 6 : Mise en situation]
    C --> D[Jour 7 : Validation & Certificat]
```

### Jours 6 à 7 — Autonomie et suivi manager

À la fin de la première semaine, le manager consulte le tableau d’avancement en un coup d’œil : quelles étapes sont acquises, où le collaborateur a hésité, et quel point mérite un débriefing de 15 minutes.

> **Bon réflexe** : créez un parcours par rôle (Commercial, ADV, Comptable, Support) plutôt qu’un catalogue générique de 40 vidéos.

## Les indicateurs qui prouvent que l’onboarding fonctionne

| Indicateur | Avant parcours structuré | Avec DemoBox |
| --- | --- | --- |
| Temps avant première tâche autonome | 3 à 4 semaines | 5 à 7 jours |
| Sollicitations répétitives des managers | Quotidiennes | Divisées par 3 |
| Traçabilité des acquis par rôle | Aucune | 100 % horodatée |

## À retenir

Un bon onboarding logiciel ne cherche pas à tout expliquer le premier jour : il sécurise les gestes critiques, laisse une trace consultable à tout moment et libère vos équipes seniors.
MD,
            ],
            [
                'id' => '019b0a10-0002-7000-8000-000000000102',
                'slug' => 'deployer-erp-sage-odoo-formation-equipes',
                'title' => 'Déployer un ERP (Sage, Odoo, SAP) sans perdre l’adhésion de vos équipes',
                'description' => 'La feuille de route terrain pour former comptables, commerciaux et opérateurs lors d’une migration ou d’une montée de version ERP.',
                'category' => 'ERP & Logiciels',
                'tags' => 'ERP, Sage, Odoo, migration, conduite du changement',
                'author_name' => 'Équipe DemoBox',
                'author_role' => 'Conseil Déploiement',
                'published_date' => '2026-12-04',
                'sort_order' => 20,
                'seo_title' => 'Formation ERP (Sage, Odoo, SAP) : réussir l’adoption par vos équipes',
                'seo_keywords' => 'formation ERP, déploiement Sage, formation Odoo, adoption logiciel comptable',
                'content' => <<<'MD'
## Le vrai risque d’un projet ERP n’est pas technique

Les intégrateurs livrent la base de données, les droits utilisateurs et les écritures de reprise. Pourtant, le lendemain de la bascule en production, les blocages s’accumulent : factures saisies sur le mauvais journal, stocks non rapprochés, retours sur Excel « en attendant ».

Dans 8 cas sur 10, le frein est humain : les utilisateurs ont assisté à une journée de formation trois semaines trop tôt, sans support concret au moment où ils doivent réellement cliquer.

## Découper la formation par processus métier

Oubliez les formations par menu (« Module Achats », « Module Ventes »). Vos équipes pensent en **opérations quotidiennes** :

- **Comptabilité** : saisir une facture fournisseur, lettrer un compte, préparer un rapprochement bancaire.
- **Administration des ventes** : transformer un devis en commande, émettre un avoir, relancer un impayé.
- **Logistique & Stocks** : réceptionner un bon de livraison, lancer un inventaire tournant.

## Filmer dans votre vrai environnement paramétré

Les tutoriels génériques de l’éditeur ne montrent jamais vos plans comptables, vos champs personnalisés ni vos règles de validation internes. En filmant directement vos écrans paramétrés, chaque salarié reconnaît immédiatement son poste de travail.

> **Astuce déploiement** : publiez les 10 procédures les plus fréquentes 48 heures avant la bascule, puis complétez chaque semaine à partir des vraies questions reçues par le support interne.

## Gérer les montées de version sans repartir de zéro

Lorsqu’une mise à jour modifie un écran ou ajoute un champ réglementaire, identifiez uniquement les procédures impactées, refilmez la séquence concernée et déclenchez une **recertification ciblée** pour les rôles concernés.
MD,
            ],
            [
                'id' => '019b0a10-0003-7000-8000-000000000103',
                'slug' => 'transformer-sop-procedures-internes-base-vivante',
                'title' => 'Transformer vos SOP et procédures internes en base de connaissances vivante',
                'description' => 'Comment sortir des fichiers Word dispersés dans des dossiers partagés et rendre vos procédures réellement consultées et appliquées.',
                'category' => 'Conformité & Qualité',
                'tags' => 'SOP, procédures, qualité, ISO, base de connaissances',
                'author_name' => 'Équipe DemoBox',
                'author_role' => 'Qualité & Opérations',
                'published_date' => '2026-11-29',
                'sort_order' => 30,
                'seo_title' => 'SOP et procédures internes : bâtir une base de connaissances vivante',
                'seo_keywords' => 'SOP Studio, procédures internes entreprise, documentation qualité ISO, base de connaissances',
                'content' => <<<'MD'
## Le syndrome du classeur qualité que personne n’ouvre

Toutes les organisations matures ont rédigé des procédures : fichiers PDF stockés sur un serveur, documents Word nommés `Procedure_Facturation_v4_FINAL2.docx`, captures d’écran datant d’il y a deux ans.

Le résultat est prévisible : en cas d’audit ou d’urgence opérationnelle, personne ne sait quelle version fait foi.

## Les 4 règles d’une SOP réellement utilisée

1. **Une procédure = une tâche précise** : visez un document lisible en 3 minutes plutôt qu’un manuel de 60 pages.
2. **Versionnage clair et validation explicite** : chaque publication crée une version datée et traçable, sans écraser l’historique.
3. **Affectation par rôle métier** : un opérateur ne voit que les procédures qui concernent son poste.
4. **Pont direct entre l’écrit et la vidéo** : une SOP peut devenir en un clic un tutoriel filmé, un cours complet avec quiz ou un agent vocal d’assistance.

## Relier documentation et preuve de conformité

Dans les secteurs réglementés (finance, santé, industrie, ISO 9001), écrire la procédure ne suffit pas : il faut prouver que les équipes concernées en ont pris connaissance et maîtrisent les changements.

Avec le suivi des lectures, des quiz et des certificats vérifiables, votre documentation cesse d’être un coût administratif et devient un véritable filet de sécurité opérationnel.
MD,
            ],
            [
                'id' => '019b0a10-0004-7000-8000-000000000104',
                'slug' => 'agents-live-demos-produit-24-7-equipes-commerciales',
                'title' => 'Agents Live 24/7 : comment automatiser vos démonstrations logiciel sans perdre l’humain',
                'description' => 'Offrez à vos prospects et clients une démonstration interactive guidée par la voix à toute heure, et concentrez vos commerciaux sur les dossiers complexes.',
                'category' => 'Produit & IA',
                'tags' => 'Agents Live, démonstration, avant-vente, IA vocale',
                'author_name' => 'Équipe DemoBox',
                'author_role' => 'Produit & Innovation',
                'published_date' => '2026-11-22',
                'sort_order' => 40,
                'seo_title' => 'Agents Live 24/7 : automatiser les démonstrations logiciel avec l’IA',
                'seo_keywords' => 'agent live démonstration, démo logiciel 24/7, avant-vente automatisée, DemoBox',
                'content' => <<<'MD'
## Pourquoi vos prospects attendent une réponse immédiate

Quand un décideur découvre votre logiciel un mardi soir ou depuis un autre fuseau horaire, lui proposer un créneau de démonstration cinq jours plus tard crée une friction majeure. La moitié des demandes refroidissent avant même le premier rendez-vous.

## Ce qu’un Agent Live DemoBox fait différemment

Un Agent Live ne se contente pas d’un chatbot texte : il **pilote la démonstration en direct**, répond aux questions à l’oral dans un français naturel et s’appuie strictement sur votre base de connaissances validée.

- **Disponible 24 h/24 et 7 j/7** sur une page dédiée ou intégrée à votre site.
- **Fidèle à votre discours produit** grâce aux règles de cadrage et aux sources vérifiées.
- **Compte-rendu exploitable** pour votre équipe commerciale dès la fin de la session.

## Quand garder l’humain au centre

L’Agent Live qualifie, montre le cœur du produit et répond aux 80 % de questions récurrentes. Vos ingénieurs avant-vente et commerciaux interviennent ensuite sur les sujets à forte valeur ajoutée : architecture spécifique, sécurité, déploiement multi-filiales et négociation.
MD,
            ],
        ];

        foreach ($extraGuides as $g) {
            $this->addSql(
                'INSERT IGNORE INTO cms_article
                    (id, section, slug, title, description, content, status, sort_order, published_date, created_at, updated_at, category, tags, cover_image, cover_alt, author_name, author_role, featured, seo_title, seo_keywords)
                 VALUES
                    (:id, \'guides\', :slug, :title, :description, :content, \'published\', :sort_order, :published_date, :created_at, :updated_at, :category, :tags, \'\', \'\', :author_name, :author_role, 0, :seo_title, :seo_keywords)',
                [
                    'id' => $g['id'],
                    'slug' => $g['slug'],
                    'title' => $g['title'],
                    'description' => $g['description'],
                    'content' => $g['content'],
                    'sort_order' => $g['sort_order'],
                    'published_date' => $g['published_date'],
                    'created_at' => $now,
                    'updated_at' => $now,
                    'category' => $g['category'],
                    'tags' => $g['tags'],
                    'author_name' => $g['author_name'],
                    'author_role' => $g['author_role'],
                    'seo_title' => $g['seo_title'],
                    'seo_keywords' => $g['seo_keywords'],
                ],
            );
        }
    }

    public function down(Schema $schema): void
    {
        // Keep columns on down to avoid destructive data loss in staging/prod.
    }
}
