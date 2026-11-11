# Lot 6 : conception de l'application e-learning

**Validé par le fondateur le 11/11/2026**, avec les sept réponses de la section 9. Rien ici n'est encore construit.

**Le cap, fixé le 11/11/2026.** Une vraie application e-learning, et non un à-peu-près : un espace apprenant du niveau de Coursera ou d'Udemy, adapté à notre produit, avec tous les modules de gestion du côté de l'admin du client et du côté du super-admin de l'application.

## 1. Ce qu'on reprend de Coursera et d'Udemy, et ce qui est à nous

**Ce qu'on reprend**
- **L'accueil de l'apprenant** : « Reprendre » en premier, puis ses formations en cours, celles qui ont une échéance, puis des suggestions.
- **Le catalogue** : recherche, filtres, cartes avec image, durée et nombre de leçons.
- **La page de présentation d'une formation** : ce qu'on y apprend, le programme leçon par leçon, la durée, le bouton « Commencer ».
- **Le lecteur de cours** : la vidéo au centre, le programme sur le côté avec une coche par leçon, et la leçon suivante qui s'enchaîne.
- **Les parcours** (les « learning paths » d'Udemy Business) : plusieurs formations dans un ordre, attribuées à des personnes ou à des groupes, avec une échéance en option.
- **L'attribution à une personne, à un groupe ou à toute l'entreprise**, comme dans Udemy Business.
- **Les tableaux de suivi** : par formation, par parcours, par groupe, avec un export.
- **Les attestations** de fin de formation.
- **Des responsables de groupe** : un chef d'équipe suit et attribue pour son équipe seulement (les « group admins » d'Udemy Business).

**Ce qui est à nous**
- **Le contenu vient de nos tutos.** Une leçon est un tuto fait par l'agent : sa vidéo à chapitres, sa voix off, ses sous-titres, son guide pas à pas. Personne ne téléverse de vidéo.
- **Tout se fait aussi depuis la conversation** : assembler une formation, écrire un quiz, attribuer, demander qui est en retard.
- **Le contenu reste à jour** : quand un tuto est refait (lot 8), la formation suit, et l'attestation dit sur quelle version la personne a été formée.
- **Pas de place de marché.** Chaque entreprise ne voit que ses propres formations. Il n'y a ni vente de cours, ni notes publiques, ni formateurs externes.

**Ce qu'on ne reprend pas** : les cours payants à l'unité, les avis publics, les forums, les diplômes, les devoirs notés par des pairs, les compétences mesurées et comparées entre entreprises (le « skills benchmarking » de Coursera).

## 2. Le vocabulaire

Trois niveaux, comme Udemy Business (leçon, cours, parcours) :

| Terme | Ce que c'est | Exemple |
| --- | --- | --- |
| **Tuto** | Ce que l'agent produit : une vidéo, son guide, ses sous-titres. Il devient une **leçon** une fois publié | « Créer un tableau dans Word » |
| **Formation** | Une suite ordonnée de leçons et de quiz, rangée en sections | « Word pour l'équipe projet » |
| **Parcours** | Une suite ordonnée de formations, pour un métier ou une arrivée | « Arrivée d'un comptable » |

Le brief ne nomme que le « parcours » (une liste de vidéos, de guides et de quiz). Le niveau « formation » s'y ajoute (décision 1).

## 3. Côté apprenant

| Écran | Ce qu'il contient |
| --- | --- |
| **Accueil** | « Reprendre » là où il s'est arrêté ; ses formations en cours avec leur avancement ; ses échéances, la plus proche d'abord ; ce qui vient d'être publié |
| **Catalogue** | Tout ce qui est publié dans son entreprise : recherche, filtres par logiciel, par catégorie et par durée ; onglets Formations, Parcours et Tutos seuls |
| **Page d'une formation** | Titre, image, logiciel, durée, objectifs, programme par section ; « Commencer » ou « Reprendre » ; l'échéance si elle est attribuée |
| **Lecteur de cours** | La vidéo avec ses chapitres et ses sous-titres ; le programme sur le côté ; le guide pas à pas sous la vidéo ; « Leçon suivante » ; la reprise à la seconde près |
| **Quiz** | Une question à la fois ; le résultat avec le seuil ; la correction expliquée ; « Réessayer » |
| **Page d'un parcours** | Les formations dans l'ordre, l'avancement global, l'échéance |
| **Mes formations** | En cours, à faire (attribuées), terminées |
| **Mes attestations** | La liste, le PDF, un lien de vérification |
| **Mon profil** | Nom, langue, préférences de notification |
| **Notifications** | Une attribution, une échéance qui approche, une formation mise à jour |

L'apprenant ne voit jamais la conversation du créateur, les postes, ni l'abonnement. Il voit tout le catalogue publié de son entreprise (décision du 11/11).

