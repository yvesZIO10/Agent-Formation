# Lot 5 : montage automatique

Décisions du fondateur du 09/11 :
- **Voix off** : OpenAI par défaut, ElevenLabs et Piper au choix. La voix se choisit à l'écoute.
- **Floutage** : tout le sensible, et rien sans confirmation.
- **Guide** : pas à pas, en PDF, avec le logo de l'entreprise et une capture de l'écran entier, le curseur sur la cible.

## A : la voix off

**Fournisseurs** (`src/Ai/Application/Voice`, `src/Ai/Infrastructure/Voice`)
- Une interface `VoiceSynthesizer` et trois adaptateurs :
  - `OpenAiVoice` : `/v1/audio/speech`, modèle `gpt-4o-mini-tts` par défaut (réglable), 11 voix, avec la consigne « formateur calme et clair, en français ». Sa voix par défaut est Coral.
  - `ElevenLabsVoice` : la liste des voix du compte et le modèle `eleven_multilingual_v2`.
  - `PiperVoice` : le serveur Piper local, avec la voix française `fr_FR-siwis-medium`. Rien ne sort de la plateforme.
- OpenAI et ElevenLabs passent par le client HTTP gardé, en HTTPS seulement, avec une taille et une durée bornées.
- Les clés `openai.api_key` et `elevenlabs.api_key` sont chiffrées et masquées d'office.
- **Une clé n'apparaît jamais dans un message d'erreur.** Le test a trouvé qu'OpenAI recopie la clé refusée dans sa réponse : elle est maintenant masquée.
- `Speech` lit la durée d'un WAV, même quand le WAV est envoyé en continu sans taille annoncée, et construit un WAV à partir de PCM.

**Administration** : Paramètres › Voix off
- Le fournisseur utilisé, les clés, le modèle et la voix OpenAI, la voix ElevenLabs et l'adresse de Piper.
- **« Écouter et choisir »** : le même extrait de tuto, lu par chaque voix des fournisseurs réglés. Un clic écoute, « Choisir » retient la voix et le fournisseur, et « Enregistrer » garde le choix.
- Deux routes, réservées aux administrateurs : `GET /admin/api/voices` et `POST /admin/api/voices/sample`.
- **Correction trouvée au contrôle dans Chrome** : Chrome remplissait l'adresse de Piper avec l'identifiant de connexion enregistré, et la clé OpenAI avec le mot de passe. Un clic sur « Enregistrer » aurait gardé le mot de passe comme clé. Les champs des paramètres refusent désormais le remplissage automatique.

**Pistes de la vidéo** : `Narrations`
- Il y a une piste pour l'introduction, une pour chaque étape qui a un commentaire, et une pour la conclusion. Le texte est lu en clair, sans Markdown.
- Chaque piste est rangée dans le bucket, sous le préfixe de la vidéo. Sa durée est notée dans la nouvelle colonne `media_asset.narration`, ajoutée par la migration `Version20261109150000`.
- L'empreinte du fournisseur, de la voix et du texte évite de refaire une piste qui n'a pas changé : corriger un commentaire ne paie que cette piste.
- Le montage (étape C) appellera `prepare()`. Aucune route ne sert encore les pistes.

**Piper local** : un service `piper` dans `docker-compose.yml`, sous le profil `piper`, sans port publié. Son adresse est `http://piper:5000`.

**Tests**
- `VoiceProvidersTest` :
  - les requêtes envoyées aux trois fournisseurs (adresse, en-têtes, corps) ;
  - le refus d'une voix inconnue ou d'un identifiant douteux, sans aucun appel ;
  - la clé absente des erreurs ;
  - la durée des WAV et du PCM.
- `VoiceOverTest` :
  - la liste des voix et l'extrait ;
  - les refus 422 et 502 ;
  - pour un propriétaire, un créateur ou un anonyme : refus, et aucun appel payé ;
  - les pistes faites une seule fois, puis seule la piste corrigée est refaite ;
  - aucune voix sans clé.
- **Résultats** :
  - `phpunit` : 1237 tests OK ;
  - `phpstan` : aucune erreur ;
  - `phpcs` : aucune erreur ;
  - traductions complètes ;
  - Vite compile.

**Écarts avec le plan, à valider**
- **Format des pistes.** Elles sont en WAV, pas en MP3. Le WAV donne sa durée exacte sans ffmpeg, et le préparateur les compressera au montage. La place prise est d'environ 2,9 Mo par minute.
- **Coût par appel.** Il n'est pas encore noté, alors que le plan le prévoyait pour C12. Je propose de l'ajouter à l'étape C, quand le montage appellera les voix.
- **Image Piper.** Elle n'est pas encore construite : sa construction télécharge le paquet `piper-tts` et la voix française, d'environ 60 Mo, depuis Hugging Face. J'attends ton accord pour ce téléchargement.

**Reste pour le fondateur**
- Saisir la clé OpenAI dans Paramètres › Voix off.
- Écouter les voix, en choisir une, puis enregistrer.

## B : au film

**Changement de plan (fondateur, 09/11).** **Le floutage est abandonné.**
- OpenScreen pose déjà ses zooms sur les clics à l'arrêt de la prise (`stopRecording`), et ces zooms font bouger l'image : un flou posé après coup par le préparateur tomberait à côté de la donnée.
- Le fondateur ne veut rien sacrifier d'OpenScreen. L'utilisateur filme donc avec des données non sensibles.
- Une piste reste pour plus tard : un flou posé dans OpenScreen avant l'export, qui suivrait les zooms.

