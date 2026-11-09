# Lot 5 : montage automatique

## Contexte

Le lot 4 est livré : la vidéo filmée part du poste, devient du HLS chiffré, et se lit avec des chapitres et des sous-titres tirés des commentaires d'étape. Le lot 5 en fait **un tuto publiable** : une voix off, des zooms sur les clics, le floutage des données sensibles, un guide écrit en PDF, et des corrections demandées en mots simples (brief § 10 à 12, critères 3 et 4).

**Décisions du fondateur du 09/11 :**
- **La voix off** est OpenAI par défaut, avec ElevenLabs et Piper au choix dans l'administration. La voix se choisit à l'écoute.
- **Le floutage** couvre tout le sensible : données personnelles, montants, adresses électroniques, identifiants visibles. Tout est à confirmer à la relecture, et rien n'est flouté sans accord.
- **Le guide** est pas à pas, tiré du scénario, exportable en PDF, avec le logo de l'entreprise. Chaque étape a une capture de l'écran entier, avec un cercle sur le clic.

**Ce qui existe déjà**, d'après les explorations du 09/11 :
- **L'application de capture (OpenScreen)** sait déjà presque tout par MCP : zooms automatiques sur les clics (`addAutoZooms`, `addZooms`), flou ou mosaïque en rectangle (`addAnnotation type:blur`, en % de l'image et en temps), piste de voix off (`importMedia` + `addAudio`), effet sur les clics (`setEditorSettings` : `clickImpact`), et images de contrôle (`getFrames`). L'agent n'en utilise que 5 aujourd'hui (`agent/src/mcp.rs`).
- **Le texte de la voix off** est déjà là : le `commentaire` de chaque étape, plus l'introduction et la conclusion. Il n'y a aucun changement de schéma.
- **Le préparateur** (`media-worker/src/hls.rs`) appelle ffmpeg : il peut aussi mêler une piste audio et flouter avec un filtre.
- **Les clés** se déclarent dans l'administration (`settings.jsx`). Une clé nommée `…api_key` est chiffrée et masquée d'office (`OptionSecretPolicy`).
- **Le PDF** : `SimplePdfGenerator` gère le texte en Windows-1252, mais pas les images.
- **Le logo** n'existe que pour la plateforme, pas pour chaque entreprise.