## 4. Côté entreprise : créateur, admin et responsable d'équipe

| Module | Ce qu'il contient |
| --- | --- |
| **Bibliothèque** | Tous les tutos de l'entreprise, avec leur état : brouillon, publié, archivé. « Publier » fait d'un tuto une leçon. Logiciel, catégorie, description, image |
| **Formations** | Créer, ordonner par glisser-déposer, ranger en sections, ajouter un quiz après une leçon. États brouillon, publiée, archivée. Aperçu « comme un apprenant ». Dupliquer |
| **Parcours** | Ordonner des formations ; état et aperçu comme pour une formation |
| **Quiz** | Écrit par l'IA depuis le scénario du tuto ; éditeur de questions (choix unique, choix multiple, vrai ou faux) ; explication par réponse ; seuil de 80 % réglable ; essais illimités |
| **Attributions** | À une personne, à une équipe ou à toute l'entreprise ; échéance en option ; obligatoire ou conseillée ; retirer une attribution |
| **Suivi** | Par formation, par parcours, par équipe, par personne : inscrits, en cours, terminés, en retard, note des quiz, temps passé ; filtres ; export CSV |
| **Relances** | Les jours de relance choisis par l'admin ; les modèles d'e-mail ; l'historique de ce qui est parti ; « Relancer maintenant » |
| **Attestations** | Le modèle (logo, couleurs, signataire) ; la liste des attestations délivrées ; révoquer |
| **Catégories et logiciels** | Les rubriques du catalogue de l'entreprise |
| **Apparence** | Le logo et les couleurs de l'espace apprenant, un mot d'accueil |
| **Liens de partage** | Le lien d'un tuto seul : désactivable, mot de passe et date de fin en option, nombre de vues |
| **Rôles** | Un **responsable d'équipe** suit et attribue pour ses équipes seulement (nouveau, décision 3) |

**Dans la conversation** : `build_course`, `generate_quiz`, `assign_course` et `get_progress`, ceux du brief. Chaque action qui touche des personnes (attribuer, relancer, publier) passe par une carte de confirmation, comme aujourd'hui.

## 5. Côté super-admin de l'application

| Module | Ce qu'il contient |
| --- | --- |
| **Tableau de bord e-learning** | Par entreprise : formations publiées, apprenants actifs, formations terminées, attestations |
| **Modèles par défaut** | Les e-mails (attribution, relance, félicitations) et l'attestation, que chaque entreprise peut reprendre |
| **Catégories par défaut** | Les rubriques proposées à une nouvelle entreprise |
| **Support** | Voir les formations d'une entreprise en lecture seule ; désactiver un lien de partage ; tout est journalisé |
| **Réglages** | Le modèle de l'IA pour les quiz, les plafonds d'envoi d'e-mails |

## 6. Le modèle de données

En reprenant les noms du brief (section 9), complétés :

