# Backlog d'Agent-Formation

**Ce fichier sert à suivre ce qui reste à faire.** Le détail de chaque lot est dans `docs/PLAN.md`, et le compte rendu de chaque étape dans `docs/notes/`.

On le met à jour à chaque étape livrée, à chaque décision et à chaque point resté en suspens.

**Les états :** ☐ à faire · ◐ en cours · ☑ fait · ⏸ en attente d'une décision du fondateur.

Dernière mise à jour : 10/11/2026, après l'essai réel du guide mis en scène.

## Fait : lot 4 (envoi et lecture des vidéos)

**Le lot 4 est livré.** Son code est fusionné et le test client est passé.

| | Tâche | Qui | Notes |
| --- | --- | --- | --- |
| ☑ | Envoi de la vidéo par parties, qui reprend après une coupure | Claude | PR n° 27 |
| ☑ | Préparateur de vidéos : HLS chiffré en 1080p, 720p et 360p, image d'aperçu et miniatures | Claude | PR n° 28 |
| ☑ | Lecteur : qualité, vitesse, sous-titres, chapitres | Claude | PR n° 29 |
| ☑ | Nouvel aspect du fil, de la zone de saisie, du lecteur et du canevas | Claude | PR n° 30 |
| ☑ | Essai réel avec le vrai agent dans le bac à sable : coupure, reprise, lecture | Claude | Compte rendu dans `docs/notes/lot-4-rapport.md` |
| ☑ | **Test client** : couper le réseau pendant un envoi, regarder la vidéo moins de 5 min après le film, vérifier qu'une autre entreprise n'y a pas accès | Claude, à la demande du fondateur | Passé le 09/11 : reprise seule, vidéo prête en 2 min 30 s, autre entreprise refusée (404) |
| ☑ | Fusionner dans l'ordre : n° 27, n° 28, n° 29, puis n° 30 | Claude | Fait le 09/11 |

## Maintenant : lot 5 (montage automatique)

Le plan est dans `docs/notes/lot-5-plan.md`, approuvé le 09/11. Le test client est le premier tuto complet : une phrase, un scénario validé, puis un tuto avec voix, sous-titres et guide. Sur 10 tutos, au moins 8 doivent pouvoir être publiés sans retouche.

