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
| ☑ | Des PC indépendants et la facturation par sièges, comme Claude Team (siège Créateur, siège Apprenant à petit prix) | Claude | Fusionné les 10 et 11/11 (PR 49, 50 et 51) ; les vrais prix restent à fixer par le fondateur |
| ☐ | Image Piper (voix locale de secours, environ 60 Mo à télécharger) | Fondateur | Pas maintenant (décision du 09/11) |
| ☑ | **C. Montage** : voix calée étape par étape, sous-titres tirés de la voix | Claude | Essai réel du 09/11 ; introduction sur la première image, sans image de titre |
| ☑ | Noter le coût de chaque appel de voix (prépare C12) | Claude | Fait le 09/11 : coût par piste et total par vidéo |
| ☑ | Prévenir quand le montage est prêt | Fondateur | Décidé le 09/11 : un message dans le fil, sans courriel ; fait |
| ☑ | Écran de titre au début du tuto, avec le logo de l'entreprise | Claude | Fait à l'étape D |
| ☑ | Vérifier si OpenAI arrête ses modèles de voix le 06/01/2027 | Claude | Confirmé sur la page officielle ; voix off passée à gpt-realtime-2.1-mini le 10/11 (`feat/voix-realtime`) |
| ☑ | Conversation orale en direct dans le chat (gpt-realtime-2.1, comme ChatGPT) | Claude | Fusionnée le 10/11 (PR 40), avec la correction « demande terminée » (PR 41) |
| ☑ | Tutos web joués en arrière-plan : la personne garde son poste | Claude | 10/11, `feat/web-arriere-plan` ; essai réel réussi (Wikipédia, 3 étapes, 2 zooms) |
| ☑ | Navigateur en arrière-plan : nouvel onglet ouvert par un lien, alertes, choix de fichier, impression | Claude | 11/11 : nouvel onglet, alertes, impression et téléchargements faits et essayés en réel (PR 54) ; choix d'un fichier : le fichier d'exemple joint au fil (décidé le 11/11), essai réel réussi depuis le fil |
| ◐ | Logiciels de bureau : demander la permission avant de prendre le poste, puis encadrer l'écran comme le computer use de Claude | Claude | Essai réel du 10/11 : Word réussi après le passage au même standard ; ce que le fondateur a vu de la carte et du cadre reste à recueillir |
| ☑ | Aucune fenêtre native de Windows : la permission en fenêtre de marque, chic et moderne | Claude | Fait le 10/11 (PR 43) ; les autres messages de l'agent restent à faire |
| ☑ | Le cadre copie celui de Claude dans Chrome (halo), au web comme au bureau, avec une pastille qui dit le geste (« Clic ») | Claude | Fait le 10/11 (PR 43), en vert Agent-Formation, validé par le fondateur |
| ☑ | Le PDF quitte le chat : il se télécharge depuis le canevas, avec couverture, sommaire paginé, pages numérotées, deux étapes par page | Claude | Fait le 10/11 (PR 45) ; un PDF du scénario avant le film reste à faire |
| ☑ | Les étapes de la vidéo quittent le chat : le canevas bascule entre le scénario et « Vidéo et étapes », les étapes à gauche | Claude | Fait le 10/11 (PR 45) |
| ☑ | Les suggestions de suite, dessinées et placées comme celles de Perplexity (liste, flèche ↳, séparateurs) | Claude | Fait le 10/11 (PR 45) |
| ☑ | L'agent ouvre n'importe quel logiciel installé, nommé par le créateur (menu Démarrer, Bureau, emplacement) | Claude | Essai réel du 10/11 : HTTrack (Bureau seul) réussi, logiciel introuvable bien signalé ; Paint échoue sur le glissé (voir ci-dessous) |
| ☑ | **Un seul standard pour tous les logiciels** : Office jugé à l'écran comme les autres, enregistrement par les boutons du logiciel quand la consigne le demande | Fondateur, puis Claude | Décidé le 10/11 ; le contrôle du fichier propre à Office est retiré de l'agent |
| ☑ | **Le geste « glisser »** : dessiner, déplacer, régler un curseur | Claude | Fusionné le 11/11 (PR 53), essai Paint réussi |
| ☑ | Un logiciel ouvert par l'agent se ferme sans enregistrer (Paint laissait sa question ouverte) | Claude | Vu par le fondateur le 11/11 ; corrigé et fusionné (PR 53) |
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
| ☑ | Essai réel complet, sur le PC du fondateur aux conditions du client (décidé le 11/11, plutôt que le bac à sable) | Fondateur et Claude | Fait le 11/11 : installateur, appairage, trois tutos Word et un tuto web de bout en bout, stockage et accès vérifiés ; compte rendu dans `docs/notes/lot-5-rapport.md` |
| ☑ | **Le premier montage n'avait pas de voix off** : aucun texte n'était écrit avant le film, il a fallu le demander dans le fil | Claude | Vu à l'essai du 11/11 ; corrigé (PR 55) : la plateforme écrit les parties vides avec Haiku dès que la vidéo filmée est prête |
| ☑ | Le titre du fil, repris par la vidéo, restait la phrase du créateur quand le premier tour lançait un outil | Claude | Vu à l'essai du 11/11, corrigé (PR 55) |
| ☑ | Un état animé dans le fil pendant l'envoi, la préparation et le montage de la vidéo | Claude | Demandé le 11/11, fait (PR 55) |
| ☑ | Une exploration longue (tableau Word à remplir) coupée à 5 minutes : tabulation frappée comme la touche Tab, limite à 15 minutes, message utile dans le fil | Claude | Vu le 11/11, corrigé (PR 56) ; rejoué en réel le 11/11 : 2 min 37, 4 étapes |
| ☐ | Un tuto surtout fait de saisie est long et répétitif : Claude doit-il proposer des exemples plus courts ? | Fondateur | Question du 11/11 |
| ☐ | Test client des 10 tutos | Fondateur | Condition pour livrer le lot |

