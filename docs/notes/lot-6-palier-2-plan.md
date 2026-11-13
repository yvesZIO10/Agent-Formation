# Lot 6, palier 2 : apprendre

Le palier 2 donne au salarié son espace d'apprentissage, sur le modèle de Coursera et d'Udemy : il trouve une formation publiée, la commence, la suit leçon par leçon, et reprend là où il s'était arrêté.

## Ce qui existe aujourd'hui

- Un apprenant ne voit presque rien : son menu n'a que l'accueil et son compte.
- Les vidéos (tutos et vidéos téléversées) ne sont lisibles que par les créateurs, les admins et le propriétaire. Un apprenant reçoit une erreur 404.
- « Voir comme un apprenant » (PR 62) montre déjà la page d'une formation et ses leçons, sans rien enregistrer. Le lecteur de cours partira de là.

## La nouvelle règle d'accès

C'est le point de sécurité du palier. **Un membre de l'entreprise lit les contenus d'une leçon** (vidéo, audio, PDF, ressources) **seulement si cette leçon appartient à une formation publiée de son entreprise.** Une formation en brouillon reste réservée aux créateurs. Une autre entreprise reçoit toujours une erreur 404.

Les tests couvrent chaque type de contenu, chaque rôle, une formation en brouillon, une formation archivée et une autre entreprise.

## Les tables

| Table | Contenu |
| --- | --- |
| `enrollment` | Une personne inscrite à une formation : début, dernière leçon ouverte, fin |
| `lesson_progress` | Pour une personne et une leçon : la position (à la seconde), le temps vu, le moment où la leçon est terminée |
| `lesson_note` | Une note personnelle, sur une leçon, avec un moment de la vidéo si elle en a un |

Ces trois tables sont rattachées à l'entreprise. Elles entrent dans le filtre d'isolation et dans l'effacement des données. Elles portent déjà ce dont le palier 4 aura besoin : le suivi, les attestations et les échéances.

## Les écrans de l'apprenant

| Écran | Contenu |
| --- | --- |
| **Accueil** | « Reprendre » sur la dernière leçon ouverte, les formations en cours avec leur avancement, les nouveautés du catalogue |
| **Catalogue** | Les formations publiées de l'entreprise : recherche, filtres par logiciel, catégorie, sous-catégorie, niveau et durée |
| **Page d'une formation** | La présentation, les objectifs, le programme et « Commencer » (ou « Reprendre ») |
| **Lecteur de cours** | Le contenu au centre ; le programme sur le côté, avec les coches ; « Leçon suivante » ; la reprise à la seconde ; les ressources ; les notes |
| **Mes formations** | Trois onglets : en cours, à faire, terminées |

- Le menu de l'apprenant gagne « Catalogue » et « Mes formations ».
- **Les créateurs et les admins apprennent aussi** : ils ont le même espace, en plus du leur.

## Les règles

- **S'inscrire** : « Commencer » inscrit la personne, sans validation. C'est décidé depuis le 11/11.
- **Une leçon est terminée** :
  - vidéo ou tuto : à 90 % vus (décidé) ;
  - audio : à 90 % écoutés ;
  - PDF, texte, lien et intégration : par un bouton « Marquer comme terminée ».
- **Une formation est terminée** quand toutes ses leçons le sont. L'attestation viendra au palier 4.
- **Une formation modifiée après sa publication** : l'apprenant voit tout de suite la nouvelle version. Une leçon ajoutée est à faire ; une leçon retirée sort de son avancement.
- **Une formation archivée** : ceux qui l'ont commencée la gardent et peuvent la finir. Elle sort du catalogue pour les autres.

## Le découpage en quatre PR

| PR | Contenu |
| --- | --- |
| **1. Catalogue et accès** | La règle d'accès et ses tests ; le catalogue ; la page d'une formation ; l'inscription |
| **2. Lecteur de cours** | Le lecteur ; l'avancement de chaque leçon ; la reprise à la seconde ; « Leçon suivante » ; les coches |
| **3. Accueil et Mes formations** | « Reprendre », les formations en cours, les nouveautés ; les trois onglets |
| **4. Notes personnelles** | Une note sur une leçon, au moment de la vidéo ; la liste des notes de la formation ; cliquer une note ramène à ce moment |

À chaque PR : les tests des droits, de l'isolation entre entreprises et de l'accès aux contenus ; `phpunit`, `phpstan`, `phpcs`, la compilation du front et les traductions ; une note de ce qui reste. Aucune fusion sans « fusionne » et une CI verte.

**Hors de ce palier** :
- les quiz et le déblocage progressif (palier 3) ;
- les échéances, les attributions et les attestations (palier 4) ;
- l'onglet Questions et les avis (palier 5) ;
- l'assistant des apprenants (lot 7).

## Ton test du palier

1. Tu invites un salarié de test, avec le rôle Apprenant.
2. Connecté avec ce compte, tu trouves la formation dans le catalogue et tu la commences.
3. Tu regardes la moitié d'une vidéo, tu fermes l'onglet, puis tu reviens : « Reprendre » te ramène à la bonne seconde.
4. Tu prends une note à un moment de la vidéo, puis tu termines la formation : elle passe dans « Terminées ».
5. Une formation en brouillon reste invisible pour ce salarié, et son adresse ne donne rien.
