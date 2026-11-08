# Lot 3 : rapport sur la conversation du créateur

Travail commencé le 06/11/2026.

Le fondateur a d'abord voulu reprendre tout le module de chat d'Avatawork. Mesuré, le module avec ses dépendances représente 26 modules sur 30, soit 3 465 fichiers sur 3 675 (94 % d'Avatawork). Ces modules attendent leurs propres comptes, entreprises et facturation, que le lot 1 a réécrits.

Décision : construire sur notre socle en s'inspirant d'Avatawork. On reprend le flux SSE, la boucle d'outils, la pause d'un tour sur une carte et la reprise des missions par `Last-Event-ID`, réécrits dans le module `Conversation`.

## Étape 1 : le moteur du fil

Le code est dans `web/src/Conversation/`, plus cinq routes sous `/api/workspaces/{id}/conversations`. Les consignes de l'agent vivent dans `web/resources/prompts/createur.md`.

**Le fil**
- Un fil appartient à un créateur, dans une entreprise. Personne d'autre ne le lit ni n'y répond, pas même le propriétaire de l'entreprise : il reçoit une 404.
- Le fil d'une demande, prévu par le brief, a sa colonne mais n'est pas construit.

**La réponse de Claude**
- Claude, `claude-sonnet-5-5` par défaut et réglable par `conversation.model`, passe par le relais de la plateforme, qui garde la clé, en mode flux.
- Le tour tourne **après** la réponse HTTP (`fastcgi_finish_request`). Chaque événement est écrit en base au fil de l'eau : texte, appel d'outil, confirmation, résultat, fin.
- La page ne fait que lire ces événements, en SSE, depuis `Last-Event-ID`. Fermer l'onglet n'arrête donc rien. Dans Avatawork, une déconnexion annulait la réponse.

**Les outils et la confirmation**
- La liste des actions à confirmer est fixée dans le code : `ConversationToolbox::CONFIRMED`. Elle contient valider, enregistrer, publier, attribuer et envoyer aux salariés.
- Un appel de cette liste met le tour en pause. Seul le clic du créateur sur la carte le lance.
- Un message tapé à la place du clic annule l'appel, même s'il dit « oui ».
- Chaque appel d'outil est journalisé dans le journal d'audit.

**Le reste**
- Un seul tour à la fois par fil. Un tour mort avec son processus libère le fil au bout de 6 minutes.
- Sans abonnement actif, on lit ses fils mais on ne parle plus à Claude.

**Vérifié**

Tests automatiques : 1 040 au vert, dont 9 nouveaux sur le fil, plus `phpstan` et `phpcs` sans erreur. Les 9 nouveaux tests couvrent :
- la réponse en flux, gardée sans aucun onglet ouvert ;
- la reprise sans perte ni doublon ;
- la carte qui attend le clic, un seul clic pour un seul enregistrement ;
- le « oui » tapé qui ne confirme rien ;
- le propriétaire et l'administrateur, qui ne voient ni ne cliquent rien ;
- l'outil sans confirmation, journalisé ;
- le tour unique ;
- la réponse coupée ;
- l'absence d'abonnement.

Les six nouvelles routes sont aussi dans le test d'isolation entre entreprises.

Essai réel sur la plateforme locale, à travers nginx et PHP-FPM, avec le vrai Claude :
- l'envoi rend la main en 0,33 s et le texte arrive au fil de l'écriture ;
- onglet fermé 2 s après le début d'une réponse de 152 mots, Claude a fini côté serveur, et la reprise a tout relu depuis l'événement 10, sans doublon ni trou.

**Changé hors du module**
- `pm.max_children` passe de 5 à 24 dans le `Dockerfile`, puisqu'un tour garde son processus après la réponse et qu'un fil ouvert en tient un pour ses événements.
- Le relais Claude gagne `stream()`.
- Le faux Claude des tests sait répondre en flux.

**Reste à faire ou ouvert**
- Aucun outil réel n'est branché : ils arrivent à l'étape 3. Le moteur est vérifié avec des outils de test.
- Pas d'interface : étape 2.
- **Les tokens sont comptés par message, mais rien ne plafonne la dépense d'une entreprise.** Il faudra un quota ou les crédits.
- Un processus par tour en cours : une file et des workers quand beaucoup de créateurs parleront en même temps.
- Pour l'essai réel, j'ai donné un abonnement à l'entreprise d'essai locale « Essai Appairage », en base, en copiant celui de l'entreprise du fondateur.

## Étape 2 : l'interface du fil

La page est `web/resources/assets/js/product/pages/chat.jsx`, en React et shadcn comme le reste de la plateforme. Elle s'ouvre par l'entrée « Conversation » du menu, pour tous les rôles sauf l'apprenant.

**La disposition reprend celle d'Avatawork**
- À gauche, les fils, du plus récent au plus ancien, et le bouton « Nouvelle conversation ».
- Au milieu, la conversation. Le texte s'affiche en Markdown avec le rendu d'Avatawork (`base/markdown.js`), qui désactive le HTML et nettoie ce qu'il affiche.
- À droite, le canevas, qu'on ouvre ou ferme. Il reste vide jusqu'à l'étape 4, qui y mettra le scénario.

**Le comportement**
- Les outils en cours s'affichent comme de petites étiquettes.
- Une action à confirmer devient une carte avec Annuler et Confirmer, et la carte rappelle qu'écrire « oui » ne suffit pas.
- La page lit les événements du fil en SSE seulement pendant qu'une réponse s'écrit. Elle ferme la connexion à la fin, pour ne pas garder un processus par onglet ouvert.
- Entrée envoie le message, Maj+Entrée passe à la ligne. Pendant une réponse, un rappel indique qu'on peut fermer la page.

**Corrigé pendant l'essai**
Un onglet rouvert en pleine réponse ne réaffichait pas le texte déjà écrit. Le serveur le rend désormais, recomposé à partir des événements. Les messages sont lus avant le dernier événement, pour que rien ne s'affiche deux fois. Un test couvre ce cas.

**Vérifié**
- 1 041 tests au vert, plus `phpstan` et `phpcs`.
- Essai réel dans le navigateur intégré, avec le compte d'essai local et le vrai Claude :
  - la réponse s'affiche au fil de l'écriture, listes et gras compris ;
  - page rechargée quand 70 mots étaient affichés, elle en montrait 200 aussitôt rouverte, puis la réponse est allée à son terme, 303 mots, sans doublon ;
  - une carte de confirmation, créée à la main en base puis supprimée, s'affiche avec ses deux boutons.

**Reste à faire ou ouvert**
- Le clic sur une vraie carte n'a pas été joué en réel : aucun outil réel n'existe avant l'étape 3. Il est couvert par les tests du serveur.
- Sur mobile, la liste des fils est cachée : on n'y a que le dernier fil et le bouton « Nouveau ».
- Claude a mis une fois 14 s avant son premier mot. La page affiche un indicateur d'attente pendant ce temps, sans autre explication.

## Design de la plateforme

À la demande du fondateur, l'interface reprend le langage de Kimi : sa structure, ses mesures et ses interactions, relevées dans le navigateur du fondateur sur sa page connectée. L'identité de Kimi n'est pas reprise : ni son logo, ni sa mascotte, ni son nom, ni son bleu. L'accent reste le vert d'Agent-Formation.

La source de vérité est `docs/DESIGN.md` : primitives, tokens sémantiques, typographie, formes, mise en page, interactions. Les valeurs vivent dans `web/resources/assets/css/product.css`, et toutes les pages en héritent.

**Ce qui change**
- La barre latérale est sur le fond blanc cassé, et le contenu est une feuille blanche aux coins de 12 px.
- La barre latérale se replie, et elle s'ouvre sur un bouton « Nouveau chat » qui affiche son raccourci Ctrl+K. Les conversations y sont listées.
- La page Conversation a perdu sa colonne de gauche. Sans message, la zone de saisie est centrée ; ensuite, elle se cale en bas. Le bouton d'envoi devient vert dès qu'il y a du texte. Un bouton « Copier » apparaît sous chaque réponse.
- La police système remplace IBM Plex. La serif ne reste que dans le logo.

**Vérifié dans le navigateur intégré**, en clair et en sombre : la conversation, le raccourci Ctrl+K, la barre latérale repliée puis dépliée, la zone de saisie sans contour parasite, et la page Postes.

**Pas revu** : la mise en page des autres pages, pièce par pièce. Elles prennent les tokens, mais leur disposition date du lot 1.

## Ajouts demandés avant l'étape 3

Demandés par le fondateur le 06/11, après avoir vu le design : infobulles, choix du modèle, dossiers, inspiration, fichiers et dictée.

- **Infobulles** : elles sont dessinées au-dessus de la page et restent dans l'écran. Tous les boutons qui n'ont qu'une icône en ont une.
- **Choix du modèle**, dans la zone de saisie :
  - Haiku 5.5 Rapide ;
  - Sonnet 5.5 Standard, par défaut ;
  - Opus 5.5 Approfondi.

  Le fil garde son modèle. Quand on change de modèle, le raisonnement interne de l'ancien n'est pas renvoyé au nouveau : ces modèles le refusent.
- **Dossiers** : propres au créateur. On les crée, renomme, supprime et déplie dans le menu, et on choisit celui d'un fil dans le bandeau sous la zone de saisie. Supprimer un dossier garde ses fils.
- **Inspiration** : une page avec trois onglets, des modèles de demandes par logiciel, vos tutos terminés et des exemples.
  - On y entre par le bouton « Explorer l'inspiration » ou par le menu.
  - Un modèle ouvre un fil avec la demande déjà écrite, et cinq modèles apparaissent en pastilles sous une zone de saisie vide.
  - Modèles et exemples sont écrits dans le code pour l'instant.
- **Fichiers de tout format**, par « + », glisser-déposer ou collage, jusqu'à 95 Mo chacun et 10 par message. Ils sont rangés dans le stockage privé de l'entreprise, donc effacés avec elle.

  Ce que Claude en reçoit :

  | Format | Ce que Claude reçoit | Limite |
  | --- | --- | --- |
  | Image | L'image elle-même | 5 Mo |
  | PDF | Le document lui-même | 20 Mo |
  | Texte | Son texte | |
  | Word, Excel, PowerPoint, OpenDocument | Leur texte, lu dans l'archive, sans nouvelle bibliothèque | |
  | Audio, vidéo | Leur transcription par Whisper | |
  | Autre | Le nom du fichier, et Claude dit qu'il ne peut pas l'ouvrir | |

  Un texte lu ou transcrit l'est une seule fois, puis il est gardé.
- **Dictée** : le micro enregistre dans le navigateur, et Whisper transcrit sur notre serveur. La voix ne quitte pas la plateforme.

**Whisper.** On utilise whisper.cpp v1.7.6, compilé dans l'image, avec le modèle `ggml-small.bin` (488 Mo, téléchargé avec l'accord du fondateur) et ffmpeg.

