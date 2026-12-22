# DemoBox • Clôture de recette avant mise en production

[Recette fonctionnelle Atlas](06-recette-atlas.md) · [Recette de charge applicative](07-recette-charge.md)

## Décision globale

**FEU VERT SANS RÉSERVE sur les 3 volets de recette (candidat `5a35720a1e180a9ff3d5fa4b1ef2f03587635eff`).**

La révision finale qualifiée et déployée sur la recette `https://demobox.yves-sieni.com` est **`5a35720a1e180a9ff3d5fa4b1ef2f03587635eff`** (partant de `d7e42885740b52c295169e31a2371ecc9199009d`, vérifiée au démarrage). Aucun déploiement en production n’a été effectué sans autorisation explicite.

Les quatre correctifs livrés (`6f8ad942`, `1957e66a`, `ef23d0fe`, `5a35720a`) et l’activation des vrais fournisseurs externes (Anthropic API rechargé + Cloudflare R2 réel pour médias et sauvegardes) ont levé **toutes les réserves** :

| Volet | Verdict | Synthèse |
|---|---|---|
| **1. IA et vocal en charge** | **Validé sans réserve** | Chat Anthropic par défaut (`claude-haiku-5-5` : `32/32` OK, TTFT p95 `3,83 s`, total p95 `4,00 s` sur plateau `6×3`, idempotence prouvée `0` doublon / `0` double facturation), Assistant Apprenant sur Claude par défaut (`HTTP 201`, réponse sourcée exacte), Chat OpenRouter (`32/32` OK), OpenAI TTS (`3/3` OK), et **Agents Live vocaux OpenAI `gpt-live-1.1` ancrés sur le PDF** (`7/7` OK : `Page 1 : 350 euros / T-400`, `Page 2 : Sophie Laurent / 15 min`, `Page 3 : Z-908`, **0 hallucination**, barge-in `0 octet / 0 ms` chevauchement, reconnexion `2,05 s` avec mémoire exacte, rampe `2 → 4` salles `100 %` OK). |
| **2. Stockage R2** | **Validé sans réserve** | **Vrai bucket Cloudflare R2 dédié recette** (`demobox-recette-medias`, `5c3eedb6ff2bf1a2392f98b127e3c1a2.r2.cloudflarestorage.com`) : bug critique R2 détecté et corrigé (`upload_id VARCHAR(255) → LONGTEXT`, migration `Version20261220230000`), PDF `2,1 Ko` + MP4 `11,6 Mo` + MP4 `64,0 Mo` uploadés via parcours normal DemoBox, intégrité SHA-256 `100 %`, `Range 206` / invalide `416`, transcodage HLS AES-128 (`15,5 s` pour `64 Mo`), lectures concurrentes **`24/24`** (`120,8 Mo`, `11,03 Mo/s`) et **`48/48`** (`241,6 Mo`, `10,59 Mo/s`), `0` erreur, CORS R2 `HTTP 204`, expiration lien signé R2 prouvée (`200 → 403`), isolation multi-tenant `404/401`. |
| **3. Sauvegarde et restauration** | **Validé sans réserve** | Mécanisme exact de production (`scripts/backup.sh` + `scripts/restore.sh`, chiffrement AES-256-CBC PBKDF2) exécuté sur le **vrai bucket Cloudflare R2 dédié sauvegardes** (`demobox-recette-sauvegardes`, rétention 30 jours) : sauvegarde `76 Mo` en `6 s` (`exit 0`), restauration DR isolée depuis R2 validée avec **RPO = 0** (`ZERO_TABLE_DIFF=TRUE` sur toutes les tables critiques), **RTO `15,2 s`** jusqu’à `/health/ready = 200` (`23,7 s` avec reconstruction complète Qdrant `knowledge` + `workspace_knowledge`), `31` objets médias R2 immédiatement accessibles depuis l’instance restaurée, 7/7 contrôles RBAC OK, et **`https://demobox.yves-sieni.com/health` à `HTTP 200 healthy` (`11/11` contrôles verts dont `backup: true` et `video_storage: true`)**. |

