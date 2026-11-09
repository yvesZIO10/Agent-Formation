# Lot 4 : envoi et lecture des vidéos

Décisions du fondateur du 09/11 :
- **Chapitres et sous-titres** : un chapitre par étape, chronométré par l'agent pendant le film. Le sous-titre de chaque étape est son commentaire du canevas, en attendant la voix off du lot 5.
- **Protection** : les segments HLS sont chiffrés en AES-128, et leur clé n'est remise qu'à un membre autorisé.
- **Lecture** : une carte dans le fil et la page de la demande, pour le créateur, le propriétaire et l'admin.

## A : stockage et envoi

**Stockage**
- Un service `storage` (SeaweedFS 3.85, passerelle S3) dans `docker-compose.yml`.
- Ses clés, et le jeton du worker à venir, sont dans `.env.media`. Ce fichier est généré par `scripts/first-start.sh` et n'est jamais commité. `.env` n'est pas touché.
- Le stockage écoute sur la boucle locale, plus sur l'adresse du bac à sable par `compose.bac-a-sable.yml`, qui est local.
- Un accès sans signature reçoit 403.
- Les tests utilisent le même stockage, dans un autre bucket.
- `MediaStore` parle au stockage par l'adresse interne, et signe les liens remis au poste ou au navigateur avec l'adresse publique (`MEDIA_S3_PUBLIC_ENDPOINT`).
- HTTP n'est admis que pour un hôte du réseau Docker, la machine elle-même ou une adresse privée.

**Plateforme**
- Une nouvelle table `media_asset`, purgée par `PrivacyDatabaseEraser`. `MediaPrivacyEraser` efface les objets de l'entreprise quand son propriétaire est effacé.
- `MediaAssets` gère l'envoi :
  - le quota vidéo et l'espace du plan sont pris au départ, et rendus si l'envoi échoue ;
  - le stockage reçoit un envoi multipart de parties de 16 Mo, sur des liens signés valables une heure ;
  - la reprise passe par `ListParts` ;
  - à l'assemblage, la plateforme relit les parties dans le stockage et vérifie la taille ;
  - les chapitres sont contrôlés : dans l'ordre, dans la durée, et un numéro d'étape connu.
- Trois routes agent : `POST` et `GET /runs/{id}/video`, et `POST /runs/{id}/video/complete`. Elles sont documentées dans `api-agent.md`.
- Le compte rendu de fin dit maintenant « La vidéo est en cours d'envoi : un message dira quand elle sera prête ».

**Agent**
- Chaque geste du film note le numéro de son étape et son heure de départ.
- `sur_export` et `chapitres` ramènent ces heures sur la vidéo montée, après les coupes et les accélérations. Ce sont des fonctions pures, testées.
- `Export` porte maintenant la durée et les chapitres.
- `envoi.rs` gère l'envoi lui-même :
  - l'empreinte SHA-256 est calculée par morceaux (BCrypt), pour qu'une vidéo de plusieurs Go ne tienne pas en mémoire ;
  - les parties sont envoyées par PUT signé, sans le jeton du poste, avec 4 essais à attente croissante ;
  - une partie perdue est redemandée ;
  - la liste d'attente est `envois.json`, reprise au démarrage, après chaque exécution et toutes les minutes environ ;
  - un refus de la plateforme retire la vidéo de la liste, une coupure du réseau la garde.
- **Un écart avec le plan** : la vidéo part après `PATCH succeeded`, et non avant. Le film est fini, et un envoi long ou coupé ne doit pas laisser la demande « en cours d'enregistrement ».

**Vérifié**
- `phpunit`, `phpstan` et `phpcs` passent, ainsi que `cargo test` (122) et `clippy`.
- `MediaUploadTest` couvre, contre le vrai stockage :
  - l'envoi par parties, coupé puis repris : seule la partie manquante repart ;
  - le même fichier qui reprend, et un autre qui est refusé ;
  - le refus pour un autre poste et pour une exploration ;
  - les valeurs invalides ;
  - le quota dépassé ;
  - un accès sans signature, qui reçoit 403.
- `WorkspaceIsolationTest` classe les 3 nouvelles routes et compte `media_asset` dans le relevé des lignes de l'autre entreprise.

## B : le préparateur de vidéos (`media-worker`)

**Le crate** `media-worker/` est écrit en Rust et tourne dans son conteneur avec ffmpeg :
- l'image est construite sur `rust:1.90-slim-bookworm`, puis exécutée sur `debian:bookworm-20251020-slim`, les deux épinglés ;
- le conteneur tourne sous un utilisateur sans droits ;
- son dossier de travail est en mémoire (`tmpfs`) et effacé après chaque vidéo, clé comprise.

