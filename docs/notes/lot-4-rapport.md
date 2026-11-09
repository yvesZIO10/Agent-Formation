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