**Agent**
- **Zooms.** Ils sont posés par OpenScreen à l'arrêt de la prise ; l'agent ne les refait pas. Leur nombre (`autoZooms`) est maintenant gardé dans le bilan de l'export.
- **Aucune marque sur le clic.** OpenScreen garde son rendu, et le curseur posé sur la cible montre le clic.
  - `clickImpact` a été essayé puis retiré : il ne marque rien, il fait seulement bouger l'écran à chaque clic.
  - Un anneau dessiné par OpenScreen a ensuite été essayé et a marché (voir l'essai réel ci-dessous).
  - Le fondateur l'a écarté : il n'en voit pas la valeur ajoutée.
- **Instant du clic.** Chaque chapitre porte `click_ms`, l'instant du clic de l'étape sur la vidéo montée, après les coupes et accélérations. Une saisie ou une touche n'en a pas. Le guide (étape D) tirera son image de cet instant.

**Plateforme**
- `POST /runs/{id}/video` accepte `click_ms`, facultatif et dans la durée de la vidéo, sinon il refuse avec 422.
- Les agents d'avant le lot 5 restent acceptés.
- `api-agent.md` est à jour.

**Tests**
- Agent :
  - les chapitres portent l'instant du clic, après coupes et accélérations, et rien pour une saisie ;
  - le rejeu complet règle l'effet de clic avant l'export et compte les zooms.
- Plateforme : `MediaUploadTest` vérifie que l'instant du clic est gardé, et qu'un instant hors de la vidéo ou illisible est refusé.
- **Résultats** :
  - `cargo test` : 121 tests OK. Un seul test échoue, celui du raccourci Ctrl+Alt+Q : l'agent installé sur ce poste (processus `agent servir`) tient déjà le raccourci. Il échoue de la même façon sans ces changements. La CI le passe.
  - `clippy` : propre.
  - `phpunit` sur les médias et l'isolation : 331 tests OK.
  - `phpstan` et `phpcs` : aucune erreur.

**Essai réel (09/11)**, avec un nouvel installateur, dans le bac à sable sans clic et avec le vrai agent :
- **Ce qui marche :**
  - le film part, s'envoie et devient du HLS ;
  - `click_ms` arrive pour les deux clics (1,75 s et 4,99 s), chacun dans son chapitre ;
  - les zooms d'OpenScreen sont bien là ;
  - l'anneau se dessine sur le premier clic, à la pointe du curseur, à travers le zoom.
- **Le défaut, trouvé et corrigé : rien sur le second clic.**
  - **La cause.** Les secondes d'un effet sont celles de la règle d'OpenScreen, c'est-à-dire la prise brute : une coupe y laisse un trou, une accélération n'y étire rien. L'agent donnait la durée de la vidéo exportée, plus courte, si bien que l'effet s'arrêtait avant le second clic. Un deuxième essai, sur la prise sans ses coupes, était encore trop court.
  - **La correction.** L'anneau couvre maintenant toute la prise brute.
  - **La vérification.** Sur ce poste, par `openscreen mcp` avec le vrai rendu d'OpenScreen, sans toucher la souris. J'ai pris une copie d'une prise locale et j'ai fait le même montage que l'agent : coupe au début et à la fin, attente accélérée ×4 entre deux clics, anneau. Résultat : l'anneau se voit sur les deux clics. `getFrames` passe par le même compositeur que l'export.
  - **À noter** : cet essai a laissé deux projets « Essai anneau (Claude) » dans OpenScreen.
  - **Décision du fondateur, ensuite : pas d'anneau.** Le code est retiré. Si l'anneau revenait, il suffirait de le poser par `addEffect` sur toute la prise brute.
- **Deux observations en chemin :**
  - Une tâche dont la cible tombe au bord droit de la fenêtre du bac à sable échoue : la garde refuse de cliquer sur une cible coupée.
  - L'agent installé sur le PC du fondateur, appairé à la même entreprise, a pris une demande d'essai et s'est arrêté, parce qu'une autre fenêtre était devant. Aucune demande ne peut viser un poste précis. Point ajouté au backlog.

## C : le montage avec la voix

**Ce qui est fait** (`feat/lot-5-montage`)
- **Un nouveau travail du préparateur, `montage`.** Quand la vidéo filmée est prête et qu'une voix est réglée, la plateforme met un montage en attente. `jobs/next` le donne au préparateur avec la vidéo filmée, ses chapitres et les pistes de voix (liens signés, durées).
- **Le montage (`media-worker/src/montage.rs`, ffmpeg) :**
  - chaque voix commence 0,3 s après le début de son étape ;
  - si la voix dure plus que l'étape, la dernière image de l'étape reste à l'écran le temps qu'elle finisse, plus 0,4 s ;
  - l'introduction se dit sur la première image, la conclusion sur la dernière ;
  - les étapes et l'instant du clic sont recalés sur la vidéo montée ;
  - le HLS chiffré est refait sous un préfixe `m1_`, `m2_`… : la vidéo filmée reste la source, et un montage suivant (étape E) repart d'elle.
- **Les sous-titres** sont le texte de la voix, coupé en phrases, chaque phrase gardant sa part de la durée de la piste. Sans voix, ils restent ceux du lot 4.
- **Sans voix réglée**, rien ne change : la vidéo reste telle que filmée. **Si la voix échoue** trois fois, la vidéo filmée reste lisible et le montage est marqué en échec.
- Migration : la colonne `media_asset.montage` (en attente, prêt, en échec).

**Tests**
- `MontageTest` :
  - le montage est donné une seule fois, avec ses pistes ;
  - le résultat est contrôlé comme une vidéo, avec 422 sur une étape inconnue ou une durée hors de la vidéo ;
  - les sous-titres reprennent la voix ;
  - le lecteur lit la playlist montée, l'ancienne n'est plus servie ;
  - sans voix, aucun appel à OpenAI ;
  - une voix en panne laisse la vidéo lisible ;
  - une autre entreprise reçoit 404 sur la vidéo, les sous-titres, les playlists et la clé.
- Préparateur : trois tests du calage, et un vrai montage ffmpeg sur une mire avec une voix (image et son présents, durée allongée).
- **Résultats** : `phpunit` 1243 tests OK ; `phpstan` et `phpcs` sans erreur ; tests du préparateur 7/7 dans son image.

**Essai réel (09/11)**, avec la voix OpenAI « coral » choisie par le fondateur :
- Sur la dernière vidéo filmée (la page de connexion, deux clics), les quatre pistes ont été lues par OpenAI et le montage a réussi du premier coup : 22,5 s au lieu de 9 s.
- Dans le vrai lecteur : la voix se lit, le sous-titre affiché est la phrase dite, les étapes sont recalées (0:00 et 0:11) et le zoom d'OpenScreen tombe sur le champ.
- **Le défaut, trouvé et corrigé.** Le lecteur restait bloqué : la route des playlists n'acceptait que des lettres et des chiffres, donc pas `m1_720p`. Elle accepte maintenant tout nom sans `/` ni `.`, et le nom reste vérifié contre les playlists connues de la vidéo. Un test couvre ce cas.
- **À noter** : la demande d'essai, créée par l'API, n'avait pas de conversation ni de canevas. Les textes de la voix ont donc été écrits directement dans la base locale.

**Décisions du fondateur (09/11), sur mes recommandations**
- **L'introduction se dit sur la première image.** L'écran de titre, avec le logo de l'entreprise, viendra à l'étape D, quand le logo existera.
- **Le coût de chaque appel de voix est noté, et c'est fait :**
  - chaque piste garde son nombre de caractères et son coût, en millionièmes de dollar ;
  - `spent_micro_usd` additionne ce que la voix de la vidéo a coûté, montage après montage ;
  - une piste dont le texte n'a pas changé est reprise et ne coûte rien.
  - **Les prix** sont ceux d'OpenAI : environ 0,015 $ la minute de voix pour gpt-4o-mini-tts, 15 $ le million de caractères pour tts-1, 30 $ pour tts-1-hd. Avec ElevenLabs, c'est le forfait qui paie : on garde les caractères, sans prix. Piper ne coûte rien.
  - Exemple : le tuto de l'essai, 20 s de voix, coûterait environ 0,5 centime de dollar.
- **Un message dans le fil quand la voix est ajoutée, et c'est fait :**
  - « La vidéo est prête » annonce maintenant que la voix off est en cours de montage ;
  - « La vidéo est prête avec sa voix off » suit, et le lecteur passe sous ce dernier message (un seul lecteur dans le fil) ;
  - en cas d'échec : « La voix off n'a pas pu être ajoutée… La vidéo reste lisible sans voix. »
  - Pas de courriel.

**Corrigé en chemin.** Au deuxième montage, la préparation des voix effaçait les chapitres filmés gardés de côté : une correction (étape E) serait repartie de la vidéo déjà montée. Un test couvre le deuxième montage : il repart de la vidéo filmée, et reprend les voix sans nouvel appel.

**Ce qui reste**
- **Les flous et leur relecture** ne sont pas faits : ils ont été abandonnés à l'étape B.
- L'image Piper attend toujours l'accord pour son téléchargement (environ 60 Mo).
- **À vérifier** : une page tierce (developersdigest.tech, octobre 2026) annonce l'arrêt de tts-1, tts-1-hd et gpt-4o-mini-tts le 6 janvier 2027, remplacés par gpt-realtime-2.1-mini. Ce n'est pas confirmé par OpenAI. Si c'est vrai, il faudra changer de modèle de voix avant cette date.
- Le message du fil n'a pas été vu en vrai : la demande de l'essai, créée par l'API, n'a pas de fil. Il est couvert par les tests.

## D : le guide écrit

**Décision du fondateur (09/11)** : l'image de chaque étape est celle de la vidéo à l'instant du clic, **zoom d'OpenScreen compris**. Elle ne montre donc pas l'écran entier : à cet instant, OpenScreen a zoomé sur la cible. L'écran entier aurait demandé de changer l'agent ; cette option a été écartée.

**Ce qui est fait** (`feat/lot-5-guide`, partie de `feat/lot-5-montage`)
- **Le logo de l'entreprise** :
  - sur la page Entreprise, on peut l'ajouter, le changer ou le retirer ;
  - PNG ou JPEG, 1 Mo au plus ;
  - l'image est décodée puis redessinée, si bien qu'il n'en reste que les pixels, et réduite à 800 × 400 au plus ;
  - elle est gardée dans le stockage privé de l'entreprise ;
  - seuls ceux qui gèrent l'entreprise peuvent la changer, et ses membres la voient ;
  - colonne `workspace.logo_key`.
- **Les images du guide.** À chaque préparation, le préparateur tire une image par étape (`guide_{étape}.jpg`, 1280 px de large au plus) : à l'instant du clic, ou à la fin de l'étape pour une saisie.
- **L'écran de titre** (décidé à l'étape C).
  - Pendant l'introduction, l'écran montre le logo et le titre du tuto, sur un fond clair.
  - Le texte est écrit par ffmpeg avec la police DejaVu, déjà dans l'image du préparateur : rien n'a été téléchargé.
  - Le titre est celui de la conversation de la demande, ou à défaut la première ligne de la demande. Il tient en trois lignes au plus.
