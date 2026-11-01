# Étape 2a : note de lecture d'Avatawork et recommandation

## Contexte

Le brief demande de lire Avatawork en lecture seule avant tout code, puis de rendre une note : ce qu'on reprend, ce qu'on écarte, les défauts à ne pas reproduire, et une recommandation entre l'option A (extraire le socle) et l'option B (dépôt vide).

Lecture faite sur `main`, version 5.1.0, dernier commit du 29/10/2026. Aucune écriture, aucune commande qui change l'état du dépôt. Je n'ai pas ouvert `.env`, `.env.bak-mcp-20260924133936` ni `PROD_CONNECTIONS.md`.

Les constats portent la mention « vérifié » quand je les ai contrôlés dans le code actuel. `MODULES.md` date du 30/09 et il est périmé sur plusieurs points, j'y reviens en section 6.

## 1. Recommandation

**Option A réduite, à une condition : une licence valable pour ce second produit.** On garde environ 25 % du code (autour de 900 fichiers sur 3 665 dans `src/`) et on supprime le reste.

Si la licence ne peut pas être obtenue, on bascule sur l'option B.

Trois raisons :
- **Couplage faible, mesuré.** Les modules `Shared`, `Workspace`, `User` et `Billing` n'importent les autres modules que 42 fois, dans 32 fichiers. Ces chiffres comptent les `use` : les références en toutes lettres et la configuration s'y ajoutent.
- **Le durcissement a de la valeur.** Authentification, CSRF, limitation de débit, journal d'audit, garde SSRF, démarrage bloquant en production, Docker, CI et sauvegarde testée ont été audités puis corrigés. Les réécrire ferait revenir des failles déjà traitées.
- **Le coût de l'option A est concentré.** L'essentiel se trouve dans `Presentation` (997 fichiers, environ 130 à 150 gestionnaires utiles sur 730) et dans le retrait des crédits.

## 2. Alerte licence : à trancher avant de choisir

Ta propriété d'Avatawork n'est pas en cause. La question porte sur le code tiers dont il dérive, que cette propriété ne couvre pas forcément.