**Une boucle**
1. Il demande une tâche avec `POST /api/media-worker/jobs/next`.
2. Il télécharge la source par un lien signé, et vérifie la taille et le SHA-256 annoncés par le poste.
3. ffmpeg produit le HLS en 1080p, 720p et 360p, jamais plus grand que la source, en segments de 4 s. Les segments sont chiffrés en AES-128, avec une clé et un vecteur tirés de `/dev/urandom`.
4. Il produit l'image d'aperçu et une miniature par chapitre.
5. Il demande des liens d'écriture (`…/uploads`), limités au préfixe de la vidéo, et y envoie les fichiers. La clé n'en fait jamais partie.
6. Il rend le résultat (`…/complete`), clé comprise, ou l'échec (`…/fail`).

**Côté plateforme**
- **L'accès.** `MediaWorkerMiddleware` accepte le jeton de `.env.media`, comparé en temps constant, et rien d'autre. Un appel passé par un proxy (`X-Forwarded-For`) est refusé. Tout refus rend 404.
- **`MediaJobs`** gère les tâches :
  - une vidéo est prise de façon atomique, avec un essai compté ;
  - un essai raté est repris aussitôt, trois fois au plus ;
  - chaque liste de lecture annoncée doit exister dans le stockage ;
  - la clé est rangée chiffrée par `EncrypterInterface`, avec le contexte `media_key:{id}`.
- **Les notes du fil :** « La vidéo est prête », ou la raison de l'échec.
- **`RetireMedia`**, toutes les minutes, retire deux cas : un dernier essai resté muet 30 min, et un envoi abandonné depuis 7 jours. Le quota est rendu, et le fil le dit.

**Vérifié**
- `media-worker` passe `cargo test` dans son image. Le test sur une mire de 10 s en 1080p, avec du son, vérifie :
  - les trois rendus ;
  - la largeur du 720p (1280) ;
  - la durée ;
  - l'aperçu et les miniatures ;
  - la clé absente des fichiers envoyés ;
  - une liste qui annonce `METHOD=AES-128` ;
  - un segment qui ne commence pas par l'octet de synchronisation MPEG-TS, et que ffprobe ne lit pas sans la clé.
- `clippy` passe aussi. La CI construit désormais l'image du préparateur, donc ses tests tournent sur un vrai ffmpeg.
- `MediaWorkerJobsTest` couvre :
  - le jeton faux ou absent, et le passage par un proxy, qui rendent 404 sans rien prendre ;
  - une vidéo prise une seule fois ;
  - les noms de fichiers piégés ;
  - la clé de mauvaise taille, et la liste de lecture absente du stockage ;
  - la clé rangée chiffrée et relue ;
  - trois échecs, puis l'échec définitif, avec le quota rendu ;
  - le retrait d'un essai muet.
- 1 212 tests PHP passent, ainsi que `phpstan` et `phpcs`.

## C : la lecture

**Les routes** sont réservées aux personnes qui ont la permission de demander des tutos : créateur, propriétaire, admin. Un apprenant ou une autre entreprise reçoit 404.
- `GET …/media/{id}` donne l'état de la vidéo, sa durée, ses chapitres (avec la miniature signée de chacun), l'image d'aperçu signée et ses adresses.
- `GET …/media/{id}/hls/master`, puis `…/hls/{rendu}`, donnent les listes de lecture réécrites à la volée :
  - chaque segment pointe vers une URL S3 signée valable 5 minutes ;
  - la clé pointe vers la plateforme ;
  - une ligne qui ne nomme pas un fichier de la vidéo est retirée.
- `GET …/media/{id}/key` donne les 16 octets de la clé, en `no-store`.
- `GET …/media/{id}/subtitles` donne un WebVTT, avec une réplique par chapitre : le commentaire de l'étape en texte brut, ou à défaut l'étape écrite en clair. Un `-->` ou une balise ne peut pas casser le fichier.
- Le titre d'un chapitre reprend les mots du canevas, par exemple « Étape 1 · Clic sur « Nouvelle facture » ».
- Le suivi de la demande (`progress`) et la liste des demandes donnent la vidéo et son état. L'API agent, elle, n'en dit rien.

**Le lecteur** (`product/media/Player.jsx`)
- hls.js est en 1.6.19, sous licence Apache-2.0, et chargé seulement avec la première vidéo.
- La qualité est automatique ou choisie parmi les rendus, et la vitesse va de 0,5× à 2×.
- Les sous-titres s'affichent ou se masquent.
- Les chapitres sont marqués sur une barre et listés sous la vidéo. Un clic sur un chapitre fait aller à son temps, et le chapitre en cours est surligné.
- Les listes de lecture sont relues toutes les 4 minutes, avant que les liens expirent.
- Pendant l'envoi et la préparation, le lecteur montre l'état et le relit toutes les 5 s. En cas d'échec, il montre la raison.
- Il s'affiche dans le fil, sous la note « La vidéo est prête », et sur la page des demandes de tuto.
- SeaweedFS répond aux requêtes CORS (`*`), et les objets restent protégés par leur signature. **En production, le fournisseur S3 devra autoriser l'origine de la plateforme.**