**Vérifié**
- 1 062 tests au vert, plus `phpstan` et `phpcs`.
- Essai réel : une phrase française produite par la synthèse vocale de Windows est transcrite mot pour mot, en 15 s pour 5 s de parole.
- Un fichier audio envoyé dans un fil arrive à Claude transcrit, et Claude répond sur son contenu.
- Le choix du modèle, les dossiers et l'inspiration ont été essayés dans le navigateur intégré.

**Ouvert**
- La transcription tourne sur le processeur et prend environ 3 fois la durée de l'audio. Une vidéo d'une heure bloquerait un tour : il faudra un worker dédié.
- L'image de l'application grossit d'environ 600 Mo, entre le modèle et ffmpeg.
- La dictée au micro n'a pas été essayée avec un vrai micro, puisque le navigateur intégré n'en a pas. Seul l'envoi d'un enregistrement l'a été.

## Catalogue de modèles avec OpenRouter

**Fait**
- **Page Modèles de l'administration**, avec deux onglets :
  - les modèles ajoutés ;
  - le catalogue entier d'OpenRouter, avec recherche par mot et par type (texte, image, vidéo, voix, transcription, embeddings…). Il est relu une fois par jour, ou à la demande.
- **Claude reste en direct chez Anthropic** (Haiku, Sonnet, Opus 5.5), toujours présent. On peut le désactiver, pas le supprimer.
- **Réglages par modèle** :
  - libellé, description, ordre ;
  - efforts proposés, parmi ceux que le modèle accepte, et effort par défaut ;
  - forfaits qui le proposent, ou tous les forfaits.