**Ordre proposé le 10/11, à confirmer :**
1. ~~Fusionner les PR 42 à 47~~ : fait le 10/11.
2. Des PC indépendants et la facturation par sièges, comme Claude Team.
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

#### 1. Des PC indépendants et la facturation par sièges, comme Claude Team

**Décidé par le fondateur le 10/11.**
- **Pas de choix du PC.** On fait le tuto sur un PC, puis on le publie pour son entreprise. Chaque PC est indépendant.
- **La facturation suit exactement Claude Team, sans rien réinventer.** Un siège par personne, payé par l'entreprise. Il y a deux types de siège : **Créateur** et **Apprenant**, à petit prix.

Plan approuvé le 10/11 : trois PR, dans l'ordre.

**Aujourd'hui.**
- Un PC ne sait pas qui l'a appairé, et tout PC de l'entreprise prend n'importe quelle demande.
- Seuls l'admin et le propriétaire peuvent appairer un PC.
- L'abonnement a un prix fixe, et les membres, le stockage et les minutes de vidéo sont comptés pour toute l'entreprise.
- Le renouvellement débite le montant de la première commande, sans quantité ni prorata.

| | PR | Contenu |
| --- | --- | --- |
| ◐ | **A. PC indépendants** | PR 49 ouverte le 10/11 ; essai réel à faire (appairer de nouveau le PC du fondateur) |
| ◐ | **B. Sièges** | PR 50 ouverte le 10/11, empilée sur la 49 ; écrans à vérifier, prix à fixer |
| ◐ | **C. Minutes par créateur et minutes en plus** | PR 51 ouverte le 10/11, empilée sur la 50 ; écrans à vérifier, prix de la minute à fixer |

**A. PC indépendants**
- Le code d'appairage et le PC gardent leur auteur, grâce à une colonne `user_id` sur `workstation` et sur `workstation_pairing_code`.
- Un créateur appaire son propre PC : le droit TRAINING_REQUEST suffit.
- Une demande n'est prise que par le PC de son auteur (`/requests/next` et `POST /runs`). « Reporter » la fait attendre son PC.
- Un PC appairé avant ce changement ne prend plus rien. La page Postes dit « Appairez de nouveau ce PC ».
- Le départ d'une personne révoque ses PC.
- Le fil prévient le créateur : « Appairez votre PC », ou « Votre PC est hors ligne ».
- La page Postes montre à un créateur ses PC. L'admin et le propriétaire voient tous les PC, avec la colonne « Appartient à ».

**B. Sièges**
- **Les règles de Claude Team** :
  - le propriétaire, les admins et les créateurs occupent un siège Créateur, les apprenants un siège Apprenant ;
  - une invitation en attente réserve le siège de son rôle.
