# Plan de construction

Proposition du 30/10/2026, à valider avant tout code. Elle suit la section 10 du brief, intègre `docs/notes/decisions.md` et les conclusions de l'étape 0.

## En bref

- **10 lots livrables**, chacun testé par toi comme un client.
- **Environ 6 à 10 mois** pour un développeur assisté, avec C14 à C20. Ce sont mes estimations, à ±50 %, sans aucune mesure.
- **Premier parcours complet après le lot 5**, soit environ 14 à 22 semaines : une demande dans la conversation, un tuto monté, lisible sur la plateforme.
- **Le risque principal est traité d'abord** : prouver le rejeu avant de construire le reste.

## Ce que je change par rapport à la section 10

| Changement | Pourquoi |
| --- | --- |
| Nouveau lot 0 : preuve du rejeu, avant le socle | Le rejeu est le cœur du produit et il n'est pas prouvé. Mieux vaut le savoir en une semaine qu'après des mois |
| L'appairage et les échanges passent à l'étape de l'agent local | L'agent et la plateforme doivent se parler dès que la conversation existe. Seul l'envoi des vidéos reste plus tard |
| L'envoi des vidéos et le lecteur passent avant le montage (étapes 6 et 5 inversées) | Tu ne peux pas relire un montage dans la conversation si la vidéo n'arrive pas sur la plateforme |
| Le web entre dès l'agent local | Décision du 30/10. Le pilotage par l'écran vaut pour le web comme pour le bureau |

## Architecture retenue

| Composant | Technologie | Remarque |
| --- | --- | --- |
| Socle web | PHP 8.5.12, extrait d'Avatawork | Compatibilité des dépendances à vérifier en premier. Repli sur PHP 8.4 si une dépendance bloque |
| Écrans du produit | React, shadcn/ui, Tailwind 4, Vite | PHP sert d'API. Le super-admin passe en React à son tour (lots admin-react), sur les mêmes composants |
| Agent de bureau | Rust, processus séparé | Client MCP avec `rmcp`, le SDK Rust officiel de MCP. Pas de SDK Rust officiel pour Claude : appels HTTP directs |
| Capture et montage | Fork léger d'OpenScreen, en dépôt séparé | Seulement le nom, le packaging, les mises à jour et la coupure du comptage d'usage |
| Chaîne média | Rust, conteneur `media-worker` avec ffmpeg | HLS, miniatures, file de traitement |
| Base et stockage | MySQL 8.4, S3 configurable | SeaweedFS en recette |
| Paiement | Paystack natif, en francs CFA | Montants en entiers, sans centimes |

Le dépôt principal contiendra `web/`, `agent/`, `media-worker/` et `docs/`. Le brief passera dans `docs/BRIEF.md`.

## Vue d'ensemble des lots

| Lot | Étape du brief | Livrable | Durée estimée | Ce que tu testes |
| --- | --- | --- | --- | --- |
| 0 | Ajout | Preuve du rejeu | 1 semaine | Une vidéo rejouée, sans temps morts |
| 1 | 2 | Socle SaaS | 4 à 7 semaines | Inscription, paiement, équipes, invitations |
| 2 | 3 | Agent local | 3 à 5 semaines | Installer, appairer, obtenir une vidéo |
| 3 | 4 | Conversation du créateur | 2 à 3 semaines | Demander et corriger en conversation |
| 4 | 6 | Envoi et lecture | 2 à 3 semaines | Voir la vidéo en streaming |
| 5 | 5 | Montage automatique | 2 à 3 semaines | **Premier tuto complet** |
| 6 | 7 | Modules e-learning | 3 à 5 semaines | Créer et suivre un parcours |
| 7 | 8 | Assistant des apprenants | 2 à 3 semaines | Poser une question en salarié |
| 8 | 9 | Mise à jour automatique | 2 à 3 semaines | Simuler une nouvelle version |
| 9 | 10 | Industrialisation | 2 à 4 semaines | Installer comme une DSI |

Les fonctions C1 à C13 viennent ensuite, dans l'ordre que tu fixeras.

## Règles communes à chaque lot

- Branche courte, Pull Request, aucune poussée directe sur `main`, aucun secret commité.
- Tests obligatoires : isolation entre entreprises, accès aux vidéos, actions interdites, confirmations de l'agent, cloisonnement de l'assistant, selon ce que le lot touche.
- **Fiche de test client :** tu exécutes le parcours toi-même, sans script. Le lot n'est pas livré tant qu'il ne passe pas.
- Une courte note sur ce qui reste à faire.
- Je m'arrête à la fin de chaque lot et j'attends ton accord.

## Détail des lots

### Lot 0 : preuve du rejeu

**Clos le 01/11/2026.** Le rejeu à l'aveugle prévu ci-dessous a échoué (17 sur 90). Le rejeu guidé, validé par le fondateur, le remplace : 58 sur 60. Reste ouvert : la machine virtuelle, et un faux succès vu avant la série finale, qui impose un contrôle séparé du résultat. Détails dans `docs/notes/lot-0-rapport.md`.