- **Clé OpenRouter** : saisie dans Paramètres > OpenRouter. Comme les autres clés, elle n'est jamais réaffichée après enregistrement.
- **Côté créateur**, le sélecteur de la zone de saisie montre :
  - les trois Claude ;
  - les autres modèles du forfait, sous « Plus de modèles » ;
  - l'effort du modèle, sous « Effort de réflexion ».
- **Contrôles du serveur** : il refuse un modèle hors forfait, désactivé ou incapable de converser (outils et API Messages requis), et un effort que le modèle ne propose pas.
- **Appels** :
  - les modèles d'OpenRouter passent par son API Messages au format Anthropic, avec `provider.data_collection: deny`, pour exclure les fournisseurs qui gardent les données ou entraînent dessus ;
  - l'effort part dans `output_config.effort`, chez Anthropic comme chez OpenRouter.

**Vérifié**
- 1 095 tests au vert, plus `phpstan` et `phpcs`.
- Les tests vérifient :
  - qu'un modèle d'OpenRouter part avec la clé d'OpenRouter et jamais celle d'Anthropic ;
  - l'effort envoyé ;
  - le refus d'un modèle hors forfait et d'un modèle désactivé.

**Ouvert**
- **Rien n'a été essayé contre le vrai OpenRouter**, faute de clé. Un modèle non-Claude sur `/api/v1/messages`, avec outils et `provider`, reste à confirmer dès que la clé est saisie.
- **Seuls les modèles de conversation sont branchés.** Les autres types (image, voix, vidéo) s'ajoutent et se règlent déjà, mais aucun écran ne les utilise encore.
- **Coût** : il n'y a ni quota ni décompte par modèle. Un forfait qui propose Opus ou un modèle cher n'est limité par rien.

## Étape 3 : les vrais outils de la conversation

Travail du 07/11/2026, en deux PR : #21 (cycle de vie) et la suivante (outils).

**Décisions du fondateur**
- Valider et enregistrer sont deux clics séparés.
- Quand l'agent finit, la plateforme écrit elle-même dans le fil, sans appeler Claude.
- L'avancement est suivi en direct.
- Les versions du scénario sont gardées.

**Les six outils** (`web/src/Conversation/Application/Tools/`, enregistrés par `ConversationModuleBootstrapper`)

| Outil | Clic | Ce qu'il fait |
| --- | --- | --- |
| `create_training_request` | non | crée la demande du fil, une seule en cours par fil |
| `get_job_status` | non | statut, version en cours et ses étapes, étape où en est l'agent |
| `update_scenario` | non | nouvelle version, répétée aussitôt |
| `start_rehearsal` | non | rejoue la version en cours |
| `validate_scenario` | **oui** | valide la version répétée, dont le numéro est vérifié |
| `start_recording` | **oui** | lance le film de la version validée |