**Ce que dit le dépôt**
- `docs/audit/remediation/US-160-vendor-legal-request.md:31` : le produit dérive d'un logiciel commercial tiers, et ce que sa licence autorise reste à établir.
- `composer.lock` : dix paquets `iziphp/*`, sous licence MIT, du même auteur (Vusal Orujov). Leur espace de noms `Easy\` sert de fondation à l'application.

**Ce que disent les sources publiques**
- Le compte Packagist `v.orujov` maintient à la fois `iziphp/*` et `heyaikeedo/*`.
- `heyaikeedo/composer` installe les extensions dans `extra/extensions/{vendor}/{package}`, le même chemin qu'Avatawork.
- Le nom Aikeedo n'apparaît nulle part dans `src/`, `packages/` ni `resources/`.

**Conclusion : forte présomption que le socle d'origine est Aikeedo, sans preuve.** Toi seul peux le confirmer.

**Ce que dit la documentation d'Aikeedo** ([page officielle](https://docs.aikeedo.com/get-started/get-aikeedo))
- Une licence couvre une installation, donc un domaine.
- Les œuvres dérivées sont autorisées.
- La revente et la redistribution sont interdites.

**Limites de cette vérification** : je n'ai pas pu lire le contrat de licence complet (aikeedo.com bloqué pour mon outil), la fiche CodeCanyon a disparu (erreur 410), et les prix trouvés se contredisent (1 499 $, 399 $, 99 $ par abonnement).

**Conséquences si la présomption est juste**

| Sujet | Effet |
| --- | --- |
| Option A | Nouveau produit et nouveau domaine : il faut très probablement une licence commerciale de plus |
| Option B | Reproduire des patterns n'est pas copier du code, le sujet disparaît pour l'essentiel |
| Paquets `iziphp/*` | MIT : réutilisables dans les deux cas, avec leur notice |
| C9 (marque blanche) et revente | La clause de non-redistribution peut bloquer une livraison du code à un tiers. Un SaaS hébergé par toi n'est a priori pas concerné, à confirmer sur le contrat |

Ce n'est pas un avis juridique : à faire relire si le montant ou le risque le justifie.

Point résiduel, une seule ligne : `docs/audit/` et `CONTRIBUTING.md` parlent encore d'un vendeur et d'un acquéreur. Si une cession est réellement en cours, son contrat doit te laisser réutiliser le code.

## 3. Comparaison des options

| Critère | A réduite | B (mêmes patterns) |
| --- | --- | --- |
| **Temps** jusqu'aux critères 1 et 2 du brief | 3 à 5 semaines | 10 à 14 semaines |
| **Dette héritée** | Microframework iziphp (dernières versions du 28/02/2025), couverture faible de `Presentation`, coupe à faire dans `Billing` | Aucune au départ, mais durcissement à refaire et audit à rejouer |
| **Maintenance** | Deux bases qui divergent : un correctif d'Avatawork se reporte à la main | Code plus simple et conçu pour ce produit, mais aucun partage avec Avatawork |
| **Licence** | Licence supplémentaire probable | Sujet écarté pour l'essentiel |

Les durées sont mes estimations pour un développeur assisté, à ±50 %. Ce ne sont pas des mesures.

**Variante à valider si la licence bloque : B sur Symfony.** L'authentification, la messagerie, les tâches planifiées et la traduction viennent du framework, pour 6 à 9 semaines estimées. C'est une divergence avec le brief, je ne la tranche pas.

**Méthode d'extraction pour A** : `git archive HEAD -- <chemins>`, jamais un clone. On ne copie ainsi ni l'historique, ni aucun fichier ignoré, donc ni `.env` ni `PROD_CONNECTIONS.md`.

## 4. Ce que je reprends

| Brique | Source | Adaptation |
| --- | --- | --- |
| Fondation | `src/Application.php`, `bootstrap/`, `config/`, routage par attributs, PSR-15 | Liste des modules réduite |
| Sécurité transverse | `Shared/Infrastructure` : `Crypto`, `Audit`, `RateLimiter.php`, `Http` (garde SSRF), `Uploads`, `Config` (gardes de production) | Telle quelle |
| Services communs | `Shared/Infrastructure` : `I18n`, `Email`, `FileSystem`, `Backup` | Retrait du lien avec `Ai` dans `UploadPolicy` |
| Entreprises | `src/Workspace` : espace, adhésion, origine et statut, invitations | Quatre rôles, ajout des équipes, invitations refaites |
| Comptes | `src/User` : comptes, JWT, sessions, OAuth Google, GitHub, LinkedIn, récupération, export et effacement | Retrait de `Affiliate` |
| Abonnements | `src/Billing` : plans, instantanés, commandes, coupons, Stripe, PayPal, webhooks | Retrait des crédits (38 fichiers sur 221 les mentionnent) |
| Configuration | `src/Option` : options chiffrées | Telle quelle |
| Tâches planifiées | `cron.php`, `CronRunner`, `CronRunGuard` et les écouteurs utiles | Module absent de la liste du brief, nécessaire |
| Fichiers | `src/File` | Module absent de la liste du brief, nécessaire |
| Interface | Middlewares, `Presentation/Security`, gestionnaires Auth, Account, Billing, Workspaces, Admin, Twig, Alpine, Tailwind, Vite | 130 à 150 gestionnaires sur 730 |
| Docker | `Dockerfile`, Compose, `docker/`, `first-start.sh`, `generate-env-secrets.php` | Ajout de `media-worker`, PHP plus récent |
| CI et qualité | Les 10 jobs de `ci.yml`, `verify-supply-chain`, `license-inventory`, `coverage-gate`, contrat OpenAPI | Seuils à refixer |

**Modèles à reprendre, sans le code d'origine**

| Besoin | Modèle dans Avatawork | Ce qu'on change |
| --- | --- | --- |
| Chat en flux | SSE sur la réponse du POST, lu par `fetch` (`MessageApi.php`, `Streamer.php`, `chat.js`), événements `tool-*` conservés dans le message | `Streamer.php` se garde, le reste est à réécrire autour de nos outils |
| Confirmation | `InteractiveToolInterface` : le tour se met en pause, puis reprend avec la réponse | Liste imposée côté serveur pour publier, attribuer, envoyer et enregistrer, jamais au choix de chaque outil (critère 14) |
| Exécutions longues | Unicité, idempotence et expiration de `GenerationRunService`, reprise par `Last-Event-ID` de `MissionEventsRequestHandler.php` | **Ne pas reprendre le lien entre flux et exécution : une déconnexion du client annule la génération (`Streamer.php:129`).** Une répétition ou un enregistrement vit sur le poste, son état est en base et le flux n'en est qu'une vue |
| Temporal, RoadRunner | Aucun import dans `src/Ai`, facultatifs pour le chat | Écartés : une table et le cron suffisent pour commencer |
| Voix off | `SpeechServiceInterface` et `AiServiceFactory` | Interface neuve : celle-ci dépend de `VoiceEntity`, et la réponse ne donne aucun minutage, alors qu'il faut caler la voix sur les étapes. Les quatre adaptateurs se reprennent en retirant le coût |
| Assistant apprenants | Isolation de `src/Rag` : portée obligatoire, documents éligibles calculés localement, filtre chez le fournisseur, revalidation de chaque passage | Reprendre ce modèle de sécurité, pas le code : le module n'ingère que SharePoint et n'a que Pinecone comme fournisseur |
| Lien de partage | `ClientPresentation` : jeton de 256 bits, mot de passe haché, 10 essais par adresse et 50 par lien | Voir les défauts restants en section 6 |
| Entra (C2) | `MicrosoftSsoIdentityProvider` implémente l'interface SSO de `User` | Extractible le moment venu, sans Graph ni SharePoint, mais pas tel quel |
| Transcodage | **Aucun HLS dans le dépôt.** `TimelineRenderer.php` et `AudioPreparation.php` servent d'exemples ffmpeg et lisent les fichiers en mémoire | `media-worker` à écrire, en flux |

## 5. Ce que j'écarte

| Élément | Raison |
| --- | --- |
| `Ai`, `AgentWork`, `Mcp`, `Assistant`, `Preset`, `Dataset`, `Rag`, `Watch`, `WorkFolder`, `ClientPresentation`, `Progression`, `Publication`, `Chatbot`, `Composio`, `Import`, `VisualStudio`, `Voice` | Hors produit : on reprend au mieux le modèle, pas le code |
| `Affiliate`, `Category`, `Stat` | Non demandés, relations à couper dans `UserEntity` et `WorkspaceEntity` |
| `Access` | Droits par ressource, plus large que nos quatre rôles et très lié aux dossiers |
| `Microsoft` | À reprendre seulement pour C2 : on garde dès maintenant `WorkspaceMembershipOrigin` et `WorkspaceMembershipStatus` |
| Crédits, clés BYOK | Facturation par abonnement simple. La primitive de chiffrement reste |
| Plugins et thèmes (`Plugin`, `avatawork/composer`, `extra/extensions`, `composer/composer` en production) | Surface inutile. **Attention : Paystack et le thème public y vivent.** Si Paystack est nécessaire, il devient une passerelle native |
| Installateur web, `ENVIRONMENT=install` | Remplacé par `first-start.sh` |
| SQLite et ses 119 fichiers de migration | MySQL seul, y compris en test : les tests d'isolation doivent tourner sur le vrai moteur |
| Les 296 fichiers de migration | Une seule version de départ, puis des versions horodatées |

## 6. Défauts à ne pas reproduire

| Défaut | État dans le code actuel | Ce qu'on fait |
| --- | --- | --- |
| Abonnement impayé qui garde ses droits | **Corrigé en partie, vérifié.** `renew()` refuse un impayé (`SubscriptionEntity.php:488`) et les webhooks traitent l'échec. Mais la période reste fixée à 30 jours (`:523`) et rien ne retire un accès | Droits calculés depuis l'état de l'abonnement et la fin de période donnée par la passerelle (critère 12) |
| Accès contrôlé gestionnaire par gestionnaire | **Toujours vrai, vérifié.** Aucun filtre Doctrine par entreprise dans `src/` | Filtre SQL par entreprise, plus tests d'isolation sur toutes les routes (critère 10) |
| Invitation acceptée par GET, sans expiration | **Toujours vrai, vérifié** (`InvitationView.php:21`, aucun champ d'expiration) | Confirmation par POST, expiration, usage unique |
| Clé d'API en SHA-1 | **Toujours vrai, vérifié** (`ApiKey.php:46`). Absence de portée signalée par `MODULES.md`, non revérifiée | Jeton de poste distinct : empreinte SHA-256, portée limitée à l'API agent, révocable, journalisé |
| Débits sans verrou, calculs en flottants | Non revérifié : ces défauts partent avec les crédits | Quotas par mise à jour SQL conditionnelle, sinon le même défaut revient sur le stockage et les minutes |
| Recherche vectorielle dans des fichiers JSON | Signalé par `MODULES.md` | Vrai index vectoriel, à proposer à l'étape 8 |
| Ordre alphabétique des migrations | Évité par une version de départ unique | Versions horodatées |
| Mises à niveau d'options lancées par une visite d'administrateur | Non revérifié | Écartées |
| CSP en mode rapport, avec `unsafe-inline` et `unsafe-eval` | Signalé par `SECURITY.md` | CSP stricte dès le départ |
| Suppression d'espace sans résiliation, plafond de membres vérifié à l'invitation, comparaison d'adresses sensible à la casse, lecture d'utilisateur qui écrit en base | Non revérifié | À traiter pendant l'extraction, avec un test pour chacun |

**Partage public (`ClientPresentation`, à reprendre comme modèle pour `ShareLink`)**
- **Corrigé depuis `MODULES.md`** : fichiers protégés par le mot de passe, essais limités.
- **Toujours vrai** : jeton jamais renouvelé à la réactivation d'un lien, champ `metadata` réécrit par une vue publique, dépendance vers la couche de présentation.
- **À vérifier** : redirection CDN non signée, déduite du code.
- **Ce qu'on fait** : nouveau jeton à chaque réactivation, mot de passe dans sa propre colonne, URL signées de courte durée (critère 7).

**Corrigés depuis `MODULES.md`, à reprendre tels quels (vérifié)** : tâche planifiée en échec qui stoppait les suivantes (`cron.php:52`), garde de chemin (`AuthorizationMiddleware.php:32`), effacement qui purgeait toute table avec `workspace_id`, désormais bloquant pour une table non classée (`PrivacyDatabaseEraser.php:25-28`).

## 7. Écarts entre le brief et le code

| Le brief dit | Ce que j'ai trouvé | Conséquence |
| --- | --- | --- |
| `docs/BRIEF.md` | Absent : le fichier est `brief-agent-formation-logiciels.md` | Je le prends comme référence |
| Stockage compatible S3 | **Partiel.** Seuls les fichiers privés peuvent aller sur S3 (`FileSystemBootstrapper.php:78`). Aucune URL signée ni envoi en plusieurs parties dans `src/`. `STORAGE.md` décrit une branche non fusionnée | La chaîne média reste à construire |
| Workspace avec rôles | Propriétaire plus `viewer`, `editor`, `manager`. Aucune notion d'équipe | Rôles et équipes à créer |
| PHP 8.2 | **Fin de support le 31/12/2026, dans deux mois** | Je propose PHP 8.4 (support jusqu'au 31/12/2028) |
| Fichiers volumineux | `client_max_body_size` et `upload_max_filesize` à 100 Mo, 512 Mo de mémoire | Les vidéos vont directement au stockage, sans passer par PHP |
| Image Docker | Pas de ffmpeg | `media-worker` à créer |

**Point hors périmètre** : l'image d'Avatawork est épinglée sur PHP 8.2.34, et des sources tierces signalent une version 8.2.35 du 21/10/2026 corrigeant une faille. Je n'ai pas pu le confirmer sur php.net : à vérifier pour ta production.

## 8. Limites de cette note

- Je n'ai rien exécuté : ni tests, ni build, ni démarrage de la pile.
- La couverture citée date du 30/09/2026 : `Presentation` 28,5 %, `Billing` 40,6 %, `Shared` 44,8 %, `Workspace` 58,2 %, `User` 65,3 %, `Option` 68,2 %.
- Les décomptes d'imports ne voient pas les références en toutes lettres ni les chaînes de configuration.
- Le chat, la voix, le RAG, le partage et `Microsoft` ont été lus par un sous-agent. J'ai recontrôlé cinq points : déconnexion du flux, seuils du mot de passe, interface de voix, interface de confirmation, absence de Temporal dans `src/Ai`. Le reste de sa lecture n'est pas recoupé.

## 9. Suite

L'étape 2b (OpenScreen) attend ton feu vert.

La question sur la licence rejoindra le lot de questions de l'étape 3.