- **S'abonner** coûte (sièges Créateur × prix) + (sièges Apprenant × prix Apprenant), au mois ou à l'année.
- **Ajouter des sièges** se paie au prorata, débité tout de suite. Une carte enregistrée est débitée par `charge_authorization` ; sinon, la page de paiement Paystack s'ouvre, ce qui couvre le mobile money. Les sièges ne s'ajoutent qu'après le paiement vérifié.
- **Baisser le nombre de sièges** prend effet au renouvellement, jamais sous l'occupation, sans remboursement.
- **Retirer une personne** libère son siège, qui reste payé jusqu'au renouvellement.
- **Changer de rôle** demande un siège libre du nouveau type.
- **Seul le propriétaire** achète, baisse ou paie. L'admin gère les membres.
- **Le plan** porte :
  - le prix du siège Créateur et celui du siège Apprenant ;
  - les minutes et le stockage par siège Créateur ;
  - au plus 150 sièges ;
  - le prix de la minute en plus.
- **Les plans `PROVISOIRE`** sont remplacés par « Équipe mensuel » et « Équipe annuel ». Leurs prix restent à fixer par le fondateur dans le super-admin.
- **Les écrans** :
  - Abonnement : sièges achetés, occupés et libres ; ajout de sièges avec le prorata affiché ; baisse au renouvellement ;
  - Plans ;
  - Membres : le type de siège de chacun ;
  - super-admin.

**C. Minutes par créateur et minutes en plus**
- **Chaque créateur a ses minutes de vidéo** par période de 30 jours, débitées à l'auteur de la demande. Un créateur à sa limite ne gêne pas les autres.
- **Le stockage reste commun.** Sa limite est le stockage par siège Créateur × le nombre de sièges Créateur.
- **Les minutes en plus**, comme les crédits d'usage de Claude : le propriétaire les active et les achète d'avance. Elles valent 12 mois, ne sont pas remboursables, et ne servent qu'une fois les minutes incluses épuisées.
- **Les plafonds de dépense** : un plafond mensuel pour l'entreprise et un par membre, fixés par le propriétaire.
- **L'écran Usage** montre la consommation de chacun, le solde et les plafonds.

**Les tests**
- Isolation entre entreprises.
- Le PC d'un collègue ne prend jamais ma demande.
- Le prorata, la baisse au renouvellement, et un siège qui n'est ajouté qu'après le paiement.
- Une invitation ou un changement de rôle refusé sans siège libre.
- Un admin ne peut pas acheter.
- Deux créateurs ont des compteurs indépendants.
- Les minutes en plus s'arrêtent au plafond.
- Le compte reste juste quand deux envois arrivent en même temps.

**Ton test.**
- Deux créateurs, chacun avec son PC : chacun ne fait que ses tutos et consomme ses propres minutes.
- Un abonnement de 2 sièges Créateur et 5 sièges Apprenant, puis un siège ajouté au prorata, puis une baisse à l'échéance.
- Le vrai mode test de Paystack attend les clés de test, qui sont à ressaisir.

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

> **11/11 : fait sur le PC du fondateur**, aux vraies conditions du client, plutôt que dans le bac à sable (décision du fondateur). Voir `docs/notes/lot-5-rapport.md`.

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

### ◐ Lot 6 : système de gestion e-learning

- **En quoi il consiste.** Un vrai système de gestion e-learning, du niveau d'Academy LMS, de Coursera ou d'Udemy : des formations complètes construites et publiées par l'entreprise, un espace apprenant, la communauté, tous les modules de gestion côté entreprise et côté super-admin, et une place de marché commune où les entreprises vendent au public.
- **D'où il vient.** Le brief prévoyait des « modules e-learning » en 3 à 5 semaines. Le fondateur a élargi le lot le 11/11 : d'abord « une vraie app e-learning », puis, après l'essai de la Bibliothèque, un système complet avec la vente au public. **La vente au public sort du brief.** Ce périmètre vaut plusieurs lots du plan d'origine.
- **Les documents.** La conception est dans `docs/notes/lot-6-conception.md`, le plan du palier 1 dans `docs/notes/lot-6-palier-1-plan.md`, le rapport des étapes dans `docs/notes/lot-6-rapport.md`. Ils sont repris en entier ci-dessous : ce backlog fait foi s'ils divergent.
- **Remis à plus tard par le fondateur (11/11)** : la reprise du guide PDF et le test client des 10 tutos du lot 5.

#### Avancement

