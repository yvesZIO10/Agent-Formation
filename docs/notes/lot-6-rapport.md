# Lot 6 : rapport des étapes

La conception (version 2) est dans `lot-6-conception.md`, le plan du palier 1 dans `lot-6-palier-1-plan.md`.

## Palier 1, PR 1 : la Bibliothèque (11/11)

**Deux versions le même jour.** La première rangeait les tutos et les publiait un par un. Après l'essai du fondateur (« la seule option c'est tuto ? »), la conception a changé : c'est la formation qui se publie. La PR a été ajustée avant fusion.

**Ce qui est fait**
- **Trois tables**, rattachées à l'entreprise (migration `Version20261111180000`) :
  - `software` : les logiciels de l'entreprise. Un logiciel est créé seul quand un premier tuto de ce logiciel est rangé : Word, le nom donné à l'application, ou le site web. Le créateur peut le renommer.
  - `category` : les rubriques du catalogue, sur deux niveaux. Une sous-catégorie n'a pas d'enfant. Un nom est pris une fois sous un même parent.
  - `tutorial` : un tuto de l'agent rangé, avec son titre, sa description, son logiciel, archivé ou non. Il ne se publie pas seul : il entrera dans une formation comme leçon (PR 2).
- **Le service `Learning/Application/Library`** et ses routes, sous `/api/workspaces/{id}` :
  - `GET /library` : les tutos dont la vidéo est prête, le plus récent d'abord ;
  - `PATCH /library/{demande}` : le titre, la description, le logiciel, archivé ou non. Le tuto est rangé au premier changement ;
  - `GET /software`, `PATCH /software/{id}` ; `GET|POST /categories` (avec `parent_id`), `PATCH|DELETE /categories/{id}`.
- **Les droits** : la Bibliothèque est réservée au propriétaire, à l'admin et au créateur. Tout membre lit les logiciels et les catégories.
- **L'écran Bibliothèque** : les cartes des tutos avec image, durée et logiciel ; les onglets Tutos et Archivés ; la fiche d'un tuto ; « Archiver » et « Restaurer » ; les catégories sur deux niveaux.

**Tests** (`LibraryTest`, et les tests transverses)
- Un tuto avec une vidéo prête est dans la Bibliothèque ; une demande sans vidéo n'y est pas.
- Le logiciel est créé une seule fois ; un tuto archivé garde son titre et se restaure.
- Les catégories : deux niveaux au plus, un nom une fois par niveau, la suppression d'une catégorie emporte ses sous-catégories.
- Un changement invalide est refusé (422) et ne range rien.
- Un apprenant est refusé (403) ; un anonyme reçoit 401.
- Une autre entreprise ne trouve rien (404), et ne peut rien ranger sous notre logiciel ni sous notre catégorie (422).
- Les routes et tables sont inscrites dans `WorkspaceIsolationTest` et dans l'effacement des données d'une entreprise.
- Résultats : `phpunit` 1 356 tests OK ; `phpstan` aucune erreur ; `phpcs` aucune erreur ; traductions complètes ; Vite compile.

**Ce qui n'est pas vérifié**
- L'écran ajusté n'a pas été revu dans Chrome : le redéploiement a fermé la session du fondateur, et je ne saisis aucun identifiant. La première version, elle, avait été vue.

**Reste à faire dans le palier 1**
- PR 2 : les formations et leur programme. PR 3 : les fichiers. PR 4 : l'aperçu et la publication. PR 5 : la conversation.

## Palier 1, PR 2 : les formations et leur programme (11/11)

**Ce qui est fait**
- **Trois tables**, rattachées à l'entreprise (migration `Version20261111210000`) :
  - `course` : la formation, avec sa fiche (titre, sous-titre, description, objectifs, prérequis, niveau, langue, logiciel, catégorie) et son état (brouillon, publiée, archivée) ;
  - `course_section` : une section, avec son rang ;
  - `lesson` : une leçon d'une section, de type tuto de l'agent, texte rédigé ou lien.
