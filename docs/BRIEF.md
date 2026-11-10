# Brief technique — Agent de formation aux logiciels internes (nom de code à définir)

> Document destiné à Claude Code. Il décrit le produit à construire, son fonctionnement, son architecture et l'ordre de construction. Lis-le en entier avant de proposer quoi que ce soit. Ne commence pas à coder avant d'avoir terminé l'étape 0 (test de faisabilité de l'agent) et la lecture d'Avatawork (section 7).

---

## 1. Le produit en une phrase

Un SaaS de formation aux logiciels internes. Chaque entreprise crée son compte, ajoute ses équipes et installe un **agent d'enregistrement** sur un poste. L'agent pilote lui-même le logiciel, l'enregistre, fait le montage, ajoute la voix off et le guide écrit. La plateforme **héberge** les formations et les diffuse aux salariés sous forme de parcours, avec quiz et suivi. Quand le logiciel change de version, l'agent refait les vidéos concernées.

Tout se pilote **en conversation**, comme avec Claude ou ChatGPT. Le créateur dirige l'agent dans un fil de discussion unique, et les salariés posent leurs questions à un assistant qui répond à partir des formations de l'entreprise. Une règle structure le produit : **la conversation sert à décider, l'exécution devant la caméra reste rejouable**.

## 2. Le problème et la valeur

- Chaque nouvelle recrue doit apprendre les logiciels de l'entreprise : ERP, paie, comptabilité, gestion commerciale, outils métiers internes.
- Aujourd'hui, ça repose sur un collègue qui explique ou sur des tutos faits à la main, faux dès la première mise à jour.
- Les outils existants capturent le web et, pour plusieurs, le bureau. Mais un humain doit exécuter la tâche devant la caméra et la refaire quand le logiciel change. Guidde, Scribe et Tella ont une application de bureau, et Trupeer filme une fenêtre ou un écran. Seul Tella Auto Capture exécute seul, et uniquement sur des applications web accessibles en ligne. Aucun de ces produits ne documente à ce jour un agent qui pilote un logiciel de bureau, le filme et refait les passages touchés à chaque version.
- Le produit couvre aussi les **applications web**, car c'est le standard du marché. Ses différences s'ajoutent à ce standard, elles ne le remplacent pas.

La valeur vendue n'est pas un enregistreur. C'est **« tous mes logiciels internes documentés en vidéo, diffusés à mes équipes, et toujours à jour »**.

Trois différenciateurs à respecter dans toutes les décisions techniques :
1. **Il exécute à la place de l'expert** : il pilote seul les applications web, ainsi que les applications de bureau (Windows en priorité), les logiciels anciens et les outils internes, sans mobiliser personne devant la caméra.
2. **Il se met à jour tout seul** quand le logiciel change.
3. **Les captures brutes restent sur le poste du client** : seules les images nécessaires à l'agent partent vers le fournisseur du modèle, et les aperçus à relire passent par un dépôt temporaire chiffré, supprimé après validation. Les contenus finaux validés montent sur la plateforme.

## 3. Les utilisateurs

| Rôle | Ce qu'il fait |
|---|---|
| **Propriétaire** | Crée le compte entreprise, choisit et paie l'abonnement, nomme les admins |
| **Admin** | Configure le compte, crée les équipes, invite les membres, installe et rattache les postes d'enregistrement, déclare les logiciels couverts |
| **Créateur** (responsable formation, RH, SI) | Demande des formations, valide les scénarios, relit les vidéos, publie, organise les parcours, suit les résultats |
| **Apprenant** (salarié) | Suit ses parcours, regarde les vidéos, répond aux quiz, obtient ses attestations |
| **Super-admin** (moi, l'éditeur) | Gère les plans, les entreprises clientes, la supervision et le support |

## 4. Périmètre

**Dans le produit**
- SaaS multi-entreprise : inscription, compte entreprise, équipes, invitations, rôles, configuration, abonnement
- Agent de bureau qui pilote une application web ou un logiciel de bureau, et l'enregistre
- Montage automatique, voix off, sous-titres, guide écrit pas à pas
- **Hébergement et diffusion des vidéos par la plateforme**, en streaming, avec accès réservé aux salariés de l'entreprise
- Modules e-learning : catalogue, parcours, quiz, attestations, suivi, relances, liens de partage
- Détection des changements de version et ré-enregistrement
- **Agent conversationnel du créateur** : un fil de discussion unique pour demander, construire, corriger, suivre et maintenir les formations
- **Assistant des apprenants** : répond aux questions des salariés sur leurs logiciels à partir des guides et scénarios de l'entreprise, et renvoie au bon chapitre de la bonne vidéo
- Déploiement entièrement dockerisé
- **Toutes les fonctions complémentaires de la section 13.** Elles font partie du produit cible. C'est le fondateur qui décide de leur ordre d'implémentation.

**Hors produit (ne pas construire)**
- Démo commerciale en direct
- Enregistreur grand public (OpenScreen le fait déjà)
- Fonctions de LMS généraliste : vente de cours, formateurs externes, classes virtuelles, forums, import SCORM

## 5. Les modes de l'agent

| Mode | Sortie |
|---|---|
| **Tuto** | Une tâche, 1 à 3 minutes, voix off et sous-titres |
| **Parcours** | Plusieurs chapitres pour un poste donné, avec quiz |
| **Procédure** | Vidéo et guide écrit pas à pas avec captures, exportable en PDF |
| **Nouveautés de version** | Ce qui a changé et la nouvelle façon de faire |

## 6. Parcours complet

### Mise en place du compte (SaaS)
1. **Inscription.** Le propriétaire crée le compte entreprise, choisit un plan et paie.
2. **Configuration.** L'admin renseigne le nom, le logo et les couleurs (affichés aux apprenants), la langue par défaut et les règles de relance.
3. **Équipes.** L'admin crée les équipes (Comptabilité, Ventes, Logistique…), invite les membres par e-mail ou import CSV et leur attribue un rôle.
4. **Poste d'enregistrement.** L'admin génère un code d'appairage, installe l'agent sur un poste et le rattache au compte.
5. **Logiciels.** L'admin déclare chaque logiciel couvert (nom, version) et fournit un **environnement de test** : une société fictive, une base de démonstration ou un compte bac à sable. L'agent ne travaille jamais sur des données de production par défaut.

### Production d'une formation
Toute la production se déroule dans le **fil de conversation du créateur**, sur la plateforme. Les étapes ci-dessous en sont les jalons.

6. **Demande.** Le créateur écrit ce qu'il veut (« Saisir une facture fournisseur dans Sage ») ou dépose une procédure existante (texte, PDF, Word).
7. **Scénario.** L'agent explore le logiciel et propose un scénario dans la conversation : étapes, écrans attendus, données utilisées, texte de la voix off, avec les captures de chaque étape. Le créateur le corrige en langage naturel (« ajoute l'étape de validation », « utilise le fournisseur Dupont ») jusqu'à le valider.
8. **Répétition.** L'agent exécute le scénario sans enregistrer pour vérifier que chaque étape fonctionne, puis remet le logiciel dans son état de départ.
9. **Enregistrement.** L'agent rejoue le scénario pendant qu'OpenScreen enregistre, avec des gestes naturels : la vidéo doit donner l'impression d'un collègue qui montre le logiciel.
10. **Montage.** Une seule prise continue : le début et la fin sont coupés, les attentes de l'agent sont accélérées et jamais retirées au milieu. Zooms sur les clics, floutage des zones sensibles, voix off, sous-titres, chapitres.
11. **Guide écrit.** Généré à partir du scénario et des captures de chaque étape.
12. **Relecture.** Le créateur regarde, demande des corrections en langage naturel (« ralentis l'étape 3 », « refais la voix off plus courte ») et valide.
13. **Envoi.** La vidéo finale, les sous-titres, les chapitres et le guide sont envoyés sur la plateforme. La plateforme les prépare pour le streaming.

### Diffusion
14. **Publication.** Le créateur range la vidéo dans un ou plusieurs parcours, ajoute ou génère un quiz, puis attribue le parcours à des équipes ou à des personnes, avec une échéance.
15. **Apprentissage.** L'apprenant reçoit une invitation, suit son parcours (vidéos, guides, quiz) et obtient une attestation à la fin.
16. **Suivi.** Le créateur voit l'avancement par équipe et par personne. Les relances partent automatiquement avant l'échéance.
17. **Questions des apprenants.** À tout moment, un salarié pose sa question à l'assistant (« Comment j'annule une facture déjà validée ? »). L'assistant répond à partir des contenus de son entreprise et ouvre la vidéo au bon chapitre. Les questions sans réponse remontent au créateur comme idées de nouvelles formations.