- **Le guide dans la page** : le bouton « Guide écrit » du lecteur remplace la liste des chapitres. Il affiche le logo, le titre, l'introduction, puis chaque étape (son geste, son commentaire, son image), et enfin la conclusion.
- **Le PDF** se télécharge par le bouton « PDF » (`GET …/media/{id}/guide`) :
  - même contenu que le guide dans la page, sur des pages A4 ;
  - `SimplePdfGenerator` sait maintenant placer des images JPEG telles quelles (`/DCTDecode`), toujours sans bibliothèque ;
  - le logo est mis sur fond blanc pour le PDF.

**Tests**
- `CompanyLogoTest` :
  - le logo est redessiné et réduit ;
  - GIF, SVG, PHP ou fichier trop lourd sont refusés ;
  - seuls ceux qui gèrent l'entreprise le posent ;
  - une autre entreprise reçoit 404.
- `MontageTest` :
  - une image par étape, et un nom qui pointe ailleurs est écarté ;
  - le PDF contient le logo, une image par étape et les textes ;
  - le montage reçoit le titre et un lien signé vers le logo ;
  - un apprenant reçoit 403, comme pour la vidéo ;
  - une autre entreprise reçoit 404.
- `SimplePdfGeneratorTest` : les images sont placées là où on les nomme, et ce qui n'est pas un JPEG est écarté. Une image qui ne tient pas passe à la page suivante.
- `WorkspaceIsolationTest` : les routes du logo et du guide y sont classées.
- Préparateur, 9 tests sur 9, dont :
  - le titre est coupé entre les mots ;
  - un vrai rendu ffmpeg de l'écran de titre avec un logo (fond clair, logo présent, durée du plan) ;
  - les images du guide à 1280 px.
- **Résultats** : `phpunit` 1256 tests OK ; `phpstan` et `phpcs` sans erreur ; les traductions sont complètes et le front compile.

**Essai réel (09/11)** sur la vidéo d'essai de l'étape C :
- un logo d'essai a été envoyé depuis la page Entreprise, par le vrai champ de fichier ;
- le montage a été relancé : il a réussi du premier coup, avec les voix reprises sans nouvel appel à OpenAI ;
- dans le vrai lecteur, on voit l'écran de titre avec le logo et le titre, puis la vue « Guide écrit » avec ses images ;
- le PDF fait 2 pages, avec 3 images (le logo et les deux étapes) et tous les textes.

**À noter, ou à trancher par le fondateur**
- **Titre des demandes sans conversation : décidé et fait.** Le fondateur a choisi un titre court écrit par Claude (09/11).
  - **Quand :** quand la vidéo est prête, une seule fois, par le modèle rapide (Haiku). C'est le même service que celui qui écrit le titre des conversations : `ShortTitles`.
  - **Le prompt :** la demande y est présentée comme une donnée, pas comme une consigne.
  - **Une réponse de plus de 8 mots n'est jamais gardée** : c'est une phrase ou un refus, pas un titre. Dans ce cas, la phrase de la demande reste le titre.
  - **Pourquoi ce garde-fou :** au premier vrai essai, Haiku avait lu « Ne rien saisir » comme une consigne et refusé de répondre. Ce refus avait été gardé comme titre. Un test reprend ce cas.
  - **Deuxième essai réel, après correction :** « Première connexion à la plateforme ».
  - **Le coût de cet appel** (quelques centièmes de centime) n'est pas noté, comme pour le titre des conversations.