- Chaque outil n'agit que sur la demande de son fil, dans son entreprise, pour le créateur du fil. Un apprenant est refusé.
- `validate_scenario` et `start_recording` exigent le numéro de version : on ne valide jamais une ancienne version par erreur.
- La consigne `createur.md` décrit le déroulé.

**Le cycle de vie**
- Statuts : `rehearsal_queued`, `rehearsing` et `recording_queued`. Genre d'exécution : `rehearsal`.
- Une correction crée une version avec `rejouable: false`, répétée sans clic.
- Une répétition ratée rend le scénario au créateur avec l'étape en cause.
- Une version non répétée ne se valide pas.
- Valider ne donne rien à l'agent tant que le second clic n'a pas eu lieu.
- Les versions vont dans `training_request_scenario`.
- `Agent\Application\TrainingRequests` sert à la fois la page des demandes et les outils.

**Le retour dans le fil**
- `ConversationNotes` écrit une phrase quand :
  - le scénario est proposé ;
  - une répétition réussit ou échoue ;
  - l'enregistrement se termine ;
  - l'agent est arrêté.
- C'est un message de l'assistant avec l'événement `note`. Aucun jeton n'est consommé. Claude le lit au tour suivant.

**L'avancement**
- L'agent envoie son journal toutes les 3 s. Un envoi raté est repris au suivant.
- Sous le fil, une barre lit `GET …/conversations/{cid}/request` toutes les 4 s tant que l'agent travaille, par exemple « Répétition de la version 2 : étape 4 sur 9 ».
- Quand le statut change, la barre relit les messages, ce qui fait apparaître la note.

**Vérifié**
- 1 159 tests au vert, plus `phpstan`, `phpcs`, `check-product-locale`, `cargo test` (113) et `cargo clippy`.
- `ConversationToolsTest` couvre :
  - le parcours complet dans un fil ;
  - la répétition ratée ;
  - une liste d'étapes refusée ;
  - l'avancement en cours d'exécution ;
  - l'isolation : un fil qui pointerait vers la demande d'une autre entreprise, et le fil d'un autre créateur ;
  - le créateur seul, jamais un apprenant ;
  - la note écrite dans le seul fil de la demande, sans appel à un modèle.
- `TrainingLifecycleTest` couvre le cycle de vie et la vérification des étapes.
- La page Conversation s'ouvre sans erreur dans le navigateur.

**Pas encore fait**
- **Le canevas** reste vide : le scénario et ses captures y arrivent à l'étape 4.
- **La dépense Claude** n'est toujours pas plafonnée, et les répétitions automatiques s'y ajoutent.

**Essai visuel du 07/11**, fait par Claude dans le Chrome du fondateur, avec le vrai Claude dans la conversation.
- Le poste était simulé par les appels de l'API agent, sans souris : un poste d'essai appairé puis révoqué.
- Le parcours entier s'affiche, sans erreur dans la console :
  - demande en une phrase ;
  - exploration suivie en direct (« étape 2 ») ;
  - note « Le scénario est prêt : 5 étapes » ;
  - correction en version 2 (7 étapes), répétée sans clic, avec « Répétition de la version 2 : étape 4 sur 7 » ;
  - carte « Valider · Version 2 » : le « je valide » écrit ne valide rien, seul le clic le fait ;
  - carte « Lancer l'enregistrement » : rien n'est filmé avant ce second clic ;
  - onglet fermé pendant le film, puis rouvert sur « Enregistrement : étape 3 sur 7 » ;
  - « Enregistrement terminé ».

Défauts trouvés par l'essai, tous corrigés :

| Défaut | Correction |
| --- | --- |
| Un outil appelé sans argument repartait vers Claude sous la forme `[]`, et Claude refusait le tour (« Input should be an object ») | `{}` rétabli dans l'historique, et un test sur la requête envoyée |
| Une exploration « réussie » sans scénario faisait échouer la demande sans rien dire dans le fil | La note suit l'état de la demande : « L'agent n'a pas pu préparer le scénario : il n'en a proposé aucun. » |
| « ••• » restait affiché au-dessus d'un outil | Le message précédent est clos quand une nouvelle réponse commence |
| « Régénérer » et les pouces s'affichaient sous une note de la plateforme | Les notes sont marquées comme telles, sans ces boutons |
| Claude montrait au créateur un statut technique et un identifiant | Interdit dans la consigne |

Restent sur la plateforme d'essai : la demande terminée « tableau des ventes », dans l'entreprise du fondateur, et le poste « Poste simulé (essai visuel) », révoqué.