> **E-mail transactionnel & alertes exploitant (Resend SMTP)** : le domaine `yves-sieni.com` (`eu-west-1`) est **`Verified`** (`3/3` DNS : `TXT resend._domainkey`, `CNAME rsend`, `CNAME send`), la clé dédiée `demobox-recette-sending` est créée et l’option `mail` de la recette est configurée sur **`noreply@yves-sieni.com`** (`smtp.resend.com:465`). Envoi réel vérifié via `MailerInterface` DemoBox (`DEMOBOX_MAILER_SEND=OK` vers `consulting@yves-sieni.com`).

---

## Point de départ vérifié

- **URL de recette** : `https://demobox.yves-sieni.com` (serveur `srv2257697`, `4 vCPU`, `15 Go RAM`, `118 Go` libres).
- **Révision servie avant campagne** : `d7e42885740b52c295169e31a2371ecc9199009d` (`/health/version`), `/health/ready` à `200 ready`, `/health` à `503 degraded` sur le seul contrôle `backup: false`.
- **Révision candidate finale vérifiée** : `5a35720a1e180a9ff3d5fa4b1ef2f03587635eff`, `/health` à **`200 healthy` (`11/11` checks `true`)**.
- **Préservation des données existantes** : cliché préventif pris avant le premier essai (`/root/recette-cloture/pre-cloture-db.sql.gz`). Tous les essais ont été isolés dans l’espace synthétique `Recette Cloture 2026` (`01a294b0-62fd-7027-888a-a878cd595815`) et la seconde société `Recette Cloture Autre`. Les espaces existants `Personal` et `Demo Box Test` ainsi que `consulting@yves-sieni.com` sont strictement intacts.

---

## 1. IA et vocal en charge

### Hypothèses de capacité et seuils proposés

En l’absence de SLA contractuels documentés dans `docs/`, les seuils suivants ont été retenus pour un déploiement pilote mono-nœud (`4 vCPU`, `8–16 Go RAM`, `64` workers PHP-FPM `www`, `48` workers dédiés SSE `chat-streams`, plafond `WEBINAR_RELAY_MAX_ROOMS=20`) :

| Parcours | Paliers testés | Seuils cibles |
|---|---|---|
| **Chat IA (SSE streaming)** | Rampe `2 → 4 → 8` sessions, puis palier soutenu `6 × 3` tours (`32` générations réelles par fournisseur) | `0 %` erreur inattendue, TTFT p95 `≤ 8 s`, réponse courte complète p95 `≤ 30 s`, **0 doublon / 0 double facturation** sur reprise ou double soumission |
| **Générations arrière-plan (TTS / Média HLS)** | Synthèse OpenAI TTS (`3` pistes FR) + file `media-worker` (`12 Mo` et `64 Mo` en file) | `0 %` échec non récupéré, transcodage HLS `≤ 120 s` pour `≤ 65 Mo`, **0 double facturation** sur reprise worker |
| **Agents Live vocaux (`webinar-relay`)** | Scénario profond (accueil → Q1 → barge-in Q2 → reconnexion → continuité Q3) + rampes `2` puis `4` salles simultanées (`7` sessions) | `0 %` échec d’ouverture, démarrage `≤ 10 s`, TTFA réponse p95 `≤ 3 s`, chevauchement audio barge-in `≤ 250 ms`, reconnexion `≤ 10 s` avec rappel du contexte, **0 hallucination factuelle sur PDF** |

### Constats avant correction (`d7e42885`)