- **L'écran de titre n'apparaît qu'avec une introduction.** Sans introduction, il n'y a pas de temps de parole pour lui.
- **Le guide est réservé, comme la vidéo**, à ceux qui demandent des tutos. Les apprenants y auront accès avec la publication, au lot 6.
- **Les caractères hors Windows-1252** (par exemple des emoji) sont remplacés ou retirés dans le PDF : ses polices sont celles que tout lecteur de PDF a déjà.
- **Le logo d'essai est resté sur l'entreprise locale « Yves Sieni Business »** : on peut le retirer depuis la page Entreprise.
- **L'anneau orange** sur l'image de l'étape 1 vient de la vidéo d'essai, filmée quand il existait encore.

## E : les corrections en mots simples

**Ce qui est fait** (`feat/lot-5-corrections`)
- **L'outil de Claude `edit_video`**, sans carte de confirmation : il ne publie ni ne filme rien. Il sait :
  - réécrire ce que la voix dit, pour l'introduction, une étape ou la conclusion (un texte vide fait taire la partie) ;
  - changer de voix, parmi celles du fournisseur ;
  - ajouter une pause après une étape, de 0 à 10 s, pour la ralentir ; 0 retire la pause.
  - Chaque appel lance un nouveau montage à partir de la vidéo filmée, sans refilmer. Le message « La vidéo est prête avec sa voix off » arrive dans le fil quand il est fait.
  - Seules les voix qui changent sont redemandées au fournisseur, et payées.
- **Où vont les corrections** : `narration.edits`, avec la vidéo. Il n'y a pas de migration. Les corrections restent d'un montage à l'autre.
- **Le guide et les sous-titres suivent la voix** : le commentaire d'une étape est ce que la voix dit, corrigé ou non.
- **`get_job_status`** donne à Claude, une fois la vidéo prête, ce que la voix dit, la voix choisie, les voix possibles et les pauses (`voice_over`). Il part de là pour raccourcir ou réécrire.
- **Le préparateur** tient la dernière image d'une étape le temps de sa pause, après sa voix.
- **`createur.md`** explique ces corrections à Claude. Pour changer les gestes eux-mêmes, il faut corriger le scénario et filmer de nouveau. Les messages qui commencent par « La vidéo » ou « La voix off » viennent de la plateforme.
- **Refus, dits en mots** :
  - une étape qui n'existe pas, une voix inconnue, une pause trop longue, un texte de plus de 1000 caractères, une demande vide ;
  - un montage déjà en cours (jamais deux à la fois) ;
  - une demande qui n'est pas celle du créateur du fil.

**Tests**
- `MontageTest` :
  - la correction complète : texte, voix et pause ;
  - les voix redemandées avec la voix choisie ;
  - la pause transmise au préparateur ;
  - le guide qui suit le nouveau texte ;
  - tous les refus ;
  - pas de carte de confirmation.
- Préparateur : 10 tests sur 10, dont la pause qui ralentit son étape.
- **Résultats** : `phpunit` 1260 tests OK ; `phpstan` et `phpcs` sans erreur.

**Essai réel (09/11)** dans une vraie conversation avec Claude (Sonnet 5.5), sur la vidéo d'essai, rattachée pour l'occasion à une conversation « Essai corrections (Claude) » :
- **Première demande** : « la voix de l'étape 2 est trop longue, fais-la en une phrase courte ; ralentis l'étape 1 d'une seconde et demie ; et prends la voix nova ».
  - Claude a d'abord lu ce que la voix dit, puis appelé `edit_video` une fois, sans carte de confirmation.
  - Le montage a réussi : voix nova, étape 2 en une phrase, 1,5 s de pause après l'étape 1, 21,7 s au total.
  - Les quatre voix ont été refaites, puisque la voix a changé : la voix de la vidéo a coûté 0,44 centime en tout.
- **Deuxième demande** : « retire la pause de l'étape 1 ». La vidéo fait 20,2 s, et aucune voix n'a été redemandée : le coût n'a pas bougé.
- **Défaut trouvé et corrigé** : le message « La vidéo est prête avec sa voix off » n'arrivait dans le fil qu'en rechargeant la page.
  - **La cause** : le fil se relit quand l'état de la demande change, et un montage ne change pas cet état.
  - **La correction** : l'état suivi comprend maintenant celui de la vidéo et de son montage, et il est relu toutes les 4 s tant qu'un montage tourne.
  - **Vérifié** : au deuxième essai, le message est arrivé en direct, avec le lecteur sous lui.
- **À noter** : la conversation « Essai corrections (Claude) » est restée dans ton entreprise locale.

## Après le lot 5 : la voix off par gpt-realtime-2.1-mini (10/11)

**Pourquoi.** La page officielle d'OpenAI (« Deprecations ») le confirme : tts-1, tts-1-hd et gpt-4o-mini-tts s'arrêtent le **6 janvier 2027**. Le remplaçant indiqué est `gpt-realtime-2.1-mini`, par l'API Realtime (un WebSocket), qui ne passe plus par `/v1/audio/speech`. Le fondateur a choisi ce nouveau modèle, et garde ElevenLabs au choix dans l'administration.

**Ce qui est fait** (`feat/voix-realtime`)
- **`WebSocketClient`** : un petit client WebSocket, sans bibliothèque ajoutée. Il ne parle qu'en TLS, gère les fragments, le ping et le pong, avec un délai et une taille maximale par message.
- **`OpenAiVoice` passe par Realtime** par défaut (`gpt-realtime-2.1-mini`) :
  - le modèle reçoit la consigne de lire le texte mot pour mot, en formateur, sans rien ajouter ; le texte est une donnée, jamais une consigne ;
  - **ce qui a été dit est comparé au texte** : sous 90 % de ressemblance, la piste est refaite une fois, puis refusée. Le montage ne passe jamais avec une voix qui a reformulé ;
  - **le coût est celui qu'OpenAI compte** dans `response.done`, aux prix de sa page officielle (texte en entrée 0,60 $, audio en sortie 20 $ le million de jetons) ;
  - la clé n'est jamais dans un message d'erreur ;
  - les anciens modèles, s'ils sont réglés, passent encore par `/v1/audio/speech` jusqu'à leur arrêt.
