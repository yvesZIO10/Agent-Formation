# Lot 6 : conception du système de gestion e-learning

**Version 2, du 11/11/2026 au soir.** Elle remplace la version du matin. À valider par le fondateur avant de reprendre le code.

**Le cap.** Un vrai système de gestion e-learning, du niveau d'Academy LMS, de Coursera ou d'Udemy, adapté à notre produit : des formations complètes construites et publiées par l'entreprise, un espace apprenant, tous les modules de gestion côté entreprise et côté super-admin, et une place de marché commune où les entreprises vendent leurs formations au public.

## 1. Deux espaces, à ne pas confondre

| | **L'espace interne de l'entreprise** | **La place de marché** |
| --- | --- | --- |
| Pour qui | Les salariés de l'entreprise | Le public : toute personne extérieure |
| Accès | Un siège, payé par l'entreprise dans son abonnement | L'achat d'une formation, à l'unité |
| Vitrine | Privée : le catalogue de l'entreprise, vu par ses seuls membres | Commune à toutes les entreprises qui vendent |
| Ce qu'on y trouve | Toutes les formations publiées en interne | Les seules formations que l'entreprise met en vente |

**L'interne offre plus que l'achat à l'unité**, pour que l'entreprise prenne des sièges pour ses salariés :

| | Salarié (siège) | Acheteur extérieur |
| --- | --- | --- |
| Suivre la formation, quiz, attestation | Oui | Oui |
| Notes personnelles, avis | Oui | Oui |
| Tout le catalogue de l'entreprise | Oui | Non : ce qu'il a acheté |
| Parcours, attribution, échéances, relances | Oui | Non |
| Suivi par l'entreprise, par équipe et par personne | Oui | Non |
| Forum de questions et annonces de la formation | Oui | À trancher (question 3) |
| Assistant des apprenants (lot 7) | Oui | Non |

## 2. Ce qui est à nous

- **Le tuto fait par l'agent** est un type de leçon que personne d'autre n'a : la vidéo à chapitres, la voix off, les sous-titres, le guide pas à pas. Il reste à jour quand le logiciel change (lot 8).
- **Tout se fait aussi depuis la conversation** : assembler une formation, écrire un quiz, attribuer, demander qui est en retard.
- **L'isolation entre entreprises** ne bouge pas : seule une formation mise en vente sort de son entreprise, et seulement vers ses acheteurs.

## 3. Le vocabulaire

| Terme | Ce que c'est |
| --- | --- |
| **Formation** | Ce qu'on construit, publie, attribue et vend : des sections, des leçons et des quiz |
| **Section** | Un chapitre de la formation |
| **Leçon** | Un élément à suivre, d'un type donné (voir section 4) |
| **Parcours** | Une suite ordonnée de formations, en interne seulement |
| **Tuto** | Ce que l'agent produit. Il se range dans la Bibliothèque et s'ajoute à une formation comme leçon |

## 4. Le constructeur de formations

- **La fiche** : titre, sous-titre, description, objectifs, prérequis, niveau, langue, image, vidéo de présentation, logiciel, catégorie et sous-catégorie.
- **Le programme** : des sections et des leçons, ordonnées par glisser-déposer. Dupliquer une formation.
- **Les types de leçons** :

| Type | Détail |
| --- | --- |
| Tuto de l'agent | Choisi dans la Bibliothèque |
| Vidéo téléversée | Préparée et protégée comme nos tutos ; compte dans le stockage |
| Audio | Lecteur dans la page |
| PDF et documents | Aperçu dans la page ; Word, Excel et PowerPoint convertis pour l'aperçu |
| Texte rédigé | Écrit dans l'éditeur : titres, listes, images |
| Lien ou intégration | YouTube, Vimeo, ou une page externe par son adresse |
| Quiz | Voir section 5 |
| Fichiers joints | Des ressources à télécharger, sur toute leçon |

