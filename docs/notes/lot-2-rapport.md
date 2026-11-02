# Lot 2 : rapport sur l'agent local

Travail commencé le 02/11/2026. Lot en cours.

## Étape 1 : fork d'OpenScreen

Dépôt privé `yvesZIO10/Agent-Formation-Capture`, PR #1 de ce dépôt, base `79ead01d`, 26 commits après la version relue dans `docs/notes/openscreen.md` (`23f6109`).

| Contrôle | Résultat |
| --- | --- |
| Enregistrement de 5 s par la CLI | 5,04 s, 302 images, aucun doublon, écart maximal 18 ms |
| Export | MP4 H.264 en 1752x1080, 303 images |
| Serveur MCP | 57 outils, dont `startRecording` et `exportVideo` |

Fait : nom et identifiant d'application, comptage d'usage retiré de l'application et de `openscreen mcp`, mises à jour pointées sur notre dépôt. Les workflows GitHub sont désactivés sur ce dépôt.

Non fait ou non vérifié :
- La suite complète de tests du fork n'a pas été lancée, seulement `tsc` et les tests des fichiers touchés.
- Icônes inchangées, à remplacer à l'étape 7.
- Le test natif `sample-times-kept-default` échoue sur ce poste : 325 ms d'écart avec l'encodeur par défaut. La vraie prise ci-dessus ne montre pas ce défaut, mais la cause n'est pas cherchée. À surveiller pour les chapitres.

À savoir sur ce poste :
- Le lancement d'un programme échoue parfois en « accès refusé », sans cause trouvée : `link.exe`, `ls`, et systématiquement un exécutable téléchargé dans le dossier Temp du système. L'antivirus Defender n'est pas en temps réel. L'agent installé ne devra rien lancer depuis Temp, et un test sur un autre poste dira si le problème est propre à celui-ci.
- `main` du fork a reçu la dernière version d'OpenScreen par erreur, au lieu de `23f6109`. Le retour en arrière forcé a été refusé par sécurité : nous avons gardé cette base et refait les contrôles.

## Étape 2 : agent Rust

Code dans la PR #8, 50 tests. Rejeu réel sur Word, gestes humains actifs, fichier contrôlé à part à chaque essai :

| Série | Conditions | Résultat |
| --- | --- | --- |
| 1 | Tâches Avatawork actives | 4 sur 7, série coupée par un arrêt |
| 2 | Tâches Avatawork actives | 3 sur 5, série coupée par un arrêt |
| 3 | Cron suspendu, filmé | 1 essai aux 6 étapes correctes, puis `stopRecording` sans réponse en 120 s, série coupée |
| 4 | Les deux tâches suspendues, sans film | **10 sur 10**, 34 s en moyenne, 0,034 $ |

**Cause des échecs :** `Avatawork Cron` (vers :31) et `Avatawork Temporal local` (vers :07) lancent chaque minute un PowerShell. D'après les traces, sa fenêtre « Terminal » passe devant le logiciel piloté. Word ferme alors son menu, et le clic suivant ne fait rien. Les 5 échecs tombent sur ces moments, et la série sans les tâches passe à 10 sur 10. Les clics perdus du lot 0 ont très probablement la même cause, sans que ce soit rejoué.

Mêmes conditions, 10 rejeux par logiciel, sans film :

| Logiciel | Rejeux réussis | Fichier contrôlé à part | Durée moyenne |
| --- | --- | --- | --- |
| Word | 10 sur 10 | 10 sur 10 | 34 s |
| Excel | 10 sur 10 | 10 sur 10 | 31 s |
| Access | 9 sur 10 | 10 sur 10 | 37 s |
| WinSCP | 10 sur 10 | Sans objet | 21 s |
| ChatGPT | 10 sur 10 | Sans objet | 26 s |
| ERPNext | Non testé | | |

**49 sur 50, seuil de 9 sur 10 atteint sur chacun des 5 logiciels testés, pour 0,15 $ environ.** L'échec d'Access est un arrêt prudent : le fichier était correct, mais Haiku a hésité sur la barre d'avertissement de sécurité. Aucun faux succès sur Word, Excel et Access.

ERPNext n'a pas tourné : le site répond 402 et « This Site is Suspended », l'essai gratuit vu au lot 0 ayant expiré. Il faut une autre application web, le critère web n'est donc pas vérifié.

Ajouté pendant les essais :
- aucune entrée si le logiciel piloté n'est plus devant, l'agent s'arrête et note la fenêtre responsable ;
- un regard non conforme est confirmé avant de conclure, sans preuve qu'il soit utile, à garder jusqu'au contrôle du fichier de l'étape 4 ;
- une capture par regard, conservée sur le poste ;
- rejeu possible sans filmer.

Non vérifié ou ouvert :
- 10 sur 10 est obtenu sur une tâche déjà connue, sans film et sans ces deux tâches : ce n'est pas le poste réel, seulement la mesure de l'agent.
- Les 5 autres logiciels ne sont pas repassés avec l'agent Rust.
- `stopRecording` sans réponse une fois sur 4 prises : cause inconnue. Le fondateur signale un problème de réseau, sans lien établi.
- Volet Aide vu une fois sur Word, et texte sélectionné à l'essai 6 : pas expliqués, tous deux pendant une série avec les tâches actives.
- Une fenêtre `tache-word-07` en récupération est restée ouverte après 10 sur 10 : effet des fermetures forcées, Word restaure ces documents. Le fermer de force laisse des fichiers de récupération.
- Un poste client peut avoir le même genre de fenêtre surgissante. La relance automatique de l'étape 4 doit couvrir ce cas.
- Les captures ont montré une fois le terminal avec le mot de passe local du super-admin, envoyé à Anthropic, parce que Word n'était plus devant.