| | Tâche | Qui | Notes |
| --- | --- | --- | --- |
| ☑ | Voix par défaut : OpenAI ; ElevenLabs et Piper au choix dans l'administration | Fondateur | Décidé le 09/11 ; la voix se choisit à l'écoute |
| ☑ | ~~Floutage~~ : abandonné | Fondateur | Révisé le 09/11 à l'étape B : les zooms d'OpenScreen déplacent l'image, rien ne doit sacrifier OpenScreen ; l'utilisateur filme avec des données non sensibles |
| ☑ | Guide : pas à pas, PDF, logo de l'entreprise, écran entier avec le curseur sur la cible | Fondateur | Décidé le 09/11 ; ni cercle ni anneau, révisé après l'essai réel |
| ☑ | **A. Voix off** : adaptateurs OpenAI, ElevenLabs et Piper, écran « Voix » avec « Écouter », pistes par étape | Claude | Fait le 09/11 (`feat/lot-5-voix`) ; pistes en WAV, coût par appel reporté à C, image Piper à construire avec accord |
| ☑ | Saisir la clé OpenAI dans l'administration | Fondateur | Fait le 09/11 |
| ☑ | Choisir la voix à l'écoute | Fondateur | « coral » d'OpenAI, le 09/11 |
| ☑ | **B. Au film** : zooms d'OpenScreen comptés, instant du clic de chaque étape | Claude | Essai réel du 09/11 ; anneau essayé puis écarté par le fondateur |
| ☑ | Choisir le poste qui tourne une demande : aujourd'hui, n'importe quel poste de l'entreprise peut la prendre, y compris le PC du fondateur pendant un essai | Fondateur | Décidé le 09/11 : le créateur choisit le poste ; **révisé le 10/11** : pas de choix du PC, des PC indépendants et un forfait par créateur |
| ☐ | Des PC indépendants et un forfait par créateur, réglable par l'administrateur de l'équipe, comme Claude Team | Claude | À faire avant le test client ; quatre points de facturation à trancher |
| ☐ | Image Piper (voix locale de secours, environ 60 Mo à télécharger) | Fondateur | Pas maintenant (décision du 09/11) |
| ☑ | **C. Montage** : voix calée étape par étape, sous-titres tirés de la voix | Claude | Essai réel du 09/11 ; introduction sur la première image, sans image de titre |
| ☑ | Noter le coût de chaque appel de voix (prépare C12) | Claude | Fait le 09/11 : coût par piste et total par vidéo |
| ☑ | Prévenir quand le montage est prêt | Fondateur | Décidé le 09/11 : un message dans le fil, sans courriel ; fait |
| ☑ | Écran de titre au début du tuto, avec le logo de l'entreprise | Claude | Fait à l'étape D |
| ☑ | Vérifier si OpenAI arrête ses modèles de voix le 06/01/2027 | Claude | Confirmé sur la page officielle ; voix off passée à gpt-realtime-2.1-mini le 10/11 (`feat/voix-realtime`) |
| ☑ | Conversation orale en direct dans le chat (gpt-realtime-2.1, comme ChatGPT) | Claude | Fusionnée le 10/11 (PR 40), avec la correction « demande terminée » (PR 41) |
| ☑ | Tutos web joués en arrière-plan : la personne garde son poste | Claude | 10/11, `feat/web-arriere-plan` ; essai réel réussi (Wikipédia, 3 étapes, 2 zooms) |
| ☐ | Navigateur en arrière-plan : nouvel onglet ouvert par un lien, alertes, choix de fichier, impression | Claude | Pas encore traités |
| ☐ | Logiciels de bureau : demander la permission avant de prendre le poste, puis encadrer l'écran comme le computer use de Claude | Claude | Codé en design de marque (PR 43, fusionnée) ; essai réel à faire |
| ☑ | Aucune fenêtre native de Windows : la permission en fenêtre de marque, chic et moderne | Claude | Fait le 10/11 (PR 43) ; les autres messages de l'agent restent à faire |
| ☑ | Le cadre copie celui de Claude dans Chrome (halo), au web comme au bureau, avec une pastille qui dit le geste (« Clic ») | Claude | Fait le 10/11 (PR 43), en vert Agent-Formation, validé par le fondateur |
| ☑ | Le PDF quitte le chat : il se télécharge depuis le canevas, avec couverture, sommaire paginé, pages numérotées, deux étapes par page | Claude | Fait le 10/11 (PR 45) ; un PDF du scénario avant le film reste à faire |
| ☑ | Les étapes de la vidéo quittent le chat : le canevas bascule entre le scénario et « Vidéo et étapes », les étapes à gauche | Claude | Fait le 10/11 (PR 45) |
| ☑ | Les suggestions de suite, dessinées et placées comme celles de Perplexity (liste, flèche ↳, séparateurs) | Claude | Fait le 10/11 (PR 45) |
| ☑ | L'agent ouvre n'importe quel logiciel installé, nommé par le créateur (menu Démarrer, Bureau, emplacement) | Claude | Décidé le 10/11 ; PR 44, essai réel à faire |
| ☑ | Remise en état entre répétition et film pour un logiciel métier | Fondateur | Décidé le 10/11 : l'agent ne supprime rien, il le signale dans le fil (PR 45) |
| ☑ | Guide mis en scène à la manière de shots.so : capture mise en scène, PDF A4 et diaporama rendus par Chromium, PNG et animations par étape, style par entreprise, mise en page par étape | Claude | Fait le 10/11 (PR 47, captures du poste en PR 46) ; essai réel avec les captures du poste fait le 10/11 (Wikipédia, 3 étapes), loupe et titres des étapes corrigés |
| ⏸ | **Le guide PDF ne convient pas au fondateur** : à reprendre | Fondateur, puis Claude | Dit le 10/11 ; on y reviendra, le fondateur dira ce qui ne va pas |
| ☑ | Fusionner les PR 42 à 47, dans l'ordre | Claude, sur « fusionne » | Fait le 10/11, CI verte ; un test du worker qui échouait une fois sur 16 corrigé au passage |
| ☐ | Image du media-worker : 1,41 Go avec Chromium (768 Mo avant) | Fondateur | À surveiller pour l'hébergement |
| ☐ | Un logiciel à session (Bloc-notes de Windows 11) rouvre les onglets de la personne : ils apparaissent dans la vidéo | Fondateur | Vu à l'essai du 10/11 ; filmer sur un poste ou une session dédiés |
| ☑ | Les messages de l'agent en carte de marque (la saisie d'un identifiant reste CredUI, pour la sécurité) | Claude | Fait le 10/11 (PR 45) |
| ☑ | **D. Guide** : logo de l'entreprise, image par étape à l'instant du clic (zoom compris, décision du 09/11), guide dans la page et PDF | Claude | Essai réel du 09/11 |
| ☑ | Titre court des demandes faites sans conversation | Claude | Décidé le 09/11 : écrit par Claude (Haiku) ; fait |
| ☑ | **E. Corrections** : l'outil `edit_video` dans la conversation (« refais la voix off plus courte », « ralentis l'étape 3 ») : textes, voix, pauses | Claude | Fait le 09/11 |
| ☐ | Essai réel avec le vrai agent dans le bac à sable | Claude | |
| ☐ | Test client des 10 tutos | Fondateur | Condition pour livrer le lot |