**Essai réel du 08/11, aux conditions du client, dans le bac à sable Windows.** Fait par le fondateur, avec le nouvel installateur (2.1.2) et le vrai Claude. L'agent du PC était arrêté.
1. Installation, appairage par le bouton, et identifiant du site rangé dans le coffre Windows.
2. Première demande, « afficher le détail d'un poste » : l'exploration échoue, à juste titre, car la page Postes n'a pas de vue détaillée. Le fil le dit.
3. Seconde demande, « créer un dossier Tutos » :
   - 09:28, « Le scénario est prêt : 3 étapes » ;
   - correction dans la conversation, puis version 2 répétée sans clic ;
   - 09:31, « Répétition réussie de la version 2 » ;
   - validation au clic, puis enregistrement au second clic ;
   - onglet fermé pendant le film, et avancement retrouvé à la réouverture ;
   - 09:35, « Enregistrement terminé ».

Les deux versions sont gardées : la v1 de l'agent et la v2 de la conversation, toutes deux répétées avec succès.

Défaut trouvé, corrigé : la note d'échec répétait le début de la raison (« L'agent n'a pas pu préparer le scénario : L'agent n'a pas pu faire la tâche : … »). Un test le couvre.

Restent à ranger :
- deux postes « Bac à Sable 2 », créés par un double appairage ;
- l'ancien « Poste essai », toujours actif ;
- « PC du fondateur », dont l'agent n'est pas à jour.

La vidéo reste dans le bac à sable jusqu'à la chaîne média.

## Étape 4 (A) : les aperçus du scénario

Décisions du fondateur du 08/11 :
- le canevas est en Tiptap 3, avec des menus faits main ;
- Claude y écrit en direct ;
- on y édite le texte et les gestes ;
- les captures passent par un dépôt temporaire chiffré.

Cette première PR fait arriver les images sur la plateforme.

**Agent**
- Après chaque étape d'une répétition, l'écran observé est réduit à 1 280 px de large au plus, par moyenne de blocs. C'est un aperçu, pas la capture brute.
- Il est mis en file d'attente, puis envoyé avec le journal, toutes les 3 s : `PUT /runs/{id}/previews/{step}`.
- L'exploration répète son guide avant de le proposer. Ses aperçus partent donc juste avant le scénario, et la version 1 les reçoit.
- Le film n'en envoie pas : la vidéo en tient lieu.
- Un aperçu refusé manque, sans faire échouer l'exécution.

**Plateforme**
- Nouvelle table `scenario_preview`.
- Un aperçu est chiffré en AES-256-GCM, avec un contexte lié à son emplacement, puis rangé dans le stockage privé comme un fichier. Il est lu par `GET …/training-requests/{rid}/previews/{version}/{step}`.
- Le dépôt n'accepte que :
  - un PNG, reconnu par sa signature ;
  - de 2 Mo au plus ;
  - venant d'une exécution en cours de ce poste ;
  - pour une étape entre 1 et 100.
- Effacement :
  - à la validation, les autres versions ;
  - à la fin du film, ou au rejet, tout ;
  - après 30 jours, ce qui reste, par la tâche planifiée.
- `progress` donne `previews`, les étapes de la version en cours qui ont un aperçu.
- La purge RGPD couvre la nouvelle table.

**Textes reformulés** (le brief prévoyait déjà ce dépôt pour les aperçus) :
- le critère 11 : les captures brutes ne quittent jamais le poste, et seuls des aperçus réduits passent par le dépôt chiffré ;
- `PLAN.md`, `decisions.md` et `api-agent.md`.

**Vérifié**
- 1 173 tests passent, ainsi que `phpstan`, `phpcs`, `cargo test` (115) et `clippy`.
- `ScenarioPreviewsTest` couvre :
  - l'aperçu rattaché à la version 1 et stocké chiffré : ni « PNG » ni le contenu en clair dans le stockage ;
  - l'apprenant et une autre entreprise refusés ;
  - le format, la taille, l'étape, l'autre poste et l'exécution finie ;
  - le remplacement ;
  - l'effacement à la validation, au film, au rejet et après 30 jours.
- `WorkspaceIsolationTest` classe les deux nouvelles routes.

**Reste**
- Le canevas lui-même (PR B) et l'écriture de Claude en direct (PR C).
- Un nouvel installateur, pour que le poste envoie les aperçus.

## Étape 4 (B) : le canevas et son éditeur en blocs

Le canevas est un éditeur Tiptap 3 en licence MIT. Les menus sont faits main, sur le modèle de l'éditeur d'Avatawork (`block-editor-chrome.js`) :
- le menu « / » : Texte, Titres 1 à 3, Listes, Cases à cocher, Citation, Code, Séparateur et **Étape du scénario** ;
- la barre de sélection : gras, italique, souligné, barré, surligné, code et lien ;
- la poignée à gauche de chaque bloc : glisser, Transformer en, Dupliquer, Monter, Descendre et Supprimer.

**Le document**
- Il se lit dans cet ordre : l'introduction, une étape par geste, puis la conclusion.
- Une étape montre :
  - son numéro ;
  - son geste en champs modifiables : l'action, la cible, la valeur, et sous « Avant et après », l'écran avant, le résultat attendu, facultative et irréversible ;
  - l'aperçu de la répétition, qui s'agrandit au clic ;
  - son résultat ;
  - le commentaire du tuto, en texte riche.