| | Palier | État |
| --- | --- | --- |
| ☑ | 1. Construire et publier | Les 5 PR faites (58 à 63). Reste ton test du palier |
| ☑ | 2. Apprendre | Les 4 PR faites (65 à 68) : catalogue et accès, lecteur et avancement, accueil et Mes formations, notes. Reste ton test du palier |
| ☑ | 3. Quiz et règles | Les 4 PR faites (70 à 73), et le test du palier joué le 14/11 : les cinq étapes passent. Deux défauts de l'éditeur de texte trouvés et corrigés (PR 75) |
| ☑ | 4. Attribuer, suivre, attester | Les 5 PR faites (77 à 81) : parcours, attributions et cloche, suivi et export, relances (premier envoi réel vu le 15/11 à 8 h), attestations et page publique `/verifier/{code}`. Test du palier joué le 15/11 : les six étapes passent ; trois défauts trouvés et corrigés (PR 83) |
| ☑ | 5. Communauté | Les 4 PR faites (85, 86, 87 et celle de la modération) : annonces, avis et notes, forum de questions, modération. Les six étapes du test jouées à l'écran le 15/11 : elles passent ; un lien en texte nu dans le fil corrigé |
| ☑ | 6. Place de marché | Les 7 PR faites (90 à 94, 96, et celle des reversements) : mise en vente, vitrine publique `/formations`, compte acheteur et achat, panier, coupons, remboursements, revenus et reversements par Paystack Transfers. Reste ton test du palier, et côté Paystack : garder les fonds en solde pour les virements |
| ☐ | 7. Super-admin et finitions | En cours : plan validé (PR 98) ; tableau de bord (PR 1) fait ; restent la modération, les modèles par défaut, le responsable d'équipe, l'apparence et le support |

**Le palier 1, PR par PR**

| | PR | État |
| --- | --- | --- |
| ☑ | 1. Bibliothèque (PR 58 ajustée) | Faite et ajustée le 11/11 : un tuto ne se publie plus seul, catégories sur deux niveaux ; écran vérifié dans Chrome |
| ◐ | 2. Formations et programme | Fait le 11/11 (PR 59) : serveur testé, parcours vérifié dans Chrome ; l'aspect et le glisser à la souris restent à voir par le fondateur |
| ☑ | 3. Fichiers | Faite le 12/11 : 3a (PR 60) audio, PDF, pièces jointes, image ; 3b (PR 61) vidéo téléversée, préparée et chiffrée comme les tutos. Word, Excel et PowerPoint restent des pièces jointes (décision du 12/11). À ajouter : le nettoyage des envois abandonnés |
| ☑ | 4. Aperçu et publication | Faite le 12/11 (PR 62) : « Voir comme un apprenant », liste de contrôle, duplication. À décider : un lecteur PDF à nous (pdf.js) pour retirer le bouton Télécharger de Chrome |
| ☑ | 5. La conversation | Faite le 12/11 : `find_tutorials`, `build_course` et `publish_course`, ces deux derniers derrière une carte qui montre les vrais titres |

#### La conception (version 2, validée le 11/11)

**Version 2, du 11/11/2026 au soir, validée par le fondateur.** Elle remplace la version du matin.

**Le cap.** Un vrai système de gestion e-learning, du niveau d'Academy LMS, de Coursera ou d'Udemy, adapté à notre produit : des formations complètes construites et publiées par l'entreprise, un espace apprenant, tous les modules de gestion côté entreprise et côté super-admin, et une place de marché commune où les entreprises vendent leurs formations au public.

##### 1. Deux espaces, à ne pas confondre

| | **L'espace interne de l'entreprise** | **La place de marché** |
| --- | --- | --- |
| Pour qui | Les salariés de l'entreprise | Le public : toute personne extérieure |
| Accès | Un siège, payé par l'entreprise dans son abonnement | L'achat d'une formation, à l'unité |
| Vitrine | Privée : le catalogue de l'entreprise, vu par ses seuls membres | Commune à toutes les entreprises qui vendent |
| Ce qu'on y trouve | Toutes les formations publiées en interne | Les seules formations que l'entreprise met en vente |

**L'interne offre plus que l'achat à l'unité**, pour que l'entreprise prenne des sièges pour ses salariés :

| | Salarié (siège) | Acheteur extérieur |
| --- | --- | --- |
| Suivre la formation, quiz, attestation | Oui | Oui |
| Notes personnelles, avis | Oui | Oui |
| Tout le catalogue de l'entreprise | Oui | Non : ce qu'il a acheté |
| Parcours, attribution, échéances, relances | Oui | Non |
| Suivi par l'entreprise, par équipe et par personne | Oui | Non |
| Forum de questions et annonces de la formation | Oui | Si le créateur l'ouvre aux acheteurs |
| Assistant des apprenants (lot 7) | Oui | Non |

##### 2. Ce qui est à nous

