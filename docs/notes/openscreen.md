# Étape 2b : note de lecture d'OpenScreen

## Contexte

Lecture du dépôt `getopenscreen/openscreen`, version 2.1.2, commit `23f6109` du 30/10/2026, licence MIT. Le clone est dans un dossier temporaire. Je n'ai rien installé ni exécuté : ni build, ni capture, ni export.

Les faits viennent du code et de la documentation technique du dépôt. Les comportements réels (qualité, machine virtuelle, fiabilité) restent à mesurer à l'étape 0.

## 1. Conclusion

**OpenScreen convient comme base, et le projet va dans notre sens : il pousse lui-même vers « un agent fait la vidéo de bout en bout ».** Le serveur MCP couvre l'enregistrement, le montage, l'export et le contrôle image par image, sans fenêtre visible.

**Je propose un fork très léger, avec un processus agent séparé qui pilote `openscreen mcp`.** On ne touche presque pas au cœur : le dépôt est gros (834 fichiers de code hors tests) et il annonce des changements cassants.

**Trois manques à construire chez nous :** sous-titres WebVTT, chapitres, détection automatique des zones à flouter.

**Cinq risques à lever à l'étape 0 :** capture en machine virtuelle, encodage sans carte graphique, clics de l'agent, stabilité du format, durée de vie du processus MCP.

## 2. Framework de l'interface

| Élément | Choix |
| --- | --- |
| Application | Electron 41.2.1, React 18, TypeScript, Vite 7 |
| Interface | Tailwind 3, Radix UI, Zustand, i18next (15 langues, dont le français) |
| Capture | Assistants natifs : C++ et Windows Graphics Capture (Windows), Swift et ScreenCaptureKit (macOS), PipeWire (Linux) |
| Rendu et export | Compositeur Rust : Direct3D 11 (Windows), Metal (macOS), Vulkan via wgpu (Linux), repli CPU sur Windows et Linux |
| Transcription | Whisper local |
| Outillage | Node 22.22.1 et npm imposés, Biome, Vitest, Playwright |

## 3. Organisation du code

| Dossier | Rôle |
| --- | --- |
| `electron/` | Processus principal, IPC, orchestration de l'enregistrement |
| `electron/mcp/` | Serveur MCP : `openscreen-mcp-server.ts`, `stdio-server.ts`, `media-tools.ts`, `project-tools.ts` |
| `electron/cli/` | Analyse des arguments, démarrage sans fenêtre, `pack`, `info` |
| `electron/ai-edition/` | Document, outils de montage, agent intégré |
| `electron/stt/` | Whisper et gestion des modèles |
| `electron/native/wgc-capture/` | Capture Windows et échantillonneur de curseur |
| `src/` | Interface React, éditeur, et `src/cli/` pour les exécuteurs cachés |
| `src/lib/ai-edition/schema/` | Schéma Zod du projet, la référence du format |
| `crates/compositor/` | Compositeur Rust |
| `technical-documentation/` | Architecture, packaging, tests |

Tous les canaux convergent sur une seule source de vérité, le document `AxcutDocument`. L'interface, l'agent intégré et les clients MCP passent par les mêmes outils.

## 4. Pilotage : CLI et MCP

### CLI