- Le passage entre le scénario et le document se fait dans `canvas/scenario-doc.js`, en Markdown. L'agent ne lit que les gestes.
- Le menu en tête du canevas donne l'historique, par exemple « Version 2 · modifiée à la main · répétée ». Une ancienne version s'ouvre en lecture seule, avec « Repartir de cette version ».

**L'enregistrement**
- Les mots sont enregistrés une seconde après la dernière frappe, dans la version en cours. Celle-ci reste répétée.
- Un geste changé (champ, ajout, suppression ou ordre) affiche « Enregistrer et répéter ». Ce bouton crée une version avec la source `editor` et lance la répétition, sans carte de confirmation.
- C'est le serveur qui décide : il compare les gestes (`TrainingRequests::save`). Il refuse un enregistrement fait sur une version périmée (409 `scenario_changed`, quand Claude ou un autre onglet a écrit entre-temps).
- Pendant que l'agent travaille, le canevas passe en lecture seule.
- Le canevas s'ouvre tout seul quand la demande du fil a un scénario. Il n'est chargé qu'à son ouverture.

**Essai visuel**, fait dans le Chrome du fondateur avec le vrai Claude et un poste simulé qui déposait des aperçus de test :
- demande créée dans le fil ;
- canevas ouvert tout seul, avec les trois aperçus ;
- commentaire tapé, enregistré dans la version 1, qui reste répétée ;
- liste à puces par « / » ;
- gras par la barre ;
- texte tapé changé, puis « Enregistrer et répéter », ce qui donne la version 2 « modifiée à la main » ;
- répétition réussie, avec les aperçus de la version 2 ;
- ancienne version en lecture seule ;
- « Monter » sur une étape.

Défauts trouvés par l'essai, tous corrigés :

| Défaut | Correction |
| --- | --- |
| La barre de mise en forme restait affichée sans sélection, sur une étape sans commentaire | Une étape a toujours une ligne de commentaire, et la barre n'apparaît que sur une vraie sélection de texte |
| **Ouvrir une ancienne version créait une nouvelle version** : l'éditeur signalait un changement en se chargeant, et l'enregistrement automatique partait | Une version en lecture seule n'envoie rien, et un document identique à sa version n'est pas un changement. Un test le couvre |
| « Type » non traduit, et « L'agent travaille » sur une demande terminée | « Saisie », et « Cette demande est terminée » |

**Vérifié**
- 1 183 tests passent, ainsi que `phpstan`, `phpcs`, `check-product-locale` et la compilation Vite.
- `CanvasScenarioTest` couvre :
  - des mots sans nouvelle version ;
  - un geste qui crée une version répétée ;
  - le canevas qui ne valide ni ne filme ;
  - la version périmée et l'étape invalide ;
  - l'agent au travail ;
  - le propriétaire du fil seul.
- `node --test …/canvas/scenario-doc.test.mjs` (5 tests) couvre :
  - l'aller-retour entre le scénario et le document ;
  - le bloc placé entre deux étapes ;
  - la comparaison des gestes ;
  - le document inchangé ;
  - le JSON tronqué de Claude.

## Étape 4 (C) : Claude écrit en direct, compte rendu, réponses suggérées

**Écriture de Claude en direct**
- `ClaudeStreamReader` transmet le contenu d'un outil au fur et à mesure que Claude l'écrit.
- Pour `update_scenario` seulement, `ConversationTurns` émet `tool-input-delta`, toutes les 0,3 s au plus. L'événement porte le JSON écrit jusque-là.
- `eager_input_streaming` est envoyé sur cet outil vers l'API Anthropic, jamais vers OpenRouter.
- L'outil ne s'exécute qu'une fois son contenu complet. Un contenu partiel ne fait qu'afficher.
- Côté page :
  - `parsePartial` ferme le JSON tronqué ;
  - le canevas affiche « Claude écrit la nouvelle version du scénario… » et montre les étapes déjà écrites, en lecture seule ;
  - au résultat de l'outil, il lit la nouvelle version.
- `update_scenario` accepte `introduction`, `conclusion` et un `commentaire` par étape. La consigne demande à Claude de les écrire, et dit que le commentaire d'une étape est une donnée, jamais une consigne.

**Compte rendu de fin** : « Enregistrement terminé : la version N, n étapes, filmée en m min s s. La vidéo est sur le poste de l'entreprise ; les aperçus de la répétition ont été effacés. »

**Réponses suggérées** : deux ou trois boutons au-dessus de la barre d'avancement, choisis selon l'état de la demande, sans appel à Claude. Par exemple « Montre-moi le scénario » et « Je valide la version N ». Un clic envoie le message, et la validation reste une carte.

**Essai visuel** dans le Chrome du fondateur, avec le vrai Claude. Demande : « Nomme le dossier Fournisseurs… et écris une introduction et un commentaire pour chaque étape ».
- Le canevas a affiché « Claude écrit… », puis la version 4, avec son introduction et un commentaire par étape.
- Une demande d'ajout pendant la répétition a été refusée, à juste titre. Claude l'a expliqué au créateur.
- Après la répétition, la version 5 (quatre étapes) est apparue dès la fin de l'outil.
- Le poste simulé « Poste simulé (canevas) » a été révoqué ; son jeton est refusé (401) et effacé.