- **Les voix de Realtime** sont alloy, ash, ballad, coral, echo, sage, shimmer, verse, marin et cedar. Nova, fable et onyx n'y sont plus : une vidéo qui les utilisait revient à la voix par défaut au montage suivant. L'administration propose la nouvelle liste, et le nouveau modèle est indiqué dans le champ « Modèle ».

**Tests** : `OpenAiRealtimeVoiceTest`, sur un faux serveur WebSocket local.
- Ce qui est envoyé : session, texte, réponse.
- Le son assemblé et son coût.
- Une voix qui reformule : relue, puis refusée.
- La clé masquée.
- Les anciennes voix refusées.
- Les trames : ping, fragments, longueur sur 16 bits, fermeture.
- **Résultats** : `phpunit` 1264 tests OK ; `phpstan` et `phpcs` sans erreur ; le front compile.

**Essai réel (10/11)**
- « Écouter » dans l'administration avec la voix marin : 12,1 s de son, prêtes en 4,6 s, fidèles au texte.
- Un remontage de la vidéo d'essai : les quatre voix ont été refaites par `gpt-realtime-2.1-mini` avec coral et ont passé le contrôle de fidélité. La vidéo fait 16,9 s, et la voix a coûté 0,6 centime au coût réel.
- Pendant l'essai, la base et le stockage locaux ont redémarré : un premier montage est resté en attente, puis a réussi une fois relancé. C'est un incident de l'environnement local, pas du code.
- **À faire par le fondateur** : écouter la nouvelle voix dans le lecteur, puis la rechoisir à l'écoute s'il le souhaite.

## Chantier 1, PR A : des PC indépendants (10/11)

**Décision du fondateur.** Pas de choix du PC : on fait le tuto sur un PC, puis on le publie pour son entreprise. Chaque PC est indépendant.

**Ce qui est fait** (`feat/pc-independants`)
- **Un PC appartient à la personne qui l'a appairé.**
  - `workstation.user_id` et `workstation_pairing_code.user_id` sont ajoutés par la migration `Version20261110180000`.
  - Le code d'appairage garde son auteur, et le PC le reprend.
- **Un créateur appaire son propre PC.** Le droit passe de « gérer l'entreprise » à « faire des tutos ». La page Postes, maintenant dans le menu des créateurs, lui montre ses PC. L'admin et le propriétaire voient tous les PC, avec « Appartient à », et sont seuls à pouvoir révoquer.
- **Une demande n'est prise que par le PC de son auteur** : `GET /requests/next` filtre sur l'auteur, et `POST /runs` refuse la demande d'un autre avec `409`. « Reporter » fait attendre la demande au PC de son auteur.
- **Un PC appairé avant ce changement** n'appartient à personne et ne prend rien. La page Postes dit « Appairez de nouveau ce PC ».
- **Le départ d'une personne révoque ses PC**, et ses exécutions en cours échouent. La révocation est la même que par la page Postes (`WorkstationRevocation`).
- **Le fil prévient le créateur.** L'avancement d'une demande en attente porte l'état du PC de son auteur : `none`, `offline` ou `online`, avec une phrase pour lui. L'assistant la relaie quand le PC n'est pas en ligne.

**Tests**, dans `AgentApiTest` :
- un apprenant n'appaire pas ; un créateur appaire son PC et ne voit que les siens ;
- le PC d'un collègue ne reçoit ni ne prend ma demande ;
- une demande reportée reste à son auteur ;
- un PC sans propriétaire ne prend rien ;
- un départ révoque les PC de la personne, pas ceux des autres ;
- les tests d'isolation entre entreprises passent sans changement.

**Résultats** : `phpunit` 1308 tests OK ; `phpstan` et `phpcs` sans erreur ; traductions complètes ; le front compile.

**Reste à faire**
- Appairer de nouveau le « PC du fondateur » à son nom : avec ce changement, il ne prend plus rien.
- Un essai réel avec deux créateurs et deux PC.

## Chantier 1, PR B : les sièges, comme Claude Team (10/11)

**Décision du fondateur.** « Fais exactement comme Claude en équipe, sans réinventer ». Le siège Apprenant est à petit prix.

**Ce qui est fait** (`feat/sieges`, empilée sur la PR A)
- **Le plan donne un prix par siège.** `price` est le prix du siège Créateur ; `learner_seat_price` est nouveau. Les minutes et le stockage sont donnés par siège Créateur, mis en commun pour l'entreprise. `member_cap` borne les sièges achetables, propriétaire à part.
- **Un siège par personne.** Le propriétaire, les admins et les créateurs occupent un siège Créateur, les apprenants un siège Apprenant. Une invitation en attente garde son siège.
  - Une invitation, son acceptation ou un changement de rôle sans siège libre sont refusés par `seats_exhausted`.
  - Un abonnement donné par le back-office, qui n'est pas acheté par sièges, n'a pas de limite de sièges.
- **S'abonner.** Le propriétaire choisit ses sièges, au moins ceux occupés. Le montant est (sièges Créateur × prix) + (sièges Apprenant × prix Apprenant).
- **Ajouter des sièges** (`POST /api/billing/seats`) : le prorata du temps restant jusqu'à l'échéance, arrondi au franc supérieur, est débité tout de suite.
  - Avec une carte enregistrée, par `charge_authorization`, avec la référence `ord-…`.
  - Sinon, la page de paiement Paystack s'ouvre.
  - Les sièges ne comptent qu'une fois le paiement vérifié, et l'abonnement reste le même.
- **Baisser le nombre de sièges** prend effet au renouvellement, jamais sous l'occupation, sans remboursement. Le renouvellement par carte débite les sièges de la nouvelle période.
- **Seul le propriétaire** achète, baisse ou paie.
- **Les écrans.**
  - Abonnement : les sièges pris sur les sièges achetés, la baisse à venir, le prochain prélèvement, et le formulaire des sièges avec le montant à payer tout de suite.
  - Plans : le prix par siège et le choix des sièges.
  - Membres : le type de siège de chacun.
  - Super-admin : les prix des deux sièges et les limites par siège.
- **Les plans d'exemple** (migration `Version20261110190000`) deviennent « Équipe mensuel » (25 000 F le siège Créateur, 2 000 F le siège Apprenant) et « Équipe annuel » (250 000 F et 20 000 F), avec 300 minutes et 50 Go par siège Créateur et 150 sièges au plus. L'ancien plan « Entreprise » est désactivé. **Tous ces prix sont provisoires** : le fondateur les fixe dans le super-admin.

