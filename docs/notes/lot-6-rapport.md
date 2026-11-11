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