**But :** vérifier que l'agent peut refaire une tâche à l'identique, sans temps morts, et s'arrêter quand l'écran change.

- Explorer une tâche, puis enregistrer un scénario : actions, coordonnées, capture de référence par étape.
- Rejouer sans appeler le modèle tant que l'écran est conforme. Le modèle n'intervient qu'en cas d'écart.
- Contrôler chaque étape à part de l'agent, en comparant l'écran à la référence. C'est la réponse au faux succès de la tâche 8.
- Rejouer 5 tâches 10 fois chacune, et mesurer la stabilité, la durée et le coût.
- Simuler un changement d'interface et vérifier l'arrêt.
- Refaire le test sur une machine virtuelle, sur un logiciel plus difficile et sur une application web.

**Seuils proposés :** au moins 9 rejeux identiques sur 10, tous les écarts détectés, aucun faux succès. Sinon, je m'arrête et je propose des solutions.

**Test client :** tu regardes les vidéos rejouées et tu dis si elles sont montrables à un salarié.

**Critère ajouté le 01/11/2026 :** la vidéo doit donner l'impression d'un collègue qui montre le logiciel, et non d'une machine. Le fondateur en est seul juge. Il s'applique à toutes les vidéos livrées par le produit, avec des gestes naturels, les attentes de l'agent coupées et des zooms sur les clics.

### Lot 1 : socle SaaS

- Extraction d'Avatawork par `git archive`, sans historique ni fichier ignoré.
- Retrait de tout ce que liste `docs/notes/avatawork.md`.
- Passage des crédits à l'abonnement avec quotas, décomptés de façon atomique.
- Quatre rôles, équipes, invitations refaites avec expiration et usage unique.
- Filtre SQL par entreprise et tests d'isolation sur toutes les routes.
- Paystack natif, avec droits calculés depuis la fin de la période payée.
- Écrans React pour l'inscription, le compte, les équipes et l'abonnement.
- Docker, script de premier démarrage, CI, une seule version de départ pour les migrations.

**Critères du brief :** 1, 2, 10, 12.

**Test client :** sur une machine neuve, une commande démarre tout. Tu inscris une entreprise, tu paies en mode test, tu crées 3 équipes et tu invites 15 membres en moins de 15 minutes.

### Lot 2 : agent local

Plan validé par le fondateur le 02/11/2026. Une Pull Request par étape.

| Étape | Livrable | Preuve |
| --- | --- | --- |
| 1. Fork d'OpenScreen | Dépôt privé séparé, à notre nom, comptage d'usage coupé, version épinglée | Enregistrement et export pilotés depuis l'agent |
| 2. Agent Rust | Rejeu guidé et gestes du lot 0, arrêt instantané | Mêmes tâches qu'au lot 0, au moins 9 sur 10 |
| 3. Boucle complète | Explorer, proposer, répéter, remettre en état, enregistrer, étapes facultatives, mode de secours (C14) | Une vidéo produite sans aide, web et bureau |
| 4. Reprise et contrôle | Relance automatique de la prise, contrôle du résultat séparé de l'agent | Aucun faux succès, sur des tâches nouvelles |
| 5. Plateforme | Appairage par code à usage unique, jeton de poste révocable, échanges, coût par exécution pour C12 | Tests d'isolation, jeton révoqué refusé |
| 6. Sécurité | Coffre Windows, actions interdites, journal | Aucun identifiant dans les prompts, journaux ou vidéos |
| 7. Installateur et machine dédiée | Installateur, essai du Microsoft Store, test en machine virtuelle | Installation sur le PC, puis sur la machine dédiée |

Sous 9 sur 10 à l'étape 4, je m'arrête et je propose des solutions.

Décisions du 02/11/2026 :
- L'agent passe par la plateforme, qui garde la clé Claude. Les captures y transitent sans y être stockées. Seuls les aperçus réduits d'une répétition sont gardés, chiffrés, jusqu'au film (décision du 08/11).
- Avant le lot 3, une page simple de la plateforme reçoit la demande et la validation du scénario.
- Machine dédiée : machine virtuelle Hyper-V sur le PC du fondateur.
- Signature : essai du Microsoft Store d'abord, certificat local pour les tests.

**Critères du brief :** 5, 6, 11.

**Test client :** tu installes l'agent sur ton PC, puis sur une machine dédiée. Tu génères un code sur la plateforme, tu appaires, et tu obtiens une vidéo d'un scénario validé. Tu testes aussi l'arrêt d'urgence.

### Lot 3 : conversation du créateur

- Fil de discussion en flux, avec historique et reprise.
- Outils : demande, proposition et modification du scénario, validation, répétition, enregistrement, avancement.
- Liste de confirmations imposée côté serveur.
- Exécutions suivies en base : fermer l'onglet n'arrête rien.
- Scénario affiché avec ses captures, compte rendu de fin et réponses suggérées.