### Maintenance
18. **Mise à jour.** À chaque nouvelle version du logiciel (déclarée par l'admin ou détectée), l'agent rejoue tous les scénarios, repère les étapes dont l'écran a changé, refait uniquement les chapitres concernés et les soumet en relecture. Les parcours publiés gardent l'ancienne version jusqu'à la validation de la nouvelle.

## 7. Architecture

### Cinq composants

1. **Agent de bureau** (fork d'OpenScreen) : capture, montage, export, et la boucle de l'agent qui pilote le logiciel.
2. **Application SaaS** : comptes, équipes, abonnements, logiciels, postes, scénarios, catalogue, parcours, quiz, suivi, lecteur.
3. **Couche conversationnelle** : l'agent du créateur et l'assistant des apprenants.
4. **Chaîne média** : réception des vidéos, préparation pour le streaming, stockage, diffusion sécurisée.
5. **API agent** : appairage des postes, envoi des contenus, échange des scénarios, des demandes et des messages de conversation.

**Choix techniques du 30/10/2026.** Le socle web est repris d'Avatawork, en PHP. L'agent de bureau et la chaîne média sont écrits en Rust, et l'agent reste un processus séparé d'OpenScreen. Les écrans du produit sont en React avec shadcn/ui.

### Principe directeur : converser pour décider, rejouer pour exécuter

- Tout ce que fait l'humain passe par la conversation : demander, corriger, valider, interroger, déclencher.
- Tout ce que l'agent fait devant la caméra est l'exécution d'un **scénario validé**. Il n'improvise jamais pendant un enregistrement : les étapes sont fixes, et un modèle léger regarde l'écran pour les exécuter et les vérifier. C'est ce qui garantit des vidéos équivalentes à chaque rejeu et rend possible la mise à jour automatique.
- Quand une conversation demande une action qui touche un logiciel (« refais l'étape 4 »), l'agent modifie d'abord le scénario, le montre, puis le rejoue.

### Agent conversationnel du créateur

- **Un fil de discussion unique par créateur**, sur la plateforme, avec historique et reprise. Une demande peut avoir son propre fil si le créateur le souhaite.
- Construit sur l'**API Claude avec tool use et streaming**. Reprends l'expérience de chat d'Avatawork (messages en flux, outils, suivi des exécutions longues) comme modèle d'interface, sans reprendre ses modules de génération.
- **Réponses riches** dans le fil : scénario sous forme de liste d'étapes avec captures, aperçu vidéo, boutons de validation, avancement d'un enregistrement en cours, comparaison avant/après d'un écran changé.
- **Ce qu'il sait faire, sous forme d'outils :**

| Outil | Rôle |
|---|---|
| `create_training_request` | Créer une demande à partir de la conversation ou d'un document déposé |
| `propose_scenario` / `update_scenario` | Proposer ou modifier un scénario, étape par étape |
| `validate_scenario` | Enregistrer la validation du créateur (jamais sans son accord explicite) |
| `start_rehearsal` / `start_recording` | Lancer la répétition ou l'enregistrement sur un poste appairé |
| `get_job_status` | Donner l'avancement d'une répétition, d'un enregistrement, d'un montage ou d'un envoi |
| `edit_video` | Appliquer une correction de montage demandée en langage naturel |
| `list_contents` / `search_contents` | Retrouver les vidéos, guides et scénarios existants |
| `build_course` | Assembler un parcours à partir de contenus existants (« un parcours pour les nouveaux comptables ») |
| `generate_quiz` | Générer ou modifier le quiz d'un contenu ou d'un parcours |
| `assign_course` | Attribuer un parcours à des équipes ou à des personnes, avec échéance |
| `get_progress` | Répondre aux questions sur le suivi (« qui n'a pas fini le parcours paie ? ») |
| `start_replay` / `get_replay_diff` | Lancer le rejeu sur une nouvelle version et montrer les étapes changées |
| `list_learner_questions` | Montrer les questions des apprenants restées sans réponse |

- **Règles :**
  - toute action qui publie, attribue, envoie aux salariés ou lance un enregistrement demande une **confirmation explicite** dans la conversation ;
  - l'agent n'agit que dans l'entreprise et avec les droits de l'utilisateur connecté ;
  - chaque appel d'outil est journalisé.

### Assistant des apprenants

- Accessible depuis l'espace apprenant, dans le lecteur vidéo et sur chaque guide.
- Répond **uniquement à partir des contenus publiés de l'entreprise** : guides, scénarios (étapes et textes de voix off), sous-titres, chapitres. Aucune réponse inventée : s'il ne trouve pas, il le dit.
- **Chaque réponse cite ses sources** et propose d'ouvrir la vidéo au chapitre et au temps exacts, ou le guide à l'étape concernée.
- **Les questions sans réponse** sont enregistrées et remontées au créateur (outil `list_learner_questions`) comme idées de nouvelles formations.
- **Index de recherche** : construit à la publication de chaque contenu et mis à jour à chaque nouvelle version. Avatawork a un module `Rag` dont tu peux t'inspirer. Attention, `MODULES.md` signale que sa recherche dans les embeddings ne passe pas à l'échelle : prévois un vrai index vectoriel et propose-le.
- **Isolation stricte** : l'index est cloisonné par entreprise, et un apprenant ne voit que les contenus publiés qui lui sont accessibles.
- Les échanges sont conservés pour le créateur, sous forme agrégée et anonymisable selon la configuration de l'entreprise.

### Socle SaaS : s'inspirer d'Avatawork

Je possède un SaaS complet et mature, **Avatawork**, à l'emplacement `C:\Users\YvesSIENI\Documents\Avatawork`. Il sert de **référence pour toute la partie SaaS**.

**Règles absolues**
- Avatawork se lit, il ne se modifie jamais. Aucune écriture, aucun commit, aucune commande qui change son état.
- Ne jamais lire ni copier `.env` ou tout autre fichier de secrets. `.env.example` suffit pour comprendre la configuration.
- Le nouveau produit vit dans **son propre dépôt**.

**Ce qu'Avatawork apporte (à confirmer par ta lecture)**
- PHP 8.2, architecture modulaire inspirée du DDD (`Domain` / `Application` / `Infrastructure` par module, `Presentation` pour HTTP et UI), routeur et middlewares PSR-15, conteneur d'injection, Doctrine ORM 3 et migrations, MySQL 8.4.
- Front : Twig côté serveur, Alpine.js, Tailwind CSS 4, Vite, React pour les surfaces riches.
- **Multi-entreprise** : le module `Workspace` est la frontière de tenant (membres, invitations, rôles), avec contrôle d'appartenance sur chaque ressource et l'en-tête `X-Workspace-Id` pour les appels API.
- Comptes, sessions, JWT, connexion Google, GitHub et LinkedIn (module `User`).
- Abonnements et paiements Stripe, PayPal et Paystack (module `Billing`).
- Stockage de fichiers via Flysystem, compatible S3, avec stockage privé hors de la racine web.
- Clés API utilisateur (`X-Api-Key`), contrats OpenAPI versionnés, journal d'audit signé, chiffrement des secrets.
- Tâches planifiées (`cron.php`), sondes de santé (`/health/live`, `/health/ready`).
- **Docker** : image PHP-FPM, Nginx et supervisord sans root, MySQL, `docker-compose.yml` de production et `docker-compose.override.yml` de recette, images épinglées par digest, script de premier démarrage qui génère les secrets.
- CI : analyse statique, tests, Playwright, scan Trivy, SBOM.

**À lire en premier dans Avatawork**
- `README.md`, `CONTRIBUTING.md`
- `docs/developer/ARCHITECTURE.md`, `docs/developer/MODULES.md`, `docs/developer/SECURITY.md`
- `docs/infrastructure/` (déploiement, stockage, sauvegarde)
- `src/Shared`, `src/Workspace`, `src/User`, `src/Billing`, `src/Option`, `src/Presentation`
- `Dockerfile`, `docker-compose*.yml`, `docker/`, `.github/`

**Ce qu'il ne faut pas reprendre**
- Les modules propres à Avatawork : génération IA, assistants, bibliothèque, dossiers de travail, présentations, affiliation, chatbot, Visual Studio, etc.
- **Les défauts listés dans `docs/developer/MODULES.md`** (sections « Points de vigilance »). Exemples : un renouvellement d'abonnement non lié au paiement, des débits sans verrou. Le nouveau produit doit les corriger, pas en hériter.
- Le système de crédits : ici, la facturation est un **abonnement simple**.

**Décision à me proposer après lecture**
- **Option A, recommandée par défaut** : créer le nouveau dépôt en extrayant le socle d'Avatawork (framework, `Shared`, `Workspace`, `User`, `Billing`, `Option`, coquille `Presentation`, Docker, CI), puis retirer tout le reste.
- **Option B** : repartir d'un dépôt vide en reproduisant les mêmes patterns.

Compare les deux sur trois critères : temps, dette héritée, facilité de maintenance. Si une partie du socle d'Avatawork provient d'un script ou d'un code sous licence tierce, signale-le : sa licence peut ne couvrir qu'un seul produit.

### Base de l'agent : OpenScreen

- Dépôt : `github.com/getopenscreen/openscreen`, licence **MIT**. Conserver la mention de licence et de copyright d'origine.
- Ce qu'on réutilise (à vérifier dans le dépôt) :
  - capture native sur Windows, macOS et Linux ;
  - compositeur et encodage GPU en Rust (MP4, GIF) ;
  - fichier de projet `.openscreen` en JSON, lisible et modifiable par un agent ;
  - CLI sans interface : `record`, `export`, `info`, sortie `--json` ;
  - serveur MCP local ;
  - transcription Whisper en local, zooms automatiques, floutage de zones, curseur enregistré séparément.
- Lire le dépôt et rendre une note : framework de l'interface, organisation du code, outils du serveur MCP, format exact du fichier de projet, modifications nécessaires. Ne pas réécrire ce qu'OpenScreen fait déjà.
- Garder un fork propre, avec les modifications isolées, pour suivre les mises à jour du projet d'origine.

### L'agent qui pilote le logiciel

- Construit sur l'**API Claude avec l'outil computer use** (captures d'écran, clics, saisie clavier). Vérifie dans la documentation Anthropic la version actuelle de l'outil et ses contraintes avant d'écrire le code.
- La boucle : explorer → proposer le scénario → répéter → remettre à l'état initial → enregistrer → monter.
- Le **scénario** est l'objet central : une suite d'étapes structurées et rejouables. Chaque étape contient :
  - l'action ;
  - la cible décrite en langage naturel ;
  - l'état attendu avant et après l'action, décrit en langage naturel ;
  - la capture de référence de l'écran attendu ;
  - le texte de voix off ;
  - les données saisies.
- L'enregistrement rejoue le scénario validé, il n'improvise pas. C'est un **rejeu guidé** : à chaque étape, un modèle léger (Claude Haiku 5.5) retrouve la cible à l'écran et vérifie le résultat selon la description de l'étape. Le rejeu à l'aveugle, par coordonnées et comparaison de pixels, est écarté (lot 0 : 17 réussites sur 90, contre 58 sur 60 en guidé).
- Si l'écran ne correspond pas à l'étape, l'agent s'arrête et signale le problème. Une action sans effet peut se refaire une fois, après relecture de l'écran. Du texte ne se retape jamais.
- Le regard du modèle ne suffit pas à prouver le résultat : quand c'est possible, un contrôle séparé vérifie aussi le fichier ou la donnée produite.
- Chaque rejeu a un coût (environ 0,003 $ mesurés au lot 0) et envoie des captures d'écran au fournisseur du modèle. Le poste dédié et les comptes de test limitent ces données.
- Le montage passe par le fichier de projet `.openscreen` et la CLI, ou par le serveur MCP si c'est plus robuste.

**Poste d'enregistrement : décision à prendre.** L'agent prend le contrôle de la souris et du clavier. Compare deux options :
- **machine virtuelle ou session dédiée** (recommandé par défaut) : résolution fixe, aucune gêne pour l'utilisateur, état facile à restaurer ;
- **poste de l'utilisateur** : plus simple à installer, mais il faut gérer les interruptions.

Dans tous les cas, l'utilisateur doit pouvoir arrêter l'agent instantanément.

**Décision du 30/10/2026.** Le poste d'enregistrement recommandé est une machine dédiée, physique ou virtuelle, toujours allumée, avec une session ouverte. C'est le mode par défaut : le créateur reste dans la conversation et ne touche jamais à cette machine. L'installation sur le PC de l'utilisateur reste possible pour l'essai (C13) et les petites équipes : l'agent le prévient avant de prendre la main, et la conversation reste identique. Le même agent couvre les deux cas. La capture en machine virtuelle reste à mesurer.

**Révisé le 10/11/2026 par le fondateur.**
- **Par défaut, le poste est le PC du responsable de formation.** Il installe l'app sur son PC, fait ses tutos et les publie pour son entreprise. La machine dédiée reste une option.
- **Chaque PC est indépendant.** Il appartient à la personne qui l'a appairé et ne prend que ses demandes à elle.
- **La facturation suit Claude Team** : des sièges Créateur et Apprenant (voir `docs/BACKLOG.md`, lot 5, chantier 1).

**Voix off.** Une interface de synthèse vocale avec plusieurs fournisseurs interchangeables, dont au moins une option locale. Avatawork intègre déjà ElevenLabs, Google, Azure et Speechify : reprends le modèle de ses adaptateurs. Français par défaut, autres langues prévues.

### API agent

- **Appairage** : l'admin génère un code à usage unique sur la plateforme. L'agent l'échange contre un jeton de poste lié à l'entreprise, révocable depuis la plateforme. Il suit le même principe que les clés API d'Avatawork, mais c'est un jeton distinct, propre au poste.
- **Envoi des contenus** : URL signées vers le stockage objet, envoi en plusieurs parties qui peut reprendre après une coupure (les vidéos sont lourdes), puis confirmation à l'API.
- **Échanges** : demandes de formation, scénarios à valider, statut des enregistrements, demandes de rejeu après une nouvelle version.
- L'API est décrite dans un contrat OpenAPI versionné, comme dans Avatawork.

### Chaîne média et hébergement

Les vidéos sont **hébergées par la plateforme**, sans service vidéo tiers.
- **Réception** : MP4 final, sous-titres WebVTT, chapitres en JSON, guide (texte et images).
- **Préparation** : un conteneur `media-worker` avec ffmpeg produit le streaming adaptatif HLS (au moins 360p, 720p et 1080p), les miniatures et l'image d'aperçu.
- **Stockage** : stockage objet compatible S3, en bucket privé. En recette, reprends SeaweedFS comme dans Avatawork. En production, le fournisseur est configurable.
- **Diffusion** : lecteur basé sur hls.js, avec chapitres, sous-titres et vitesse de lecture. Accès par URL signées de courte durée, délivrées uniquement aux membres autorisés de l'entreprise. Un CDN pourra être ajouté plus tard.
- **Progression** : le lecteur remonte le temps de visionnage, sur lequel s'appuie le suivi.
- **Quotas** : espace de stockage et durée vidéo par plan, visibles par l'admin.

### Modules e-learning

- **Catalogue** des vidéos, tutos et procédures par logiciel.
- **Parcours** : une liste ordonnée de vidéos, de guides et de quiz.
- **Quiz** : générés par l'IA à partir du scénario, modifiables par le créateur, avec un seuil de réussite.
- **Attribution** à des équipes ou à des personnes, avec échéance, et relances automatiques par e-mail.
- **Suivi** par équipe et par personne, exportable en CSV.
- **Attestation** de fin de parcours en PDF.
- **Lien de partage** d'une vidéo isolée, désactivable, avec mot de passe en option. Reprends le principe du partage public de `ClientPresentation` dans Avatawork.
- **Plus tard** : export d'un parcours en SCORM 1.2 ou xAPI, pour les entreprises qui ont déjà un LMS.

### Modèles

- Pilotage du logiciel et scénarios : `claude-sonnet-5-5` par défaut.
- Logiciels complexes, échecs répétés, analyse des changements de version : `claude-opus-5-5`.
- Textes en volume (guides, quiz, résumés, voix off) : `claude-haiku-5-5`.
- Agent conversationnel du créateur : `claude-sonnet-5-5`.
- Assistant des apprenants : `claude-haiku-5-5` par défaut, `claude-sonnet-5-5` pour les questions complexes.
- Le modèle se configure par tâche, jamais codé en dur.

### Dockerisation

Reprends l'approche d'Avatawork :
- `docker-compose.yml` de production, sans secret ni outil de développement ; `docker-compose.override.yml` pour la recette.
- Services :
  - `app` : PHP-FPM, Nginx, supervisord et cron, sans root ;
  - `db` : MySQL, jamais publié sur l'hôte ;
  - `media-worker` : ffmpeg et la file de traitement ;
  - `storage` : stockage compatible S3, en recette seulement.
- Images épinglées par tag et digest, sondes de santé, migrations au démarrage.
- Un script de premier démarrage qui génère les secrets et démarre la pile en une commande.
- Sauvegarde et restauration de la base et du stockage, documentées et testées.
- Interface en français par défaut, traduction prévue dès le départ.

Si une alternative est nettement meilleure sur un point, propose-la avec ses compromis avant de coder.

## 8. Sécurité et confidentialité

- **Isolation des entreprises** : chaque ressource est rattachée à une entreprise, et chaque accès vérifie l'appartenance, comme dans Avatawork. Un identifiant n'est jamais une autorisation.
- **Les identifiants des logiciels pilotés** sont stockés dans le coffre du système (Windows Credential Manager, Trousseau macOS). Ils ne passent jamais dans les prompts, les journaux ni la plateforme, et l'agent se connecte hors caméra.
- **Les données de production sont interdites par défaut** : l'agent travaille sur l'environnement de test déclaré.
- **Une liste d'actions interdites** par logiciel (valider un paiement, supprimer, envoyer, clôturer), plus une confirmation humaine obligatoire pour toute action irréversible.
- **Le floutage automatique** des zones sensibles repérées sur l'écran (montants, noms, numéros), à confirmer en relecture.
- **Les enregistrements bruts ne quittent pas le poste.** Ils restent en local, avec une durée de conservation configurable. Les captures de travail vont au fournisseur du modèle pour le pilotage, et les aperçus à relire passent par un dépôt temporaire chiffré, supprimé après validation.
- **Les vidéos** sont stockées dans un bucket privé et servies uniquement par URL signées de courte durée.
- **Le jeton de poste** est révocable, limité à l'API agent, et chaque utilisation est journalisée.
- **Chaque action de l'agent est journalisée** (étape, capture, décision, durée, coût), ainsi que chaque action d'administration. Reprends le journal d'audit signé d'Avatawork.
- **L'installateur Windows de l'agent doit être signé.** L'exécutable d'OpenScreen ne l'est pas, ce qui bloque le déploiement en entreprise. Un paquet MSI est à prévoir pour le déploiement par la DSI.

## 9. Modèle de données (première ébauche)

**Plateforme**
- `Workspace` (entreprise cliente : nom, logo, couleurs, langue, plan), `User`, `WorkspaceMembership` (rôle), `Invitation`
- `Team` + `TeamMembership`
- `Plan`, `Subscription`, `Order` (repris d'Avatawork, sans crédits)
- `Software` + `SoftwareVersion`
- `Workstation` (poste appairé, jeton, état, version de l'agent)
- `TrainingRequest` (demande du créateur)
- `Scenario` + `ScenarioVersion` + `ScenarioStep`
- `MediaAsset` (fichier source, statut de traitement, rendus HLS, miniatures, durée, taille)
- `Video` + `Chapter` + `Subtitle`, `Guide`
- `Course` (parcours) + `CourseItem`
- `Quiz` + `Question` + `QuizAttempt`
- `Assignment` (parcours attribué à une équipe ou à une personne, avec échéance)
- `Progress` (avancement par apprenant et par élément), `Certificate`
- `ShareLink`
- `ReplayRun` (rejeu sur une nouvelle version) + `StepDiff` (résultat par étape)
- `Conversation` + `ConversationMessage` + `ToolCall` (fil du créateur, appels d'outils et confirmations)
- `LearnerQuestion` (question d'un apprenant, réponse, sources citées, statut : répondue, sans réponse, remontée au créateur)
- `KnowledgeChunk` (fragment indexé d'un guide, d'une étape de scénario ou d'un sous-titre, avec lien vers la vidéo et le temps exact)
- `AuditLog`

**Pour les fonctions de la section 13**
- `IdentityProvider` + `DirectorySync` (connexion Microsoft ou Google, synchronisation de l'annuaire)
- `OnboardingRule` (équipe ou poste → parcours attribués automatiquement, avec délai)
- `Translation` (langue, voix off, sous-titres, guide, statut de relecture)
- `ContentFeedback` (signalement d'un apprenant : faux, obsolète, pas clair, avec étape et temps)
- `PlaybackEvent` (événements de lecture par étape : décrochage, revisionnage, vitesse)
- `Simulation` + `SimulationStep` + `SimulationAttempt` (mode Essai)
- `ApprovalWorkflow` + `Approval` (circuit d'approbation des procédures, date de revue)
- `Partner` + `PartnerClient` (compte partenaire et entreprises gérées, marque blanche)
- `LibraryItem` (contenu de la bibliothèque prête à l'emploi, version du logiciel concerné)
- `ChannelIntegration` (Teams, e-mail, intégration intranet)
- `UsageCost` (coût par exécution : computer use, voix off, stockage, diffusion)
- `ValueMetric` (indicateurs de valeur agrégés par entreprise)

**Poste (local)**
- Projets `.openscreen`, captures brutes, captures de référence, journaux d'exécution de l'agent, file d'envoi

Toutes les tables métier portent l'identifiant de l'entreprise et sont filtrées par lui.

## 10. Ordre de construction

0. **Test de faisabilité de l'agent (bloquant).** Sur un logiciel de bureau Windows courant, avec un environnement de test, faire piloter 10 tâches différentes par l'agent (computer use) pendant qu'OpenScreen enregistre via sa CLI ou son MCP. Mesurer le taux de réussite, la durée et le coût par tâche, puis rendre une note. **Si moins de 8 tâches sur 10 aboutissent proprement, s'arrêter et proposer des solutions** avant d'aller plus loin.
1. **Lecture d'Avatawork et décision sur le socle** (option A ou B, section 7).
1 bis. **Analyse approfondie de la concurrence** (section 14) et rapport. Le rapport doit être rendu avant de concevoir les écrans et l'expérience.
2. **Socle SaaS** : dépôt, Docker, inscription, entreprises, équipes, invitations, rôles, configuration, abonnements, super-admin, CI.
3. **Agent local** : fork d'OpenScreen, appairage, demande → scénario → répétition → enregistrement (mode Tuto).
4. **Agent conversationnel du créateur** : fil de discussion, premiers outils (demande, scénario, validation, répétition, enregistrement, statut).
5. **Montage automatique** : voix off, sous-titres, guide écrit, corrections de montage en langage naturel depuis la conversation.
6. **API agent et chaîne média** : envoi des contenus, `media-worker`, HLS, lecteur, URL signées.
7. **Modules e-learning** : catalogue, parcours, quiz, attribution, suivi, relances, attestations, liens de partage (modes Parcours et Procédure), et les outils conversationnels correspondants.
8. **Assistant des apprenants** : index par entreprise, réponses sourcées avec renvoi au chapitre, questions sans réponse remontées au créateur.
9. **Mise à jour automatique** : rejeu, comparaison d'écrans, ré-enregistrement ciblé (mode Nouveautés de version), pilotable depuis la conversation.
10. **Industrialisation** : installateur signé, MSI, mises à jour de l'agent, supervision des postes, sauvegardes, export SCORM/xAPI.
11. **Fonctions complémentaires de la section 13**, dans l'ordre que je fixerai. Conçois dès le départ le modèle de données et les modules pour les accueillir : aucune d'elles ne doit exiger de refonte.

## 11. Critères d'acceptation

1. Sur une machine neuve, une seule commande construit et démarre toute la pile Docker. Les sondes de santé répondent et le premier administrateur peut se connecter.
2. Une entreprise peut s'inscrire, payer un plan, créer 3 équipes, inviter 15 membres et appairer un poste en moins de 15 minutes.
3. À partir d'une demande en une phrase, l'agent produit un scénario, le répète, l'enregistre et livre un tuto monté avec voix off, sous-titres et guide écrit. La seule intervention humaine est la validation du scénario et la relecture.
4. Sur le logiciel de test, au moins 8 tutos sur 10 sont publiables sans retouche manuelle du montage.
5. L'agent s'arrête et signale le problème quand un écran ne correspond pas au scénario.
6. Aucun identifiant n'apparaît dans les prompts, les journaux ni les vidéos. Aucune action interdite n'est exécutée. L'utilisateur peut arrêter l'agent instantanément.
7. Une vidéo envoyée par l'agent est lisible en streaming adaptatif sur la plateforme en moins de 5 minutes, et seuls les membres autorisés de l'entreprise y ont accès.
8. Un parcours de 5 vidéos avec quiz peut être créé, attribué à une équipe et suivi par apprenant. Les relances partent avant l'échéance et l'attestation est délivrée à la fin.
9. Après un changement d'interface simulé sur 2 étapes d'un scénario, l'agent les détecte, ne refait que les chapitres concernés et les soumet en relecture. Le parcours publié reste sur l'ancienne version jusqu'à la validation.
10. Aucune donnée ni aucune vidéo d'une entreprise n'est accessible depuis une autre (tests d'isolation automatisés).
11. Les captures brutes ne quittent jamais le poste. Seuls des aperçus réduits passent par un dépôt temporaire chiffré, effacé après validation et film.
12. Un abonnement impayé ne garde pas ses droits : le défaut du renouvellement signalé dans `MODULES.md` d'Avatawork n'est pas reproduit.
13. Depuis un seul fil de conversation, un créateur peut demander un tuto, corriger le scénario, lancer l'enregistrement, suivre son avancement, corriger le montage, assembler un parcours et l'attribuer à une équipe, sans quitter la conversation.
14. Aucune publication, attribution ou lancement d'enregistrement n'a lieu sans confirmation explicite du créateur dans la conversation.
15. L'assistant des apprenants répond à une question couverte par un guide en citant sa source et en ouvrant la vidéo au bon chapitre. Pour une question non couverte, il dit qu'il ne sait pas et la question remonte au créateur.
16. L'assistant d'une entreprise ne cite jamais un contenu d'une autre entreprise, ni un contenu non publié ou non accessible à l'apprenant (tests automatisés).

## 12. Comment travailler

1. Lis Avatawork en lecture seule et rends une note : ce que tu reprends, ce que tu écartes, les défauts à ne pas reproduire, et ta recommandation entre l'option A et l'option B.
2. Lis le dépôt OpenScreen et rends ta note.
2 bis. Fais l'analyse de la concurrence décrite en section 14 et rends le rapport. Pendant toute la construction, compare chaque écran et chaque parcours que tu conçois aux constats de ce rapport.
3. Pose ensuite les questions qui bloquent réellement, en priorité :
   - poste dédié ou poste de l'utilisateur ;
   - logiciel cible du test de faisabilité ;
   - fournisseur de stockage en production ;
   - fournisseur de voix off ;
   - plans et limites de l'abonnement.
4. Réalise l'étape 0 et rends le rapport chiffré.
5. Propose ensuite un plan découpé en étapes livrables, dans l'ordre de la section 10.
6. À chaque étape : code, tests (dont l'isolation des entreprises, l'accès aux vidéos, les actions interdites, les confirmations de l'agent conversationnel et le cloisonnement de l'assistant) et une courte note sur ce qui reste à faire. Mêmes conventions qu'Avatawork : branches courtes, Pull Requests, aucune poussée directe sur `main`, aucun secret commité.
7. Les prompts de l'agent de bureau, de l'agent conversationnel et de l'assistant des apprenants vivent dans des fichiers dédiés et versionnés, séparés de la logique applicative.
8. **Test client, impératif.** Chaque étape livrable se termine par un parcours que le fondateur exécute lui-même dans les conditions du client final : mêmes installateurs, même inscription, même appairage, mêmes écrans, sans script ni raccourci de développement. Une étape n'est pas livrée tant que ce parcours ne passe pas. Une courte fiche indique quoi faire et quoi regarder.

## 13. Fonctions complémentaires

> Toutes ces fonctions font partie du produit cible. Leur ordre d'implémentation sera décidé par le fondateur. Ne les implémente pas tant qu'il ne te l'a pas demandé, mais conçois l'architecture et le modèle de données pour les accueillir sans refonte. Chaque fonction a un identifiant (C1, C2…) pour pouvoir y faire référence.

### Positionnement à garder en tête

Whatfix guide déjà les salariés dans les applications web et de bureau (SAP GUI, Java, Citrix, Azure Virtual Desktop), surtout pour de grands groupes multi-applications, à partir de 25 à 35 k$ par an environ. Ses guides sont écrits par des auteurs, avec une création par prompt et une réparation assistée en bêta. Sur le web, il teste ses guides par programme. Sur le bureau, la réparation documentée reste manuelle. Notre avantage : **la production vidéo et la mise à jour autonomes sur le poste, à un prix lisible pour les entreprises moyennes**. Chaque fonction ci-dessous doit renforcer cet avantage.

### A. Les fonctions qui conditionnent la vente

**C1. Tableau de bord de la valeur**
- Pour l'acheteur (propriétaire, admin) : temps d'onboarding moyen avant et après, nombre de questions résolues par l'assistant sans intervention d'un collègue, part des formations à jour par logiciel, taux de complétion des parcours, signalements traités.
- Export PDF mensuel, envoyé automatiquement au propriétaire.
- Agent conversationnel : outil `get_value_report` (« combien de temps on a gagné ce trimestre ? »).

**C2. Connexion d'entreprise et synchronisation de l'annuaire**
- Connexion avec Microsoft Entra ID et Google Workspace (SSO). Avatawork a déjà un module `Microsoft` dont tu peux t'inspirer.
- Synchronisation des utilisateurs et des groupes (SCIM ou API de l'annuaire) : arrivées, départs, changements d'équipe.
- Un départ désactive l'accès immédiatement et garde l'historique de formation.

**C3. Onboarding automatique**
- Règles par équipe ou par poste : « toute personne qui rejoint Comptabilité reçoit les parcours Sage et Paie, à finir sous 15 jours ».
- Déclenchées par l'ajout manuel, l'import CSV ou la synchronisation de l'annuaire (C2).
- Agent conversationnel : outil `create_onboarding_rule`.

**C4. Diffusion là où sont les salariés**
- Notifications et rappels par e-mail et dans Microsoft Teams (application ou bot Teams), avec un lien direct vers la vidéo au bon chapitre.
- Intégration d'une vidéo ou d'un parcours dans l'intranet, SharePoint ou un wiki : code d'intégration et oEmbed, avec accès contrôlé.
- Lecture confortable sur mobile : interface adaptative, lecteur mobile, guides lisibles sur petit écran.
- L'assistant des apprenants est disponible dans Teams.

**C5. Traduction**
- Traduction de la voix off, des sous-titres, des guides et des quiz dans les langues choisies par l'entreprise.
- Voix off régénérée dans chaque langue, synchronisée sur les mêmes étapes du scénario.
- Relecture optionnelle par langue avant publication.
- L'apprenant choisit sa langue, et l'assistant répond dans la langue de la question.
- À chaque mise à jour d'un scénario, toutes les langues sont régénérées.

**C6. Retours des apprenants et statistiques par étape**
- Bouton « cette vidéo est fausse, obsolète ou pas claire » sur chaque vidéo et chaque étape de guide, avec commentaire et temps exact.
- Un signalement « fausse » ou « obsolète » propose au créateur un rejeu du scénario concerné.
- Statistiques par étape : décrochage, revisionnage, ralentissement, questions posées à l'assistant sur cette étape.
- Le créateur voit les étapes les plus problématiques, et l'agent conversationnel peut proposer de les réécrire (outil `get_content_insights`).

### B. Les fonctions qui créent un avantage net

**C7. Mode Essai (simulation cliquable)**
- Généré automatiquement à partir du scénario : captures de chaque étape, zones de clic, champs à remplir.
- L'apprenant refait la tâche lui-même sur une réplique, sans toucher au vrai logiciel. La plateforme vérifie chaque clic et chaque saisie.
- Deux niveaux : **guidé** (la zone à cliquer est indiquée) et **évaluation** (aucune aide, avec un score).
- Un essai réussi peut remplacer ou compléter le quiz dans un parcours.
- Régénéré à chaque mise à jour du scénario.
- Les zones de clic et les champs sont enregistrés par l'agent pendant la répétition : prévois-les dès maintenant dans `ScenarioStep`.

**C8. Traçabilité pour les audits**
- Circuit d'approbation des procédures : rédaction par l'agent → validation par le créateur → approbation par un responsable métier désigné.
- Date de revue obligatoire par procédure, avec rappel au responsable.
- Historique complet des versions, avec comparaison entre deux versions.
- **Chaque attestation indique la version du contenu sur laquelle le salarié a été formé.** Quand une procédure change, la plateforme liste les salariés formés sur l'ancienne version et propose de leur réattribuer le contenu.
- Export d'un dossier d'audit (procédures, versions, approbations, salariés formés) en PDF et CSV.

**C9. Compte partenaire**
- Pour les intégrateurs d'ERP, éditeurs de logiciels et cabinets qui forment les utilisateurs de nombreux clients.
- Un compte partenaire gère plusieurs entreprises clientes depuis un seul espace : création, bascule, facturation consolidée ou par client.
- Réutilisation d'un scénario ou d'un parcours d'un client à l'autre pour le même logiciel, en adaptant les données de démonstration.
- Marque blanche : logo, couleurs, nom de domaine du partenaire, e-mails à son nom.
- Partage de revenus ou remise partenaire, configurable par le super-admin.

**C10. Bibliothèque prête à l'emploi**
- Catalogue de tutos et de parcours produits par l'éditeur sur les logiciels les plus courants chez les clients cibles (Excel, Outlook, Teams, Sage, Odoo…).
- Disponible dès l'inscription : une entreprise peut l'utiliser avant même d'avoir installé l'agent.
- Une entreprise peut copier un contenu de la bibliothèque et le personnaliser.
- Mise à jour par l'éditeur à chaque nouvelle version des logiciels concernés.
- Une sélection est publique (sans connexion) et sert de vitrine commerciale et de référencement.

### C. Plus tard, à fort potentiel

**C11. Aide directement dans le logiciel**
- Un client léger sur le poste de chaque salarié, avec un raccourci clavier : « comment je fais ici ? ».
- L'agent reconnaît le logiciel et l'écran actifs (fenêtre, titre, comparaison avec les captures de référence des scénarios), puis propose l'étape, la vidéo au bon chapitre ou le mode Essai correspondant.
- Mode guidage : surligne à l'écran la prochaine zone à cliquer, à partir des zones enregistrées dans le scénario.
- Déploiement par MSI, configuration centralisée, aucune capture envoyée hors du poste sans accord de l'entreprise.
- C'est le terrain de Whatfix. Notre différence : les guides se fabriquent et se mettent à jour tout seuls.

### D. Les fonctions pour l'éditeur

**C12. Coûts et marge**
- Super-admin : coût réel par exécution (tokens de computer use, voix off, traduction, stockage, diffusion), par tuto, par entreprise et par mois.
- Marge par entreprise comparée à son abonnement, avec alertes sur les clients non rentables.
- Plafonds configurables par plan (enregistrements par mois, minutes de vidéo, langues, stockage), visibles par l'admin du client.

**C13. Essai avec un tuto offert**
- À l'inscription, l'essai gratuit inclut la production d'un tuto sur le logiciel du prospect.
- Parcours d'essai guidé : appairage du poste, demande en conversation, tuto livré, partagé à 3 collègues.
- Conversion vers un plan payant sans perte de contenu.

### E. Les fonctions ajoutées après l'analyse de la concurrence

Validées par le fondateur. Elles entrent dans les lots de `docs/PLAN.md`.

**C14. Mode de secours : l'expert montre.** Si l'agent échoue, l'expert exécute la tâche, le poste capture en local et l'agent structure le scénario. Le contenu reste marqué non rejouable tant qu'une répétition n'a pas réussi.

**C15. Rapport de fin d'exécution.** Ce qui est montré, ce qui est fait hors caméra, les écarts, les limites et l'état laissé, avec des boutons vers le bon moment de la vidéo. Il est stocké avec le scénario.

**C16. Preuve de fraîcheur.** Un badge indique à l'apprenant « rejoué avec succès le JJ/MM sur la version X », et l'admin voit un tableau par version.

**C17. Diagnostic en langage clair.** Élément déplacé, libellé changé ou écran nouveau, avec avant et après, dans `StepDiff`.

**C18. Pause et reprise d'exécution.** États `needs_code` et `needs_decision`. Un code se saisit sur une page à durée limitée, jamais dans le fil. La reprise part de la dernière étape validée, par tout créateur autorisé.

**C19. Consommation annoncée avant lancement.** La demande de confirmation donne la durée estimée et la part du plafond mensuel.

**C20. Dictionnaire d'espace.** Une table par entreprise pour le script, la voix, les sous-titres et la traduction, enrichie à la relecture.

### Critères d'acceptation des fonctions complémentaires

À appliquer quand chaque fonction est implémentée :
- **C1** : le rapport de valeur se calcule uniquement à partir des données de l'entreprise et peut être demandé dans la conversation.
- **C2** : un salarié retiré de l'annuaire perd l'accès en moins de 15 minutes, et son historique est conservé.
- **C3** : une personne ajoutée à une équipe reçoit ses parcours automatiquement, avec l'échéance de la règle.
- **C5** : un tuto traduit garde les mêmes étapes et chapitres, et une mise à jour du scénario régénère toutes les langues.
- **C6** : un signalement « obsolète » apparaît au créateur avec la proposition de rejeu.
- **C7** : le mode Essai d'un tuto est généré sans intervention humaine. Un clic hors zone est refusé en évaluation et indiqué en mode guidé.
- **C8** : pour une procédure modifiée, la plateforme liste les salariés formés sur l'ancienne version.
- **C9** : un partenaire ne voit que ses entreprises clientes, et une entreprise ne voit jamais les autres clients du partenaire.
- **C11** : aucune capture du poste du salarié ne quitte la machine sans configuration explicite de l'entreprise.
- **C12** : le coût d'un tuto est visible dans le super-admin moins d'une heure après sa production.

## 14. Analyse approfondie de la concurrence

> À faire au démarrage (étape 1 bis), puis à mettre à jour avant chaque grande étape d'interface. L'objectif n'est pas de copier leur proposition de valeur : c'est de voir ce qu'ils ont appris sur l'expérience, de repérer les fonctions auxquelles on n'aurait pas pensé, et de s'inspirer de leurs choix d'interface.

### Les produits à analyser

| Produit | Pourquoi |
|---|---|
| **Tella**, et en particulier **Auto Capture** | L'agent qui enregistre seul à partir d'une URL : le plus proche de notre agent. Exploration, scénario, vérification, enregistrement, note de passation, chapitres, coupes suggérées, MCP. |
| **Trupeer** | Transformer un enregistrement en vidéo de formation : montage IA, zooms, voix off, avatars, traduction, base de connaissances avec recherche par moment de la vidéo, kit de marque. |
| **Guidde** | Guides vidéo pas à pas, extension de navigateur, diffusion dans les outils de l'entreprise, documentation de procédures. |

Ajoute en complément, plus rapidement, **Scribe** (procédures écrites) et **Whatfix** (guidage dans les applications de bureau), car ils couvrent des parties de notre produit.

### Méthode : uniquement des moyens légitimes

- **Sources autorisées** : sites publics, documentation, centres d'aide, changelogs, blogs produit, vidéos de démonstration publiques, webinaires, comparatifs, avis d'utilisateurs (G2, Capterra, Product Hunt), et **comptes d'essai gratuits utilisés normalement**.
- **Les comptes d'essai sont créés par moi** avec mes propres identifiants. Demande-les-moi au lieu d'en créer. Si tu as accès à un navigateur, utilise-les comme un utilisateur normal : parcours d'inscription, création d'un contenu, réglages, partage, diffusion, et capture d'écran de chaque étape.
- **Interdit** :
  - décompiler leurs applications ou extensions ;
  - contourner une protection, une limite d'essai ou un paiement ;
  - extraire leurs prompts, leur code ou leurs API privées ;
  - aspirer leurs sites en masse ;
  - enfreindre leurs conditions d'utilisation.
- **On s'inspire, on ne copie pas** : aucun code, texte, illustration, icône, logo ni élément de marque repris. Les idées d'expérience et de fonctions sont réinterprétées pour notre produit.

### Ce qu'il faut couvrir pour chaque produit

1. **Inscription et première valeur** : nombre d'étapes et temps avant le premier contenu utile ; ce qui est demandé, ce qui est différé ; essai, paiement, limites.
2. **Création de contenu** : comment on lance une capture, comment l'IA intervient, ce qui est automatique et ce qui reste manuel, les corrections possibles, le temps total pour un tuto.
3. **Montage et habillage** : zooms, curseur, coupes, voix off, sous-titres, chapitres, kit de marque, modèles, avatars, musique.
4. **Expérience conversationnelle et agentique** : où l'IA parle à l'utilisateur, comment elle montre son plan et son avancement, comment elle demande confirmation, comment elle se trompe et se corrige (surtout Tella Auto Capture).
5. **Diffusion** : partage, intégration, base de connaissances, recherche, intégrations (Teams, Slack, Confluence, LMS), exports (vidéo, PDF, SCORM).
6. **Expérience de l'apprenant ou du lecteur** : lecteur, navigation par étapes, recherche dans la vidéo, mobile, langues.
7. **Administration et entreprise** : espaces, rôles, SSO, statistiques, gouvernance, sécurité, conformité.
8. **Mise à jour des contenus** : que se passe-t-il quand le logiciel change ? (C'est notre avantage : vérifie précisément ce qu'ils proposent.)
9. **Interface et design** : structure de navigation, hiérarchie, états vides, chargements, messages d'erreur, micro-interactions, ton des textes. Joins des captures annotées.
10. **Prix et limites** : plans, ce qui est réservé aux plans chers, limites de durée, de langues, de stockage.
11. **Ce que leurs utilisateurs reprochent** : plaintes récurrentes dans les avis et forums. Ce sont nos opportunités.

### Livrable : un rapport dans `docs/competition/`

- Une fiche par produit, qui suit les 11 points, avec des captures annotées et des sources datées.
- Un **tableau comparatif** fonction par fonction : eux, nous (prévu dans ce brief), écart.
- Une liste **« À reprendre »** : idées d'expérience, de fonctions ou d'interface absentes de ce brief, chacune avec le produit d'origine, le bénéfice attendu, la façon de l'adapter chez nous et l'effort estimé. Ces idées s'ajoutent à la section 13 avec un nouvel identifiant (C14, C15…) **seulement après ma validation**.
- Une liste **« À éviter »** : ce qui frustre leurs utilisateurs, et comment notre produit l'évite.
- Une **planche d'inspiration d'interface** : les principes visuels et d'interaction retenus, réinterprétés pour notre identité, sans reprise d'éléments de marque.
- Les **limites de l'analyse** : ce qui n'a pas pu être testé (fonctions payantes, entreprise) et pourquoi.