**Ordre proposé le 10/11, à confirmer :**
1. ~~Fusionner les PR 42 à 47~~ : fait le 10/11.
2. Des PC indépendants et un forfait par créateur.
3. Reprendre le guide PDF, quand le fondateur aura dit ce qui ne va pas.
4. Les essais réels des PR 43 et 44, sur le bureau (le design de marque est déjà fait).
5. Les cas restants du navigateur en arrière-plan.
6. L'essai réel complet dans le bac à sable.
7. Le test client des 10 tutos.

## Les lots en clair

Pour chaque lot : en quoi il consiste, ce que je fais, et ce que tu testes toi-même pour le livrer. Au début de chaque lot à venir, je te soumets un plan détaillé, et je ne code rien avant ton accord.

### ☑ Lot 0 : preuve du rejeu

- **En quoi il consiste.** Prouver, avant tout le reste, que l'agent sait refaire une tâche à l'identique, sans temps morts, et s'arrêter quand l'écran change.
- **Ce que j'ai fait.** Le rejeu à l'aveugle a échoué : 17 sur 90. Le rejeu guidé l'a remplacé : 58 sur 60. J'ai ajouté un contrôle de chaque étape, séparé de l'agent, contre les faux succès.
- **Ton test.** Clos le 01/11 : tu as jugé les vidéos montrables à un salarié.

### ☑ Lot 1 : socle SaaS

- **En quoi il consiste.** La plateforme où une entreprise s'inscrit, paie et organise ses équipes.
- **Ce que j'ai fait.**
  - Le socle extrait d'Avatawork, nettoyé.
  - L'abonnement en francs CFA par Paystack, avec des quotas.
  - Quatre rôles, des équipes et des invitations à usage unique.
  - Le filtre par entreprise sur toutes les routes, et les écrans React.
  - Docker et la CI.
- **Ton test.** Inscrire une entreprise, payer en mode test, créer 3 équipes et inviter 15 membres en moins de 15 minutes.

### ☑ Lot 2 : agent local

