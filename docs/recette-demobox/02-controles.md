# Diagnostic technique et plan de contre-recette

[Décision](README.md) · [Observations par écran](01-parcours-utilisateur.md) · [Rendus](03-medias.md)

## Périmètre et traçabilité

Dépôt local `678d8605`, 20 décembre 2026. Application locale sur le port 8000. Les supports courants sont ceux du scénario fictif Lumen. Contrôle de cohérence du manifeste web local avec le conteneur et de sept fichiers applicatifs clés, sans prétendre à une reconstruction complète de l’application web. Reconstruction de `media-worker` et `film-studio` sur les sources du dépôt, activation locale en préservant les volumes. Le scénario initial avait été rédigé avant le remplacement du studio. Le rendu, le réimport et le montage ont ensuite été réalisés avec les moteurs reconstruits. Les empreintes de `atelier.mjs`, `produire.mjs` et `SANS-ECRAN.md` concordent avec celles du dépôt.

La recette a utilisé l’interface pour créer les objets, valider le film et importer le PDF puis le MP4. Pour les preuves complémentaires, lectures dans le périmètre de l’espace, par les services métier, requêtes en lecture seule et fichiers du projet de film créé. L’activation des moteurs locaux n’est pas une correction du code applicatif. Aucun fichier produit n’a été modifié. Les fichiers de ce dossier documentent les essais.

### Vérifications exécutées

| Vérification | Résultat et portée |
|---|---|
| PHP sur la base de tests déjà présente | 2 465 tests, 22 505 assertions, une erreur de vérification de chaîne d’audit dans un test et trois échecs. Dérive de mapping sur `video_vision_job`, 116 migrations exécutées pour 115 attendues et une migration sans fichier. Ne pas en déduire que le journal de l’espace est corrompu. |
| PHP en environnement isolé | Après initialisation des bases de test et de travail requises, MySQL 8.4.10 éphémère et 115 migrations, **2 465 tests et 22 507 assertions OK** en 3 min 08 s. Un premier amorçage incomplet de cette base temporaire a été écarté puis rejoué avec son initialisation complète. Aucun effacement de la base initiale. |
| Construction des moteurs | Deux suites dans les journaux de construction, 37 et 7 tests réussis. Vérifier à part le résultat éditorial et la destination réelle des objets. |
| Interface | `node scripts/check-ui-primitives.mjs` et `node scripts/check-product-locale.mjs` passent depuis `web`. Contrôles statiques seulement. Audit sans livraison de code front, pas de nouvelle compilation Vite dans ce lot. |
| Catalogue avant et après | 38 → 39 médias prêts hors attente de validation. Les 38 lignes historiques sont identiques après décalage du rang. Aucun signalement structurel dans les deux passages. [Résultat final](integrite-apres.csv). |
| Lecture de bout en bout | Écoute intégrale des deux bandes-son Lumen, inspection d’images datées, extraction et lecture des sept SRT et treize VTT, mesures FFprobe et EBU R128, contrôle des PDF par page et des sept PNG, décodage complet des sept clips. Écoute partielle des répétitions et lecture des échanges. |

### Rejouer le contrôle de stockage

Depuis la racine PowerShell, fournir l’identifiant de l’espace courant dans `$env:QA_WORKSPACE`. Le script PHP reçu sur l’entrée standard utilise le filtre de périmètre et une transaction de lecture seule. Il n’écrit ni identifiant personnel, ni URL signée, ni secret dans les résultats. Les appels de lecture des playlists et des tailles d’objets peuvent prendre du temps.

```powershell
Get-Content -Raw -Encoding UTF8 docs/recette-demobox/verifier-medias.php |
  docker exec -i -e "QA_WORKSPACE=$env:QA_WORKSPACE" agent_formation_app php
```

Le rang 1 du fichier livré correspond au tutoriel Lumen. Avant, 38 médias, 1 790 221 ms, 152 chapitres, 132 commentés, 411 repères, 113 variantes, 1 384 segments et 1 626 objets. Après, 39 médias, 1 843 671 ms, 159 chapitres, 139 commentés, 424 repères, 116 variantes, 1 426 segments et 1 691 objets. Le décompte d’objets porte sur les segments et ressources déclarées, dédupliqués par nom dans chaque média. Le script vérifie les durées et les ruptures avec tolérance de 500 ms, la taille des objets et le nombre d’entrées VTT. Il ne contrôle ni vérité, ni visibilité, ni mixage, ni décodage complet du catalogue. Une absence de livrable optionnel ne déclenche pas d’alerte.

## Corrections ordonnées et tests imposant un résultat observable

Les chemins `src/` et `resources/` sont relatifs à `web/`. Les autres moteurs sont à la racine du dépôt. Les lignes se rapportent à la révision auditée. Les interventions proposées restent à implémenter. P0 bloque une livraison client sur le chemin testé, P1 dégrade fortement la fiabilité, P2 concerne la fluidité ou la montée en charge.