- **Le tuto fait par l'agent** est un type de leçon que personne d'autre n'a : la vidéo à chapitres, la voix off, les sous-titres, le guide pas à pas. Il reste à jour quand le logiciel change (lot 8).
- **Tout se fait aussi depuis la conversation** : assembler une formation, écrire un quiz, attribuer, demander qui est en retard.
- **L'isolation entre entreprises** ne bouge pas : seule une formation mise en vente sort de son entreprise, et seulement vers ses acheteurs.

##### 3. Le vocabulaire

| Terme | Ce que c'est |
| --- | --- |
| **Formation** | Ce qu'on construit, publie, attribue et vend : des sections, des leçons et des quiz |
| **Section** | Un chapitre de la formation |
| **Leçon** | Un élément à suivre, d'un type donné (voir section 4) |
| **Parcours** | Une suite ordonnée de formations, en interne seulement |
| **Tuto** | Ce que l'agent produit. Il se range dans la Bibliothèque et s'ajoute à une formation comme leçon |

##### 4. Le constructeur de formations

- **La fiche** : titre, sous-titre, description, objectifs, prérequis, niveau, langue, image, vidéo de présentation, logiciel, catégorie et sous-catégorie.
- **Le programme** : des sections et des leçons, ordonnées par glisser-déposer. Dupliquer une formation.
- **Les types de leçons** :

| Type | Détail |
| --- | --- |
| Tuto de l'agent | Choisi dans la Bibliothèque |
| Vidéo téléversée | Préparée et protégée comme nos tutos ; compte dans le stockage |
| Audio | Lecteur dans la page |
| PDF et documents | Aperçu dans la page ; Word, Excel et PowerPoint convertis pour l'aperçu |
| Texte rédigé | Écrit dans l'éditeur : titres, listes, images |
| Lien ou intégration | YouTube, Vimeo, ou une page externe par son adresse |
| Quiz | Voir section 5 |
| Fichiers joints | Des ressources à télécharger, sur toute leçon |

