# Lot 6, palier 5 : la communauté

Le palier 5 donne une voix aux apprenants. Une formation a ses annonces, ses avis et son forum de questions. Le créateur répond, l'apprenant est prévenu. Ce qui dérape se signale et se masque.

Le test du palier, tiré du backlog : un salarié pose une question, tu réponds, il est notifié.

## Ce qui existe déjà

- **Les notes personnelles** des apprenants (palier 2). Elles restent privées et ne changent pas.
- **La cloche** et ses notifications, et **les e-mails** à gabarit (palier 4).
- **L'éditeur de texte** des notes (Tiptap). Il servira aux questions, aux réponses et aux annonces.
- **Le lecteur de cours** et la page d'une formation. Ils accueillent des onglets.
- **Le suivi** et la page Entreprise. Les questions à traiter et la file de modération s'y ajoutent.

## Ce qui est décidé

- La communauté comprend quatre choses : les notes (déjà faites), les annonces, les avis et le forum.
- L'acheteur extérieur n'aura accès au forum et aux annonces que si le créateur les lui ouvre (palier 6). La modération par le super-admin vient au palier 7.

## Ce que je propose, à valider

**Validé le 15/11** : les avis après une leçon terminée ; la publication tout de suite, avec signalement et masquage ; tout inscrit répond ; un e-mail pour une annonce et pour la réponse retenue. Les autres lignes restent à confirmer.

| Sujet | Ma proposition |
| --- | --- |
| **Qui peut laisser un avis** | Une personne inscrite qui a terminé au moins une leçon. Une note de 1 à 5 étoiles, et un texte facultatif. Un seul avis par personne, qu'elle peut modifier ou retirer |
| **Les avis sont signés** | Le prénom et l'initiale du nom, entre collègues. Pas d'avis anonyme |
| **Modération des avis et du forum** | **Après publication** : un message paraît tout de suite. Chacun peut le signaler. Le créateur de la formation, l'admin et le propriétaire peuvent le masquer, puis le rétablir. Rien ne se supprime sans trace |
| **Qui répond aux questions** | Tout membre inscrit peut répondre. Le créateur, l'admin ou l'auteur de la question marque **la réponse retenue** |
| **Une question se rattache** | À la formation, et si on le souhaite à une leçon. Pour une vidéo, la question garde la seconde où on l'a posée, avec un lien qui y ramène |
| **Qui est prévenu** | **Cloche** : l'auteur de la question, à chaque réponse ; le créateur et les admins, à chaque nouvelle question. **E-mail** : seulement pour une réponse retenue et pour une annonce |
| **Les annonces** | Écrites par le créateur de la formation, l'admin ou le propriétaire. Envoyées à tous les inscrits, par la cloche et par un e-mail. Pas de réponse sous une annonce : les questions vont au forum |
| **La réponse du créateur à un avis** | Une seule réponse publique, sous l'avis, comme sur Udemy |
| **Dans la conversation** | `open_questions` (lecture seule) : « quelles questions attendent une réponse ? ». `post_announcement` publie une annonce, toujours après un clic sur sa carte |

## Le découpage en quatre PR

| PR | Contenu |
| --- | --- |
| **1. Les annonces** | Table `course_announcement`. Écrire, modifier et retirer une annonce depuis le constructeur de la formation. Côté apprenant : un onglet Annonces sur la page de la formation et dans le lecteur. La cloche et l'e-mail aux inscrits. Dans la conversation : `post_announcement`, avec un clic |
| **2. Les avis et les notes** | Table `course_review`. La note moyenne et le nombre d'avis sur les cartes du catalogue et sur la page de la formation, avec la répartition des étoiles. Laisser, modifier et retirer son avis. La réponse du créateur |
| **3. Le forum de questions** | Tables `course_question` et `course_answer`. Un onglet Questions dans le lecteur : poser une question, avec la leçon et la seconde ; répondre ; marquer la réponse retenue. Rechercher dans les questions de la formation. Côté entreprise : « Questions à traiter », celles sans réponse retenue, la plus ancienne d'abord. La cloche et l'e-mail. Dans la conversation : `open_questions` |
| **4. La modération** | Table `content_report` : signaler un avis, une question ou une réponse, avec un motif. La file « À modérer » de l'entreprise : masquer ou rétablir, avec qui, quand et pourquoi. Un message masqué disparaît pour tous, sauf pour son auteur, qui voit qu'il est masqué |

À chaque PR :
- les tests d'isolation entre entreprises, d'accès aux contenus (une formation non suivie ou d'une autre entreprise reste fermée), de confirmation dans la conversation, et des actions interdites (un apprenant ne masque pas, ne publie pas d'annonce) ;
- phpunit, phpstan, phpcs, la compilation du front et les traductions ;
- un essai réel à l'écran, en clair, en sombre et sur mobile ;
- une note de ce qui reste.

Aucune fusion sans « fusionne » et une CI verte.

**Le modèle de données laisse la place**, sans les construire :
- au signalement d'une étape de tuto « fausse, obsolète, pas claire » (C6), qui pourra réutiliser `content_report` ;
- à l'ouverture du forum aux acheteurs (palier 6), par un réglage de la formation ;
- à la modération par le super-admin (palier 7) ;
- aux questions sans réponse remontées au créateur par l'assistant des apprenants (lot 7).

## Ton test du palier

1. Tu publies une annonce sur une formation : chaque inscrit la voit, reçoit la cloche et l'e-mail.
2. Un salarié pose une question sur une leçon vidéo, à une seconde précise : elle apparaît dans tes « Questions à traiter ».
3. Tu réponds et tu marques la réponse retenue : il est prévenu, et le lien le ramène à la seconde de la vidéo.
4. Il laisse un avis de 4 étoiles : la note moyenne change sur le catalogue. Tu réponds à son avis.
5. Un autre salarié signale un message : il arrive dans « À modérer », tu le masques, puis tu le rétablis.
6. Dans un fil de conversation : « quelles questions attendent une réponse ? », puis une annonce publiée après un clic.