- **En quoi il consiste.** Le programme installé sur un poste Windows, qui pilote les logiciels et filme.
- **Ce que j'ai fait.**
  - Le fork d'OpenScreen et l'agent en Rust.
  - Le cycle complet : explorer, répéter, filmer.
  - L'appairage par code ou par lien, et le coffre Windows pour les identifiants.
  - Les actions interdites, le journal signé et l'installateur.
- **Ton test.** Installer l'agent, l'appairer, obtenir une vidéo d'un scénario validé, et tester l'arrêt d'urgence.

### ☑ Lot 3 : conversation du créateur

- **En quoi il consiste.** Le créateur demande un tuto en une phrase et le corrige en conversation.
- **Ce que j'ai fait.**
  - Le fil de discussion en flux.
  - Le canevas du scénario, avec ses versions.
  - Les confirmations imposées par le serveur, par bouton.
  - L'avancement en direct, qui continue quand l'onglet est fermé.
- **Ton test.** Demander, corriger, valider, fermer l'onglet, revenir et retrouver l'avancement.

### ☑ Lot 4 : envoi et lecture

- **En quoi il consiste.** La vidéo filmée part sur la plateforme et se regarde en streaming, sans que les autres entreprises y aient accès.
- **Ce que j'ai fait.**
  - L'envoi par parties, qui reprend après une coupure.
  - Le préparateur en Rust : HLS chiffré en 1080p, 720p et 360p, avec les miniatures.
  - Le lecteur, avec les chapitres, les sous-titres et la vitesse.
- **Ton test.** Passé le 09/11.

### ◐ Lot 5 : montage automatique

- **En quoi il consiste.** Le premier tuto complet, sans retouche : à partir d'une phrase, une vidéo avec voix off, sous-titres, chapitres et zooms, plus un guide écrit et un diaporama.
- **Ce qui est fait.** La voix, les sous-titres, le guide mis en scène, les corrections en conversation, le web en arrière-plan, et la prise du poste au bureau, codée en design de marque.
- **Ce que je ferai** : cinq chantiers, dans l'ordre proposé, détaillés ci-dessous.
- **Ton test.** 10 tutos, dont au moins 8 publiables sans retouche.

#### 1. Des PC indépendants et un forfait par créateur, comme Claude en équipe

**Décidé par le fondateur le 10/11.** Le choix du PC est abandonné : on fait le tuto sur un PC, puis on le publie pour son entreprise. En revanche, chaque PC est indépendant. L'abonnement est celui de l'entreprise, avec **un forfait par créateur, réglable par l'administrateur de l'équipe**, comme dans Claude Team.

- **Aujourd'hui.**
  - Tout PC appairé de l'entreprise prend la demande la plus ancienne en attente (`/requests/next`). Le PC d'un collègue peut donc prendre ma demande, comme à l'essai du 09/11.
  - La plateforme ne sait pas qui a appairé un PC.
  - Les quotas (membres, stockage, minutes de vidéo par période de 30 jours) sont comptés pour toute l'entreprise (`workspace_usage`). Un créateur peut épuiser les minutes de ses collègues.
- **Ce que je ferai, côté PC.**
  - **Un PC appartient à la personne qui l'a appairé.** Le code d'appairage est créé par cette personne, et le PC lui reste rattaché.
  - **Une demande n'est prise que par le PC de son créateur.** L'exploration, la répétition et le film se font donc sur son PC. Le créateur ne voit rien de plus à l'écran.
  - **Le tuto publié est visible de toute l'entreprise**, comme un document partagé dans Cowork.
  - **Un créateur sans PC appairé** : la demande attend, et le fil le dit, avec le lien pour installer l'app.
  - **« Reporter »** : la demande attend le PC de son créateur. Cela remplace la règle du 10/11 qui la passait à un autre PC libre.
  - **Un créateur qui quitte l'entreprise** : son PC est révoqué avec lui.
