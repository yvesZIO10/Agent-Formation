# Essais réels dans les comptes d'essai

Essais du 30/10/2026, faits avec les comptes créés par le fondateur, dans Chrome, comme un utilisateur normal. Ce sont des observations directes, de plus grande valeur que les sources publiques en cas de conflit. Rien n'a été acheté, aucune extension ni application n'a été installée, aucun prompt ni code interne n'a été extrait. Les captures sont dans `docs/competition/captures/`.

## Tella

**Accueil.** Interface sombre. Colonne gauche : Record, Upload, My videos, Workspace videos, Analytics, Playlists. Le centre de la page est une boîte de conversation « What do you want to make? » (« Ask Tella to edit or create a video »), avec sélecteur de modèle (Claude Opus 5.5, Sonnet 5.5 par défaut, Haiku 5.5, GPT-6 et d'autres), réglage du niveau de réflexion, Record, Skills, et « or start from a blank canvas ». Des exemples sous forme de vignettes. Essai de 7 jours, compte à rebours visible en permanence avec un bouton d'achat.

**Enregistrement.** Le choix proposé est « Tella for Windows » (natif, 4K, son système, Windows 10 ou plus) ou le navigateur. Une application de bureau existe donc, pilotée par un humain.

**Compétences (Skills).** Panneau latéral : compétences personnelles et d'espace, ajout depuis un dépôt GitHub public contenant un SKILL.md. Environ 22 compétences livrées, décrites comme passant par le « Tella MCP » : auto-cut, retrait des erreurs, callouts d'écran numérotés par étape, vidéo de changelog, plan de vidéo, sous-titres et titres, UI redraw, etc.

**Test de l'agent.** Demande envoyée : tutoriel d'une minute sur la recherche d'un article sur fr.wikipedia.org, avec voix off en français.
- L'éditeur s'ouvre, avec la conversation en colonne droite (mention Beta), et le chat reste ouvert à côté de la vidéo.
- Avancement visible et détaillé : réflexions courtes, étapes (« Checking other chats », « Reading timeline »), commandes exécutées, durée de chaque étape.
- **Échec visible : « Creating auto capture failed » en rouge. Auto Capture exige un plan payant, y compris pendant l'essai.**
- **L'agent change de méthode seul, sans demander : il l'annonce en une phrase, filme la page dans un bac à sable et produit une voix de synthèse locale.**
- Durée : « Worked for 5m 13s », repliable. Vidéo de 59 secondes obtenue, avec un titre donné automatiquement.
- Compte rendu final en français : ce qui est fait, l'écart par rapport à la demande, le déroulé avec **des boutons qui sautent au bon moment de la vidéo**, et une limite reconnue (« voix un peu robotique »).
- **Réponses suggérées en boutons** : sous-titres, zooms, script pour enregistrer sa voix, musique.
- Aucune étape de scénario à valider, aucune confirmation avant production.
- Qualité observée sur 2 images : curseur rouge visible, autocomplétion réelle, texte d'écran lisible. Le montage est sobre, sans zoom par défaut. La vidéo n'a pas été écoutée.

**Correction.** Demande : ajouter des sous-titres français. Fait en quelques secondes, découpés par horodatage, panneau de styles nombreux (Backdrop, Spotlight, Midnight, Editorial, Headline, Casual, Highlight, Lime).

**Mise à jour.** Question posée à l'agent sur un changement d'interface. Sa réponse : retourner la page, remplacer la vidéo d'écran dans le projet, garder voix, sous-titres et titre, réécrire la phrase concernée et régénérer seulement ce passage, vérifier la synchronisation. **Rien n'est détecté automatiquement : il faut lui dire que le site a changé.** C'est la réponse de l'agent, pas un engagement écrit de l'éditeur.

**Éditeur.** Colonne gauche : Setup, Library, Layout, Cut, Effect, Overlay, Style, Subs, Audio. Chapitres, langue de transcription, transitions. Boutons View, Download, Share.

**Partage.** Fenêtre avec Share, Email, Embed, Gate, Publish. **La vidéo créée par l'agent est « Anyone with the link, published to web » par défaut**, sans confirmation.

**Analyse.** État vide soigné : données d'exemple floutées derrière un message clair et un bouton « View sample data ».

**Prix (page publique, 30/10/2026, tarif annuel affiché)** : Pro 13 $ par utilisateur et par mois (4 500 crédits, 106 langues, vidéos illimitées), Premium 19 $ (9 000 crédits, domaine personnalisé, restriction de domaine, sans marque, 4K, analyses avancées), Enterprise sur devis (SSO et SCIM). Remise annuelle de 50 % affichée.

## Trupeer

**Accueil guidé.** 5 écrans : prénom, objectif (Support, Customer onboarding, How-to, Team training, Marketing, Product demos, Knowledge base), source de découverte (ignorable), extension Chrome (ignorable), récapitulatif de l'essai avec confettis. Moins d'une minute. Une citation client et des preuves (100 000 utilisateurs, 4,8/5 sur G2, SOC 2 Type II, RGPD, ISO 27001) occupent le panneau gauche, selon l'éditeur.

**Essai.** 10 jours du plan Scale débloqués d'office, sans carte demandée pendant notre parcours. Compteur de crédits visible (0/1 000).

**Accueil.** Trois cartes : Start recording, Upload videos, Upload documents. Liste Quick Start à 4 étapes (0/4). Une petite barre de question flottante avec suggestions qui tournent. Exemples de la communauté.

**Navigation.** Home, Ask AI, Library, Skills, Brand Kit, Knowledge Base, Organization. Style clair et chaleureux, titres avec empattements.

**Enregistrement.** Conseil avant capture : parler pendant l'enregistrement, l'IA s'occupe du reste. **Sans l'extension, le bouton renvoie vers le Chrome Web Store.** Non testé : extension non installée.

**Ask AI.** Conversation sur ses propres contenus, avec réponses sourcées annoncées. Exemples : vues d'une page, retrouver des fiches, résumer avec horodatages, extraire la transcription. Historique.

**Brand Kit.** Voix, avatars, fonds, logos, musique, glossaire, prononciations. Connexion de voix externes.

**Organization.** Tableau simple, sièges verrouillés affichés comme lignes grisées.

**Prix (pages internes, 30/10/2026)** : Free (1 000 crédits, 5 minutes, liens publics seulement), Pro 49 $ (2 000 crédits, 10 minutes, un créateur), Scale 249 $ (10 000 crédits, 15 minutes, 3 créateurs, traduction, MCP, kit de marque), Enterprise sur devis (3 heures, SSO et SCIM, journaux d'audit). Remise annuelle de 20 %.
- **Réservé à Enterprise : version history, reviewer and approval workflow, content health checks, automatic smart blur for PII, SCORM export, multi-workspace, viewer analytics, white label.**
- Base de connaissances en option : 150 $ par mois, ou 200 $ avec recherche IA, 1 000 recherches et saut au moment exact de la vidéo.
- Le mot « Content health » n'a pas pu être testé : sa définition reste à établir.

## Guidde

**Accueil.** Bandeau bleu permanent : 25 vidéos au maximum. Cartes : Install the extension, PowerPoint to Guidde (payant), Invite members, Agent Skill (payant). Tutoriels de l'éditeur, dont Guidde MCP for Claude, Ask Guidde, Interactive Demo.

**Un brouillon vide a consommé 1 des 25 vidéos** : le compteur est passé à 1/25 après la simple ouverture de « New ».

**Création.** Choix du format d'abord (16:9, 4:3, 9:16, tablette). L'éditeur s'ouvre sur une structure par étapes : Cover, Step 1, Ending, plus Intro et Outro. Limite affichée de 100 étapes.
- **Chaque étape a son propre texte de voix off**, tapé ou enregistré, dans la colonne de gauche. La voix IA est payante.
- Outils : Speaker, Background, Elements, Text, Captions, Audio, Media, Interactions.
- Filigrane sur le plan gratuit.

**Vidéo et document.** Bascule Video / Document en haut de l'éditeur : un même contenu, deux vues. La vue Document a une table des matières, des étapes masquables et un paragraphe d'ouverture.

**Partage.** Share, Embed, Export. Partage en Video & Doc, Video ou Doc. **Par défaut : « Anyone with a link can view », et le brouillon vide est déjà marqué public.**

**Intégrations (dans l'application)** : Chrome, Edge, Google Drive, OneDrive et Zoom (payants), Slack, Confluence, SharePoint. SharePoint demande un réglage administrateur. Pas de Teams dans la liste affichée.

**Channels.** Espaces d'équipe, avec onglets My Channels, Favorites, Discover. État vide avec illustration et bouton.

**Prix (fenêtre interne, 30/10/2026, tarif annuel)** : Pro 19 $ (29 $ au mois), Business 39 $ (59 $ au mois), par créateur, jusqu'à 5 créateurs, Enterprise sur devis. Les lecteurs sont gratuits.
- **Business : « Work with any web & desktop app ».**
- Enterprise : traduction, Magic Redaction of PII, SSO, content review & version control.

## Comparaison directe observée

| Point | Tella | Trupeer | Guidde |
| --- | --- | --- | --- |
| Point d'entrée | Conversation | Trois cartes et liste de démarrage | Cartes et bouton New |
| Création sans extension | Oui | Non | Non testé |
| Plan montré à l'utilisateur | Après coup | Non testé | Non testé |
| Confirmation avant production | Aucune | Non testé | Non testé |
| Partage par défaut | Public par lien | Non testé | Public par lien |
| Détection d'un changement de logiciel | Aucune, à la demande | Annoncée en Enterprise, non testée | Non testé |

## Non testé, et pourquoi

- Tella Auto Capture : plan payant exigé, l'essai ne l'inclut pas.
- Application Tella pour Windows : téléchargement non autorisé.
- Extensions Trupeer et Guidde : installation non autorisée.
- Toute capture réelle sur un logiciel de bureau.
- Expérience de l'apprenant, liens publics vus par un tiers.
- Fonctions Enterprise : SSO, approbation, contrôle de santé, floutage automatique.
