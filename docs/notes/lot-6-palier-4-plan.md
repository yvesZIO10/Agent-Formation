# Lot 6, palier 4 : attribuer, suivre, attester

Le palier 4 fait de l'espace interne un vrai outil de formation d'entreprise. L'entreprise attribue des formations et des parcours, avec une échéance. Elle suit qui avance et qui est en retard. Les relances partent seules. Une attestation est délivrée à la fin.

Il remplit deux critères du brief :
- **Critère 8** : un parcours de 5 vidéos avec quiz est créé, attribué à une équipe et suivi par apprenant. Les relances partent avant l'échéance, et l'attestation est délivrée à la fin.
- **Critère 13** : depuis un seul fil de conversation, le créateur assemble un parcours et l'attribue à une équipe.

## Ce qui existe déjà

- **Les équipes** et leurs membres (tables `team` et `team_membership`). Il n'y a pas encore de responsable d'équipe : il est prévu au palier 7.
- **L'avancement** : `enrollment` (commencée, terminée), `lesson_progress`, `quiz_attempt`.
- **L'envoi d'e-mails** (Symfony Mailer, gabarits Twig), avec un faux transport dans les tests.
- **Une tâche qui tourne chaque minute** (`cron.php`). Une relance s'y ajoute en une ligne, sur le modèle du rappel d'abonnement qui expire.
- **La base d'une cloche de notifications** (`Notifications`), écrite mais pas branchée : ni table, ni route, ni icône.
- **Le rendu PDF** par le Chromium du media-worker, déjà utilisé pour le guide du tuto, avec le logo et les couleurs de l'entreprise.
- **Dans la conversation**, la liste des actions à confirmer prévoit déjà `assign_course`.

## Les décisions (14/11)

| Sujet | Décision |
| --- | --- |
| Obligatoire ou conseillé | **Obligatoire** : une échéance, des relances par e-mail, et le compte « en retard » au suivi. **Conseillé** : la formation apparaît dans « À faire », sans relance ni retard |
| Ordre d'un parcours | Une option du parcours, désactivée par défaut. Activée, la formation suivante porte un cadenas tant que la précédente n'est pas terminée |
| Attestations | Une par formation terminée, et une par parcours complet. Une page publique `/verifier/{code}` dit seulement : valide ou révoquée, le nom, la formation et la date |
| Relances | L'admin règle les jours : avant l'échéance, et après si l'apprenant est en retard. Il peut réécrire l'objet et le texte d'un modèle fourni, avec des champs (prénom, formation, échéance). Chaque envoi est historisé |

## Ce que je propose, à valider

- **Une attribution à une équipe ou à toute l'entreprise suit ses membres.** Une personne qui arrive ensuite dans l'équipe la reçoit, avec la même échéance. Une personne qui part la perd, mais son avancement est gardé.
- **Une attribution inscrit l'apprenant** : la formation passe dans « À faire », sans attendre qu'il clique sur « Commencer ».
- **Accorder un essai de plus**, promis au palier 3, se fait depuis le suivi : l'admin ou le créateur rouvre un quiz épuisé pour une personne.
- **Le responsable d'équipe** reste au palier 7. D'ici là, l'admin et le créateur attribuent et suivent.

## Le découpage en cinq PR

| PR | Contenu |
| --- | --- |
| **1. Les parcours** | Tables `learning_path` et `learning_path_item`. Construire un parcours (titre, description, formations dans l'ordre, option d'ordre imposé), le publier, l'archiver. Côté apprenant : la page du parcours, son avancement, les cadenas si l'ordre est imposé. Le parcours apparaît aussi au catalogue |
| **2. Les attributions et les notifications** | Table `assignment` : une formation ou un parcours, attribué à une personne, une équipe ou toute l'entreprise, avec une échéance, obligatoire ou conseillé. La page Attributions de l'admin. Côté apprenant : « À faire » avec les échéances, sur l'accueil et dans Mes formations. La cloche est branchée et notifie une attribution reçue. Dans la conversation, `build_path` et `assign_course` : l'attribution demande toujours un clic |
| **3. Le suivi** | Par formation, par parcours, par équipe et par personne : commencé, terminé, en retard, score aux quiz. Export CSV. « Accorder un essai de plus » sur un quiz épuisé. Dans la conversation, `who_is_late`, en lecture seule |
| **4. Les relances** | Tables `reminder_rule` (l'entreprise : les jours, l'objet, le texte) et `reminder_log` (chaque envoi). Une tâche dans le cron envoie les relances des attributions obligatoires, une seule fois par jour prévu et par personne. Une section Relances dans la page Entreprise, avec un aperçu de l'e-mail et l'historique. La cloche notifie aussi l'échéance qui approche |
| **5. Les attestations** | Tables `certificate` et `certificate_template`. L'attestation est délivrée quand la formation, ou le parcours complet, est terminée. PDF rendu par le media-worker, au logo et aux couleurs de l'entreprise. Un code de vérification et la page publique `/verifier/{code}`. « Mes attestations » côté apprenant. Côté entreprise : la liste et la révocation |

À chaque PR :
- les tests d'isolation entre entreprises, d'accès aux contenus, de confirmation dans la conversation, et de la page publique (elle ne doit rien montrer de plus) ;
- phpunit, phpstan, phpcs, la compilation du front et les traductions ;
- un essai réel à l'écran ;
- une note de ce qui reste.

Aucune fusion sans « fusionne » et une CI verte.

**Hors de ce palier :** le responsable d'équipe et les modèles d'attestation par défaut du super-admin (palier 7), l'attestation d'un acheteur extérieur (palier 6), la version du tuto sur l'attestation (C8).

## Ton test du palier

1. Tu crées un parcours de 5 tutos avec un quiz, l'ordre imposé, et tu l'attribues à une équipe, en obligatoire, avec une échéance à 2 jours.
2. Un membre de l'équipe voit le parcours dans « À faire », avec l'échéance, et la cloche le prévient.
3. Tu règles une relance à 1 jour avant l'échéance : l'e-mail part, et il apparaît dans l'historique.
4. Le membre termine le parcours : il obtient l'attestation, et son code se vérifie sur la page publique.
5. Dans le suivi, tu vois qui a terminé, qui est en retard, et tu exportes en CSV.
6. Dans un seul fil de conversation, tu assembles un parcours et tu l'attribues à une équipe : la carte de confirmation apparaît.
