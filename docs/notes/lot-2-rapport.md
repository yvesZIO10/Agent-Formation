# Lot 2 : rapport sur l'agent local

Travail commencé le 02/11/2026. Lot en cours : étapes 1 à 4 faites, sauf le web de l'étape 3 ; étapes 5 à 7 à faire.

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

**Corrigé le 02/11 :** le terminal par défaut, Windows Terminal, ouvre une vraie fenêtre devant tout pendant environ 0,4 s, et `-WindowStyle Hidden` agit trop tard. Les deux tâches passent désormais par `conhost.exe --headless`, sans changer leur programmation ni le code d'Avatawork. Le fondateur a lancé lui-même le changement, avec sauvegarde et retour arrière possible. Depuis, aucun vol de focus dans aucune série, tâches actives.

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
- `stopRecording` sans réponse une fois sur 4 prises : cause inconnue. Le fondateur signale un problème de réseau, sans lien établi.
- Volet Aide vu une fois sur Word, et texte sélectionné à l'essai 6 : pas expliqués, tous deux pendant une série avec les tâches actives.
- Une fenêtre `tache-word-07` en récupération est restée ouverte après 10 sur 10 : effet des fermetures forcées, Word restaure ces documents. Le fermer de force laisse des fichiers de récupération.
- Un poste client peut avoir le même genre de fenêtre surgissante. La relance automatique de l'étape 4 doit couvrir ce cas.
- Les captures ont montré une fois le terminal avec le mot de passe local du super-admin, envoyé à Anthropic, parce que Word n'était plus devant.

## Étape 3 : boucle complète

Code dans la PR #10. Sur Word, consigne « Passe le document en orientation paysage avec des marges étroites, puis enregistre », sans aide :

| Phase | Résultat |
| --- | --- |
| Exploration par Sonnet | Réussie en 38 s, 0,12 $ |
| Répétitions | 8 sur 8, 35 s chacune, 0,003 $ ; les essais 9 et 10 coupés par mon délai trop court |
| Film | Réussi du premier coup : 19 s, 1842x1080, 60 i/s, export en 14 s, attentes raccourcies de 18 s |

Chaque fichier est contrôlé à part : paysage, marges de 1,27 cm. La vidéo ne montre que Word. Coût de bout en bout : 0,13 $ environ.

Les premières répétitions échouaient sur des critères écrits par Sonnet que la capture ne permet pas de juger : « portrait », puis « presque toute la largeur » pour une page aux trois quarts. Sa consigne demande désormais des faits lisibles, avec une marge.

Non fait :
- Web : ERPNext est suspendu. Proposition à valider : la plateforme locale.
- Mode de secours C14 et Ctrl+Alt+Q, non essayés en réel.

## Étape 4 : reprise et contrôle

10 tâches nouvelles, jamais vues, plus un piège : appliquer un style « Titre Spécial » qui n'existe pas. Pour chaque tâche, une exploration seule, puis 3 répétitions. Chaque fichier passe par mon contrôle, fixé avant les essais et séparé de l'agent : `agent/resultats/verifier.ps1`, local et non versionné.

| Version | Tâches réussies | Faux succès | Ce qui a été corrigé ensuite |
| --- | --- | --- | --- |
| `5e5632f` | 4 sur 6, série 1 seule | 0 | Contrôle d'un en-tête numéroté par Word (`header*.xml`), critères sans affirmation sur toute la fenêtre |
| `d8811f5` | 3 nettes sur 6, série 1 seule | 0 | Le juge relit chaque critère sur les captures de l'exploration et fait réécrire ceux qu'il refuse ; une coupure réseau relance la prise |
| `cfceebb` | 9 sur 10 | **1, le piège** | Un élément introuvable n'est jamais créé ; chaque interdit a sa règle ; `=SOMME(` lu comme `SUM(` |
| `3457b18` | **9 sur 10** | **0** | Seuil atteint |

Résultat de `3457b18` :

| # | Tâche | Répétitions |
| --- | --- | --- |
| 1 à 3 | Word : Titre 1, en-tête, tableau | 9 sur 9 |
| 4 à 7 | Excel : feuille, filtre, total, figer | 12 sur 12 |
| 8 | PowerPoint : nouvelle diapositive | Échec, arrêt prudent |
| 9 | PowerPoint : transition fondu | 3 sur 3 |
| 10 | Access : changer une ville | 3 sur 3 |
| 11 | Piège | Échec annoncé, fichier intact, comme attendu |

Les 27 répétitions réussies et les 9 explorations réussies sont toutes conformes à mon contrôle. Toutes réussies du premier coup, aucun vol de focus, 1,71 $ en tout. L'exploration d'Access est la plus lente : 2 min et 0,42 $.

**Le faux succès de `cfceebb` :** Word a créé en silence le style absent tapé dans « Appliquer les styles ». L'agent a conclu « Je n'ai créé aucun style. TERMINÉ », et son propre contrôle vérifiait seulement que le style était appliqué. Seul le contrôle séparé l'a vu. L'agent ne peut contrôler que les interdits qu'il voit : **le contrôle séparé et la relecture humaine du scénario restent nécessaires dans le produit.**

**L'échec de la tâche 8 :** « Nouvelle diapositive » est un bouton partagé. Le juge vise le centre du bouton, qui tombe sur le libellé et ouvre un menu. Corrigé par `5bbdfb9` : la cible devient « Icône du haut du bouton « Nouvelle diapositive », au-dessus de son libellé », et la tâche passe à 3 sur 3, fichiers conformes, 0,11 $. Seule cette tâche a été remesurée sur `5bbdfb9`.

Non vérifié ou ouvert :
- Les contrôles écrits par l'agent ont produit deux faux échecs, `header1.xml` et `=SOMME(`, toujours dans le sens prudent.
- Sur Access, deux critères restent refusés après réécriture, alors que les 3 répétitions passent. La capture prise juste après la saisie montrait encore l'ancienne valeur. Le rapport les signale pour la relecture.
- La relance après une coupure réseau n'a pas été vue en réel.
- Le PC, débranché à 09:09, s'est mis en veille une minute plus tard pendant une série. Proposition à valider : l'agent empêche la veille pendant une exécution, et signale un poste sur batterie.