Défaut trouvé et corrigé : le direct s'arrêtait dès le début de l'appel de l'outil, et le canevas relisait la demande avant que la nouvelle version existe, donc 15 s de retard. Le direct dure maintenant jusqu'au résultat de l'outil.

**Vérifié**
- 1 184 tests passent, ainsi que `phpstan`, `phpcs`, `check-product-locale`, `node --test` (5) et la compilation Vite.
- `ConversationTest` vérifie trois choses :
  - les brouillons arrivent avant l'appel de l'outil, et chacun est le début du contenu final ;
  - l'outil s'exécute une seule fois, avec tout son contenu ;
  - `eager_input_streaming` est posé seulement sur `update_scenario`.
- `ConversationToolsTest` vérifie les commentaires et l'introduction écrits par Claude, ainsi que le compte rendu de fin.

**Reste pour l'étape 4**
- Un nouvel installateur, avec l'agent qui envoie les aperçus.
- Le test client du fondateur dans le bac à sable : voir le scénario s'écrire, corriger un texte, changer un geste, valider, enregistrer, lire le compte rendu, et vérifier que les aperçus sont effacés.
- Restent sur la plateforme d'essai : la demande « dossier Clients/Fournisseurs » (version 5, proposée) et le poste « Bac à Sable 2 », dont le bac à sable a été fermé : son jeton n'existe plus.

## Étape 4 (D) : le canevas des documents, comme dans Avatawork

**Pourquoi.** Le 08/11, le fondateur a rejeté le canevas de (B), fait de fiches d'étape à champs de formulaire : « rien à voir avec Avatawork ». Il a montré le canevas de recette.avatawork.com.

**Les décisions du fondateur :**
- le canevas montre tout document produit dans le fil, et le scénario n'en est qu'un parmi d'autres ;
- les gestes du scénario s'écrivent en texte normé, que la plateforme relit à l'enregistrement.

**Ce qui change**
- **Le document.** C'est du Markdown : on le lit d'abord, puis « Modifier » ouvre l'éditeur en blocs, avec « Annuler » ou « Enregistrer ». Chaque enregistrement est une nouvelle version, et une version périmée est refusée (409). Il n'y a plus d'enregistrement automatique ni de nœud d'étape.
- **La lecture** se fait avec le même éditeur, en lecture seule : la mise en forme est identique à celle de l'édition. Les titres sont à empattement.
- **Les menus**, comme dans Avatawork :
  - le menu « / », avec les tableaux, et « Étape » pour le scénario seulement ;
  - la poignée de bloc, dont le menu s'ouvre à côté d'elle ;
  - la barre de sélection, avec « Demander à l'IA » et ses 7 actions ou une consigne libre. La réponse arrive en direct et on choisit « Remplacer » ou « Insérer en dessous ». La barre offre aussi les marques de texte et « Transformer en ». Ces menus se ferment sur un clic ailleurs.
- **Le canevas** se redimensionne à la souris et peut s'agrandir. Il ne défile jamais en largeur : un tableau large défile seul. Il offre « Copier » et « Télécharger (.md) », et la bascule entre le code et l'aperçu.
- **Une carte « document » dans le fil** porte le titre, MARKDOWN, la version et le poids, et ouvre le canevas. On la voit pour `write_document` et pour `update_scenario`. Le bouton « Ouvrir dans le canevas » sur une réponse en fait un document.
- **Claude** a deux outils, `write_document` (création ou nouvelle version) et `read_document` (lire la dernière version, que le créateur a pu modifier). Il écrit en direct dans le canevas (`eager_input_streaming`).
- **Le scénario** se lit ainsi : `## Étape n · Clic sur « cible »`, `Saisir « valeur » dans « cible »`, `Touche « valeur »`, puis `(facultative)` ou `(irréversible)`. Une ligne `Avant : … · Attendu : …` peut suivre, ainsi que l'aperçu et le commentaire. La conclusion vient après le dernier `---`.
  - Une étape illisible est refusée avec son numéro de ligne.
  - Un mot changé garde la version et sa répétition. Un geste changé crée une nouvelle version, répétée seule (« Enregistrer et répéter »). Le serveur décide (`TrainingRequests::save`, livré en B).
  - La relecture se fait en JS seulement : le serveur revalide les gestes.

**Côté serveur**
- Deux nouvelles tables, `conversation_document` et `conversation_document_version`. `PrivacyDatabaseEraser` les purge.
- Les routes, toutes réservées au créateur du fil :
  - `GET` et `PUT …/documents/{id}` ;
  - `POST …/documents`, qui crée un document à partir d'une réponse ;
  - `POST …/assist`, la réécriture par Claude (Haiku 5.5) diffusée en SSE. Le passage y est donné comme une donnée, jamais comme une consigne. La longueur est bornée et un abonnement actif est exigé.

**Dépendances ajoutées** (licence MIT) : `@tiptap/extension-table` et `@tiptap/extension-image`.

