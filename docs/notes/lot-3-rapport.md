# Lot 3 : rapport sur la conversation du créateur

Travail commencé le 06/11/2026.

Le fondateur a d'abord voulu reprendre tout le module de chat d'Avatawork. Mesuré, le module avec ses dépendances représente 26 modules sur 30, soit 3 465 fichiers sur 3 675 (94 % d'Avatawork). Ces modules attendent leurs propres comptes, entreprises et facturation, que le lot 1 a réécrits.

Décision : construire sur notre socle en s'inspirant d'Avatawork. On reprend le flux SSE, la boucle d'outils, la pause d'un tour sur une carte et la reprise des missions par `Last-Event-ID`, réécrits dans le module `Conversation`.

## Étape 1 : le moteur du fil

Le code est dans `web/src/Conversation/`, plus cinq routes sous `/api/workspaces/{id}/conversations`. Les consignes de l'agent vivent dans `web/resources/prompts/createur.md`.

**Le fil**
- Un fil appartient à un créateur, dans une entreprise. Personne d'autre ne le lit ni n'y répond, pas même le propriétaire de l'entreprise : il reçoit une 404.
- Le fil d'une demande, prévu par le brief, a sa colonne mais n'est pas construit.

**La réponse de Claude**
- Claude, `claude-sonnet-5-5` par défaut et réglable par `conversation.model`, passe par le relais de la plateforme, qui garde la clé, en mode flux.
- Le tour tourne **après** la réponse HTTP (`fastcgi_finish_request`). Chaque événement est écrit en base au fil de l'eau : texte, appel d'outil, confirmation, résultat, fin.
- La page ne fait que lire ces événements, en SSE, depuis `Last-Event-ID`. Fermer l'onglet n'arrête donc rien. Dans Avatawork, une déconnexion annulait la réponse.

**Les outils et la confirmation**
- La liste des actions à confirmer est fixée dans le code : `ConversationToolbox::CONFIRMED`. Elle contient valider, enregistrer, publier, attribuer et envoyer aux salariés.
- Un appel de cette liste met le tour en pause. Seul le clic du créateur sur la carte le lance.
- Un message tapé à la place du clic annule l'appel, même s'il dit « oui ».
- Chaque appel d'outil est journalisé dans le journal d'audit.

**Le reste**
- Un seul tour à la fois par fil. Un tour mort avec son processus libère le fil au bout de 6 minutes.
- Sans abonnement actif, on lit ses fils mais on ne parle plus à Claude.

**Vérifié**

Tests automatiques : 1 040 au vert, dont 9 nouveaux sur le fil, plus `phpstan` et `phpcs` sans erreur. Les 9 nouveaux tests couvrent :
- la réponse en flux, gardée sans aucun onglet ouvert ;
- la reprise sans perte ni doublon ;
- la carte qui attend le clic, un seul clic pour un seul enregistrement ;
- le « oui » tapé qui ne confirme rien ;
- le propriétaire et l'administrateur, qui ne voient ni ne cliquent rien ;
- l'outil sans confirmation, journalisé ;
- le tour unique ;
- la réponse coupée ;
- l'absence d'abonnement.

Les six nouvelles routes sont aussi dans le test d'isolation entre entreprises.

Essai réel sur la plateforme locale, à travers nginx et PHP-FPM, avec le vrai Claude :
- l'envoi rend la main en 0,33 s et le texte arrive au fil de l'écriture ;
- onglet fermé 2 s après le début d'une réponse de 152 mots, Claude a fini côté serveur, et la reprise a tout relu depuis l'événement 10, sans doublon ni trou.

**Changé hors du module**
- `pm.max_children` passe de 5 à 24 dans le `Dockerfile`, puisqu'un tour garde son processus après la réponse et qu'un fil ouvert en tient un pour ses événements.
- Le relais Claude gagne `stream()`.
- Le faux Claude des tests sait répondre en flux.

**Reste à faire ou ouvert**
- Aucun outil réel n'est branché : ils arrivent à l'étape 3. Le moteur est vérifié avec des outils de test.
- Pas d'interface : étape 2.
- **Les tokens sont comptés par message, mais rien ne plafonne la dépense d'une entreprise.** Il faudra un quota ou les crédits.
- Un processus par tour en cours : une file et des workers quand beaucoup de créateurs parleront en même temps.
- Pour l'essai réel, j'ai donné un abonnement à l'entreprise d'essai locale « Essai Appairage », en base, en copiant celui de l'entreprise du fondateur.
