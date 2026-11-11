# Lot 6 : rapport des étapes

La conception est dans `lot-6-conception.md`, le plan du palier 1 dans `lot-6-palier-1-plan.md`.

## Palier 1, PR 1 : la bibliothèque et la publication (11/11)

**Ce qui est fait**
- **Trois tables**, rattachées à l'entreprise (migration `Version20261111180000`) :
  - `software` : les logiciels de l'entreprise. Un logiciel est créé seul quand un premier tuto de ce logiciel entre dans la bibliothèque : Word, le nom donné à l'application, ou le site web. Le créateur peut le renommer.
  - `category` : les rubriques du catalogue.
  - `lesson` : un tuto rangé, avec son titre, sa description, son logiciel, sa catégorie et son état (brouillon, publié, archivé). Elle pointe la vidéo publiée.
- **Le service `Learning\Application\Library`** et ses routes, sous `/api/workspaces/{id}` :
  - `GET /library` : les tutos dont la vidéo est prête, le plus récent d'abord ;
  - `PATCH /library/{demande}` : le titre, la description, le logiciel, la catégorie et l'état. La leçon est créée au premier changement ;
  - `GET /software`, `PATCH /software/{id}` ; `GET|POST /categories`, `PATCH|DELETE /categories/{id}`.
- **Les droits** : la bibliothèque est réservée au propriétaire, à l'admin et au créateur. Tout membre lit les logiciels et les catégories, dont le catalogue aura besoin.
- **Un tuto refilmé** : la leçon reste sur la vidéo publiée, et la bibliothèque affiche « Nouvelle version à publier ».
- **L'écran Bibliothèque** : les cartes des tutos avec image, durée, état et logiciel ; les onglets Tous, Brouillons, Publiés, Archivés ; la fiche d'un tuto ; « Publier » avec confirmation, « Dépublier », « Archiver » ; la gestion des catégories.
- Chaque publication, dépublication ou archivage est inscrit au journal d'audit.

**Écart avec le plan**
- Le plan prévoyait une route `POST /library/{demande}/publish`. Publier passe par `PATCH /library/{demande}` avec l'état `published` : une seule route pour tous les changements.
- « Voir comme un apprenant » attend la PR 2, qui construit la page de l'apprenant.

**Tests** (`LibraryTest`, et les tests transverses)
- Un tuto est un brouillon jusqu'à sa publication ; une demande sans vidéo n'est pas dans la bibliothèque.
- Le logiciel est créé une seule fois ; une catégorie supprimée laisse ses tutos.
- Un changement invalide est refusé (422) et ne publie rien.
- Un apprenant est refusé (403) sur la bibliothèque et sur toute modification ; un anonyme reçoit 401.
- Une autre entreprise ne trouve rien (404) : ni notre bibliothèque, ni notre tuto, ni nos catégories ; elle ne peut pas ranger son tuto sous notre catégorie.
- Les nouvelles routes et tables sont inscrites dans `WorkspaceIsolationTest`, et les tables dans l'effacement des données d'une entreprise.
- Résultats : `phpunit` 1 356 tests OK ; `phpstan` aucune erreur ; `phpcs` aucune erreur ; traductions complètes ; Vite compile.
- Vu dans Chrome sur la plateforme locale : les 12 tutos existants apparaissent en brouillon, et la fiche s'ouvre. Je n'ai rien publié ni modifié.

**Reste à faire dans le palier 1**
- PR 2 : le catalogue, la page d'un tuto et l'accès vidéo de l'apprenant.
- PR 3 : l'avancement, l'accueil de l'apprenant et `publish_tutorial` dans la conversation.