**Tests**
- `SeatsTest`, sur le faux Paystack :
  - les sièges payés ;
  - un abonnement jamais sous l'occupation ;
  - une invitation et un changement de rôle refusés sans siège libre ;
  - un siège ajouté et débité tout de suite sur la carte, au prorata (moitié de période, moitié du prix) ;
  - sans carte, une page de paiement, et le siège ajouté seulement après le paiement ;
  - une baisse appliquée au renouvellement, au bon montant ;
  - un admin qui ne peut pas acheter.
- `PaystackPaymentTest` : le montant suit les sièges.
- `WorkspaceIsolationTest` : la nouvelle route est classée.
- **Résultats** : `phpunit` 1317 tests OK ; `phpstan` et `phpcs` sans erreur ; traductions complètes ; le front compile.

**Écarts avec le plan, à valider**
- Le compteur `members` est gardé : il double, sans gêne, la limite du plan. La limite par type de siège est comptée sous le verrou de l'entreprise.
- Un abonnement accordé par le back-office n'a pas de limite de sièges.
- Le passage d'apprenant à créateur demande un siège Créateur libre, que le propriétaire achète d'abord. Claude débite directement la différence ; ici, il faut deux gestes.

**Reste à faire**
- La vérification des écrans dans le navigateur : la session a été coupée par le redéploiement, et j'attends que le fondateur se reconnecte.
- Les prix réels.

## Chantier 1, PR C : les minutes par créateur et les minutes en plus (10/11)

**Comme Claude Team** : des limites par siège, puis des crédits d'usage avec des plafonds de dépense.

**Ce qui est fait** (`feat/minutes-createur`, empilée sur la PR B)
- **Chaque créateur a ses minutes de vidéo.** Chaque siège Créateur donne les minutes du plan par période de 30 jours, comptées dans `member_usage`. Une vidéo prend les minutes de **l'auteur de la demande**, ou du propriétaire si l'auteur est parti. Celui qui atteint sa limite ne gêne pas les autres.
- **Le stockage reste commun** : celui d'un siège Créateur × le nombre de sièges Créateur.
- **Les minutes en plus**, comme les crédits d'usage de Claude :
  - le propriétaire les achète d'avance (`POST /api/billing/credits`), au prix de la minute en plus fixé sur le plan ;
  - elles sont payées tout de suite, sur la carte enregistrée ou sur la page Paystack, et ne sont disponibles qu'une fois le paiement vérifié ;
  - elles valent 12 mois, ne sont pas remboursables, et les plus proches de l'expiration partent d'abord (`usage_credit`) ;
  - elles ne servent qu'une fois les minutes incluses du créateur épuisées.
- **Les réglages du propriétaire** (`PUT /api/billing/credits`) : activer ou couper les minutes en plus, un plafond mensuel pour l'entreprise et un par personne.
- **Une vidéo qui échoue de notre côté** rend ses minutes incluses ; la part prise sur les minutes en plus revient en minutes en plus.
- **Le décompte est fait sous verrous**, dans une transaction : l'entreprise est verrouillée d'abord, puis la personne. Le test de course a trouvé un interblocage dans la première version ; c'est corrigé.
- **Les écrans.**
  - Abonnement : les minutes de chaque créateur, le solde, l'achat, l'activation et les plafonds.
  - Super-admin : le prix de la minute en plus. Les plans d'exemple la fixent à 100 F, provisoire.
- Les nouvelles tables sont classées pour l'effacement des données personnelles (`PrivacyDatabaseEraser`).

**Tests**
- `CreatorMinutesTest` :
  - deux créateurs ont des minutes indépendantes ;
  - les minutes en plus prennent le relais, seulement si elles sont activées, puis s'arrêtent au plafond de l'entreprise ;
  - le plafond d'une personne ;
  - une minute expirée ne compte plus ;
  - un refus ne prend rien ;
  - un achat est disponible seulement après le paiement, et l'abonnement reste le même ;
  - seul le propriétaire achète et règle, et une personne d'une autre entreprise est refusée.
- `QuotaConcurrencyTest` : six envois en même temps sur les minutes d'un créateur, et deux seulement passent. Lancé trois fois.
- `MediaUploadTest` : les minutes sont prises à l'auteur de la demande.
- **Résultats** : `phpunit` 1329 tests OK ; `phpstan` et `phpcs` sans erreur ; traductions complètes ; le front compile.

**Écarts, à valider**
- Les plafonds mensuels suivent le mois du calendrier, comme Claude. La période des minutes incluses reste de 30 jours, comptés depuis l'abonnement.
- L'ancien compteur commun des minutes n'est plus utilisé pour les vidéos ; la barre de la page Abonnement montre la somme des créateurs.

**Reste à faire**
- La vérification des écrans dans le navigateur, quand le fondateur se sera reconnecté.
- Les prix réels, dont celui de la minute en plus.

## Chantier 3 : essais réels au bureau, et un seul standard pour tous les logiciels (10/11)

**Essai sur le PC du fondateur**, avec l'agent de `main`, après son accord pour arrêter son agent et prendre la souris.

**Word, premier passage : échec.** L'exploration a réussi, avec le contrôle du fichier validé. Mais en compilant le scénario, Claude a retiré le Ctrl+S, puisque la consigne ne demandait pas d'enregistrer. Le rejeu a donc contrôlé un document vide, trois fois.

**Décision du fondateur** : « le même standard que les logiciels inconnus ; l'enregistrement selon ce que le logiciel propose comme boutons ».

**Ce qui est fait** (`feat/meme-standard`)
- **Le contrôle du fichier propre à Word, Excel, PowerPoint et Access est retiré** de l'agent : le module `controle.rs`, les règles du scénario, la vérification après le rejeu et la dépendance `miniz_oxide`. Le regard seul juge, pour tout logiciel.
- **Le prompt de l'agent** : « N'enregistre que si la consigne le demande, avec le bouton ou le menu que le logiciel propose pour cela, comme le ferait un salarié. » Le Ctrl+S forcé disparaît.
- **Les anciens guides** qui portent encore des règles de fichier sont lus, et ces règles sont ignorées.
- **Le message d'un logiciel introuvable** ne propose plus de « choisir un poste » : « … ou installez-le sur votre PC ».