- **Les règles** : déblocage progressif (une leçon s'ouvre quand la précédente est terminée, ou son quiz réussi) ; leçon en aperçu libre, pour la place de marché.
- **Les états** : brouillon, publiée, archivée. Publier montre la formation aux salariés. La mettre en vente est une décision à part (section 8).
- **L'aperçu** « comme un apprenant ».

##### 5. Les quiz

- Écrits par l'IA depuis le contenu de la leçon, puis modifiables ; ou écrits à la main.
- Types de questions : choix unique, choix multiple, vrai ou faux, texte à trous.
- Par quiz : le seuil de réussite (80 % par défaut), un chronomètre en option, un nombre d'essais limité en option (illimité par défaut).
- La correction expliquée après chaque essai.

##### 6. Côté apprenant (salarié)

| Écran | Contenu |
| --- | --- |
| Accueil | « Reprendre » ; ses formations en cours ; ses échéances ; les nouveautés |
| Catalogue de l'entreprise | Recherche, filtres par logiciel, catégorie, sous-catégorie, niveau et durée |
| Page d'une formation | Présentation, objectifs, programme, note moyenne et avis, « Commencer » |
| Lecteur de cours | Le contenu au centre, le programme sur le côté avec les coches, « Leçon suivante », reprise à la seconde, notes personnelles, ressources, onglet Questions |
| Quiz | Une question à la fois, chronomètre, résultat, correction, nouvel essai |
| Mes formations | En cours, à faire, terminées |
| Mes attestations | Le PDF, avec un code de vérification |
| Notifications | Attribution, échéance, annonce, réponse à une question |
| Profil | Nom, langue, préférences |

Une formation ouverte au catalogue sans attribution inscrit le salarié. Une leçon vidéo est terminée à 90 %.

##### 7. Côté entreprise (créateur, admin, responsable d'équipe)

| Module | Contenu |
| --- | --- |
| Bibliothèque | Les tutos de l'agent et les fichiers téléversés, prêts à entrer dans une formation |
| Formations | Le constructeur (section 4) |
| Parcours | Des formations dans un ordre |
| Quiz | L'éditeur (section 5) |
| Catégories | Catégories et sous-catégories, logiciels |
| Attributions | À une personne, une équipe ou toute l'entreprise ; échéance ; obligatoire ou conseillée |
| Suivi | Par formation, parcours, équipe et personne ; export CSV |
| Relances | Jours choisis par l'admin, modèles d'e-mail, historique |
| Attestations | Le modèle de l'entreprise, la liste, révoquer |
| Communauté | Les annonces d'une formation ; les questions à traiter ; la modération des avis |
| Vente | Mettre une formation en vente, son prix, ses coupons ; les ventes et les revenus ; les reversements |
| Apparence | Logo, couleurs, mot d'accueil |
| Rôles | Responsable d'équipe : suit et attribue pour ses équipes |

##### 8. La place de marché

**Décisions du fondateur (11/11)**
- **La plateforme encaisse**, puis reverse à l'entreprise.
- **La plateforme prend une commission** sur chaque vente.
- **L'acheteur extérieur est hors sièges** : il a un compte d'acheteur, pas une place dans l'entreprise.
- **Une place de marché commune** à toutes les entreprises ; la vitrine interne de chacune reste privée.

**Ce qu'elle contient**
- **Côté public** : la page d'accueil, la recherche, les catégories, la page d'une formation (présentation, programme, leçons en aperçu, avis, vendeur), le panier, le paiement, « Mes achats », le lecteur de cours et l'attestation.
- **Côté entreprise** : la mise en vente (prix, coupons), le tableau des ventes, les revenus nets de commission, les reversements.
- **Côté super-admin** : la validation d'une formation avant sa mise en vente, le taux de commission, les reversements à faire, les remboursements, la modération.
- **Le paiement** passe par Paystack, déjà en place pour les abonnements.

**Ce que la vente change au cloisonnement.** Une formation en vente est lisible par ses acheteurs, qui ne sont pas membres de l'entreprise. C'est une nouvelle porte dans l'isolation : elle aura sa propre règle d'accès et ses propres tests.

##### 9. Côté super-admin

| Module | Contenu |
| --- | --- |
| Tableau de bord | Par entreprise : formations, apprenants actifs, formations terminées, ventes |
| Place de marché | Formations à valider, commission, reversements, remboursements, litiges |
| Modération | Avis, questions et formations signalés |
| Modèles par défaut | E-mails et attestation |
| Catégories de la place de marché | Communes à toutes les entreprises |
| Support | Voir une entreprise en lecture seule ; tout est journalisé |

##### 10. Le modèle de données

- **Contenu** : `Software`, `Category` (avec parent), `Course`, `CourseSection`, `Lesson` (type, contenu, règles), `LessonResource`.
- **Quiz** : `Quiz`, `Question`, `QuizAttempt`.
- **Suivi** : `Enrollment`, `LessonProgress`, `Certificate`, `CertificateTemplate`.
- **Interne** : `LearningPath`, `LearningPathItem`, `Assignment`, `ReminderRule`, `ReminderLog`.
- **Communauté** : `LessonNote`, `Announcement`, `CourseReview`, `CourseQuestion`, `CourseAnswer`.
- **Vente** : `Listing` (formation en vente, prix, état de validation), `Coupon`, `Purchase`, `Payout`, `MarketCategory`.

**Sur la PR 58, déjà ouverte.** Sa table `lesson` porte l'état de publication d'un tuto. Dans cette conception, c'est la formation qui se publie : la table devient le rangement des tutos dans la Bibliothèque, et la leçon d'une formation est une nouvelle table. Je l'ajusterai avant de fusionner.

L'architecture laisse la place, sans les construire, à l'onboarding automatique (C3), la traduction (C5), les statistiques par étape (C6), la traçabilité d'audit (C8), l'export SCORM (lot 9) et l'assistant des apprenants (lot 7).

##### 11. Les paliers

Ce périmètre vaut plusieurs lots du plan d'origine. Je propose sept paliers, chacun utilisable et testé par toi avant le suivant.

| Palier | Ce qui est livré | Ton test |
| --- | --- | --- |
| **1. Construire et publier** | Bibliothèque ; constructeur de formations avec sections ; leçons tuto, vidéo téléversée, audio, PDF et documents, texte, lien ; catégories et sous-catégories ; publication | Tu construis une formation de 5 leçons de types différents et tu la publies |
| **2. Apprendre** | Accueil de l'apprenant ; catalogue ; page d'une formation ; lecteur de cours ; avancement ; reprise ; notes personnelles | En salarié, tu suis la formation et tu reprends où tu t'étais arrêté |
| **3. Quiz et règles** | Quiz écrit par l'IA et éditeur ; chronomètre ; essais limités ; déblocage progressif ; outils de la conversation | Une leçon ne s'ouvre qu'après un quiz réussi |
| **4. Attribuer, suivre, attester** | Attributions ; parcours ; suivi et export ; relances réglables ; notifications ; attestations | Tu attribues à une équipe, une relance part, tu obtiens l'attestation |
| **5. Communauté** | Annonces ; avis et notes ; forum de questions ; modération | Un salarié pose une question, tu réponds, il est notifié |
| **6. Place de marché** | Mise en vente ; vitrine publique ; panier et paiement ; compte acheteur ; commission ; reversements ; validation par le super-admin | Tu vends une formation à un compte extérieur, et le reversement apparaît |
| **7. Super-admin et finitions** | Tableau de bord ; modération ; modèles par défaut ; responsable d'équipe ; apparence | Tu modères un avis et tu changes le modèle d'attestation |

Les critères 8 et 13 du brief sont atteints à la fin du palier 4. À chaque palier : les tests d'isolation, d'accès aux contenus, de confirmation dans la conversation, et une note de ce qui reste.

##### 12. Décisions déjà prises

- Bouton « Publier » ; un salarié voit tout le catalogue de son entreprise.
- Quiz : seuil de 80 % par défaut, réglable ; chronomètre et essais limités en option, par quiz.
- Relances réglables par l'admin de l'entreprise.
- Rôle de responsable d'équipe.
- Aucune fonction de la section 13 du brief dans ce lot.
- Aucune limite par plan sur les formations ou les apprenants : seuls les sièges comptent.
- Une leçon vidéo est terminée à 90 %.
- Communauté : notes, annonces, avis, forum.
- Vente : la plateforme encaisse et reverse, avec une commission ; acheteur hors sièges ; place de marché commune.

##### 13. Décisions du 11/11 au soir sur la vente et la Bibliothèque

1. **Commission et reversements** : le taux et le rythme se règlent dans le super-admin.
2. **Validation avant la vente** : une formation mise en vente est validée par le super-admin avant d'être en ligne.
3. **L'acheteur et la communauté** : c'est une option de la formation. Le créateur ouvre ou ferme le forum et les annonces aux acheteurs extérieurs.
4. **Remboursements** : une option réglée par le super-admin (délai de remboursement, ou aucun).
5. **La Bibliothèque de la PR 58** est ajustée au constructeur de formations avant d'être fusionnée.

#### Le plan du palier 1 : construire et publier une formation

Plan à valider par le fondateur avant le code. Il détaille le palier 1 de `lot-6-conception.md` (version 2) et remplace le premier plan, centré sur les tutos.

##### Ce que le palier livre

Le créateur construit une formation complète et la publie :
- une fiche (titre, description, objectifs, image, logiciel, catégorie) ;
- un programme en sections et en leçons, ordonné par glisser-déposer ;
- des leçons de six types : tuto de l'agent, vidéo téléversée, audio, PDF et documents, texte rédigé, lien ou intégration ;
- des fichiers joints sur toute leçon ;
- les états brouillon, publiée, archivée, et un aperçu « comme un apprenant ».

L'espace de l'apprenant est le palier 2 : à la fin du palier 1, une formation publiée n'est encore vue que dans l'aperçu.

##### Les données

| Table | Contenu |
| --- | --- |
| `software` | Les logiciels de l'entreprise (fait dans la PR 58) |
| `category` | Les rubriques, avec une rubrique parente pour les sous-catégories |
| `tutorial` | Un tuto de l'agent rangé dans la Bibliothèque : titre, description, logiciel, archivé ou non. Remplace la table `lesson` de la PR 58 : un tuto ne se publie plus seul |
| `course` | La formation : fiche, niveau, langue, image, état, publiée par qui et quand |
| `course_section` | Une section : titre, rang |
| `lesson` | Une leçon d'une section : type, titre, rang, durée, contenu selon le type (tuto, fichier, texte, adresse), aperçu libre |
| `lesson_resource` | Un fichier joint à une leçon |

- Toutes sont rattachées à l'entreprise et entrent dans le filtre d'isolation, l'effacement des données et leurs tests.
- Une leçon « tuto » pointe la vidéo choisie. Un tuto refilmé ne remplace pas seul la leçon : le constructeur propose « Prendre la nouvelle version ».

##### Les fichiers téléversés

| Type | Traitement | Limite proposée |
| --- | --- | --- |
| Vidéo | Envoyée par morceaux, puis préparée et chiffrée par le préparateur, comme nos tutos | 2 Go |
| Audio (MP3, M4A, WAV) | Rangé tel quel, lu dans la page | 200 Mo |
| PDF | Rangé tel quel, lu dans la page | 100 Mo |
| Word, Excel, PowerPoint | Convertis en PDF pour l'aperçu ; l'original reste téléchargeable | 100 Mo |
| Fichiers joints | Rangés tels quels, téléchargeables | 100 Mo |

- Tout fichier compte dans le stockage de l'entreprise, comme les vidéos des tutos.
- Le type réel du fichier est vérifié à l'arrivée, pas seulement son extension.
- **À signaler** : convertir Word, Excel et PowerPoint demande LibreOffice dans l'image du préparateur, soit environ 400 Mo de plus sur une image qui en pèse déjà 1,4 Go.

##### Les liens et intégrations

- YouTube et Vimeo : reconnus par leur adresse, affichés dans leur lecteur.
- Une autre page : affichée dans un cadre isolé, en HTTPS seulement. Certains sites refusent d'être intégrés : la leçon propose alors « Ouvrir dans un nouvel onglet ».

##### Les droits

| Action | Qui |
| --- | --- |
| Bibliothèque, formations, sections, leçons, téléversements, publication | Propriétaire, admin, créateur |
| Catégories et logiciels : lire | Tout membre |
| Lire une formation publiée | Palier 2 |

Un apprenant et une autre entreprise sont refusés sur tout le constructeur. Les fichiers ne sont lisibles que par des liens signés et courts.

##### Les écrans

- **Bibliothèque** : les tutos de l'agent (fait dans la PR 58, à ajuster) et les fichiers téléversés.
- **Formations** : la liste, avec l'état, le nombre de leçons et la durée ; « Nouvelle formation » ; dupliquer ; archiver.
- **Le constructeur**, en trois onglets :
  - Fiche : les informations de la formation ;
  - Programme : les sections et les leçons, glisser-déposer, « Ajouter une leçon » avec le choix du type ;
  - Publication : l'état, les contrôles avant de publier (au moins une leçon, un titre, une image), « Publier ».
- **L'éditeur d'une leçon** : selon son type, le choix du tuto, l'envoi du fichier avec sa barre d'avancement, l'éditeur de texte ou l'adresse.
- **L'aperçu** : la formation telle que l'apprenant la verra.
- **Catégories** : deux niveaux.
- **Dans la conversation** : `build_course` assemble une formation à partir des tutos, avec une carte de confirmation ; `publish_course` la publie, avec une carte de confirmation.

##### Le découpage en cinq PR

| PR | Contenu |
| --- | --- |
| **1. Bibliothèque (PR 58 ajustée)** | La table `tutorial` à la place de `lesson` ; plus de publication d'un tuto seul ; les sous-catégories |
| **2. Formations et programme** | `course`, `course_section`, `lesson` ; la liste, la fiche, le programme avec glisser-déposer ; les leçons tuto, texte et lien ; les états |
| **3. Fichiers** | Les leçons vidéo téléversée, audio, PDF et documents ; les fichiers joints ; le stockage compté ; la conversion des documents |
| **4. Aperçu et publication** | L'aperçu « comme un apprenant » ; les contrôles avant publication ; dupliquer |
| **5. La conversation** | `build_course` et `publish_course`, avec leurs cartes de confirmation |

À chaque PR : les tests des droits, de l'isolation entre entreprises et de l'accès aux fichiers ; `phpunit`, `phpstan`, `phpcs`, la compilation du front et les traductions ; une note de ce qui reste. Aucune fusion sans « fusionne » et une CI verte.

##### Ton test du palier

1. Tu crées une formation « Word pour l'équipe projet », avec deux sections.
2. Tu y mets un tuto de l'agent, une vidéo à toi, un PDF, un texte et un lien YouTube.
3. Tu changes l'ordre par glisser-déposer, puis tu regardes l'aperçu.
4. Tu la publies. Depuis la conversation, tu demandes une seconde formation à partir de trois tutos.

##### Ce que le palier ne fait pas

L'espace de l'apprenant, les quiz, le déblocage progressif, les attributions, la communauté et la vente : ce sont les paliers 2 à 6.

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
| ☐ | **Comment le client obtient l'installateur** : la plateforme n'offre aucun lien aujourd'hui. Piste : faire comme Claude, une page de téléchargement selon les usages habituels | Fondateur | Pas encore tranché (11/11) ; pour les essais, on installe directement le fichier construit |
| ☐ | Mettre à jour l'agent du « PC du fondateur » | Fondateur | Il a encore l'ancien agent |
| ☐ | PR n° 1 et n° 2 du dépôt de capture (Agent-Formation-Capture) | Claude, sur accord | Ouvertes |
| ☐ | Administration : retirer Alpine et l'ancien style d'Avatawork | Claude | Ancienne « PR 4 » de l'administration |
| ☐ | Administration : vérifier l'affichage à la largeur d'un téléphone | Claude | |
| ☐ | Test intermittent `AdminScreensTest` (réponse 302) | Claude | |
| ☐ | Corriger les tests de parcours dans le navigateur (e2e) | Claude | |
