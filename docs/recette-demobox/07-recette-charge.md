# DemoBox • Recette de charge

[Recette fonctionnelle Atlas](06-recette-atlas.md) · **[Clôture de recette — IA/vocal, R2 et sauvegarde/restauration](08-cloture-recette.md)** · **[Clôture de recette — IA/vocal, R2 et sauvegarde/restauration](08-cloture-recette.md)**

## Décision actuelle

La candidate `d7e42885` est déployée sur la recette. La campagne de charge est terminée et les seuils sont atteints pour les parcours applicatifs mesurés. Le feu vert global dépend aussi de la configuration et de la capacité des services externes sur la cible de production.

## Périmètre et protocole

Le banc `demobox-charge` utilise l’image applicative d’Atlas en mode production avec son cache et Nginx/PHP-FPM. Il reproduit l’entrée HTTPS et HTTP/2 avec la même image Caddy que le déploiement. Son certificat est émis par une autorité locale. MySQL 8.4, SeaweedFS et le générateur de trafic ont leurs propres conteneurs. Le réseau Docker est interne, sans port publié. Aucune copie de données, d’identifiants ou de configuration de l’espace de travail n’est utilisée.

Les données fictives comprennent une propriétaire, 48 créateurs, 48 apprenants, 120 formations de 5 leçons, 12 parcours ordonnés de 10 cours, 600 tutoriels et une seconde société. Les contrôles vérifient le contenu des réponses et les droits par rôle, en plus des codes HTTP. Les petits appels récupèrent aussi les listes Brand Kit, Connaissances et Agents Live. Le dernier protocole inclut les suggestions d’Inspiration et les trois requêtes émises ensemble par la page Membres et équipes. Le corpus de recherche sémantique et les fournisseurs d’IA restent hors de ce banc HTTP.

Le générateur passe par le vrai Caddy et le vrai routeur, avec une connexion HTTP/2 par session. Le scénario mixte fait des lectures sur plusieurs modules, en alternant créateurs et apprenants. Une session attend la réponse puis observe un délai de 1,9 à 2,55 s. L’échauffement précède des paliers de 40 s à 16, 48 et 96 sessions. Le débit est le débit effectivement obtenu. Quand les temps augmentent, le scénario fermé ralentit naturellement. Le plafond client est de cinq secondes pour les interactions ordinaires. Les flux d’événements sont mesurés séparément.

Ces paliers sont des cibles de qualification proposées en l’absence d’un volume contractuel. Le contrôle de préproduction devra les rapporter au nombre de clients simultanés, à la volumétrie réelle et aux limites des fournisseurs. L’allocation du banc est de 3 vCPU et 1 600 Mio pour l’app, 1 vCPU et initialement 620 Mio pour MySQL, 0,5 vCPU pour Caddy et 1 vCPU pour le générateur. Le plafond de MySQL est porté à 1 Gio dans la dernière série. Le serveur de recette distant dispose de 4 vCPU et 15,6 Gio de mémoire utilisable. Il héberge en parallèle la recette publique.

## Mesure de référence

| Sessions | Requêtes | Débit observé | Expirations | Bibliothèque p95 | Recherche p95 | Fiche apprenant p95 |
|---:|---:|---:|---:|---:|---:|---:|
| 16 | 278 | 6,57/s | 0 | 408 ms | 410 ms | 130 ms |
| 48 | 689 | 16,11/s | 4 | 4 610 ms | 4 950 ms | 1 369 ms |
| 96 | 768 | 16,59/s | 143 | 5 001 ms | 5 001 ms | 4 169 ms |

Les expirations à 96 sessions concernent 94 ouvertures de bibliothèque, 48 recherches et une fiche apprenant. Les métriques PHP donnent en médiane 810 requêtes SQL par appel à la bibliothèque, 133 au catalogue et 159 à la fiche apprenant dans l’échantillon de référence.

## Correction 1 — Bibliothèque

La galerie matérialisait les vidéos et leurs métadonnées pour tout le catalogue avant de filtrer et paginer. La liste de sélection utilise maintenant une projection sans données de narration. Les entités et les URL signées sont préparées pour la page retenue. Les règles de titre, de recherche, de fraîcheur, de tri naturel et de tenant restent couvertes.