**Vérifié**
- `MediaPlaybackTest` prépare une vidéo jusqu'à « prête » par les routes du worker, puis vérifie :
  - les chapitres et leurs titres, et l'image d'aperçu signée qu'on peut lire ;
  - la liste principale ;
  - la liste du rendu : clé de la plateforme, segment signé pour 300 s qu'on peut lire, ligne étrangère retirée ;
  - la clé elle-même, et les sous-titres ;
  - l'accès refusé à l'apprenant et à une autre entreprise, et un rendu inconnu ;
  - une vidéo pas encore prête, qui n'a rien à lire ;
  - le texte brut tiré du Markdown.
- `WorkspaceIsolationTest` classe les 3 nouvelles routes.
- 1 222 tests PHP passent, ainsi que `phpstan` et `phpcs`, la compilation Vite et les traductions.

## Essai réel du 09/11, fait par Claude à la demande du fondateur

Il a été mené avec le vrai agent dans le bac à sable, installé et appairé sans clic par `Essai auto.wsb`, avec le nouvel installateur, et avec le vrai Claude dans le Chrome du fondateur.
1. **La demande**, sur la page de connexion : ouvrir la page de création de compte, avec un commentaire par étape.
2. **L'exploration.** Le vrai agent propose une étape. Claude ajoute le commentaire, l'introduction et la conclusion, ce qui donne la version 2. Sa répétition échoue, parce que l'attendu exigeait un bouton coupé en bas du petit écran. Une correction dans le fil donne la version 3, répétée avec succès.
3. **La validation, puis l'enregistrement**, par les cartes.
4. **La coupure.** Le stockage est arrêté pendant le film. À la fin, l'annonce de la vidéo reçoit un 500, et la vidéo reste dans `envois.json`.
5. **La reprise.** Le stockage revient à 08:13:31. L'agent reprend seul l'envoi : deux refus, puis l'annonce, les parties et l'assemblage, à 08:14:47.
6. **La préparation.** Le préparateur fait le 1080p, le 720p et le 360p, l'image d'aperçu et la miniature, et la vidéo est prête à 08:15:07. Entre la fin du film et la vidéo prête, il s'est écoulé **2 min 30 s, la minute de coupure comprise**.
7. **La lecture dans Chrome**, dans le fil, sous « La vidéo est prête » :
   - la vidéo est lue en 1080p ;
   - le sous-titre affiche le commentaire de l'étape ;
   - le chapitre est listé, avec sa miniature ;
   - la qualité automatique et la vitesse sont proposées.
8. **Ce que montre le réseau**, comme prévu :
   - les listes de lecture et la clé viennent de la plateforme ;
   - les segments, l'image d'aperçu et la miniature viennent du stockage, par des liens signés.
9. **Sans session**, chaque route de la vidéo répond 401. Un segment demandé sans signature est refusé par le stockage (403). Le refus pour une autre entreprise et pour un apprenant est vérifié par `MediaPlaybackTest`.

**Observation, sans lien avec le lot 4** : cette fois, l'exploration n'a envoyé aucun aperçu, alors que les répétitions en ont envoyé. À regarder à part.

**Reste**
- Le test client du fondateur.
- **La fusion**, dans l'ordre #27, #28, puis la Pull Request C.
- **La production** : régler la CORS chez le fournisseur S3, donner l'adresse publique du stockage (`MEDIA_S3_PUBLIC_ENDPOINT`) en HTTPS, et ajouter éventuellement un CDN plus tard.

## Test client du 09/11, fait par Claude à la demande du fondateur

Les trois points du plan :
1. **Couper le réseau pendant un envoi, puis vérifier la reprise.** C'est fait avec le vrai agent dans le bac à sable. Le stockage a été coupé pendant le film, l'envoi a échoué et la vidéo est restée en attente sur le poste. L'agent a repris seul l'envoi environ une minute après le retour du stockage (voir l'essai réel ci-dessus).
2. **Regarder la vidéo moins de 5 minutes après le film.** Elle était prête 2 min 30 s après la fin du film, la minute de coupure comprise, puis lue dans Chrome.
3. **Vérifier qu'un membre d'une autre entreprise n'y a pas accès.** C'est vérifié avec une vraie inscription : l'« Entreprise B (test lot 4) », créée sur la plateforme d'essai, dont les identifiants sont générés et rangés hors du dépôt.
   - Sa session est reconnue : la plateforme lui répond 404, pas 401.
   - La fiche, la liste principale, le rendu 1080p, la clé et les sous-titres de la vidéo de l'entreprise A répondent tous 404, que la demande passe par l'espace de A ou par celui de B.

**Le lot 4 est livré.**