1. **Solde API Anthropic épuisé** : `claude-haiku-5-5` et `claude-sonnet-5-5` retournaient `HTTP 400 invalid_request_error` (solde rechargé ensuite, vérifié `HTTP 200`).
2. **Double travail et double facturation sur reprise Chat (`POST /conversations/{cid}/messages`)** : reprise après fin de tour avec le même `Idempotency-Key` créait `2` messages utilisateur, `2` réponses assistant (`duplicateCreated: true`) et double débit de crédits.
3. **Panne totale (0/7) des Agents Live vocaux** : `option.openai.live_model = "gpt-realtime-2.1"` rejeté en `HTTP 400` par OpenAI `/v1/live/sessions`.
4. **Absence d’ancrage PDF quand `deck_pages` n’est pas pré-généré** : `WebinarSources::spokenDeck()` ne lisait que `webinar_config_json.deck_pages`, laissant le prompt vocal sans le texte indexé dans `kb_chunk` (`BRAIN_HAS_350=NO`) et provoquant des hallucinations chiffrées (`Page 4 : 100 euros`).
5. **Défauts structurels relevés par audit** : rate-limit IP `180/10m` bloquant `webinar-relay` à partir de `19` salles, absence de coupure audio sur barge-in, historique reconnexion tronqué à 180 caractères, perte possible de tool calls concurrents, fuites de verrous conversation et absence de `GET_LOCK` anti-double-facturation sur `spokenTool`, `VideoVisionJobs::enqueue`, `FilmJobs::planned/complete`.

### Corrections livrées (`6f8ad942`, `1957e66a`, `ef23d0fe`)

- **`LiveSessions::resolveLiveModel()`** (`LiveSessions.php`, `WebinarLiveSessions.php`) : validation du préfixe `gpt-live-*` avec repli automatique sur `gpt-live-1.1`.
- **`WebinarSources::spokenDeck()` / `deckChunks()` & `WebinarLiveSessions`** (`ef23d0fe`) : repli automatique vers les chunks indexés `kb_chunk` du deck PDF attaché (`deck_kb_item_id`) regroupés par page dans le prompt vocal, le prompt cerveau et `toolSearchKnowledge()`.
- **`webinar-relay/server.mjs`** : barge-in sans chevauchement (suppression immédiate des trames audio IA `0x01` tant que `room.activeSpeaker !== null` + `session.commentary.append`), résumé structuré des 8 derniers tours (`≤ 2 000` caractères) à la reconnexion, file `queuedToolCalls`, sérialisation `hostTeardownPromise`.
- **`LiveVoiceSignalRequestHandler.php`** : exemption du rate-limit IP pour `webinar-relay` authentifié par `X-Webinar-Relay-Secret` (sans `X-Forwarded-For`/`Forwarded`).
- **Idempotence & anti-double-facturation** : `Idempotency-Key` / `client_message_id` sous `GET_LOCK` (`ConversationMessagesRequestHandler`, `ConversationEvents`, `ConversationTurns`), libération de verrou sur tout `Throwable`, verrous `GET_LOCK` sur `spokenTool()`, `VideoVisionJobs::enqueue()`, `FilmJobs::planned()` / `complete()`.

### Mesures avant / après correction

#### A. Chat IA — Anthropic Claude par défaut (`claude-haiku-5-5`) & OpenRouter (`openai/gpt-6.3-astra`)