**Critères du brief :** 14, en partie 13.

**Test client :** tu demandes un tuto en une phrase, tu corriges le scénario, tu valides, tu fermes l'onglet, tu reviens et tu retrouves l'avancement.

### Lot 4 : envoi et lecture

- Envoi en plusieurs parties, reprenable, par URL signées.
- Dépôt temporaire chiffré des aperçus, supprimé après validation.
- `media-worker` en Rust : HLS 360p, 720p et 1080p, miniatures.
- Lecteur hls.js avec chapitres, sous-titres et vitesse, accès par URL signées de courte durée.

**Critère du brief :** 7.

**Test client :** tu coupes le réseau pendant un envoi et tu vérifies la reprise. Tu regardes la vidéo en moins de 5 minutes. Un membre d'une autre entreprise n'y a pas accès.

### Lot 5 : montage automatique

- Voix off : ElevenLabs, OpenAI et Piper, au choix dans le back-office.
- Sous-titres WebVTT et chapitres générés depuis le scénario.
- Coupes, zooms, floutage automatique à confirmer en relecture.
- Guide écrit, exportable en PDF.
- Corrections de montage en langage naturel.

**Critères du brief :** 3, 4.

**Test client :** le premier parcours complet. Une phrase, un scénario validé, un tuto avec voix, sous-titres et guide. Tu juges 10 tutos : au moins 8 doivent être publiables sans retouche.

### Lot 6 : modules e-learning

Catalogue, parcours, quiz, attribution, suivi, relances, attestations, liens de partage, et leurs outils conversationnels.

**Critères du brief :** 8, 13.

**Test client :** depuis la conversation, tu assembles un parcours et tu l'attribues. Puis tu te connectes en salarié, tu le suis et tu obtiens l'attestation.

### Lot 7 : assistant des apprenants

Index par entreprise, réponses sourcées avec ouverture au bon chapitre, questions sans réponse remontées. Je proposerai le choix de l'index vectoriel au début de ce lot.

**Critères du brief :** 15, 16.

**Test client :** en salarié, tu poses une question couverte, puis une question non couverte.

### Lot 8 : mise à jour automatique

Rejeu sur une nouvelle version, comparaison d'écrans, refilmage ciblé, relecture, mode Nouveautés de version.

**Critère du brief :** 9.

**Test client :** tu simules un changement d'interface sur 2 étapes. Seuls les chapitres touchés sont refaits, et le parcours publié ne change qu'après ta validation.

### Lot 9 : industrialisation

Installateur signé, MSI, mises à jour de l'agent, supervision des postes, sauvegarde testée, export SCORM et xAPI.

**Test client :** tu installes par MSI comme une DSI, et tu restaures une sauvegarde sur un environnement vierge.

## Préparation des fonctions C1 à C13

Rien n'est construit avant ta demande, mais le modèle de données les accueille dès le lot où chaque objet apparaît.

| Fonction | Ce qui est prévu |
| --- | --- |
| C2 | Origine et statut des adhésions, conservés depuis Avatawork |
| C5 | Langue portée par les sous-titres, les guides et les voix |
| C6, C7 | Événements de lecture par étape, zones de clic et champs dans `ScenarioStep` |
| C8 | Version du contenu inscrite sur chaque attestation |
| C9 | Entreprise rattachable à un compte partenaire |
| C12 | Coût enregistré à chaque exécution, dès le lot 2 |

## Risques

| Risque | Effet | Parade |
| --- | --- | --- |
| Rejeu instable | Le cœur du produit ne tient pas | Lot 0, avec arrêt si les seuils ne sont pas atteints |
| Faux succès de l'agent | Vidéo fausse en relecture | Contrôle d'étape séparé |
| Capture impossible en machine virtuelle | Mode dédié limité à un PC physique | Mesure au lot 0 |
| OpenScreen change de format | Rupture de l'agent | Version épinglée et tests de contrat |
| Dépendances PHP 8.5 | Retard du socle | Vérification en premier, repli sur 8.4 |
| Installateur non signé jusqu'au lot 9 | Avertissement Windows, écart avec le client final | Essai du Microsoft Store au lot 2, certificat local pour tes tests |

## Décisions à prendre avant de commencer

Tranchées le 31/10/2026, voir `docs/notes/decisions.md`. Restent ouverts :
- la liste des applications du lot 0 ;
- le choix de signature, après un essai de publication par le Microsoft Store au lot 2.

Placement proposé de C14 à C20 :

| Fonction | Lot |
| --- | --- |
| C14 Mode de secours | 2 |
| C15 Rapport de fin, C18 Pause et reprise, C19 Consommation annoncée | 3 |
| C20 Dictionnaire d'espace | 5 |
| C16 Preuve de fraîcheur, C17 Diagnostic clair | 8 |
