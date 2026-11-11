# Lot 6, palier 1 : construire et publier une formation

Plan à valider par le fondateur avant le code. Il détaille le palier 1 de `lot-6-conception.md` (version 2) et remplace le premier plan, centré sur les tutos.

## Ce que le palier livre

Le créateur construit une formation complète et la publie :
- une fiche (titre, description, objectifs, image, logiciel, catégorie) ;
- un programme en sections et en leçons, ordonné par glisser-déposer ;
- des leçons de six types : tuto de l'agent, vidéo téléversée, audio, PDF et documents, texte rédigé, lien ou intégration ;
- des fichiers joints sur toute leçon ;
- les états brouillon, publiée, archivée, et un aperçu « comme un apprenant ».

L'espace de l'apprenant est le palier 2 : à la fin du palier 1, une formation publiée n'est encore vue que dans l'aperçu.

## Les données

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

## Les fichiers téléversés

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

## Les liens et intégrations

- YouTube et Vimeo : reconnus par leur adresse, affichés dans leur lecteur.
- Une autre page : affichée dans un cadre isolé, en HTTPS seulement. Certains sites refusent d'être intégrés : la leçon propose alors « Ouvrir dans un nouvel onglet ».

## Les droits

| Action | Qui |
| --- | --- |
| Bibliothèque, formations, sections, leçons, téléversements, publication | Propriétaire, admin, créateur |
| Catégories et logiciels : lire | Tout membre |
| Lire une formation publiée | Palier 2 |

Un apprenant et une autre entreprise sont refusés sur tout le constructeur. Les fichiers ne sont lisibles que par des liens signés et courts.

## Les écrans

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

## Le découpage en cinq PR

| PR | Contenu |
| --- | --- |
| **1. Bibliothèque (PR 58 ajustée)** | La table `tutorial` à la place de `lesson` ; plus de publication d'un tuto seul ; les sous-catégories |
| **2. Formations et programme** | `course`, `course_section`, `lesson` ; la liste, la fiche, le programme avec glisser-déposer ; les leçons tuto, texte et lien ; les états |
| **3. Fichiers** | Les leçons vidéo téléversée, audio, PDF et documents ; les fichiers joints ; le stockage compté ; la conversion des documents |
| **4. Aperçu et publication** | L'aperçu « comme un apprenant » ; les contrôles avant publication ; dupliquer |
| **5. La conversation** | `build_course` et `publish_course`, avec leurs cartes de confirmation |

À chaque PR : les tests des droits, de l'isolation entre entreprises et de l'accès aux fichiers ; `phpunit`, `phpstan`, `phpcs`, la compilation du front et les traductions ; une note de ce qui reste. Aucune fusion sans « fusionne » et une CI verte.

## Ton test du palier

1. Tu crées une formation « Word pour l'équipe projet », avec deux sections.
2. Tu y mets un tuto de l'agent, une vidéo à toi, un PDF, un texte et un lien YouTube.
3. Tu changes l'ordre par glisser-déposer, puis tu regardes l'aperçu.
4. Tu la publies. Depuis la conversation, tu demandes une seconde formation à partir de trois tutos.

## Ce que le palier ne fait pas

L'espace de l'apprenant, les quiz, le déblocage progressif, les attributions, la communauté et la vente : ce sont les paliers 2 à 6.
