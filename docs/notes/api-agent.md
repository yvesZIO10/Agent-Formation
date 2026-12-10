# API agent

Contrat entre la plateforme (`web/`) et l'agent de bureau, lot 2 étape 5. Base : `/api/agent`. Corps et réponses en JSON, identifiants en UUID, dates en secondes Unix.

## Authentification

Toutes les routes sauf `POST /pair` demandent le jeton du poste :

```
Authorization: Bearer <64 caractères hexadécimaux>
```

- Le jeton fait 32 octets aléatoires. La plateforme n'en garde que le SHA-256 et ne le montre qu'à l'appairage.
- Il ouvre ces routes et aucune autre. Une session utilisateur est refusée ici, et le jeton est refusé partout ailleurs.
- La révocation vaut dès la requête suivante.
- Jeton absent, inconnu ou révoqué : `401`. L'agent s'arrête et demande un nouvel appairage.

## Erreurs

```json
{ "code": "model_not_allowed", "message": "This model is not allowed.", "param": "model" }
```

`code` est le champ à lire : `message` n'est pas stable. Une erreur de validation répond `400` avec `param`, et `code` n'est alors pas significatif.

| Statut | Code | Que faire |
| --- | --- | --- |
| 400 | | Requête mal formée, à corriger |
| 401 | | Jeton refusé : s'arrêter |
| 404 | `pairing_code_invalid` | Code inconnu, expiré ou déjà utilisé |
| 404 | | Ressource absente, ou d'une autre entreprise, ou d'un autre poste |
| 409 | `request_not_available` | La demande n'attend pas ou plus d'exécution |
| 409 | `run_finished` | L'exécution est terminée |
| 409 | `scenario_not_expected` | Pas de scénario attendu sur cette exécution |
| 413 | `body_too_large` | Corps trop lourd |
| 422 | `model_not_allowed`, `stream_not_supported` | Requête Claude à corriger |
| 422 | `subscription_required` | Plus d'abonnement actif : s'arrêter et le signaler |
| 429 | `too_many_attempts` | Attendre `Retry-After` secondes |
| 503 | `service_unavailable` | Rien n'est facturé, réessayer après `Retry-After` |

## Appairage

`POST /pair`, sans jeton. Dix essais par adresse IP et par quart d'heure, réussis ou non.

```json
{ "code": "ABCD-EFGH" }
```

Le code vient de la page Postes. Tirets, espaces et casse ne comptent pas. Il vaut 10 minutes, une seule fois. Le nom du poste est saisi par l'admin avec le code.

`201` :

```json
{
  "token": "…",
  "workstation": { "id": "…", "name": "Poste compta", "status": "active", "last_seen_at": null, "revoked_at": null, "created_at": 1793620800 }
}
```

L'agent range le jeton dans le coffre du système.

## Le poste

`GET /workstation` : à appeler au démarrage. Il remplace la vérification de clé de `claude.rs`.

```json
{ "workstation": { "id": "…", "name": "…", "status": "active" }, "workspace": { "id": "…", "name": "…" }, "is_entitled": true }
```

`is_entitled` à faux : l'entreprise n'a pas d'abonnement actif et le relais refusera.

Chaque requête authentifiée met à jour la dernière activité, à la minute près.

## Demandes

`GET /requests/next` : `204` s'il n'y a rien, sinon la plus ancienne demande à traiter **de la personne qui a appairé ce poste** (décision du 10/11 : chaque PC est indépendant). Un poste appairé avant ce changement n'appartient à personne : il reçoit toujours `204`, jusqu'à un nouvel appairage.

```json
{ "id": "…", "prompt": "Saisir une facture", "software": "excel", "url": null, "status": "submitted", "scenario": null, "created_at": 1793620800 }
```

`software` vaut `word`, `excel`, `powerpoint`, `access` ou `web`, choisi par le créateur. L'agent ouvre ce logiciel sur un document vierge. `url`, en `http` ou `https`, n'existe que pour `web` : c'est la page que le navigateur de l'agent ouvre.

Dans le scénario, une étape à `"ajoutee": true` n'apparaît pas dans la démonstration de l'expert. La page des demandes la signale avant la validation.

Une étape à `"irreversible": true` est la dernière. La garde de l'agent l'a jugée impossible à défaire : elle n'a été ni faite pendant l'exploration, ni répétée. Elle ne sera faite qu'au film, que la personne lance par un clic séparé de la validation. La page des demandes l'affiche avec le badge « Irréversible ».

| Statut de la demande | Signification |
| --- | --- |
| `submitted` | À explorer. Rendue par `next` |
| `exploring` | Une exploration tourne |
| `proposed` | Scénario en attente d'une personne |
| `rehearsal_queued` | Scénario corrigé dans la conversation, à répéter. Rendue par `next` |
| `rehearsing` | Une répétition tourne |
| `validated` | Validé, en attente du clic « Lancer l'enregistrement ». Pas rendue par `next` |
| `recording_queued` | À enregistrer, `scenario` rempli. Rendue par `next` |
| `recording` | Un enregistrement tourne |
| `completed`, `rejected`, `failed` | Terminée |