| Sessions | Requêtes | Débit observé | Expirations | Bibliothèque p95 | Recherche p95 | Fiche apprenant p95 |
|---:|---:|---:|---:|---:|---:|---:|
| 16 | 283 | 6,76/s | 0 | 65 ms | 48 ms | 131 ms |
| 48 | 849 | 20,11/s | 0 | 67 ms | 68 ms | 208 ms |
| 96 | 1 226 | 28,17/s | 0 | 1 499 ms | 1 022 ms | 2 704 ms |

La médiane de requêtes SQL pour la bibliothèque descend de 810 à 35. Le palier de 96 sessions révèle ensuite le coût des résumés de formations. Les compteurs mémoire de MySQL montrent des passages proches de la limite du conteneur, sans arrêt par manque de mémoire.


## Correction 2 — Cartes de formation

La liste chargeait chaque leçon complète puis résolvait sa section et les métadonnées des vidéos. Le nouveau calcul projette les types, durées et premières vignettes. Le contenu des leçons reste chargé à l’ouverture du cours. Dans l’échantillon après correction, les listes auteur passent de 128 à 8 requêtes SQL, les catalogues apprenant de 133 à 13 et les fiches de parcours de 136 à 16.

| Sessions | Requêtes | Débit observé | Expirations | Bibliothèque p95 | Catalogue p95 | Fiche apprenant p95 |
|---:|---:|---:|---:|---:|---:|---:|
| 16 | 288 | 6,85/s | 0 | 62 ms | 49 ms | 74 ms |
| 48 | 863 | 20,51/s | 0 | 62 ms | 46 ms | 70 ms |
| 96 | 1 725 | 40,66/s | 0 | 91 ms | 49 ms | 124 ms |

## Correction 3 — Flux de chat

Deux groupes de 24 puis 48 clients reçoivent des flux SSE de 12 s sur des conversations distinctes. Des lectures ordinaires sont exécutées en parallèle avec 24 sessions. Une trame déjà enregistrée et sa réception sont vérifiées. Ce test couvre le transport et la concurrence PHP. La génération du texte est hors périmètre de cette mesure.

- **Pool commun.** Avec 48 flux ouverts, 18 requêtes ordinaires sur 81 expirent. Le p95 du premier octet des événements atteint 5 605 ms.
- **Pool dédié à démarrage à la demande.** Zéro échec des lectures ordinaires. Lors du premier groupe de 24 flux, le p95 du premier octet reste proche de 12 s.
- **Pool dédié préalloué.** Nouveau démarrage de l’application puis départ direct de 48 flux. Zéro erreur pour les 48 flux et les 138 lectures. Les premiers octets arrivent en 215 ms au p95 et les flux se terminent en 12 489 ms au p95. Le p95 des lectures ordinaires les plus lentes sur ce passage est de 201 ms. Les événements passent toujours par le routeur et ses contrôles d’accès.

## Préparation et lecture vidéo

Six nouveaux MP4 de 15 secondes en 1 280 × 720, avec un signal audio synthétique, ont été déposés dans le stockage privé. Le préparateur réel produit deux rendus par vidéo et termine les six traitements HLS en 12 à 49 s après dépôt. Les six rendus documentaires sont prêts entre 71 et 143 s. Les opérations sont exécutées sur un seul préparateur plafonné à 2 vCPU et 1 080 Mio.

Avec SeaweedFS plafonné à 0,5 vCPU et 256 Mio, 7 lectures sur 48 expirent pendant une rafale de téléchargements. Le système compte 135 périodes de limitation CPU sur le conteneur de stockage. Avec 1 vCPU et 384 Mio pour cette seule substitution locale, le même protocole donne 48 lectures sans erreur en 1 463 ms au p95. Les 192 segments, soit 238 883 328 octets déchiffrés côté lecteur de test, passent le contrôle du format MPEG-TS. Les listes, la clé servie au lecteur autorisé et le WebVTT sont récupérés via les routes de lecture. Ce résultat caractérise le banc SeaweedFS. La latence depuis le réseau des utilisateurs et les performances du stockage R2 restent à mesurer en préproduction.

## Correction 4 — Inscriptions simultanées


Lors de l’arrivée groupée sur un même parcours, les inscriptions prenaient un verrou exclusif les unes après les autres. Un échantillonnage des attentes MySQL a confirmé la contention sur `learning_path`. Le verrou de lecture est désormais partagé entre apprenants. L’édition garde le verrou exclusif. La clé unique arbitre les soumissions répétées. Le calcul de progression charge les résultats du cours concerné et la fiche réutilise l’état de ses prérequis.