- **Ce que je ferai, côté forfait.**
  - **Chaque créateur a ses minutes de vidéo**, par période de 30 jours. Un créateur qui atteint sa limite ne gêne pas les autres.
  - **L'administrateur de l'équipe règle le forfait de chaque créateur**, dans l'écran Équipe : il donne ou retire un forfait de créateur, et baisse ou relève sa limite dans ce que permet le plan.
  - **Le stockage reste commun à l'entreprise**, puisque les tutos sont publiés pour elle.
  - **Le compte est tenu par personne**, de façon atomique comme aujourd'hui, et la page Abonnement montre la consommation de chacun.
- **Les tests.**
  - Le PC d'un collègue ne prend jamais ma demande.
  - Un PC révoqué, ou celui d'une autre entreprise, ne prend rien.
  - Le forfait d'un créateur est indépendant des autres.
  - Un créateur à sa limite est arrêté sans rien consommer, avec un message clair.
  - Seuls l'administrateur et le propriétaire règlent les forfaits.
- **⏸ À trancher avant de coder.**
  - **Prix.** Paie-t-on au créateur, comme les sièges de Claude Team (prix du plan × nombre de créateurs, par Paystack) ? Ou le plan reste-t-il à prix fixe, avec un nombre de créateurs inclus ?
  - **Apprenants.** Je propose que seuls les créateurs prennent un forfait, et que les apprenants restent comptés comme membres, sans forfait.
  - **À la limite.** Le créateur est-il bloqué jusqu'à la période suivante, ou peut-il acheter des minutes en plus, comme les crédits de Claude ?
  - **Un forfait ajouté en cours de mois.** Est-il facturé au prorata, ou à la prochaine échéance ?
  - **Un créateur avec deux PC** (le sien et une machine dédiée) : je propose que le premier libre des deux prenne la demande.
- **Ton test.** Deux créateurs, chacun avec son PC : chacun ne fait que ses tutos, et chacun consomme son forfait sans toucher à celui de l'autre.

#### 2. Reprendre le guide PDF

- **Aujourd'hui.** Un guide A4 rendu par Chromium :
  - une couverture, un sommaire et deux étapes par page ;
  - des captures mises en scène : plein cadre, zoom, avant/après ou séquence ;
  - un style réglé par entreprise ;
  - en plus, un diaporama 16:9.
  Il ne te convient pas.
- **Ce que je ferai.**
  - **Recueillir ton avis** sur le PDF Wikipédia, page par page : couverture, sommaire, pages d'étapes, captures, typographie et densité. Un modèle de guide qui te plaît, même d'un autre produit, m'aiderait beaucoup.
  - **Te proposer 2 ou 3 maquettes de pages**, rendues par le même moteur, avant de coder.
  - **Appliquer celle que tu retiens**, à l'identique dans l'aperçu du canevas et dans le PDF.
  - **Éprouver la tenue sur un long tuto**, de 100 étapes et 100 pages.
  - **Le PDF du scénario avant le film**, resté à faire depuis la PR 45, si tu le veux toujours.
- **Ton test.** Tu valides le PDF d'un vrai tuto.

#### 3. Bureau : les essais réels des PR 43 et 44

- **Correction du backlog.** Le design de marque est déjà fait dans la PR 43 :
  - la carte de permission avec son compte à rebours ;
  - le halo vert autour de l'écran ;
  - la pastille qui dit le geste ;
  - le bandeau « Arrêter ».
  Aucune fenêtre n'est native, et rien n'apparaît dans la vidéo. Il reste à l'éprouver en réel.
- **L'essai de la PR 43, sur Word.**
  - La carte de permission s'affiche, avec son compte à rebours de 15 s.
  - « Commencer » lance le film. « Reporter » remet la demande en attente, et l'agent redemande dix minutes plus tard.
  - Pendant le film, le halo, le bandeau et la pastille s'affichent.
  - La vidéo ne montre aucun de ces éléments.
  - « Arrêter » et l'arrêt d'urgence fonctionnent, et le poste est rendu en l'état.