- **Catalogue** : `Software` (logiciel), `Category`, `Lesson` (un tuto publié : il pointe la version du scénario et la vidéo).
- **Formation** : `Course`, `CourseSection`, `CourseItem` (une leçon ou un quiz, avec son rang).
- **Parcours** : `LearningPath`, `LearningPathItem`.
- **Quiz** : `Quiz`, `Question`, `QuizAttempt`.
- **Attribution et suivi** : `Assignment` (formation ou parcours, vers une personne, une équipe ou l'entreprise, avec échéance), `Enrollment` (une personne dans une formation), `Progress` (par élément, avec la position de reprise).
- **Attestation** : `Certificate` (avec la version du contenu, pour C8), `CertificateTemplate`.
- **Relances** : `ReminderRule`, `ReminderLog`.
- **Partage** : `ShareLink`.

Chaque table porte l'entreprise et passe par le filtre d'isolation existant. L'architecture laisse la place, sans les construire, à : l'onboarding automatique (C3), la traduction (C5), les retours et statistiques par étape (C6), la traçabilité d'audit (C8), l'export SCORM (lot 9) et l'assistant des apprenants (lot 7).

## 7. Les paliers de livraison

Une application de ce niveau dépasse les 3 à 5 semaines prévues au plan pour le lot 6. Je propose cinq paliers, chacun utilisable et testé par toi avant le suivant. Chaque palier compte plusieurs PR.

| Palier | Ce qui est livré | Ton test |
| --- | --- | --- |
| **1. Publier et apprendre** | Bibliothèque et bouton « Publier » ; logiciels et catégories ; catalogue ; page et lecteur d'un tuto côté apprenant ; accueil apprenant ; reprise de lecture | Tu publies deux tutos. En salarié, tu les trouves au catalogue et tu les regardes |
| **2. Formations et quiz** | Éditeur de formation avec sections ; quiz écrit par l'IA et éditeur ; lecteur de cours avec programme ; avancement ; `build_course` et `generate_quiz` | Depuis la conversation, tu assembles une formation de 5 leçons avec quiz. En salarié, tu la suis |
| **3. Attribuer et suivre** | Attributions avec échéance ; « Mes formations » ; tableaux de suivi ; export CSV ; relances réglables ; notifications ; `assign_course` et `get_progress` | Tu attribues à une équipe, tu vois l'avancement, une relance part avant l'échéance |
| **4. Attestations, parcours et partage** | Attestation PDF avec version et lien de vérification ; modèle par entreprise ; parcours ; liens de partage | Tu obtiens l'attestation en salarié ; un lien désactivé est refusé |
| **5. Super-admin et finitions** | Tableau de bord e-learning ; modèles par défaut ; responsable d'équipe ; apparence de l'espace apprenant | Tu changes le modèle d'attestation par défaut, et un responsable d'équipe ne voit que son équipe |

Les critères 8 et 13 du brief sont atteints à la fin du palier 4.

À chaque palier : les tests d'isolation entre entreprises, l'accès aux vidéos, les confirmations de la conversation, et une note de ce qui reste.

## 8. Ce que le code offre déjà

- Les équipes, les invitations et le rôle Apprenant existent, avec le siège Apprenant à petit prix.
- Le lecteur vidéo, les chapitres, les sous-titres et le guide pas à pas existent, pour le créateur.
- La conversation, ses outils et ses cartes de confirmation existent.
- Les tâches planifiées et l'envoi d'e-mails existent.
- Il n'y a encore ni publication, ni catalogue, ni logiciel déclaré, ni espace apprenant : un apprenant connecté ne voit aujourd'hui presque rien.

## 9. Décisions du fondateur (11/11/2026)

1. **Trois niveaux** : tuto, formation, parcours.
2. **Catalogue libre** : un apprenant qui ouvre une formation sans attribution est inscrit et suivi comme les autres, avec attestation à la fin.
3. **Responsable d'équipe** : le rôle est ajouté, au palier 5. Il suit et attribue pour ses équipes seulement.
4. **Section 13** : aucune fonction (C3, C5, C6, C8) n'entre dans ce lot. L'architecture les accueille.
5. **Limites par plan** : aucune sur les formations ni sur les apprenants. Seuls les sièges comptent.
6. **Fin d'une leçon** : la vidéo vue à 90 %.
7. **Laissés de côté** : les avis, les forums et les notes des apprenants.

## 10. Révision du 11/11 au soir : un vrai système de gestion e-learning

Après l'essai de la Bibliothèque, le fondateur a précisé sa vision, avec Academy LMS comme référence. **Cette section l'emporte sur les sections 1 à 9 là où elles se contredisent. Le document est à réécrire sur cette base avant de reprendre le code.**

- **La formation d'abord.** Le créateur construit une formation complète (sections, leçons, quiz) et la publie comme un tout. Le tuto de l'agent devient un type de leçon parmi d'autres.
- **Tous les types de leçons habituels** : tuto de l'agent, vidéo téléversée, audio, PDF et documents, texte rédigé, lien ou intégration (YouTube, Vimeo, page externe).
- **La vente au public aussi** : une entreprise peut vendre ses formations à des personnes extérieures (prix, panier, paiement, coupons). Cela sort du brief, qui ne prévoit que la formation interne, et revient sur « pas de place de marché » (section 1).
- **La communauté** : notes de l'apprenant, annonces, avis et notes, forum de questions. Cela revient sur la décision 7.
- **Les règles** : déblocage progressif des leçons, quiz chronométré, nombre d'essais limité par quiz (réglage par quiz), sous-catégories.

**Questions ouvertes par la vente au public, à trancher avant la réécriture**
- Qui encaisse : la plateforme, qui reverse à l'entreprise, ou l'entreprise avec son propre compte de paiement ?
- La plateforme prend-elle une commission sur chaque vente ?
- Un acheteur extérieur a-t-il un compte sur la plateforme, et occupe-t-il un siège Apprenant ?
- Y a-t-il une vitrine publique par entreprise, ou une place de marché commune à toutes ?

## Sources

- [Udemy Business : attribuer des cours](https://business-support.udemy.com/hc/articles/115005251247)
- [Udemy Business : parcours d'apprentissage](https://business-support.udemy.com/hc/sections/4419761940887)
- [Udemy Business : fonctions](https://www.g2.com/products/udemy-business/features)
- [Coursera for Business](https://www.coursera.org/business/)
- [Coursera for Business : fonctions](https://www.g2.com/products/coursera-for-business/features)
- [Coursera : tableaux de bord des compétences](https://blog.coursera.org/coursera-for-business-releases-skills-development-dashboards-to-measure-learning-outcomes)