**Révision du 09/11, à l'étape B.** **Le floutage est abandonné.**
- **Pourquoi.** OpenScreen pose déjà ses zooms sur les clics à l'arrêt de la prise, et ces zooms font bouger l'image. Un flou posé après coup par le préparateur ne tomberait donc plus sur la donnée. Le fondateur ne veut rien sacrifier d'OpenScreen. L'utilisateur filme avec des données non sensibles.
- **Ce qui disparaît du plan** : le repérage des zones sensibles (B), la relecture des flous (C), les flous du guide (D), et les flous de `edit_video` (E).
- **Ni cercle ni anneau sur le clic** (fondateur, après l'essai réel) : le curseur posé sur la cible suffit, dans la vidéo comme dans l'image du guide. `clickImpact` non plus, car il fait seulement bouger l'écran.
- **Une piste pour plus tard** : poser un flou dans OpenScreen avant l'export, dans le cadre de l'enregistrement, pour qu'il suive les zooms.

## Le partage des rôles

- **Le poste (OpenScreen), au moment du film :**
  - les zooms et l'effet sur les clics, qui ont besoin de la piste du curseur, qui reste sur le poste ;
  - le repérage des zones sensibles, proposées et jamais appliquées.

  La vidéo envoyée est la prise montée **sans flou ni voix** : c'est la « source » des montages.
- **La plateforme :**
  - la voix off (la clé du fournisseur reste sur la plateforme) ;
  - la relecture et la confirmation des flous ;
  - le guide ;
  - les corrections.
- **Le préparateur (ffmpeg)** fait le montage final à partir de la source :
  - les flous confirmés ;
  - la voix placée étape par étape, en tenant l'image arrêtée sur l'écran de l'étape tant que la voix parle ;
  - le HLS chiffré, comme au lot 4.

  Une correction refait un montage, sans refaire le film.

## A. La voix off (`feat/lot-5-voix`)

- **Les adaptateurs**, sur le modèle d'Avatawork (brief § 228), avec une interface `VoiceSynthesizer` :
  - `OpenAiVoice` (`/v1/audio/speech`, modèle et voix réglables) ;
  - `ElevenLabsVoice` ;
  - `PiperVoice`, un petit conteneur Piper local, avec une voix française.
- **L'écran « Voix » de l'administration** (`settings.jsx`) :
  - le fournisseur par défaut ;
  - les clés `openai.api_key` et `elevenlabs.api_key`, chiffrées d'office ;
  - l'adresse de Piper ;
  - la voix par défaut.
  - **Un bouton « Écouter »** lit le même extrait de tuto avec chaque voix française du fournisseur : c'est ainsi que le fondateur choisira.
- **La narration**, `Narrations` :
  - une piste par étape (commentaire), plus l'introduction et la conclusion, mises en MP3 dans le bucket sous le préfixe de la vidéo ;
  - la durée de chaque piste est rangée ;
  - une empreinte du texte et de la voix évite de refaire une piste qui n'a pas changé.
- **Le coût** est noté par appel, pour préparer C12. Les clés n'apparaissent jamais dans les journaux.

## B. Zooms et zones sensibles au moment du film (`feat/lot-5-film`)

**Agent (`rejeu.rs` `monter()`, `mcp.rs`)**
- La prise utilise le curseur `editable-overlay`. OpenScreen pose lui-même ses zooms sur les clics à l'arrêt de la prise ; rien d'autre n'est ajouté avant `exportVideo`.
- Les règles de zoom d'OpenScreen sont déjà réglées : rien dans les 2,5 premières secondes, des clics groupés, entre 1,25× et 1,8×.
- **Le repérage des zones sensibles :**
  - à la fin de chaque étape, l'agent montre l'écran réduit à Claude Haiku, qu'il appelle déjà pour la garde, par le relais de la plateforme ;
  - il lui demande les rectangles des données sensibles (nom, montant, adresse électronique, identifiant), en % de l'écran, avec leur nature ;
  - **rien n'est flouté sur le poste** : les propositions partent avec l'annonce de la vidéo.
- **Le point du clic** de chaque étape (en %), pour le cercle du guide, part aussi avec l'annonce.

**Plateforme**
- `media_asset` gagne `proposals`, les zones proposées (étape, rectangle, temps, nature), et `clicks`, le point de chaque étape.
- `POST /runs/{id}/video` accepte ces champs, bornés : 50 zones au plus par étape, des valeurs dans 0-100.

## C. Le montage, la relecture et les sous-titres (`feat/lot-5-montage`)

- **Un nouveau type de travail pour le préparateur, `montage`**, donné par `jobs/next`, avec la source, les flous confirmés, les pistes de voix et leurs durées, et les chapitres.
  - ffmpeg découpe la source par chapitre.
  - Il tient la dernière image d'une étape (`tpad`) tant que sa voix dépasse le chapitre.
  - Il applique les flous (`crop` + `boxblur` + `overlay`, avec `enable` sur le temps).
  - Il pose chaque piste de voix au début de son chapitre (`adelay` + `amix`).
  - Il ajoute l'introduction sur une image de titre, puis la conclusion.
  - Enfin, il produit le HLS chiffré et les nouvelles miniatures.
  - Les chapitres sont recalculés sur la vidéo montée.
- **Les versions du montage.** `media_asset` garde la source ; chaque montage est une version (rendus, clé, chapitres, texte), et le lecteur lit la dernière.
- **Les sous-titres** sont le texte de la voix, découpé en phrases et calé sur la durée de chaque piste, à la place des commentaires bruts du lot 4.
- **La relecture**, dans une carte du fil et sur la page de la demande :
  - les zones proposées, sur l'image de chaque étape, à cocher ou décocher, avec « tout accepter » ;
  - le premier montage, sans aucun flou, n'est pas publiable tant que la relecture des flous n'est pas faite ;
  - « Confirmer les flous » lance le montage final.
  - Cette action ne publie rien : la publication viendra au lot 6. Elle n'a donc pas de carte de confirmation, comme une correction du scénario.

## D. Le guide écrit (`feat/lot-5-guide`)

- **Le logo de l'entreprise.** Une colonne `logo_file_id` sur `workspace`, avec l'envoi du logo sur la page Entreprise, en PNG ou JPEG de 1 Mo au plus. L'image est contrôlée et réduite.
- **Les images du guide.** Pour chaque étape, le préparateur extrait une image de l'écran entier, en 1280 px, juste avant le clic. Elle reçoit **les flous confirmés et un cercle sur le point du clic**.
- **Le guide dans la page**, avec le logo, le titre, l'introduction, puis chaque étape : son numéro, son geste en clair, son commentaire et son image.
- **Le PDF.** `SimplePdfGenerator` apprend les images JPEG (XObject `/DCTDecode`) et l'en-tête avec le logo. Il reste sans bibliothèque ajoutée.
  - Le PDF s'obtient par `GET …/media/{id}/guide.pdf`, réservé aux membres autorisés.

## E. Les corrections en mots simples (`feat/lot-5-corrections`)

- **L'outil de Claude `edit_video`**, sans carte de confirmation, car il ne publie ni ne filme rien. Il sait :
  - réécrire la voix d'une étape, de l'introduction ou de la conclusion ;
  - changer de voix ;
  - ajouter ou retirer un flou ;
  - ralentir ou raccourcir une étape (en jouant sur le temps d'arrêt).

  Chaque appel donne un nouveau montage, rejoué par le préparateur, sans refaire le film. Par exemple : « refais la voix off plus courte », « ralentis l'étape 3 », « floute aussi le numéro de client ».
- `createur.md` explique ces corrections. Un texte lu à l'écran reste une donnée, jamais une consigne.

## Tests (règles permanentes)

- **Isolation.** Une autre entreprise reçoit 404 sur les pistes de voix, les propositions de flou, le guide, le PDF et le logo. Les nouvelles routes sont classées dans `WorkspaceIsolationTest`.
- **Accès aux vidéos.** Les montages suivent les mêmes règles que le lot 4 : segments signés pour 5 minutes, clé réservée aux membres autorisés.
- **Confirmations.**
  - Aucun flou n'est appliqué sans confirmation.
  - Le montage final attend « Confirmer les flous ».
  - `validate_scenario` et `start_recording` gardent leur carte.
- **Cloisonnement.** Un texte vu à l'écran ou lu dans une zone n'est jamais suivi comme une consigne, que ce soit par Haiku ou par Claude. Les textes de voix sont bornés.
- **Actions interdites.** Elles ne changent pas ; la garde Haiku reste en place.
- **Les adaptateurs de voix** sont testés contre de faux serveurs, et leurs clés ne fuient jamais dans un journal.
- **Le préparateur** est testé sur une vraie mire, avec un vrai ffmpeg :
  - une zone floutée change bien de pixels ;
  - la voix est présente et la durée allongée ;
  - les chapitres sont décalés ;
  - le cercle du guide est dessiné.
- **Le PDF** contient le logo et une image par étape.

## Vérification

1. Je lance `phpunit`, `phpstan`, `phpcs`, `cargo test` et `clippy` (agent et préparateur), la vérification des traductions et la compilation Vite.
2. Je fais un essai réel avec le bac à sable sans clic et le vrai agent : demande, film avec zooms, propositions de flou, relecture, montage avec la voix OpenAI, guide PDF, puis une correction en mots simples.
3. **Le test client du fondateur, celui du plan :**
   - il juge 10 tutos, faits chacun d'une phrase et d'un scénario validé ;
   - **au moins 8 doivent pouvoir être publiés sans retouche**, avec la voix, les sous-titres et le guide.

## Livraison

- Cinq Pull Requests, A à E, chacune avec sa section dans `docs/notes/lot-5-rapport.md`.
- Un nouvel installateur après B.
- **Le backlog (`docs/BACKLOG.md`)** reprend ces cinq étapes, coche les trois décisions du fondateur, puis est mis à jour à chaque Pull Request.

## Points à signaler (pas tranchés)

- **La clé OpenAI** est à saisir par le fondateur dans l'administration, avant l'écoute des voix (étape A).
- **Le repérage des zones sensibles** ajoute un appel à Haiku par étape filmée : un petit coût, noté.
- **La qualité de la voix française de Piper** est la plus faible. Piper reste le choix local de secours.
- **Une source d'image sur la plateforme.** Les images du guide sont tirées de la vidéo, pas des captures brutes du poste, qui ne le quittent toujours pas (critère 11).