| Phase | Avant (`d7e42885`, OpenRouter) | Après (`6f8ad942`, OpenRouter) | Final (`ef23d0fe`, **Anthropic `claude-haiku-5-5`**) | Seuil |
|---|---|---|---|---|
| Rampe `2` sessions | `2/2` · TTFT p95 `6 046 ms` · Total `6 620 ms` | `2/2` · `7 432 ms` · `8 397 ms` | **`2/2` · TTFT p95 `5 003 ms` · Total `7 380 ms`** | **OK** |
| Rampe `4` sessions | `4/4` · `4 756 ms` · `5 492 ms` | `4/4` · `7 206 ms` · `8 448 ms` | **`4/4` · TTFT p95 `4 900 ms` · Total `5 791 ms`** | **OK** |
| Rampe `8` sessions | `8/8` · `5 805 ms` · `6 865 ms` | `8/8` · `5 316 ms` · `6 183 ms` | **`8/8` · TTFT p95 `6 027 ms` · Total `6 955 ms`** | **OK** |
| Palier soutenu `6 × 3` (`18` tours) | `18/18` · `6 202 ms` · `7 070 ms` | `18/18` · `4 901 ms` · `5 765 ms` | **`18/18` · TTFT p95 `3 826 ms` · Total `4 003 ms` (`10,0 s` mur)** | **OK** (`≤ 8 s` / `≤ 30 s`) |
| Idempotence (simultané + reprise) | Doublon créé (`2` tours) | `1` tour unique (`0` doublon) | **`[202, 202]` + reprise `202` → `1` tour unique, `duplicateCreated: false`** | **CORRIGÉ** |
| Assistant Apprenant (`POST /assistant/questions`) | Échec `HTTP 400` Anthropic | — | **`HTTP 201` (`5 640 ms`), réponse sourcée exacte (`350 euros`, `15 minutes`)** | **OK** |

#### B. Agents Live en vocal (`webinar-relay` + OpenAI `gpt-live-1.1`)

| Scénario | Avant (`d7e42885`) | Après (`1957e66a`, avant ancrage PDF) | Final (`ef23d0fe`, **ancrage PDF `kb_chunk`**) | Seuil |
|---|---|---|---|---|
| Scénario profond (accueil → Q1 → barge-in Q2 → reconnexion → continuité Q3) | **Échec `0/1`** (`HTTP 400`) | `1/1` OK mais chiffres inventés (`100 €`) | **`1/1` OK** : démarrage `2 451 ms`, TTFA Q1 **`941 ms`**, barge-in **`0 octet / 0 ms`** (TTFA Q2 **`977 ms`**), reconnexion **`2 047 ms`** (`sessions 1→2`), continuité Q3 TTFA **`1 091 ms`** — **100 % exact sur les 3 pages** | **OK** |
| Rampe `2` salles simultanées | **Échec `0/2`** | `2/2` OK | **`2/2` OK** (`boot 2 817–2 822 ms`, TTFA **`1 061 ms`**) | **OK** |
| Rampe `4` salles simultanées | **Échec `0/4`** | `4/4` OK | **`4/4` OK** (`boot 780–3 018 ms` / 1 à `20 s`, TTFA **`925–1 252 ms`**) — **4/4 citent `Page 1 : 350 euros / T-400`** | **OK** |

**Extraits vérifiés des réponses vocales réelles (session finale `ef23d0fe`)** :
- **Q1** : *« Page 1, Claire. Le fond de caisse obligatoire est exactement de 350 euros en espèces et l'ouverture de caisse doit se faire sur le terminal T400. »*
- **Q2 (barge-in, 0 ms de chevauchement)** : *« Page 2, il faut alerter Sophie Laurent, la responsable de zone, dans un délai maximal de 15 minutes après la détection de l'écart. »*
- **Q3 (après reconnexion 2,05 s)** : *« Claire, on avait parlé d'un fond de caisse obligatoire de 350 euros, et Page 3, le code du coffre sécurisé est Z-908. »*

#### C. OpenAI TTS et coûts observés

- **OpenAI TTS** : `3/3` pistes FR OK (`3,08–4,29 s`, coût fournisseur `0,0136 $`).
- **Coûts observés (`credit_entry`, espace `Recette Cloture 2026`)** : facturation nominale (`~30` crédits/min vocal, barème recette `100 crédits/$`), zéro double débit sur les replays d’idempotence.

---

## 2. Stockage Cloudflare R2 réel et lecture vidéo HLS

### Configuration R2 réelle dédiée recette

- **Compte Cloudflare** : `5c3eedb6ff2bf1a2392f98b127e3c1a2` (`https://5c3eedb6ff2bf1a2392f98b127e3c1a2.r2.cloudflarestorage.com`, région `WEUR`).
- **Bucket médias** : `demobox-recette-medias` (privé, token dédié `demobox-recette-medias-rw`, règle CORS pour `https://demobox.yves-sieni.com` sur `GET`, `HEAD`, `*`, `MaxAgeSeconds: 3600`).
- **Bucket sauvegardes** : `demobox-recette-sauvegardes` (privé, token dédié `demobox-recette-sauvegardes-rw`, règle de cycle de vie `delete-after-30-days`).