### P0.1 · Le film existe, le dépôt échoue

- **Preuves.** `docker-compose.yml:60–61,153–185` distingue le stockage interne et l’adresse publique. Valeur effective de l’adresse publique dans l’application locale, `http://127.0.0.1:8333`. Le studio est isolé. Une requête HEAD depuis le studio vers cette destination renvoie `ECONNREFUSED`. Le studio annonce zéro image déposée au scénario et deux `fetch failed` après le rendu. `src/Agent/Application/FilmJobs.php:129,151–153` prépare des adresses publiques pour les images et les deux dépôts vidéo. `film-studio/atelier.mjs:228–265` lit le MP4 puis le dépose avant notification. `FilmJobs.php:561–580` clôt après deux essais. Diagnostic solide pour ce déploiement local. Ne pas extrapoler aux environnements dont le stockage est joignable.
- **Action.** Donner au studio une destination de dépôt dédiée et joignable via le service applicatif, avec accès limité à la tâche, sans élargir son accès au réseau privé. Vérifier la capacité de dépôt avec un petit objet de test avant calcul. Persister un bordereau avec empreinte, durée, pistes et état de transfert. Distinguer « rendu prêt », « dépôt en attente », « disponible » et « échec du rendu ». Une reprise doit transférer les octets existants sans rappeler le réalisateur.
- **Contre-recette.** Rendre 20 s, interrompre uniquement le dépôt en environnement isolé, le rétablir puis cliquer deux fois sur reprendre. Attendre un rendu, une version active, une seule facturation de chaque prestation, un MP4 lisible, le SRT accessible et un message explicite en cas d’échec. Vérifier le coût même si la notification finale échoue.

### P0.2 · Les deux voix se superposent

**Défaut de contrat confirmé.** `src/Ai/Application/VideoVision/VideoVisionPrompts.php:308,740` et `src/Agent/Application/Narrations.php:29–32,203–215` ne partagent aucune valeur littérale. `src/Conversation/Application/VideoVisionAssetBridge.php:267–271` recopie le résultat tel quel. Sur le nouvel objet, lecture réelle de la recommandation `keep_original` et du calcul `Narrations::audioMode` donnant `duck_original_under_voiceover`. Les sept étapes demandent la conservation du son original.

| Valeur de l’analyseur | Valeur à traduire vers le moteur | Attente |
|---|---|---|
| `keep_original` | `keep_original_only` | Garder la piste parlée sans créer une autre voix sur les mêmes phrases |
| `voiceover_only` | `replace_with_voiceover` | Remplacer la source |
| `duck_with_cues` | `duck_original_under_voiceover` | Baisser l’ambiance pendant la voix et préserver les signaux distincts |

`src/Agent/Application/MediaJobs.php:150,214–245,921–945` configure des gains de 0,18 en atténuation et 0,95 sur les passages signalés. `media-worker/src/montage.rs:180–258,477–487` privilégie le signal à préserver sur la fenêtre de parole. Les voix peuvent donc coexister presque à plein volume. Une normalisation du niveau seul ne corrigerait pas le chevauchement.

**Action et test.** Unifier les énumérations à la frontière et à la lecture des anciennes valeurs, conserver la priorité d’un choix manuel et signaler toute valeur inconnue. Vérifier les trois modes avec et sans voix source, avec une ambiance et un signal bref. Mesurer la cohérence des pistes et écouter à 8,3 / 12,45 / 17,5 / 29,4 / 39 s sur ce cas. Visée minimale, une seule parole intelligible à la fois, aucun mot coupé, aucun crédit voix débité pour une synthèse inutile. Le rendu sans voix ajoutée doit garder les bons repères.

### P0.3 · Présentation blanche et réponses contradictoires

**Image.** `resources/assets/js/product/pages/webinar-live.jsx:2303` charge le lecteur de présentation. Dans `media/PdfViewer.jsx:168–238`, le canevas est masqué jusqu’à résolution de la promesse de dessin. Un échec peut être absorbé par un bloc de capture vide. L’état observé est un canevas de 1 011 × 568, puis 1 173 × 660 en plein écran, opacité zéro sur les quatre pages. Les métadonnées, le script et le compteur changent. Le même PDF est lisible hors du lecteur. La cause précise de la promesse non aboutie reste à isoler. Instrumenter chargement, annulations, changement de dimensions, durée et erreur de rendu par page. Conserver la dernière image valide et proposer la page rasterisée côté serveur en secours. Ne lancer l’introduction qu’après première page visible.