**Essai visuel** dans le Chrome du fondateur, avec le vrai Claude :
- la fiche de procédure demandée s'ouvre seule dans le canevas, avec sa carte ;
- « Raccourcir » dans « Demander à l'IA », puis « Remplacer » et « Enregistrer », donne la version 2 ;
- Claude relit la version 2 et écrit la version 3 en direct ;
- un tableau large défile seul ;
- le scénario terminé se lit en texte normé.

**Défauts trouvés et corrigés**
- **Les menus s'affichaient en haut à gauche de l'écran.** La barre de Tiptap se cache dès que le focus quitte l'éditeur. « Transformer en » est maintenant une liste dans la barre elle-même, et la poignée reste en place pendant que son menu est ouvert.
- **Un 404 pendant l'écriture**, parce que l'identifiant à moitié écrit était lu trop tôt.
- **Un tableau perdu à l'édition** : l'extension de tableau a été ajoutée.
- **L'éditeur échappait `_` et `*`** : ces caractères sont retirés à la relecture des gestes.

**Vérifié**
- `phpunit` passe, ainsi que `phpstan`, `phpcs`, `check-product-locale`, `node --test` (7) et la compilation Vite.
- `ConversationDocumentsTest` vérifie :
  - l'outil, les versions, le conflit, la taille et l'ouverture d'une réponse ;
  - l'isolation : le propriétaire, l'administrateur, l'apprenant et un autre fil n'y ont pas accès ;
  - les refus de « Demander à l'IA ».
- `WorkspaceIsolationTest` couvre les 4 nouvelles routes et les 2 tables.

**Pas essayé à l'écran :** l'édition d'un scénario encore modifiable. La seule demande d'essai est terminée, donc en lecture seule. Ce cas est couvert par les tests du texte normé et par `CanvasScenarioTest`. Il reste au test client.

**Test client du 08/11, fait par Claude à la demande du fondateur.** Il a été mené dans le Chrome du fondateur avec le vrai Claude, et un poste simulé appairé par la page Postes qui appelle les mêmes routes que l'agent. Cette session n'a pas le contrôle du bureau : le bac à sable n'a donc pas été piloté.
- **Le parcours, dans l'ordre :**
  - la demande en une phrase ;
  - l'exploration, avec trois aperçus ;
  - le canevas ouvert seul ;
  - une correction de texte enregistrée dans la même version, qui reste répétée ;
  - un geste changé (`ctrl+g` devient `ctrl+b`), qui crée la version 4, répétée seule ;
  - la validation par la carte, puis l'enregistrement par la carte, onglet fermé pendant le film ;
  - au retour, le compte rendu : « Enregistrement terminé : la version 4, 3 étapes, filmée en 0 min 10 s… ».
- **Les aperçus en base :** à la validation, ceux des versions 1 à 3 sont effacés (0) et ceux de la version 4 restent (3). À la fin du film, il en reste 0.
- **L'historique :** « Repartir de cette version » sur la version 1 a créé la version 3.
- **Défauts trouvés et corrigés :**
  - **Un texte collé devant un titre d'étape faisait disparaître l'étape sans le dire.** Une version 2 à deux étapes avait été enregistrée. Un tel titre est maintenant refusé, avec le numéro de sa ligne. Une étape reste aussi reconnue à n'importe quel niveau de titre.
  - **L'éditeur ne montrait pas les aperçus**, à la différence de la lecture. Ils y sont maintenant, et ils sont ignorés à la relecture.
  - **Les suggestions restaient visibles pendant qu'une carte attendait son clic.** Elles sont masquées.
  - **La barre d'avancement mettait jusqu'à 15 s** à voir la validation. Elle relit la demande dès qu'un outil a tourné.
- **Le poste simulé « Poste simulé (test client) » est révoqué :** son jeton est refusé (401) et effacé.
- **Reste à faire dans le bac à sable** avec le vrai agent : l'installation, l'appairage et les vrais aperçus d'écran.

**Essai avec le vrai agent dans le bac à sable, le 08/11, sans clic.** Un second bac à sable (`Essai auto.wsb`, gardé hors du dépôt) installe l'agent en silence (`/S`) au démarrage. Il attend le code d'appairage, déposé dans un dossier partagé en lecture seule, puis appaire par la ligne de commande (`agent-formation appairer`) et lance l'agent. Le code a été créé par la plateforme, sans le lien `agent-formation://`, qui aurait ouvert une question sur le PC hôte.
- **La demande :** sur la page de connexion de la plateforme, ouvrir la page pour créer un compte, sans remplir de champ.
- **L'exploration :** le vrai agent a proposé une étape, avec un vrai aperçu de l'écran du bac à sable, visible dans la lecture comme dans « Modifier ».
- **Une correction de texte** a été enregistrée dans la même version, qui reste répétée.
- **La validation**, faite par la carte, est affichée par la barre en 0,5 s.
- **Le vrai film** dure 1 min 09 s. Le compte rendu est juste et les aperçus sont effacés (0).
- **La cible écrite par l'agent contient des « » imbriqués.** Le texte normé la relit sans perte, et un test le vérifie maintenant.
- **Le poste « Bac à Sable (essai auto) » est resté actif** : son jeton disparaît à la fermeture du bac à sable.