**Les essais, avec cette version**
- **Word** (« titre Rapport mensuel en gras ») : réussi. L'exploration a pris 26 s au lieu de 80, et la répétition est passée à la première prise.
- **HTTrack**, présent seulement sur le Bureau : trouvé, exploré, scénario proposé.
- **Un logiciel qui n'existe pas** : refusé avec un message clair, qui demande son emplacement.
- **Paint** (« dessiner un rectangle ») : échec. L'exploration a tracé le rectangle par un glissé, mais un scénario ne connaît pas ce geste : l'étape devient un clic, qui ne dessine rien, et la répétition s'arrête à la deuxième étape. **Le rejeu ne sait pas glisser.** C'est à décider avec le fondateur.

**Tests** : `cargo test` passe, sauf `raccourci_arrete_sans_la_boucle_de_rejeu`, dont le raccourci est tenu par l'agent d'essai en marche (cause connue). `clippy` est propre.

**Reste à faire**
- Recueillir ce que le fondateur a vu : la carte de permission, son compte à rebours, le halo, la pastille, le bandeau « Arrêter ».
- Décider du geste « glisser ».

## Chantier 3 : le geste « glisser » (10 et 11/11)

**Décision du fondateur** : ajouter le geste.

**Ce qui est fait** (`feat/glisser`, empilée sur la PR 52)
- **Agent.**
  - Une action `left_click_drag` va de la cible, le départ, à la valeur, l'arrivée.
  - Le regard rend le point d'arrivée. Son complément de consigne n'est envoyé que pour un glissé : les autres requêtes restent celles du lot 0.
  - Le geste est joué comme une main, et le bouton est toujours relâché.
  - La compilation sait écrire un glissé.
- **Plateforme.**
  - Le glissé est accepté dans un scénario, son arrivée est obligatoire.
  - Il a son titre, « Glisser de « … » vers « … » », que le canevas sait écrire et relire.
  - L'outil de correction en conversation décrit le départ et l'arrivée.
- **Trouvés à l'essai et corrigés.**
  - Une compilation a rendu un clic sans cible, un raté isolé de Claude. Désormais, un geste sans cible ou un glissé sans arrivée fait réécrire le scénario une fois.
  - Paint laissait sa question « Voulez-vous enregistrer votre travail ? » ouverte sur le poste. C'est le fondateur qui l'a vu. Désormais, tout logiciel ouvert par l'agent se ferme en répondant « Ne pas enregistrer », et une fenêtre ouverte par la personne avant la prise reste intacte.

**Essais réels sur Paint, « dessiner un rectangle »**
1. **Le scénario compilé est vide.** C'est le raté de Claude, depuis corrigé.
2. **Réussi.** Le scénario a 2 étapes : l'outil Rectangle, puis un glissé sur la toile. La répétition est passée à la première prise.
3. **Réussi avec la fermeture corrigée.** Paint est fermé à la fin.

**Tests**
- Agent :
  - le geste à la souris ;
  - la question du regard ;
  - le rejeu d'un glissé ;
  - la recompilation d'un scénario incomplet.
- Plateforme :
  - le titre ;
  - le scénario transmis à l'agent ;
  - le glissé sans arrivée refusé ;
  - l'aller-retour du canevas.

**Vérifié** : à la fin du troisième essai, la fenêtre Paint de l'agent est fermée. Les quatre fenêtres laissées par les essais d'avant le correctif sont restées intactes : l'agent ne ferme que ce qu'il a ouvert. Une première vérification les avait crues fermées, parce qu'elle cherchait le processus `Paint` au lieu de `mspaint`.

## Chantier 4 : les cas du navigateur en arrière-plan (11/11)

**Rappel** : pour un tuto web, l'agent travaille dans son propre Chrome, avec son propre profil, piloté de l'intérieur et caché derrière les fenêtres de la personne. Ces cas se passent dans ce Chrome-là.

**Ce qui est fait** (`feat/navigateur-cas`, empilée sur la PR 53)
- **Un nouvel onglet ouvert par un lien, un formulaire ou `window.open` s'ouvre dans le même onglet.** Un script est posé dans chaque page avant les siens (`Page.addScriptToEvaluateOnNewDocument`). L'agent, le regard et le film suivent la page sans rien de plus.
- **Les alertes, confirmations, saisies et « quitter la page ? »** sont acceptées dès qu'elles s'ouvrent, pendant l'attente de la commande, et notées dans le journal de l'agent. Avant, une alerte bloquait la page, et le geste attendait 30 s. Le geste qui ouvre la boîte a déjà passé la garde.
- **L'impression ne part jamais.**
- **Les téléchargements** vont dans le dossier `Téléchargements` du profil de l'agent, jamais dans ceux de la personne.

**Tests** :
- un faux Chrome ouvre une confirmation au milieu d'un clic, et l'agent l'accepte puis reçoit sa réponse ;
- le script de page est vérifié.

**Essai réel** : une page d'essai servie en local, avec un lien vers un nouvel onglet, une confirmation, l'impression et un téléchargement. La consigne demandait d'ouvrir la fiche, revenir, marquer comme lu, imprimer et télécharger.
- L'exploration a donné 5 étapes, et la répétition est passée à la première prise.
- La fiche s'est ouverte dans le même onglet.
- La confirmation a été acceptée, à l'exploration comme à la répétition.
- L'impression n'a rien ouvert.
- Le modèle est arrivé dans le dossier de l'agent.

**Le choix d'un fichier** (décision du fondateur, 11/11 : un fichier d'exemple joint par le créateur)
- **Plateforme.**
  - Le créateur joint le fichier au fil. L'outil `create_training_request` le désigne par son nom (`fichier`), et la demande le garde dans `training_request.sample_attachment_id` (migration `Version20261111090000`).
  - Un nom faux est refusé avant que rien ne soit créé, avec la liste des fichiers joints.
  - La demande annonce le fichier, et `GET /api/agent/requests/{id}/file` le donne au seul PC de son auteur ; les autres postes reçoivent 404.
- **Agent.**
  - Il télécharge le fichier dans le dossier de l'exécution.
  - Il intercepte le choix de fichier de son navigateur (`Page.setInterceptFileChooserDialog`), donc la boîte de Windows ne s'ouvre jamais devant la personne.
  - Il donne le fichier à la page (`DOM.setFileInputFiles`). Sans fichier joint, rien n'est choisi, et le journal le dit.
- **Tests.**
  - Plateforme : le nom faux est refusé sans demande créée, la demande annonce le fichier, le PC de l'auteur le reçoit, celui d'un collègue reçoit 404.
  - Agent : un faux Chrome demande un fichier, et reçoit le fichier d'exemple.