Les commandes sont des sous-commandes de l'exécutable de l'application. Sous Windows, il se trouve dans `%LOCALAPPDATA%\Programs\Openscreen\` ou `C:\Program Files\Openscreen\`.

| Commande | Usage |
| --- | --- |
| `record` | `--window`, `--display`, `--cursor`, `--duration`, `--project`, `--system-audio`, `--mic`, `--camera`, `--json` |
| `export` | MP4, GIF, WAV, M4A ; `--quality`, `--fps`, `--auto-zoom`, `--audio`, `--audio-mode`, `--audio-offset`, `--json` |
| `captions` | Whisper local, sous-titres incrustés seulement |
| `sources` | Écrans, fenêtres, micros, caméras |
| `info`, `pack` | Résumé d'un projet, regroupement dans un dossier |
| `mcp` | Serveur MCP sur stdin et stdout |

Avec `--json`, la sortie est du NDJSON : `started`, `log`, `progress`, `stopping`, `warning`, `error`, `done`. Codes de sortie : 0 succès, 1 échec, 2 mauvais arguments.

Limites : Electron exige une session de bureau réelle, et **seul `record` s'arrête proprement : un export s'abandonne en tuant le processus.**

### Serveur MCP

Deux transports exposent les mêmes outils :
- `openscreen mcp` en stdio, lancé par le client, sans jeton ;
- un serveur HTTP dans l'application, sur `127.0.0.1:47821`, avec jeton, désactivé par défaut.

J'ai compté 57 outils. La documentation parle de sept outils média, mais en liste huit, que je reprends ci-dessous.

| Famille | Outils |
| --- | --- |
| Média (8) | `listSources`, `startRecording`, `stopRecording`, `setPointerTrack`, `exportVideo`, `exportAudio`, `getFrames`, `createProject` |
| Projet (5) | `listProjects`, `setProjectInfo`, `importMedia`, `removeMedia`, `transcribe` |
| Reprise (2) | `createCheckpoint`, `restoreCheckpoint` |
| Lecture (4) | `getCurrentDocument`, `getTranscript`, `getTranscriptWords`, `getCursorTrack` |
| Coupes et clips (10) | `setWordText`, `removeWords`, `addTrim`, `addTrims`, `setTrim`, `removeTrim`, `setClipRange`, `moveClip`, `insertClip`, `duplicateClip` |
| Timeline (3) | `replaceTimeline`, `removeClip`, `removeModifier` |
| Zooms et vitesse (6) | `addZoom`, `addZooms`, `addAutoZooms`, `setZoom`, `addSpeed`, `setSpeed` |
| Annotations et flou (2) | `addAnnotation`, `setAnnotation` |
| Mise en page (3) | `addLayoutChange`, `setLayoutPreset`, `moveLayoutBoundary` |
| Effets (4) | `addEffect`, `setEffect`, `setEffectDefinition`, `getEffect` |
| Audio (2) | `addAudio`, `setAudio` |
| Réglages (2) | `setAspectRatio`, `setEditorSettings` |
| Sous-titres (6) | `getCaptions`, `setCaptionSettings`, `getCaptionTranslationUnits`, `putCaptionTranslation`, `removeCaptionTranslation`, `setVocabulary` |

Points utiles pour nous :
- `startRecording` renvoie `startedAt`, en millisecondes epoch. On peut donc situer chaque étape du scénario dans la vidéo.
- `getFrames` rend des images sans export complet, ce qui permet à l'agent de vérifier son propre montage.
- `stopRecording` crée un point de reprise. Un projet fermé ne se modifie qu'avec un point de reprise.
- **Ces points de reprise sont en mémoire.** Ils disparaissent à la fin du processus et sont limités à 20.
- `transcribe` ne donne aucune progression.

## 5. Format exact du fichier `.openscreen`

C'est du JSON, mais **il existe deux formats**, et c'est le piège principal.

| | Format 2 | Format 9 (actuel) |
| --- | --- | --- |
| Produit par | `openscreen record --project` | L'éditeur, `captions`, le MCP |
| Clé de version | `version: 2` | `schemaVersion: 9` |
| Zooms | `editor.zoomRegions` | `zoomRanges` |
| Annotations et flou | `editor.annotationRegions` | `annotations` |

Plus petit projet accepté par `export` :

```json
{ "version": 2, "media": { "screenVideoPath": "/chemin/clip.mp4" }, "editor": {} }
```

Structure du format 9 (`src/lib/ai-edition/schema/index.ts`) :

| Champ | Contenu |
| --- | --- |
| `schemaVersion` | `9`, toute autre valeur est refusée après migration |
| `project` | `id`, `title`, `createdAt`, `updatedAt`, `primaryAssetId`, `vocabulary` |
| `assets[]` | `id`, `kind` (`video` ou `audio`), `label`, `originalPath`, `durationSec`, `sizeBytes`, `video`, `audio`, `cameraTrack` |
| `transcript`, `transcripts[]` | Mots et segments, par média |
| `timeline` | `clips[]`, `gaps[]`, `trimRanges[]`, `muteRanges[]`, `speedRanges[]`, `captionRanges[]` |
| `annotations[]` | `id`, `startMs`, `endMs`, `type` (`text`, `image`, `figure`, `blur`), `position`, `size`, `style`, `zIndex`, `blurData`, `figureData`, ancrage au clip |
| `zoomRanges[]` | `id`, `startMs`, `endMs`, `depth` (1 à 6), `focus` (`cx`, `cy` de 0 à 1), `focusMode`, `source`, ancrage au clip |
| `audioTracks[]` | `id`, `assetId`, `kind` (`voiceover` ou `music`), `startMs`, `endMs`, `offsetMs`, `gainDb`, fondus |
| `layoutRegions[]`, `shaderEffects[]`, `shaderEffectRanges[]` | Facultatifs |
| `legacyEditor` | Fond, curseur, format, réglages d'export, stockés sans schéma strict |

Fichiers annexes : `<video>.cursor.json` pour le curseur, enregistré à part. Les projets du MCP sont dans `userData/projects/<id>.openscreen`.

**Recommandation : ne pas écrire ce JSON à la main.** On passe par les outils MCP, qui valident chaque écriture et absorbent les changements de format. Le dépôt prévient lui-même que le format et la CLI peuvent casser d'une version à l'autre.

## 6. Ce que le brief annonçait

| Le brief dit | Vérifié dans le dépôt | Remarque |
| --- | --- | --- |
| MIT, avec mention à conserver | Oui | Deux titulaires : Siddharth Vaddem et les contributeurs d'OpenScreen |
| Capture native sur les trois systèmes | Oui | Linux demande une validation humaine à chaque enregistrement, donc pas d'automatisation |
| Compositeur Rust et GPU | Oui | MP4 toujours en H.264 |
| Projet JSON modifiable | Oui | Deux formats, voir section 5 |
| CLI `record`, `export`, `info`, `--json` | Oui | Plus `captions`, `sources`, `pack`, `mcp` |
| Serveur MCP local | Oui | 57 outils |
| Whisper local | Oui | Modèle de 264 Mo téléchargé à la première utilisation |
| Zooms automatiques | Oui | Calculés sur les clics |
| Floutage de zones | **Partiel** | Zones posées à la main ou par outil. Aucune détection automatique |
| Curseur enregistré séparément | Oui | Mode `editable-overlay` |
| Exécutable Windows non signé | Oui | Seule la version Microsoft Store est signée, et elle n'a pas de chemin stable pour la CLI |

## 7. Modifications nécessaires

### Dans le fork, le strict minimum

| Modification | Où | Pourquoi |
| --- | --- | --- |
| Nom, identifiant d'application, icônes | `electron-builder.json5`, `package.json` | Nom propre au produit, notices MIT conservées |
| Signature Windows et cible MSI | `electron-builder.json5` | Aujourd'hui NSIS seul, sans signature |
| Flux de mise à jour | `publish` dans `electron-builder.json5` | Il pointe vers les versions publiques d'OpenScreen |
| Comptage d'usage coupé | `electron/usage-ping.ts`, ou `DO_NOT_TRACK=1` | Envoi quotidien vers PostHog |
| Modèles livrés avec l'installateur, si Whisper est conservé | `electron/stt/modelManager.ts` | Téléchargements depuis huggingface.co et github.com, gênants chez un client filtré |
| Assistants natifs reconstruits en CI | Scripts `build:native:*` | Le dépôt prévient que ces binaires peuvent être périmés sans alerte |

### Dans un processus agent séparé, le vrai travail

Le nouveau dossier `agent/` ne modifie pas le code d'origine. Il contient :
- la boucle computer use et les scénarios ;
- le client MCP vers `openscreen mcp` ;
- l'appairage et les échanges avec la plateforme ;
- le coffre des identifiants ;
- la liste d'actions interdites ;
- l'arrêt d'urgence ;
- la génération des sous-titres et des chapitres.

| Besoin du brief | Ce qui manque | Solution proposée |
| --- | --- | --- |
| Sous-titres WebVTT | Sous-titres incrustés seulement | Générés depuis le texte de voix off et la durée de chaque audio : plus juste que Whisper, puisque le texte est connu |
| Chapitres | Aucune notion de chapitre | Générés depuis les temps d'étapes via `startedAt` |
| Temps après montage | Coupes et accélérations décalent les temps | Conversion à écrire, en s'appuyant sur `timelineMap.ts` |
| Voix off par étape | `export --audio` accepte un seul fichier | `importMedia` puis `addAudio`, une piste par étape |
| Floutage automatique | Aucune détection | Analyse des captures par l'agent, puis `addAnnotation` de type `blur` |
| Rejeu par chapitre | Aucun remplacement ciblé | `importMedia` et opérations sur les clips, à valider |
| Arrêt instantané | `stopRecording` existe, l'export ne s'annule pas | Raccourci global dans notre agent, arrêt de la boucle puis fin du processus |

**Effet sur Whisper :** si la voix off est toujours synthétique, il ne sert plus au parcours principal. On évite alors le téléchargement et la charge de calcul.

## 8. Risques à tester à l'étape 0

| Risque | Ce que je sais | Test proposé |
| --- | --- | --- |
| Machine virtuelle | `recording.md` n'en dit rien. La documentation exige une vraie session de bureau. Il y a des bugs ouverts sur Windows (#1247, accès refusé à la capture) et un repli en cours de revue (#1254) | Capture en VM, avec session ouverte puis déconnectée |
| Sans carte graphique | Repli CPU et `libopenh264` présents dans le code, débit non maîtrisé sur ce chemin | Export 1080p, durée et qualité mesurées |
| Clics de l'agent | L'échantillonneur Windows utilise un hook bas niveau sans filtre visible sur les événements injectés, et le skill du dépôt cite le computer use comme « vraie souris » | Vérifier curseur et zooms sur une prise réelle |
| Stabilité | Version 2.x, format passé en v9, projet présenté comme non « production-grade » | Version épinglée, tests de contrat sur les outils utilisés avant chaque mise à jour |
| Durée de vie du MCP | Points de reprise perdus si le processus s'arrête | Garder un seul processus de l'enregistrement à l'export |

## 9. Points à trancher

**Ambiguïté dans le brief : ce qui peut quitter le poste avant validation.** La section 8 dit que seuls les contenus validés quittent le poste et que les captures de travail restent en local. Or, aux étapes 7 et 12, le créateur voit les captures du scénario et la vidéo à relire dans la conversation, donc sur la plateforme. Sur un poste dédié, il n'est pas devant la machine.

Je propose un dépôt temporaire chiffré des aperçus, supprimé après validation, avec les captures de référence conservées sur la plateforme. **Cela change le différenciateur n° 3 tel qu'il est écrit, la décision te revient.** Je l'ajoute au lot de questions de l'étape 3.

**Divergence à valider :** le brief parle d'un fork qui porte la boucle de l'agent. Je propose de la mettre dans un processus séparé, dans le même dépôt. Le fork reste ainsi facile à resynchroniser.

**Licences à reporter dans le produit :** `LICENSE` et `THIRD-PARTY-NOTICES.md` conservés. FFmpeg est en LGPL et en bibliothèques partagées, à garder ainsi, sans passer à une version GPL. Les brevets H.264 sont à faire vérifier pour une distribution commerciale.

## 10. Limites de cette note

- Rien n'a été exécuté : les comportements viennent du code et de la documentation.
- Je n'ai lu que les parties utiles au produit, pas le compositeur ni tout l'éditeur.
- Le nombre d'outils de sous-titres vient de la documentation, les autres de `agent-tools.ts` et `media-tools.ts`.
- Le clone est superficiel : je n'ai pas mesuré le rythme des changements cassants dans l'historique.

## 11. Suite

L'étape 2c (analyse de la concurrence) attend ton feu vert. Il me faudra alors tes comptes d'essai pour Tella, Trupeer et Guidde, et si possible pour Scribe et Whatfix.