- **Les règles** : déblocage progressif (une leçon s'ouvre quand la précédente est terminée, ou son quiz réussi) ; leçon en aperçu libre, pour la place de marché.
- **Les états** : brouillon, publiée, archivée. Publier montre la formation aux salariés. La mettre en vente est une décision à part (section 8).
- **L'aperçu** « comme un apprenant ».

## 5. Les quiz

- Écrits par l'IA depuis le contenu de la leçon, puis modifiables ; ou écrits à la main.
- Types de questions : choix unique, choix multiple, vrai ou faux, texte à trous.
- Par quiz : le seuil de réussite (80 % par défaut), un chronomètre en option, un nombre d'essais limité en option (illimité par défaut).
- La correction expliquée après chaque essai.

## 6. Côté apprenant (salarié)

| Écran | Contenu |
| --- | --- |
| Accueil | « Reprendre » ; ses formations en cours ; ses échéances ; les nouveautés |
| Catalogue de l'entreprise | Recherche, filtres par logiciel, catégorie, sous-catégorie, niveau et durée |
| Page d'une formation | Présentation, objectifs, programme, note moyenne et avis, « Commencer » |
| Lecteur de cours | Le contenu au centre, le programme sur le côté avec les coches, « Leçon suivante », reprise à la seconde, notes personnelles, ressources, onglet Questions |
| Quiz | Une question à la fois, chronomètre, résultat, correction, nouvel essai |
| Mes formations | En cours, à faire, terminées |
| Mes attestations | Le PDF, avec un code de vérification |
| Notifications | Attribution, échéance, annonce, réponse à une question |
| Profil | Nom, langue, préférences |

Une formation ouverte au catalogue sans attribution inscrit le salarié. Une leçon vidéo est terminée à 90 %.

## 7. Côté entreprise (créateur, admin, responsable d'équipe)

| Module | Contenu |
| --- | --- |
| Bibliothèque | Les tutos de l'agent et les fichiers téléversés, prêts à entrer dans une formation |
| Formations | Le constructeur (section 4) |
| Parcours | Des formations dans un ordre |
| Quiz | L'éditeur (section 5) |
| Catégories | Catégories et sous-catégories, logiciels |
| Attributions | À une personne, une équipe ou toute l'entreprise ; échéance ; obligatoire ou conseillée |
| Suivi | Par formation, parcours, équipe et personne ; export CSV |
| Relances | Jours choisis par l'admin, modèles d'e-mail, historique |
| Attestations | Le modèle de l'entreprise, la liste, révoquer |
| Communauté | Les annonces d'une formation ; les questions à traiter ; la modération des avis |
| Vente | Mettre une formation en vente, son prix, ses coupons ; les ventes et les revenus ; les reversements |
| Apparence | Logo, couleurs, mot d'accueil |
| Rôles | Responsable d'équipe : suit et attribue pour ses équipes |

## 8. La place de marché

**Décisions du fondateur (11/11)**
- **La plateforme encaisse**, puis reverse à l'entreprise.
- **La plateforme prend une commission** sur chaque vente.
- **L'acheteur extérieur est hors sièges** : il a un compte d'acheteur, pas une place dans l'entreprise.
- **Une place de marché commune** à toutes les entreprises ; la vitrine interne de chacune reste privée.

**Ce qu'elle contient**
- **Côté public** : la page d'accueil, la recherche, les catégories, la page d'une formation (présentation, programme, leçons en aperçu, avis, vendeur), le panier, le paiement, « Mes achats », le lecteur de cours et l'attestation.
- **Côté entreprise** : la mise en vente (prix, coupons), le tableau des ventes, les revenus nets de commission, les reversements.
- **Côté super-admin** : la validation d'une formation avant sa mise en vente, le taux de commission, les reversements à faire, les remboursements, la modération.
- **Le paiement** passe par Paystack, déjà en place pour les abonnements.

**Ce que la vente change au cloisonnement.** Une formation en vente est lisible par ses acheteurs, qui ne sont pas membres de l'entreprise. C'est une nouvelle porte dans l'isolation : elle aura sa propre règle d'accès et ses propres tests.

## 9. Côté super-admin

| Module | Contenu |
| --- | --- |
| Tableau de bord | Par entreprise : formations, apprenants actifs, formations terminées, ventes |
| Place de marché | Formations à valider, commission, reversements, remboursements, litiges |
| Modération | Avis, questions et formations signalés |
| Modèles par défaut | E-mails et attestation |
| Catégories de la place de marché | Communes à toutes les entreprises |
| Support | Voir une entreprise en lecture seule ; tout est journalisé |

## 10. Le modèle de données

- **Contenu** : `Software`, `Category` (avec parent), `Course`, `CourseSection`, `Lesson` (type, contenu, règles), `LessonResource`.
- **Quiz** : `Quiz`, `Question`, `QuizAttempt`.
- **Suivi** : `Enrollment`, `LessonProgress`, `Certificate`, `CertificateTemplate`.
- **Interne** : `LearningPath`, `LearningPathItem`, `Assignment`, `ReminderRule`, `ReminderLog`.
- **Communauté** : `LessonNote`, `Announcement`, `CourseReview`, `CourseQuestion`, `CourseAnswer`.
- **Vente** : `Listing` (formation en vente, prix, état de validation), `Coupon`, `Purchase`, `Payout`, `MarketCategory`.

**Sur la PR 58, déjà ouverte.** Sa table `lesson` porte l'état de publication d'un tuto. Dans cette conception, c'est la formation qui se publie : la table devient le rangement des tutos dans la Bibliothèque, et la leçon d'une formation est une nouvelle table. Je l'ajusterai avant de fusionner.

L'architecture laisse la place, sans les construire, à l'onboarding automatique (C3), la traduction (C5), les statistiques par étape (C6), la traçabilité d'audit (C8), l'export SCORM (lot 9) et l'assistant des apprenants (lot 7).

## 11. Les paliers

Ce périmètre vaut plusieurs lots du plan d'origine. Je propose sept paliers, chacun utilisable et testé par toi avant le suivant.

| Palier | Ce qui est livré | Ton test |
| --- | --- | --- |
| **1. Construire et publier** | Bibliothèque ; constructeur de formations avec sections ; leçons tuto, vidéo téléversée, audio, PDF et documents, texte, lien ; catégories et sous-catégories ; publication | Tu construis une formation de 5 leçons de types différents et tu la publies |
| **2. Apprendre** | Accueil de l'apprenant ; catalogue ; page d'une formation ; lecteur de cours ; avancement ; reprise ; notes personnelles | En salarié, tu suis la formation et tu reprends où tu t'étais arrêté |
| **3. Quiz et règles** | Quiz écrit par l'IA et éditeur ; chronomètre ; essais limités ; déblocage progressif ; outils de la conversation | Une leçon ne s'ouvre qu'après un quiz réussi |
| **4. Attribuer, suivre, attester** | Attributions ; parcours ; suivi et export ; relances réglables ; notifications ; attestations | Tu attribues à une équipe, une relance part, tu obtiens l'attestation |
| **5. Communauté** | Annonces ; avis et notes ; forum de questions ; modération | Un salarié pose une question, tu réponds, il est notifié |
| **6. Place de marché** | Mise en vente ; vitrine publique ; panier et paiement ; compte acheteur ; commission ; reversements ; validation par le super-admin | Tu vends une formation à un compte extérieur, et le reversement apparaît |
| **7. Super-admin et finitions** | Tableau de bord ; modération ; modèles par défaut ; responsable d'équipe ; apparence | Tu modères un avis et tu changes le modèle d'attestation |

Les critères 8 et 13 du brief sont atteints à la fin du palier 4. À chaque palier : les tests d'isolation, d'accès aux contenus, de confirmation dans la conversation, et une note de ce qui reste.

## 12. Décisions déjà prises

- Bouton « Publier » ; un salarié voit tout le catalogue de son entreprise.
- Quiz : seuil de 80 % par défaut, réglable ; chronomètre et essais limités en option, par quiz.
- Relances réglables par l'admin de l'entreprise.
- Rôle de responsable d'équipe.
- Aucune fonction de la section 13 du brief dans ce lot.
- Aucune limite par plan sur les formations ou les apprenants : seuls les sièges comptent.
- Une leçon vidéo est terminée à 90 %.
- Communauté : notes, annonces, avis, forum.
- Vente : la plateforme encaisse et reverse, avec une commission ; acheteur hors sièges ; place de marché commune.

## 13. Questions à trancher

1. **Le taux de commission** et le rythme des reversements (par exemple 20 %, reversés chaque mois). Réglables dans le super-admin : il me faut seulement les valeurs de départ, ou je mets des valeurs provisoires.
2. **La validation avant la vente** : une formation mise en vente passe-t-elle par une validation du super-admin (ma proposition), ou part-elle en ligne tout de suite ?
3. **L'acheteur et la communauté** : un acheteur extérieur peut-il poser des questions sur le forum de la formation et lire les annonces, ou est-ce réservé aux salariés ?
4. **Les remboursements** : y a-t-il un délai de remboursement pour l'acheteur (par exemple 14 jours), ou aucune vente n'est remboursable ?
5. **La Bibliothèque de la PR 58** : je l'ajuste au constructeur de formations avant de la fusionner (ma proposition), ou je la fusionne telle quelle et je l'ajuste ensuite ?

## Sources

- [Academy LMS](https://codecanyon.net/item/academy-course-based-learning-management-system/22703468)
- [Udemy Business : attribuer des cours](https://business-support.udemy.com/hc/articles/115005251247)
- [Udemy Business : parcours d'apprentissage](https://business-support.udemy.com/hc/sections/4419761940887)
- [Coursera for Business](https://www.coursera.org/business/)