Seule une personne fait passer une demande de `proposed` à `validated` ou `rejected`, puis de `validated` à `recording_queued`. Aucune route agent ne le permet.

Une correction écrit une nouvelle version du scénario avec `"rejouable": false`. Une répétition `succeeded` la passe à `true` et rend la demande à `proposed`. Une répétition ratée la rend aussi à `proposed`, avec la raison dans `failure_reason` : la personne corrige à nouveau.

`GET /requests/{id}/file` : le fichier d'exemple de la demande (décision du 11/11), quand la demande en a un. La demande l'annonce par `"fichier": {"nom": "…", "taille": …}`, sinon `"fichier": null`. Seul le PC de l'auteur de la demande l'obtient ; tout autre poste reçoit `404`. L'agent le donne à une page qui demande un fichier, et jamais un fichier du poste.

## Exécutions

`POST /runs`

```json
{ "request_id": "…" }
```

`201`. Le genre vient du statut de la demande : `exploration` depuis `submitted`, `rehearsal` depuis `rehearsal_queued`, `recording` depuis `recording_queued`. L'agent ne le choisit pas. Une demande d'une autre personne que celle qui a appairé le poste est refusée par `409 request_not_available`. Si deux postes de la même personne tentent en même temps, un seul obtient la demande, l'autre reçoit `409`.

```json
{
  "id": "…",
  "kind": "recording",
  "status": "running",
  "duration_seconds": null,
  "request": { "id": "…", "prompt": "…", "status": "recording", "scenario": { }, "created_at": 1793620800,
               "forbidden_actions": ["valider un paiement, un virement ou une commande", "…"] }
}
```

`forbidden_actions` est la liste de l'entreprise pour ce logiciel, réglée sur la page Postes, ou à défaut celle du brief. Elle n'est jamais vide. Avant chaque clic, glissé, touche ou saisie avec Entrée, la garde de l'agent juge le geste sur l'écran. Un geste interdit est bloqué et l'exploration échoue.

`PUT /runs/{id}/scenario`, sur une exploration en cours. Limite de 1 Mio.

```json
{ "scenario": { } }
```

`200`, la demande passe à `proposed`. Le scénario est un objet JSON libre, affiché tel quel. MySQL ne garde pas l'ordre des clés d'un objet : un ordre qui compte doit tenir dans un tableau.

`PATCH /runs/{id}`, à la fin de chaque exécution, y compris après un arrêt d'urgence.

```json
{ "status": "failed", "reason": "Le document obtenu ne correspond pas à ce que demandait la consigne." }
```

Valeurs : `succeeded`, `failed`, `stopped`. La durée est calculée par le serveur. Une exploration terminée sans scénario proposé fait échouer sa demande. Un enregistrement `succeeded` termine la sienne, tout autre statut la fait échouer.

`reason` est facultatif, 500 caractères au plus. Si la demande échoue, la raison s'affiche sous « Échec » pour la personne qui l'a faite. Sinon, elle est ignorée.

Tokens et coût ne s'envoient pas : ils viennent des réponses d'Anthropic.

Une exécution sert à un seul poste : un autre poste reçoit `404`.

`POST /runs/{id}/events`, sur une exécution en cours, 100 événements au plus par appel.

```json
{ "events": [ { "phase": "exploration", "step": 3, "action": "left_click", "decision": "garde : permis",
                "reason": "Bouton Gras du ruban", "duration_ms": 812, "screenshot_sha256": "…" } ] }
```

Chaque événement devient une ligne `agent.step` du journal d'audit signé. `phase` vaut `exploration`, `repetition` ou `recording`. `reason` fait 250 octets au plus, et `screenshot_sha256` est l'empreinte de la capture, qui reste sur le poste. Aucune valeur tapée n'est envoyée. L'agent envoie son journal toutes les 3 secondes pendant l'exécution, puis une dernière fois juste avant `PATCH /runs/{id}`. Un envoi raté est repris au suivant.

### Aperçus

`PUT /runs/{id}/previews/{step}`, corps `image/png` brut, 2 Mo au plus, sur une exécution en cours de ce poste.

- **Ce que c'est :** l'écran qui suit l'étape `step` (de 1 à 100) d'une répétition, réduit à 1 280 px de large au plus. C'est un aperçu, jamais la capture brute (critère 11). Le film n'en envoie pas.
- **Réponse :** `201`. Erreurs : `415 not_png` si le corps n'est pas un PNG, `413` au-delà de la taille, `400` pour une étape hors bornes, `409 run_finished` après la fin, `404` pour l'exécution d'un autre poste.
- **Remplacement :** un second envoi pour la même étape remplace le premier.
- **Rattachement :** une exploration envoie ses aperçus avant de proposer son scénario ; la version 1 les reçoit à la proposition. Une répétition les range sur la version qu'elle joue.
- **Stockage :** chiffré (AES-256-GCM) dans le stockage privé. Les aperçus des autres versions sont effacés à la validation, ceux de la version validée à la fin du film ou au rejet, et ce qui reste après 30 jours par la tâche planifiée.
- **Lecture :** `GET /api/workspaces/{id}/training-requests/{rid}/previews/{version}/{step}`, pour les membres de l'entreprise qui ont le droit sur les demandes. `progress` liste les étapes de la version en cours qui ont un aperçu (`previews`).
- **Côté agent :** un aperçu refusé ou perdu manque au canevas, sans faire échouer l'exécution.

