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