- **L'essai de la PR 44, sur n'importe quel logiciel.**
  - Un logiciel du menu Démarrer autre qu'Office.
  - Un logiciel présent seulement sur le Bureau.
  - Un logiciel introuvable : l'agent doit demander son emplacement au créateur.
  - Le signalement, dans le fil, de ce que l'exploration et la répétition ont laissé.
- **Les conditions.**
  - Je te préviens avant de prendre la souris.
  - L'agent de ton PC doit être mis à jour.
  - Il vaut mieux filmer dans une session dédiée, parce que le Bloc-notes rouvre tes onglets.
- **Ensuite.** Je corrige ce que l'essai trouve, puis j'écris le rapport.
- **Ton test.** Tu lances toi-même une demande sur Word, puis une sur un autre logiciel.

#### 4. Les cas restants du navigateur en arrière-plan

- **Aujourd'hui.** L'agent pilote son propre Chrome par CDP, hors de ta vue. Il ne suit qu'un seul onglet, et il ne gère aucune boîte de dialogue.
- **Ce que je ferai.**
  - **Un nouvel onglet ou une nouvelle fenêtre ouverts par un lien.** L'agent suit le nouvel onglet, et le film continue dessus. À sa fermeture, il revient à l'onglet d'origine.
  - **Les alertes** (alerte, confirmation, saisie, « quitter la page ? »).
    - L'agent les détecte et y répond selon le scénario.
    - Une confirmation qui mène à une action irréversible passe d'abord par la confirmation du créateur, selon les règles du lot 2.
  - **Le choix d'un fichier.** L'agent intercepte la boîte de dialogue, et ne prend jamais un fichier du poste au hasard. ⏸ D'où vient le fichier ? Je propose un fichier d'exemple joint par le créateur à sa demande.
  - **L'impression.** Aucune impression réelle n'a lieu : l'étape est montrée, et l'agent passe à la suite.
  - **Les téléchargements**, rangés dans un dossier propre à l'agent. Ce cas n'était pas dans la liste : je le signale.
  - **Les tests.** Des tests par CDP simulé, puis un essai réel sur une page de test.
- **Ton test.** Un tuto web qui ouvre un lien dans un nouvel onglet et confirme une alerte.

#### 5. L'essai réel complet dans le bac à sable

- **En quoi il consiste.** Le bac à sable Windows est un PC neuf, comme chez un client. J'y refais tout le parcours, sans raccourci.
- **Ce que je ferai.**
  - Installer l'agent en silence et l'appairer.
  - Faire une demande en une phrase.
  - Dérouler la suite : exploration, scénario, validation, répétition, film, envoi et préparation.
  - Vérifier le montage : voix, sous-titres, chapitres, guide, diaporama, captures et animations.
  - Faire un tuto web et un tuto de bureau.
  - Mesurer le temps entre la demande et le tuto prêt, puis vérifier les fichiers dans le stockage et l'isolation avec une autre entreprise.
  - Écrire le rapport dans `docs/notes/lot-5-rapport.md`.
- **Les limites.** Le bac à sable n'a pas Office : le tuto de bureau se fera sur un logiciel présent, comme Paint. Aucun identifiant n'est saisi.
- **Ensuite.** Ton test client des 10 tutos, qui livre le lot 5.

### ☐ Lot 6 : modules e-learning