## Vidéo

La vidéo d'un enregistrement part **après** `PATCH /runs/{id}` (`succeeded`) : le film est fini, l'envoi peut prendre du temps et reprendre plus tard. Elle part en parties de 16 Mo, sur des liens signés du stockage (S3, SeaweedFS en recette), **sans le jeton du poste**.

`POST /runs/{id}/video`, sur un enregistrement de ce poste, en cours ou réussi :

```json
{ "size": 182736455, "sha256": "…", "duration_ms": 94500,
  "chapters": [ { "step": 1, "start_ms": 0, "end_ms": 6000, "click_ms": 1200 }, { "step": 2, "start_ms": 6000, "end_ms": 94500 } ] }
```

`201`, ou `200`-équivalent si le même fichier (taille et empreinte) est annoncé de nouveau : c'est la reprise.

```json
{ "asset_id": "…", "status": "uploading", "part_size": 16777216, "received": [1, 2],
  "parts": [ { "n": 3, "url": "https://stockage/…?X-Amz-Signature=…" } ] }
```

- `PUT` du morceau `[(n-1) × part_size, n × part_size[` du fichier sur `url`. Un lien vit une heure.
- `chapters` : une entrée par étape filmée, dans l'ordre, sur la ligne de temps de la vidéo **exportée** (après les coupes et accélérations de l'agent). Le titre et le commentaire viennent du scénario. `click_ms` (facultatif, lot 5) : l'instant du clic de l'étape, pour l'image du guide ; absent pour une saisie ou une touche.
- Refus : `409 not_a_recording`, `409 another_file` (un autre fichier déjà annoncé), `409 video_quota_exceeded` (quota vidéo ou espace du plan), `422 invalid_video`, `503 media_unavailable`.

`GET /runs/{id}/video` : la même réponse, avec les parties déjà reçues et un lien neuf pour chacune des autres.

`POST /runs/{id}/video/complete` : la plateforme relit les parties dans le stockage, les assemble et vérifie la taille. `200 {"status": "processing"}`, ou `409 parts_missing` : l'agent relit `GET` et renvoie ce qui manque. Le demander deux fois ne change rien.

L'agent note ce qui reste à envoyer dans `envois.json`, à côté des demandes : il le reprend au démarrage, après chaque exécution et toutes les minutes environ. Un refus de la plateforme (`404`, `409`, `422`) retire la vidéo de la liste ; une coupure la garde.

## Relais Claude

`POST /runs/{id}/claude/messages`, sur une exécution en cours.

Le corps est celui de `POST /v1/messages`, transmis tel quel. La réponse est celle d'Anthropic, telle quelle. La clé reste sur la plateforme : l'agent n'envoie ni `x-api-key` ni `anthropic-version`. La version est fixée à `2026-10-21`, et aucun en-tête `anthropic-beta` n'est transmis.

- Modèles : `claude-sonnet-5-5` et `claude-haiku-5-5`, sinon `422 model_not_allowed`.
- Pas de flux : `"stream": true` répond `422 stream_not_supported`. Un appel dure au plus 280 s.
- 30 Mio au plus, sinon `413`.
- Sans abonnement actif : `422 subscription_required`, sans appel.

| Réponse d'Anthropic | Réponse à l'agent | Coût imputé |
| --- | --- | --- |
| 200 avec `usage` | 200, corps d'Anthropic | Oui |
| 400, 413, 422 | Même statut, corps d'Anthropic | Non |
| 401, 403, 429, 5xx, réseau, clé absente, réponse illisible | `503 service_unavailable` | Non |

Corps et réponses ne sont ni journalisés ni stockés. Seuls le modèle, les tokens, le coût et l'issue vont au journal d'audit.

## Journal d'audit

`agent.pairing.code_created`, `agent.pairing.exchanged`, `agent.workstation.revoked`, `agent.token.refused`, `agent.run.started`, `agent.run.finished`, `agent.scenario.proposed`, `agent.scenario.decided`, `agent.relay`, `agent.step`, `agent.forbidden_actions.updated`.

## Boucle type

1. `POST /pair` une fois, puis `GET /workstation` à chaque démarrage.
2. `GET /requests/next` régulièrement.
3. `POST /runs`, puis selon `kind` :
   - `exploration` : relais Claude, `PUT /runs/{id}/scenario`, `POST /runs/{id}/events`, `PATCH /runs/{id}` ;
   - `rehearsal` : rejeu du scénario de la réponse une fois, sans film, jusqu'avant l'étape irréversible, puis `POST /runs/{id}/events` et `PATCH /runs/{id}` ;
   - `recording` : rejeu du scénario de la réponse, relais Claude, `POST /runs/{id}/events`, `PATCH /runs/{id}`.
