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