- **En quoi il consiste.** Transformer les tutos en formations suivies : le créateur les range en parcours et les attribue, le salarié les suit, et l'entreprise voit qui est formé.
- **Ce que je ferai.**
  - **Le catalogue** des tutos et des procédures, par logiciel.
  - **Les parcours** : une suite ordonnée de vidéos, de guides et de quiz.
  - **Les quiz**, écrits par l'IA à partir du scénario, modifiables, avec un seuil de réussite.
  - **L'attribution** à des équipes ou à des personnes, avec une échéance et des relances automatiques par e-mail avant cette échéance.
  - **Le suivi** par équipe et par personne, exportable en CSV.
  - **L'attestation** de fin de parcours en PDF, qui porte la version du contenu (prépare C8).
  - **Le lien de partage** d'une vidéo seule, désactivable, avec un mot de passe en option.
  - **L'espace apprenant**, où le salarié voit ses parcours.
  - Les outils de la conversation pour tout cela : assembler un parcours, générer un quiz, attribuer.
  - Les tests : isolation entre entreprises, un apprenant qui ne voit que ce qui lui est attribué, un lien de partage désactivé qui est refusé.
- **Ton test.** Depuis la conversation, assembler un parcours et l'attribuer. Puis te connecter en salarié, le suivre et obtenir l'attestation.

### ☐ Lot 7 : assistant des apprenants