| Essai de 48 apprenants | Échecs HTTP ou contrat | Inscription p95 | Écriture de progression p95 |
|---|---:|---:|---:|
| Référence, sans double clic simultané | 0 | 3 089 ms | 2 503 ms |
| Reproduction et relevé des verrous, deuxième parcours | 20 | 5 001 ms | 3 591 ms |
| Verrou partagé et lecture de suivi, troisième parcours | 0 | 1 690 ms | 2 150 ms |
| Huit doubles clics réels, quatrième parcours | 4 | 1 899 ms | 2 457 ms |
| Lecture courante de l’inscription, cinquième parcours | 0 | 1 912 ms | 2 165 ms |

Les quatre erreurs du quatrième parcours venaient d’une inscription concurrente visible à l’écriture et invisible à la lecture dans l’ancien instantané de transaction. La nouvelle lecture prend la ligne courante. Le cinquième essai confirme 56 soumissions d’inscription acceptées et 48 écritures de progression. La base contient 48 inscriptions, 480 étapes figées, 48 leçons terminées et aucune validation anticipée du parcours.

## Qualification de l’image candidate

### Endurance locale sur l’image candidate

La candidate locale `sha256:7bb3dfa428a38e594c9b123c88b682cc86396e497b333fcf19fd9cd5661dd709` a passé 15 vérifications fonctionnelles après recréation du conteneur, dont le refus de lecture des événements chat d’un autre espace. Sur 300 s de trafic à débit constant, 12 000 arrivées sont prévues. Le générateur en émet 11 864, pour 39,54 requêtes/s en moyenne. 136 arrivées sont écartées parce que leur session a déjà une requête en vol. Quatre requêtes émises expirent. Le p95 de la bibliothèque vaut 1 718 ms et celui de la fiche apprenant 1 604 ms.

Ce passage échoue aux seuils. Les compteurs du conteneur applicatif indiquent 536 périodes de limitation CPU à la fin du passage. Le serveur distant permet un nouvel essai avec un budget de ressources distinct. Les chiffres de pointe à 40 s ne se substituent pas aux résultats d’endurance.

La construction complète et la première suite PHP sur une base neuve ont été interrompues par l’indisponibilité de Docker Desktop et de WSL. Après redémarrage autorisé, le poste a construit une image candidate à partir de l’image Atlas compilée et des seuls fichiers PHP, Nginx et PHP-FPM modifiés. Les vérifications syntaxiques PHP, JavaScript et PowerShell passent.

Les seuils proposés pour achever cette campagne sont de zéro erreur et zéro arrivée écartée à 40 requêtes/s avec 96 sessions, 500 ms au p95 des lectures ordinaires, 750 ms au p95 du premier octet SSE et 3 s au p95 des écritures lors d’une arrivée groupée de 48 inscrits. Les profils locaux excluent les fournisseurs d’IA, R2, les accès Internet des clients et la montée en charge des agents vocaux avec de vraies générations.

