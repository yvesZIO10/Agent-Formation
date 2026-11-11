# Lot 6, palier 1 : publier et apprendre

> **Dépassé le 11/11 au soir.** Ce plan suivait la première conception, centrée sur les tutos. La version 2 de `lot-6-conception.md` met la formation au centre : un nouveau plan du palier 1 le remplacera. Seule sa PR 1, la Bibliothèque, a été faite.

## Ce que le palier livre

- **Le créateur** range ses tutos dans une bibliothèque, les décrit et les publie.
- **L'apprenant** a enfin un espace : un accueil avec « Reprendre », le catalogue de son entreprise, la page d'un tuto avec la vidéo et le guide, et sa lecture reprend où il s'est arrêté.

## Ce que le code offre aujourd'hui (exploration du 11/11)

- Un apprenant connecté ne voit que « Accueil » et « Mon compte ».
- Aucune vidéo n'est lisible par un apprenant : l'accès aux vidéos demande le droit du créateur.
- Il n'existe ni état « publié », ni logiciel déclaré, ni catégorie, ni avancement de lecture.
- Le lecteur n'a ni point de départ, ni signal d'avancement.

## Les données (quatre tables, toutes rattachées à l'entreprise)

| Table | Contenu |
| --- | --- |
| `software` | Les logiciels de l'entreprise : nom, type (Word, Excel, site web, autre). Créé seul à la première publication d'un tuto de ce logiciel ; le créateur peut le renommer |
| `category` | Les rubriques du catalogue : nom, rang |
| `lesson` | Un tuto rangé dans la bibliothèque : la demande, la vidéo et la version du scénario publiées, titre, description, logiciel, catégorie, état (brouillon, publié, archivé), qui a publié et quand |
| `lesson_progress` | Par personne et par leçon : position de reprise, point le plus loin atteint, date de fin (à 90 %) |

- Une leçon pointe **la vidéo publiée**. Un nouveau montage de la même vidéo (voix, pauses) suit seul. Un tuto refilmé reste, lui, sur l'ancienne vidéo jusqu'à ce que le créateur clique « Publier la nouvelle version ».
- Chaque table entre dans le filtre d'isolation, dans l'effacement des données d'une entreprise et dans les tests qui les vérifient.

## Les droits

| Action | Qui |
| --- | --- |
| Voir la bibliothèque, décrire, publier, dépublier, archiver | Propriétaire, admin, créateur |
| Gérer les catégories et renommer un logiciel | Propriétaire, admin, créateur |
| Voir le catalogue et une leçon publiée | Tout membre de l'entreprise, apprenant compris |
| Lire la vidéo d'une leçon | Tout membre, **seulement si une leçon publiée pointe cette vidéo** |
| Enregistrer son avancement | Chacun, pour lui-même |

- Un brouillon, une leçon archivée ou la vidéo d'une autre entreprise répondent « introuvable » (404) à l'apprenant.
- La vue donnée à l'apprenant ne contient pas les réglages du créateur (mises en page, exports, aperçus).

## Les routes (sous `/api/workspaces/{id}`)

- **Bibliothèque** : `GET /library` ; `POST /library/{demande}/publish` ; `PATCH /lessons/{leçon}` (titre, description, logiciel, catégorie, état).
- **Rubriques** : `GET|POST /categories`, `PATCH|DELETE /categories/{c}` ; `GET /software`, `PATCH /software/{s}`.
- **Catalogue** : `GET /catalog` (recherche, filtres par logiciel, catégorie et durée) ; `GET /catalog/{leçon}`.
- **Avancement** : `PUT /catalog/{leçon}/progress` ; `GET /learning/home` (reprendre, en cours, nouveautés).
- La lecture passe par les routes vidéo existantes, ouvertes à l'apprenant pour les seules leçons publiées.

## Les écrans

- **Bibliothèque** (créateur) : la liste des tutos avec leur état, l'image, la durée et le logiciel ; une fiche pour le titre, la description, le logiciel et la catégorie ; « Publier », « Dépublier », « Archiver » ; « Voir comme un apprenant ».
- **Catalogue** (tous) : cartes avec image, titre, logiciel, durée et avancement ; recherche et filtres.
- **Page d'un tuto** (tous) : la vidéo avec chapitres et sous-titres, la description, les étapes, le guide pas à pas ; reprise à la seconde.
- **Accueil de l'apprenant** : « Reprendre », « En cours », « Nouveautés ».
- **Menu** : « Catalogue » pour tous ; « Bibliothèque » pour les créateurs. L'accueil du créateur ne change pas.
- **Dans la conversation** : l'outil `publish_tutorial`, avec une carte de confirmation, car publier montre le tuto à toute l'entreprise. Il n'est pas dans la liste du brief : je le propose.

## Le découpage en trois PR

| PR | Contenu | Tests |
| --- | --- | --- |
| **1. Bibliothèque et publication** | Les tables `software`, `category` et `lesson` ; les routes de la bibliothèque et des rubriques ; l'écran Bibliothèque | États et droits ; un apprenant refusé ; isolation entre entreprises ; schéma et effacement |
| **2. Catalogue et lecture** | Les routes du catalogue ; l'accès vidéo de l'apprenant ; les écrans Catalogue et Page d'un tuto ; le menu | L'apprenant ne voit que le publié ; brouillon, archivé et autre entreprise introuvables ; clé et segments refusés hors publication |
| **3. Avancement et accueil** | La table `lesson_progress` ; reprise et fin à 90 % dans le lecteur ; l'accueil de l'apprenant ; `publish_tutorial` dans la conversation | Chacun n'écrit que son avancement ; reprise ; la carte de confirmation |

Chaque PR : `phpunit`, `phpstan`, `phpcs`, compilation du front, traductions, et une note de ce qui reste. Aucune fusion sans « fusionne » et une CI verte.

## Ton test du palier

1. Tu publies deux tutos depuis la bibliothèque, avec leur logiciel et une catégorie.
2. Tu te connectes en salarié : tu les trouves au catalogue, tu en regardes un à moitié.
3. Tu reviens : l'accueil propose « Reprendre », et la vidéo repart au bon endroit.
4. Tu dépublies un tuto : il disparaît du catalogue, et son lien répond « introuvable ».

## Ce que le palier ne fait pas

Les formations, les quiz, les attributions, le suivi, les attestations, les parcours et les liens de partage : ce sont les paliers 2 à 4.