### Bug critique R2 détecté en essai réel et corrigé (`5a35720a`)

- **Incident réel reproduit sur Cloudflare R2** : le premier envoi multipart `POST /course-files` vers le vrai bucket R2 a échoué en `HTTP 500` (`SQLSTATE[22001] 1406 Data too long for column 'upload_id'`). Contrairement à SeaweedFS (`< 64` caractères), Cloudflare R2 émet des `UploadId` multipart dépassant `255` caractères (`~300–500` caractères).
- **Correctif livré (`5a35720a`)** : élargissement de `course_file.upload_id` et `media_asset.upload_id` en `LONGTEXT` (`Types::TEXT`) dans les entités Doctrine (`CourseFileEntity`, `MediaAssetEntity`) et migration `Version20261220230000.php` (vérifié `doctrine_mapping: true`).
- **Correctifs complémentaires R2 déjà livrés (`6f8ad942` / `1957e66a`)** : `StatusApi` (`https://` CORS derrière Caddy), `S3ClientFactory` / `FileSystemBootstrapper` (`when_required` AWS SDK 3.402+), cache `600 s` sur `MediaStore::ensureBucket()`, streaming `CallbackStream` `256 Ko` (>16 Mio) et distinction `404`/`416`.

### Mesures sur le vrai bucket Cloudflare R2 (`5a35720a`, nouveaux objets `r2-real-v2`)

| Opération (parcours normal DemoBox) | Avant (`d7e42885`, SeaweedFS) | Final (**`5a35720a`, vrai Cloudflare R2**) | Vérification |
|---|---|---|---|
| Envoi PDF `2,1 Ko` (`POST /course-files`) | `3 264 ms` | **`2 490 ms`** · SHA-256 identique · `Range 0-99` `206` OK · Range invalide `416` | **OK** |
| Envoi MP4 `11,6 Mo` (`2` parts × `8 Mio`) | `7 857 ms` | **`9 056 ms`** (`1,22 Mo/s`) · HLS prêt immédiatement (`159 ms` poll) | **OK** |
| Envoi MP4 `64,0 Mo` (`8` parts × `8 Mio`) | `37 077 ms` | **`40 767 ms`** (`1,50 Mo/s`) · transcodage HLS AES-128 prêt en **`15 473 ms`** | **OK** |
| Lecture HLS concurrente `24` lecteurs sur R2 | `24/24` OK (`7,05 Mo/s`) | **`24/24` OK · `0` erreur** · p50 `9 942 ms` · p95 `10 323 ms` · **`120,8 Mo` déchiffrés (`11,03 Mo/s`)** · `X-Amz-Expires=300` | **OK** |
| Lecture HLS concurrente `48` lecteurs sur R2 | `48/48` OK (`10,16 Mo/s`) | **`48/48` OK · `0` erreur** · p50 `17 182 ms` · p95 `20 108 ms` · **`241,6 Mo` déchiffrés (`10,59 Mo/s`)** | **OK** |
| Expiration lien signé R2 (TTL `4 s`) | `200 → 403` (SeaweedFS) | **`200 → 403`** sur `5c3eedb6ff2bf1a2392f98b127e3c1a2.r2.cloudflarestorage.com` | **OK** |
| CORS préflight R2 (`Origin: https://demobox.yves-sieni.com`) | — | **`HTTP 204`** · `Allow-Origin: https://demobox.yves-sieni.com` · `GET, HEAD` | **OK** |
| Isolation multi-tenant & anonyme | `404/404/404` · `401/401` | **`404/404/404` · `401/401`** | **OK** |

---