**Voix et texte.** `pages/webinar-live.jsx:914` appelle la réponse à la question. `src/Learning/Application/WebinarBroadcastService.php:650–690` injecte la question dans le relais puis génère séparément le texte enregistré. `webinar-relay/server.mjs:1101–1117` limite le contexte injecté à 700 caractères. `WebinarBroadcastService.php:916–947` borne à quatre résultats, 450 caractères par extrait, considère les six premières pages puis limite l’ensemble à huit extraits. La ligne 971 et les replis 1022–1023 encouragent le rappel ultérieur même sans processus de suivi. Produire une réponse vérifiable avec la page pertinente, conserver la transcription réellement diffusée et attendre l’accusé de diffusion avant « Résolue ». Si aucune source ne couvre la question, le dire et ne promettre aucun envoi.

**Test.** Réimporter le PDF de quatre pages, comparer les pixels visibles en taille normale et en plein écran, avancer et reculer rapidement. Demander « effectif inconnu, P2 ? », exiger « demander l’effectif avant de classer » dans les deux canaux et une référence à la page 2. Interroger ensuite L-42 et une règle sur une septième page ajoutée dans une copie de test. Couper le relais en test et vérifier que la question reste récupérable.

### P0.4 · Export du menu titre

`resources/assets/js/product/pages/sop-studio.jsx:1814–1816,2181,2946` accepte un document optionnel, mais transmet directement la fonction au gestionnaire de sélection du menu titre. L’événement est donc pris pour le document. `canvas/Slides.jsx:146–154,285` transforme l’entrée inconnue en chaîne. L’aperçu imprimé confirme la chaîne `[object CustomEvent]`. Appeler explicitement `onSelect={() => exportSlidesPdf()}`, valider la structure de l’entrée et bloquer un export non conforme. Les deux accès doivent rendre quatre pages 16:9 avec les mêmes quatre titres, sans chaîne d’événement. Vérifier aussi l’annulation et le retour au thème précédent.

### P1 et P2 · Autres points reproductibles

| Priorité | Piste vérifiée | Modification et test de sortie |
|---|---|---|
| P1 | `src/Learning/Application/WebinarLiveSessions.php:444,2794` filtre le test par webinaire et indicateur de répétition. | Ajouter une clé de session aux tours, questions et état du relais. Nouvelle répétition vide, reprise explicite seulement, aucune entrée dans les statistiques publiques. |
| P1 | `src/Assistant/Application/SopStudio.php:488,991–1054` et `pages/demo-knowledge-panel.jsx:760` traduisent dans l’interface « ready » et « indexed » par le même badge. Les deux Lumen ont `ready`, version publiée 0, zéro segment et texte extrait vide, avec 4 752 et 4 455 octets de brouillon. Le PDF est `indexed`, cinq segments, non visible directement par les apprenants. | Séparer état du fichier, statut éditorial et disponibilité en recherche. Restituer une absence motivée si la source demandée est introuvable. Contrôler l’index sur la version publiée. Tester un brouillon puis sa publication en bac d’essai et son retrait. |
| P1 | `src/Conversation/Application/VideoVisionJobs.php:273–301` enregistre l’analyse avant création du média et ignore certaines exceptions du pont. `VideoVisionAssetBridge.php:287–295` démarre le traitement. `MediaJobs.php:921–945,1002–1033` annonce un premier média prêt avant le montage et les documents. | Renvoyer des états séparés et une raison si le passage au média échoue. Une demande qui exige un clic doit attendre un clic. Sinon, annoncer le démarrage automatique et ses coûts dès le départ. |
| P1 | `src/Agent/Application/MediaPlayback.php:435`, `VideoVisionAssetBridge.php:641`, `MediaJobs.php:264–280` et `media-worker/src/rendu.rs:98–139`. Les documents et clips utilisent des repères source, le lecteur utilise les placements montés. | Conserver les deux horloges. Tester 24/25/30 i/s, source et montage, première image de chaque clip après découpe, titres et preuve de l’étape. Contrôler la remise à zéro des horodatages avant superposition. |
| P1 | `src/Presentation/RequestHandlers/Admin/Api/Workspaces/AdjustWorkspaceCreditsRequestHandler.php:62` autorise jusqu’à 200 caractères comme référence. `src/Billing/Application/Services/Credits.php:785,883` écrit dans `credit_entry.reference`, VARCHAR(64) mesuré. | Séparer motif et identifiant d’opération court et idempotent. Tester 2, 3, 64, 65, 200, 201 caractères, accents et double clic sur base fictive. Zéro écriture si refus, une si succès. |
| P1 | `pages/chat.jsx:3005,3039,3961–3965` donne priorité au texte du routeur et peut rouvrir un document sans identifiant. | Consommer le modèle une fois. Après modification, rafraîchissement, erreur de crédit et réouverture, conserver la saisie exacte et retrouver le dernier document. |
| P1 | `src/Learning/Application/LearningPaths.php:82–94,128–134` refuse le cours brouillon. `pages/paths.jsx:343` désactive seulement une liste vide. `src/Conversation/Application/Tools/BuildPathTool.php:36` demande confirmation pour publication. | Partager un diagnostic de publication entre l’UI, le chat et l’API. Éviter une confirmation vouée à l’échec. Vérifier aussi dépublication ou suppression du dernier cours. |
| P1 | `src/Learning/Application/Courses.php:174–196,904` vérifie la présence des leçons, les leçons prévues, le quiz, la grille orale et les fichiers. L’existence d’un webinaire n’atteste pas sa disponibilité. | Tester sur données isolées un agent inactif puis actif, un fichier en attente et un média publié sans accès apprenant. Fournir des erreurs localisées par leçon, même en cas de changement après publication. |
| P1 | `src/Workspace/Application/BrandKitExtractor.php:350,431,500` fusionne les apports et prépare les consignes. `visuals/NapkinVisualNode.jsx:365,512` et `visuals/visual-code-block.jsx:198` ont un fond de repli blanc. | Prévisualiser la fusion avant application et comparer le manifeste effectif au kit sur le document, les images et le film. Vérifier chaque branche avec un graphe dont un connecteur croise une autre carte. |
| P2 | `src/Learning/Application/Library.php:46–71` charge les médias prêts, tutoriels et relectures avant déduplication. `pages/AddToCourseDialog.jsx:69` utilise le premier élément récent par défaut. | Filtrer et paginer après sélection du dernier média par demande en base, mesurer à 40, 1 000 et 10 000 éléments. Pas de lenteur chiffrée alléguée ici. Exiger une destination lisible et prévenir les doubles ajouts. |
| P2 | `pages/inspiration.jsx:159–164` traite la demande avant ouverture du fil. `src/Conversation/Infrastructure/ConversationModuleBootstrapper.php:108` enregistre l’atelier, tandis que le chat affiche encore des libellés 2D historiques. | Exposer les capacités réellement actives et les temps estimés. Simuler une création de fil interrompue, conserver la demande et le sujet, retirer le mode sans laisser sa consigne technique. |
| P2 | `pages/members.jsx:443–462,566` connaît l’expiration par ligne. `src/Learning/Application/Webinars.php:905–910` utilise le maximum entre présence calendaire et durée suivie. | Filtrer les invitations en attente par validité. Séparer présence et activité vidéo. Tester un onglet laissé ouvert, une reconnexion et une sortie sans signal de fin. |