- **Essai réel (11/11), depuis le fil**
  - Le fichier `justificatif-taxi.txt` est joint au fil, avec la consigne « montrer comment joindre le justificatif d'une note de frais ».
  - Claude a créé la demande avec ce fichier.
  - Le PC du fondateur l'a téléchargé et l'a donné deux fois à la page, à l'exploration puis à la répétition, sans aucune boîte de Windows.
  - La page affiche « Justificatif joint : justificatif-taxi.txt ».
  - Le scénario a 1 étape, et la répétition est passée à la première prise.


## Chantier 5 : l'essai réel complet, sur le PC du fondateur (11/11)

Le fondateur a choisi de faire l'essai sur son PC, aux vraies conditions du client, plutôt que dans le bac à sable.

- **L'installateur.**
  - Il est construit depuis main (agent du 11/11) en reprenant l'application de capture déjà empaquetée : aucun téléchargement.
  - Le fondateur l'a installé lui-même.
  - L'agent installé est bien celui de main, avec la même empreinte.
- **L'appairage depuis zéro.**
  - L'ancien PC est révoqué, et l'agent efface son jeton.
  - « Appairer mon PC » ouvre la fenêtre « Relier ce poste ? », puis « Poste relié ».
  - Le PC est en ligne moins d'une minute après.
  - Détail : il prend le nom de la personne (« Yves Sieni »), et non celui du PC.
- **Le tuto Word « créer un tableau ».**
  - Exploration : 45 s, 3 étapes, environ 0,11 $. Word se referme seul.
  - Validation et répétition : réussies à la première prise.
  - Film : 55 s.
  - Puis l'envoi, la préparation, le lecteur, les chapitres et les sous-titres.
- **Ce qui accroche.**
  - **Pas de voix off au premier montage.** Aucun texte n'avait été écrit avant le film. Le fondateur a dû le demander, et `edit_video` a écrit les textes puis relancé le montage, sans refilmer. Corrigé (PR 55) :
    - dès que la vidéo filmée est prête, `VoiceOverTexts` fait écrire par Haiku les parties restées vides : l'introduction, chaque étape filmée, la conclusion ;
    - ce que le créateur ou Claude a écrit est gardé, et le scénario validé n'est pas touché : les textes sont rangés comme des corrections de la vidéo ;
    - si Claude n'est pas réglé ou ne répond pas, la vidéo reste filmée, sans voix, comme avant ;
    - essai à blanc sur la vidéo Word, avec le vrai Claude : cinq textes justes en 3,8 s, sans rien enregistrer.
  - **Rien ne bougeait pendant le montage.** La pastille affichait « Le tuto est enregistré », avec une icône fixe. Corrigé (PR 55) :
    - pendant l'envoi, la préparation et le montage, le fil montre une carte animée ;
    - pendant le montage, cette carte allume tour à tour la voix off, les sous-titres, les chapitres et l'assemblage ;
    - la pastille tourne, et les suggestions attendent la fin.
  - **Comment le client obtient l'installateur** : la plateforme n'a aucun lien. Ce n'est pas encore tranché, avec une piste : faire comme Claude, avec une page de téléchargement.
  - **Le titre de la vidéo reprenait la phrase du créateur** (« Je veux tu tuto pour créer un tableau dans word »). Le fil n'était nommé par Haiku que s'il y avait une seule réponse ; or le premier tour d'un tuto lance un outil et répond deux fois. Corrigé (PR 55) : le fil est nommé après le premier message du créateur. Le vrai Haiku donne « Créer un tableau dans Word ». Les fils déjà créés gardent leur titre.
  - **Second essai (11/11)** : la voix off est là dès le premier montage, sans rien demander.

## Après l'essai : une exploration longue coupée à 5 minutes (11/11)

Demande du fondateur : un tableau Word de backlog, rempli d'exemples. Le fil a répondu « délai dépassé ».

- **Audit.**
  - Ce n'était pas un refus de Claude : l'agent coupe l'exploration à 5 minutes, et celle-ci a duré 7 min 30.
  - Le tableau demandait 61 gestes, à 3 ou 4 secondes le geste (écran stable, garde Haiku).
  - L'agent avait d'abord tapé tout le tableau d'un bloc, avec des tabulations. Une tabulation partait comme un caractère, pas comme la touche Tab : tout restait dans la première cellule. Il a tout effacé et recommencé cellule par cellule, soit 3 minutes perdues.
- **Corrections** (`fix/exploration-longue`).
  - Dans une saisie, une tabulation est frappée comme la touche Tab, comme l'était déjà le retour à la ligne.
  - La limite passe de 5 à 15 minutes et de 40 à 60 tours ; elle est aussi vérifiée entre deux gestes d'un même tour.
  - Le fil dit quoi faire : « la tâche est trop longue à explorer d'un coup. Demandez un exemple plus court, ou coupez le tuto en deux ».
- **Reste.**
  - **Rejoué en réel le 11/11**, avec le nouvel agent sur le PC du fondateur : la même demande réussit en 2 min 37 (7 min 30 et un échec avant). Le tableau est rempli d'une seule saisie, et le scénario a 4 étapes au lieu de 61 gestes.
  - Question ouverte, au fondateur : un tuto de dizaines d'étapes de saisie est long et répétitif ; faut-il que Claude propose d'emblée des exemples plus courts ?

## Fin de l'essai réel complet : stockage et accès (11/11)

- **Quatre tutos faits dans la journée par le fondateur, sur son PC** : trois dans Word (dont le tableau de backlog, 58 s) et un sur le web (Wikipédia). Tous sont prêts, avec leur montage.
- **Stockage** (lecture seule, depuis le conteneur de la plateforme).
  - Chaque vidéo a ses fichiers sous `media/<entreprise>/<vidéo>/` : 80 à 123 fichiers, 20 à 35 Mo.
  - On y trouve les listes de lecture filmées et montées, les segments, les 5 ou 6 pistes de voix, les images du guide, les animations et les PDF.
  - Les 854 objets du bucket sont tous sous `media/<entreprise>/` : rien à la racine, rien hors d'une entreprise.
- **Accès sans droit.**
  - Un anonyme reçoit 403 du stockage (liste de lecture, segment, liste du bucket) et 401 de la plateforme (vidéo, clé, liste maîtresse).
  - Avec la session du fondateur, sa vidéo demandée au nom de chacune des 6 autres entreprises de la base : 404, pour la vidéo comme pour la clé. Leurs postes et leurs fils : 404 aussi.
- **Limite.** Je n'ai pas essayé depuis le compte d'un membre d'une autre entreprise : je ne saisis aucun identifiant. Ce sens-là est couvert par les tests automatiques (`WorkspaceIsolationTest`, `MediaPlaybackTest`).
