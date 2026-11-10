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
| ☑ | Choisir le poste qui tourne une demande : aujourd'hui, n'importe quel poste de l'entreprise peut la prendre, y compris le PC du fondateur pendant un essai | Fondateur | Décidé le 09/11 : le créateur choisit le poste |
| ☐ | Le créateur choisit le poste qui tourne sa demande | Claude | À faire avant le test client |
| ☐ | Image Piper (voix locale de secours, environ 60 Mo à télécharger) | Fondateur | Pas maintenant (décision du 09/11) |
| ☑ | **C. Montage** : voix calée étape par étape, sous-titres tirés de la voix | Claude | Essai réel du 09/11 ; introduction sur la première image, sans image de titre |
| ☑ | Noter le coût de chaque appel de voix (prépare C12) | Claude | Fait le 09/11 : coût par piste et total par vidéo |
| ☑ | Prévenir quand le montage est prêt | Fondateur | Décidé le 09/11 : un message dans le fil, sans courriel ; fait |
| ☑ | Écran de titre au début du tuto, avec le logo de l'entreprise | Claude | Fait à l'étape D |
| ☑ | Vérifier si OpenAI arrête ses modèles de voix le 06/01/2027 | Claude | Confirmé sur la page officielle ; voix off passée à gpt-realtime-2.1-mini le 10/11 (`feat/voix-realtime`) |
| ☑ | Conversation orale en direct dans le chat (gpt-realtime-2.1, comme ChatGPT) | Claude | Fusionnée le 10/11 (PR 40), avec la correction « demande terminée » (PR 41) |
| ☑ | Tutos web joués en arrière-plan : la personne garde son poste | Claude | 10/11, `feat/web-arriere-plan` ; essai réel réussi (Wikipédia, 3 étapes, 2 zooms) |
| ☐ | Navigateur en arrière-plan : nouvel onglet ouvert par un lien, alertes, choix de fichier, impression | Claude | Pas encore traités |
| ☐ | Logiciels de bureau : demander la permission avant de prendre le poste, puis encadrer l'écran comme le computer use de Claude | Claude | Codé (PR 43) ; à refaire en design de marque, puis essai réel |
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
2. Le créateur choisit le poste.
3. Reprendre le guide PDF, quand le fondateur aura dit ce qui ne va pas.
4. Le bureau en design de marque, puis les essais réels des PR 43 et 44.
5. Les cas restants du navigateur en arrière-plan.
6. L'essai réel complet dans le bac à sable.
7. Le test client des 10 tutos.

## Plus tard : les lots suivants

| | Lot | Contenu |
| --- | --- | --- |
| ☐ | 6 | Catalogue, parcours, quiz, attribution, suivi, relances, attestations, liens de partage |
| ☐ | 7 | Assistant des apprenants |
| ☐ | 8 | Mise à jour automatique quand un logiciel change de version |
| ☐ | 9 | Industrialisation : installation à grande échelle, comme le ferait un service informatique |
| ☐ | C1 à C13 | Fonctions de la section 13, dans l'ordre que fixera le fondateur |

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