- **En quoi il consiste.** Un salarié pose sa question (« comment j'annule une facture déjà validée ? »). L'assistant répond seulement à partir des contenus publiés de son entreprise, et il ouvre la vidéo au bon chapitre.
- **Ce que je ferai.**
  - **Le choix de l'index de recherche**, proposé au début du lot. La recherche d'Avatawork ne tient pas la charge, il en faut une vraie.
  - **L'index par entreprise**, construit à chaque publication à partir des guides, des scénarios, des voix off, des sous-titres et des chapitres.
  - **Des réponses qui citent leurs sources**, avec un lien vers la vidéo au temps exact ou vers le guide à la bonne étape. S'il ne trouve pas, l'assistant le dit.
  - **Les questions sans réponse**, remontées au créateur comme idées de nouveaux tutos.
  - **L'assistant dans l'espace apprenant**, dans le lecteur et sur chaque guide.
  - Les tests de cloisonnement : un salarié n'obtient jamais un contenu d'une autre entreprise, ni un contenu qui ne lui est pas accessible.
- **Ton test.** En salarié, poser une question couverte, puis une question qui ne l'est pas.

### ☐ Lot 8 : mise à jour automatique

- **En quoi il consiste.** Quand un logiciel change de version, les tutos se remettent à jour presque seuls. C'est la promesse qui distingue le produit.
- **Ce que je ferai.**
  - **Déclarer une nouvelle version** d'un logiciel, ou la détecter.
  - **Rejouer tous ses scénarios.**
  - **Comparer chaque écran** à sa référence, pour repérer les étapes qui ont changé.
  - **Refilmer seulement les chapitres touchés** et les soumettre en relecture. Le parcours publié garde l'ancienne version jusqu'à ta validation.
  - **Le mode « Nouveautés de version »**, qui montre ce qui a changé.
  - **C16 : la preuve de fraîcheur.** Un badge « rejoué avec succès le JJ/MM sur la version X ».
  - **C17 : un diagnostic en langage clair** : élément déplacé, libellé changé ou écran nouveau, avec un avant et un après.
- **Ton test.** Simuler un changement d'interface sur 2 étapes. Seuls ces chapitres doivent être refaits, et le parcours publié ne doit changer qu'après ta validation.

### ☐ Lot 9 : industrialisation

- **En quoi il consiste.** Rendre le produit vendable à des entreprises qui ont un service informatique.
- **Ce que je ferai.**
  - **Un installateur signé**, en MSI, déployable sur tout un parc, avec les mises à jour automatiques de l'agent.
  - **La supervision des postes** : ceux qui sont en ligne, leur version, leurs erreurs.
  - **Des sauvegardes de la plateforme**, avec une restauration testée.
  - **L'export d'un parcours en SCORM 1.2 et en xAPI**, pour les entreprises qui ont déjà un LMS.
  - **La mise en service réelle du stockage des vidéos** (HTTPS, CORS), si ce n'est pas déjà fait.
- **Ton test.** Installer par MSI comme le ferait un service informatique, puis restaurer une sauvegarde sur un environnement vierge.

### ☐ Fonctions C1 à C13 (section 13 du brief)

Je ne les construis que quand tu les demandes, dans l'ordre que tu fixeras. Le modèle de données les accueille déjà : coût par exécution (C12), langue (C5), zones de clic (C7), version sur l'attestation (C8), compte partenaire (C9).

| Fonction | En quoi elle consiste |
| --- | --- |
| C1. Tableau de bord de la valeur | Le gain de temps, les questions résolues, les formations à jour et la complétion. Un PDF chaque mois au propriétaire, et la question possible dans la conversation |
| C2. Connexion d'entreprise et annuaire | Connexion avec Microsoft Entra ID et Google Workspace. Les arrivées et les départs sont synchronisés, et un départ coupe l'accès en moins de 15 minutes |
| C3. Onboarding automatique | Une règle par équipe : « qui rejoint la Compta reçoit les parcours Sage et Paie, sous 15 jours » |
| C4. Diffusion là où sont les salariés | Teams, l'intranet, SharePoint et le mobile, avec un lien direct au bon chapitre |
| C5. Traduction | La voix, les sous-titres, les guides et les quiz dans d'autres langues, régénérés à chaque mise à jour |
| C6. Retours et statistiques par étape | Le bouton « fausse, obsolète, pas claire », et le décrochage et le revisionnage par étape |
| C7. Mode Essai | Le salarié refait la tâche sur une réplique cliquable, en mode guidé ou en évaluation |
| C8. Traçabilité pour les audits | Le circuit d'approbation, les versions, la liste des personnes formées sur l'ancienne version, et un dossier d'audit |
| C9. Compte partenaire | Un intégrateur gère plusieurs entreprises clientes, en marque blanche |
| C10. Bibliothèque prête à l'emploi | Des tutos tout faits sur Excel, Outlook, Sage ou Odoo, dont une vitrine publique |
| C11. Aide dans le logiciel | Un raccourci sur le poste du salarié, « comment je fais ici ? », avec un guidage à l'écran |
| C12. Coûts et marge | Le coût réel par tuto et la marge par entreprise, dans le super-admin. Le coût est déjà noté depuis le lot 2 |
| C13. Essai avec un tuto offert | L'essai gratuit inclut un premier tuto sur le logiciel du prospect |

## En suspens

| | Point | Qui | Notes |
| --- | --- | --- | --- |
| ☐ | **Mise en service réelle du stockage des vidéos** : il doit accepter les demandes de la plateforme (CORS) et avoir une adresse sécurisée (HTTPS) | Claude, puis le fondateur pour le choix du fournisseur | Lot 4 |
| ☐ | Une exploration n'a envoyé aucun aperçu, alors que les répétitions en ont envoyé | Claude | Vu le 09/11 |
| ☐ | Trois failles signalées dans la bibliothèque de navigation de l'interface (`@remix-run/router`) | Claude | Mise à jour à part |
| ⏸ | Plafond de dépense de Claude | Fondateur | Toujours ouvert |
| ☐ | Clés de test Paystack et OpenRouter à saisir de nouveau | Fondateur | |
| ☐ | Signature de l'installateur et publication sur le Store | Fondateur et Claude | Après le lot 2 |
| ☐ | Mettre à jour l'agent du « PC du fondateur » | Fondateur | Il a encore l'ancien agent |
| ☐ | PR n° 1 et n° 2 du dépôt de capture (Agent-Formation-Capture) | Claude, sur accord | Ouvertes |
| ☐ | Administration : retirer Alpine et l'ancien style d'Avatawork | Claude | Ancienne « PR 4 » de l'administration |
| ☐ | Administration : vérifier l'affichage à la largeur d'un téléphone | Claude | |
| ☐ | Test intermittent `AdminScreensTest` (réponse 302) | Claude | |
| ☐ | Corriger les tests de parcours dans le navigateur (e2e) | Claude | |
