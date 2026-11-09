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