## Observations antérieures, hors note des moteurs actuels

Ces données servent uniquement à choisir des tests de non-régression. Elles ne permettent pas d’attribuer un défaut au code actuel.

- Un ancien exemple de 40,6 s sur la presse X200 associait vers 24,37 s une indication orale de disponibilité à un écran de danger. Avant toute réutilisation de ce média, faire valider la correspondance image, son et signal par son responsable métier. Le correctif de cadence présent dans le dépôt est postérieur à la vidéo. Rejouer sur des signaux de test sans enjeu de sécurité.
- Une ancienne voix avait lu une formule conversationnelle vers 54 s, sans texte correspondant dans les sous-titres. Ajouter un test qui compare texte autorisé, rendu de parole et sous-titres.
- Cinq anciens parcours publiés sans cours et des affectations ou attestations historiques justifient un contrôle d’intégrité. La suppression en cascade d’une liaison est une piste à vérifier, sans cause établie. Un ancien webinaire cible 15 min mais affiche 548 min de présence, avec 32 874 s entre entrée et sortie et zéro seconde de visionnage suivie pour cette ligne.
- Les contrôles historiques des médias et certificats n’ont pas servi à estimer la qualité de génération Lumen.

## Test ciblé livré pour le contrat audio

[verifier-audio.php](verifier-audio.php) lit un seul média de l’espace indiqué. Pour le cas de cette recette, définir `$env:QA_MEDIA` sur `01a29188-5d37-72e2-ab67-a2bae8e254f7` et renseigner `$env:QA_WORKSPACE` comme pour l’inventaire.

```powershell
Get-Content -Raw -Encoding UTF8 docs/recette-demobox/verifier-audio.php |
  docker exec -i -e "QA_WORKSPACE=$env:QA_WORKSPACE" -e "QA_MEDIA=$env:QA_MEDIA" agent_formation_app php
```

**Résultat observé avant correction, code de sortie 1.** Analyse `keep_original`, aucun choix manuel, attendu `keep_original_only`, effectif `duck_original_under_voiceover`, source et voix placées sur les étapes 1 à 7. Rejouer sur un nouveau rendu après correction. Le code 0 vérifie le contrat et les placements en conservation seule. Il faut toujours écouter le mix et rejouer les autres modes.