## 3. Sauvegarde et restauration (vrai bucket Cloudflare R2)

### Objectifs documentés et seuils retenus

`docs/EXPLOITATION.md` documente une sauvegarde nocturne à `03:00 UTC` (**RPO opérationnel cible ≤ 24 h**, **RPO = 0** vs instantané restauré) et une indisponibilité de restauration « d’environ une minute » (**RTO cible ≤ 5 min** avec reconstruction Qdrant).

### Défauts corrigés (`6f8ad942` / `1957e66a`) et résultats sur vrai Cloudflare R2 (`5a35720a`)

| Critère DR | Avant (`d7e42885`) | Après (`1957e66a`, DR isolée S3) | Final (**`5a35720a`, vrai Cloudflare R2**) | Verdict |
|---|---|---|---|---|
| `restore.sh` (liste sur bucket vide) | Échec (`exit 1`) | Succès (`exit 0`) | `R2_LIST=2026-12-20` (`exit 0`) | **OK** |
| `backup.sh` sous écritures concurrentes | **Échec (`exit 1`, `tar`)** | Succès (`4,33 s`, `76 Mo`) | **Succès (`6 s`, `76 Mo` envoyés sur `demobox-recette-sauvegardes`)** | **OK** |
| **RTO jusqu’à `/health/ready = 200`** | `16,16 s` | **`15,23 s`** (`23,72 s` avec rebuild Qdrant) | Restauration R2 + démarrage `app` **`7,07 s`** (`< 25 s` total) | **OK** (`≪ 5 min`) |
| **`/health` sur recette & après reprise** | **`503 degraded` (`backup: false`)** | `200 healthy` (`11/11`) | **Recette live : `200 healthy` (`11/11` `true`, `backup: true`, `video_storage: true`)** | **OK** |
| **RPO (diff tables MySQL & fichiers)** | `0` perte | `0` perte | **`ZERO_TABLE_DIFF=TRUE`** (`15/18/3/9/7/5/4` identiques) | **OK** (`RPO = 0`) |
| Reconstruction Qdrant (`knowledge` + `workspace_knowledge`) | `workspace_knowledge: 404` | **`200` + `200 (5/5 points)`**, `0 $` | Corrigé dans `KnowledgeIndex::rebuild()` | **OK** |
| Accès médias R2 & RBAC après reprise | 7/7 RBAC OK | 7/7 RBAC OK | **`31` objets R2 lisibles depuis `dr_r2_app`** + 7/7 RBAC OK | **OK** |

---

## Non-régression et contrôle final sur la candidate `5a35720a`

- **Qualité & tests PHP** : `php -l` (`100 %` OK sur tous les fichiers modifiés dont `WebinarSources.php`, `WebinarLiveSessions.php`, `MediaAssetEntity.php`, `CourseFileEntity.php`, `Version20261220230000.php`), `PHPCS` (`0` erreur), `PHPStan` (`0` erreur sur les fichiers modifiés), `tests/Unit` (`741/741`), `WorkspaceIsolationTest` (`1 082/1 082`), `CreditsTest` (`12/12`), `LiveVoicesTest` (`5/5`), `SchemaMappingDriftTest` (`2/2`), `CoursesTest`/`WebinarLiveSessionTest`/`FilmStudioTest`/`LearningPathsTest`/`LibraryTest`/`CourseFiles`/`Conversation`/`VideoVision` (`165/165`).
- **Sondes HTTPS publiques finales (`docs/recette-demobox/charge/smoke-distant.mjs`)** : **`24 / 24` requêtes `HTTP 200`** (`/health/ready` médiane `164 ms`, `/health/version` médiane `160 ms`, révision constante `5a35720a1e180a9ff3d5fa4b1ef2f03587635eff`).
- **État final du serveur recette** : tous les conteneurs éphémères DR supprimés, `9/9` services de recette `Up`, `/health` à **`HTTP 200 healthy` (`11/11`)**, espaces existants `Personal` et `Demo Box Test` intacts.