- **Le service `Learning/Application/Courses`** et ses routes, sous `/api/workspaces/{id}` :
  - `GET|POST /courses` ; `GET|PATCH|DELETE /courses/{formation}` ;
  - `POST /courses/{formation}/sections` ; `PATCH|DELETE …/sections/{section}` ;
  - `POST …/sections/{section}/lessons` ; `PATCH|DELETE …/lessons/{leçon}` ;
  - `PUT /courses/{formation}/programme` : l'ordre complet après un glisser-déposer.
- **Les règles**
  - Une formation s'ouvre sur une première section.
  - Une leçon « tuto » pointe la vidéo choisie. Si le tuto est refilmé, la leçon affiche « Nouvelle version » et ne change que si le créateur l'enregistre de nouveau.
  - Un lien est en HTTPS seulement, sans identifiant dans l'adresse. YouTube et Vimeo sont reconnus par leur adresse, et le lecteur est construit à partir de l'identifiant lu, jamais d'une adresse prise telle quelle.
  - L'ordre du programme est envoyé en entier. Un ordre qui oublie ou répète une leçon est refusé : une page restée ouverte ne peut pas en perdre une.
  - Une formation se publie avec au moins une leçon. Seul un brouillon se supprime : une formation publiée s'archive.
  - Au plus 50 sections et 300 leçons par formation.
- **Les écrans**
  - « Formations » dans le menu : la liste en cartes, les onglets par état, « Nouvelle formation ».
  - Le constructeur, en trois onglets : Programme (sections, leçons, glisser-déposer et flèches pour le clavier), Fiche, Publication.
  - Une leçon de texte s'écrit dans l'éditeur de documents déjà présent dans le canevas.

**Ce qui attend la suite**
- L'image de la formation et les leçons avec fichier (vidéo, audio, PDF, documents) : PR 3. En attendant, la carte montre l'image du premier tuto.
- L'aperçu « comme un apprenant », les contrôles avant publication et la duplication : PR 4.
- `build_course` et `publish_course` dans la conversation : PR 5.

**Tests** (`CoursesTest`, et les tests transverses)
- Une formation se construit de la fiche au programme ; ce qui n'est pas envoyé reste.
- Le programme se réordonne en entier, ou est refusé sans rien déplacer.
- La publication, l'archivage et la suppression suivent leurs règles.
- Les entrées invalides sont refusées (422) : niveau, langue, listes trop longues, lien en clair ou `javascript:`, tuto sans vidéo.
- Une section ou une leçon ne se trouve que sous sa propre formation (404 ailleurs).
- Un apprenant est refusé (403) sur les douze routes ; un anonyme reçoit 401 ; une autre entreprise ne trouve rien (404), et ne peut mettre ni notre tuto ni notre leçon dans sa formation (422).
- Résultats : `phpunit` 1 386 tests OK ; `phpstan` aucune erreur ; `phpcs` aucune erreur ; traductions complètes ; Vite compile.

**Vérifié dans Chrome, sur la plateforme locale (11/11)**
- Une formation d'essai créée depuis « Nouvelle formation » : le constructeur s'ouvre sur sa première section.
- Les trois leçons ajoutées par le menu : un tuto choisi parmi les 12 de la Bibliothèque, un lien YouTube reconnu, un texte tapé dans l'éditeur et retrouvé côté serveur.
- L'ordre : une section ajoutée, une leçon descendue par la flèche, une leçon glissée dans la section vide, une autre glissée devant sa voisine. Le serveur garde l'ordre affiché.
- La fiche enregistrée ; la publication avec sa confirmation, la dépublication, puis la suppression du brouillon. La formation d'essai est supprimée : il ne reste rien.
- La Bibliothèque ajustée : les onglets Tutos et Archivés, les 12 tutos, la fiche d'un tuto.

**Limite de cette vérification**
- Les captures d'écran ne passaient pas : j'ai contrôlé par le texte de la page et par des événements simulés. Le glisser-déposer à la vraie souris et l'aspect visuel restent à voir par le fondateur.