Yves a confirmé que [demobox.yves-sieni.com](https://demobox.yves-sieni.com/) est la recette distante. Avant déploiement, les 24 vérifications publiques donnent toutes HTTP 200. La disponibilité est mesurée à 218 ms en médiane, avec un maximum de 727 ms. Le serveur annonce la révision `d6ac92ee69c876766c99bcce405ed83299918a80` aux 12 vérifications.

### Candidate construite sur le serveur de recette

L’accès SSH fourni a permis de partir de la révision effectivement servie. Le commit `d2c3a88f325e11651fda5e37578d2e680ede7093` conserve les correctifs de sécurité de `main`, dont la sélection explicite des documents des agents publics. Le worktree de travail d’origine a été préservé et les données, captures et journaux personnels sont absents du commit.

Le banc isolé a exigé des fichiers lisibles par le compte applicatif et des secrets de service distincts. Après correction de cette préparation, ses 15 contrôles HTTP passent, dont trois refus hors espace. La candidate compilée passe les 49 tests d’interface, les contrôles des composants et des traductions. Les 7 régressions PHP ciblées réussissent sur une nouvelle base du serveur avec 120 assertions. Une sauvegarde privée de la base de recette a été créée et vérifiée et les anciens conteneurs ont des références d’image conservées. Le commit a été poussé en avance rapide sur `main` pour la procédure de déploiement fournie.

### Recette publique après le premier déploiement

Le serveur sert désormais `d2c3a88f325e11651fda5e37578d2e680ede7093`. L’URL de disponibilité répond HTTP 200 après migration et les contrôles de stockage, tâches planifiées et préparateur vidéo sont positifs. `/health` conserve le même état dégradé qu’avant le déploiement, avec `backup: false` comme seul contrôle en défaut. Cette configuration de sauvegarde R2 est connue en recette. Le dump privé créé avant la migration est indépendant de ce contrôle périodique.

Pendant l’endurance du banc sur ce serveur, les 24 sondes publiques depuis le poste répondent HTTP 200. La médiane de disponibilité est de 152 ms, et les 12 sondes de version donnent le même commit. Les fichiers Nginx et PHP-FPM ont les mêmes empreintes sur le banc et sur la recette publique. Les préparateurs vidéo partagent le même identifiant d’image.

### Endurance et écritures sur le serveur de recette

Le serveur exécute la même révision sur un réseau Docker isolé, avec ses propres données de test. Le palier de 300 s atteint les 12 000 arrivées prévues et traite 40 requêtes/s. Il n’y a aucune erreur et aucune arrivée écartée. Les p95 des onze routes vont de 34 à 83 ms pour un seuil de 500 ms. Les trois routes les plus sensibles aux essais locaux passent à 83 ms pour la bibliothèque, 76 ms pour la fiche apprenant et 72 ms pour la liste des parcours.

Les 48 nouvelles inscriptions d’un parcours à dix cours aboutissent, dont huit doubles soumissions simultanées. Le p95 est de 1 005 ms pour l’inscription et de 1 131 ms pour l’écriture de progression. Les 200 réponses passent les contrôles HTTP et de contenu. La base contient 48 inscriptions uniques, 480 éléments figés, 48 leçons terminées et zéro cours déclaré terminé par avance.

### Pointes des flux SSE distants

Les 48 flux et les 135 lectures ordinaires aboutissent. Le p95 des flux au premier octet est de 1 039 ms pour un seuil de 750 ms. Au deuxième passage, avec le même générateur, il est de 54 ms. Le générateur ouvrait 96 connexions TLS même pour les sessions sans requête dans ce profil. Il ouvre maintenant une connexion lors de la première requête de chaque session, puis la réutilise. Ce changement ne modifie ni les 48 flux, ni le trafic parallèle, ni les seuils.

La première série avec le générateur corrigé donne 161 ms à froid, puis 79 ms et 777 ms. Tous les flux aboutissent. MySQL a atteint 159 fois son plafond de 620 Mio et reste proche de cette limite entre les essais. Le plafond du banc passe à 1 Gio. Les trois nouvelles rafales passent les seuils, avec 83, 65 et 36 ms au p95 du premier octet SSE et jusqu’à 160 ms au p95 des lectures en parallèle. Les 144 flux et les 407 lectures aboutissent. Le compteur mémoire de MySQL reste stable pendant les trois rafales et la recette publique conserve ses propres paramètres.

### Nouvelles vidéos avec le préparateur du déploiement

Six nouveaux médias de 15 secondes sont préparés sur le serveur par le conteneur issu du déploiement. Ils sont tous prêts en 49 à 104 s et disposent de deux rendus chacun, dès la première tentative. Pendant l’encodage, les 24 sessions de navigation traitent 529 requêtes sans erreur. Leur plus haut p95 est de 121 ms. Les 48 lectures simultanées contrôlent ensuite 192 segments HLS et le texte WebVTT. Le p95 des lectures est de 2 310 ms pour 224 390 784 octets de média effectivement lus. Le son de contrôle est synthétique et ce passage ne sollicite ni la génération vocale, ni un fournisseur de stockage externe.

Sur `d7e42885`, un second lot de six fichiers distincts produit à nouveau deux rendus par vidéo, en 44 à 97 s dès la première tentative. Les 529 requêtes pendant le transcodage réussissent, avec un p95 maximal de 124 ms. Les 48 lecteurs vérifient les sous-titres et 192 segments HLS, soit 224 553 216 octets. Le p95 du scénario de lecture est de 1 387 ms.

### Dernier passage à débit constant

Le palier élargi couvre 15 routes durant 300 s. Les deux passages traitent chacun 12 000 requêtes à 40/s avec zéro erreur et zéro arrivée écartée. Avec `d2c3a88f`, les p95 sont compris entre 32 et 143 ms. Le dernier passage, sur l’image exacte de `d7e42885`, donne 32 à 138 ms. Le seuil de 500 ms s’applique au p95 de chaque route.

| Module | p95 observé sur les routes du scénario |
|---|---:|
| Formations | 52 ms pour la liste et 74 ms pour la fiche apprenant |
| Agents Live | 32 ms pour la liste |
| Parcours | 67 à 73 ms selon la route |
| Base de connaissances | 34 ms pour la liste |
| Brand Kit | 34 ms pour les données de marque |
| Bibliothèque | 75 ms pour la galerie et 51 ms pour la recherche |
| Inspiration | 33 ms pour les suggestions issues des questions |
| Configuration | 138 ms pour l’espace, 37 ms pour les équipes et 33 ms pour les rôles |
| Chat | 36 ms pour la lecture du fil. Les flux SSE sont testés séparément. |

### Non-régression et périmètre de la décision

La suite PHP complète de `d2c3a88f` passe sur une base MySQL neuve après 122 migrations. Elle exécute 2 563 tests et 23 218 assertions. Le contrôle de syntaxe PHP passe sur les 80 fichiers PHP du commit.

Les contrôles statiques du premier passage ont relevé 118 écarts de formatage et trois diagnostics d’analyse de types. Le correctif `d7e42885740b52c295169e31a2371ecc9199009d` corrige la forme et les annotations sur 20 fichiers. La comparaison des jetons PHP hors commentaires et espaces confirme que leurs instructions restent identiques. La recette publique sert cette révision et le banc utilise désormais exactement la même image Docker que le service exposé.

Les 19 sondes fonctionnelles passent après recréation du conteneur, avec un maximum de 717 ms lors de cette première rafale à froid. Les 200 requêtes du deuxième parcours, dont huit doubles clics simultanés, réussissent. Le p95 est de 1 174 ms pour l’inscription et de 1 299 ms pour l’écriture de progression. La base confirme de nouveau 48 inscriptions, 480 éléments figés et 48 leçons terminées, sans validation anticipée. Les 48 flux SSE aboutissent avec 89 ms au p95 du premier octet. Le p95 maximal des 138 lectures simultanées est de 95 ms.

La suite complète de `d7e42885` est rejouée avec une autre base neuve après les scénarios de charge et de vidéo. Les 2 563 tests et les 23 218 assertions passent de nouveau. PHPCS ne relève aucune erreur sur les 1 326 fichiers analysés et PHPStan termine sans erreur avec le verrou Composer de la version livrée.

Après l’arrêt du banc isolé, la recette publique répond `ready`, annonce `d7e42885` et compte zéro migration en attente. L’application et le relais Live sont sains. Le seul contrôle global en défaut reste la sauvegarde R2 non configurée sur cette recette. Les données synthétiques et les mesures du banc sont conservées pour reproduction.

La charge applicative est qualifiée dans l’enveloppe mesurée. La capacité des fournisseurs d’IA, des agents vocaux en direct et du stockage R2, ainsi que la restauration sur l’infrastructure de production, demandent une qualification sur leur configuration cible. La mesure de la liste des Agents Live couvre la navigation. La mesure du chat porte sur la lecture et le transport d’événements.

## Rejouer le banc

Depuis la racine du dépôt en PowerShell, avec Docker Desktop et les images locales du projet.

```powershell
& ./docs/recette-demobox/charge/start.ps1
& ./docs/recette-demobox/charge/run.ps1 -Profile smoke
& ./docs/recette-demobox/charge/run.ps1 -Profile mixed -Seconds 40
& ./docs/recette-demobox/charge/run.ps1 -Profile streams -Sessions 48
& ./docs/recette-demobox/charge/run.ps1 -Profile enrollment -Cohort 5 -DoubleClick
& ./docs/recette-demobox/charge/run.ps1 -Profile rate -Seconds 300
& ./docs/recette-demobox/charge/regression.ps1
```

Pour reconstruire la même couche de recette sur l’image Atlas déjà compilée, depuis la racine du dépôt.

```powershell
docker build --pull=false --network none -t demobox-charge-app:qualified -f docs/recette-demobox/charge/Dockerfile.atlas web
& ./docs/recette-demobox/charge/activate.ps1
```

Le profil d’inscription demande un numéro de cohorte libre entre 0 et 11 pour rejouer de nouvelles inscriptions. Les profils de charge, la compilation et les tests PHP se mesurent séparément sur ce poste. Le script d’amorçage réserve des clés au banc à son premier démarrage. Pour le reprendre après un arrêt de Docker, la commande `docker compose -f docs/recette-demobox/charge/compose.yml start` conserve les conteneurs et leurs clés. Le script d’activation accepte une image construite localement sous le tag `demobox-charge-app:qualified`.


