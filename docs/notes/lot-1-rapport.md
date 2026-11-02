# Lot 1 : rapport sur le socle SaaS

Travail du 01/11/2026, sur quatre Pull Requests empilées : #3 extraction, #4 entreprises, #5 abonnement, #6 écrans.

## Résultat

**Le parcours du test client passe de bout en bout dans un vrai navigateur, contre un faux serveur Paystack. Il n'a encore jamais touché le vrai Paystack.** Le lot n'est pas clos : il attend le test du fondateur.

Dernière vérification, faite sur un clone vierge indépendamment des agents :

| Contrôle | Résultat |
| --- | --- |
| Démarrage par `first-start.sh`, sans `.env` | 114 s, images de base déjà présentes et cache Docker en place |
| phpunit sur MySQL réel | 827 tests, 3 924 assertions, tous réussis |
| Parcours Playwright | 2 sur 2, ordinateur et téléphone, 1,4 min |
| Erreur fatale dans le journal | Aucune |

Le temps mesuré par le robot, 10 à 11 s jusqu'à la 15e invitation, ne dit rien du temps d'un humain.

Le nombre d'assertions a baissé de 4 050 à 3 924 à la dernière étape : les pages Twig retirées et leurs tests ont disparu, et un test des palettes de couleurs a été retiré avec ces palettes. Les routes d'API qui les remplacent sont dans le test d'isolation.

## Ce qui est livré

- Socle réduit, sous PHP 8.5.12 et MySQL 8.4, une seule migration de départ.
- Filtre SQL par entreprise, fermé par défaut. Toute route nouvelle doit être classée, sinon le test d'isolation échoue.
- Quatre rôles, équipes, invitations à jeton haché, expiration à 7 jours et usage unique.
- Paystack natif en XOF, droits calculés depuis `paid_until`, quotas atomiques.
- Écrans React en français, garde de production sur le SMTP, CI, parcours automatique.

## Ce qui n'est pas vérifié

- Vrai Paystack : page de paiement, carte, webhook réel, montant XOF encaissé.
- Mobile money : aucune donnée de test trouvée pour la Côte d'Ivoire. À confirmer avec Paystack.
- En local, un webhook du vrai Paystack ne peut pas atteindre le poste. Le paiement passe par le retour et l'API de vérification ; les renouvellements et le webhook réel demandent une adresse publique.
- Vrai SMTP, reCAPTCHA, boutons SSO.
- Écrits sans être cliqués : transfert de propriété, suppression d'entreprise ou de compte, quitter l'entreprise, changement d'adresse ou de mot de passe, langue, export, impression du reçu, changement de plan pendant un abonnement, paiement refusé.
- Deux acceptations simultanées d'une même invitation : verrou écrit, pas éprouvé.
- Temps de téléchargement des images sur une machine vraiment neuve.

## Constats du test client du 02/11/2026

- Paiement réel non abouti, à reprendre : Wave répond « URL scheme not permitted », cause probable l'adresse de retour en `http://127.0.0.1`, non prouvée. Orange répond « Payment refused, period over », cause inconnue. La page ne propose ni carte ni mention de test. La suite du test s'est faite en local avec le plan Equipe à 0 F : le parcours payant reste à éprouver.
- Corrigé : un invité dont l'adresse est refusée par le filtre d'adresses jetables, comme `example.com`, ne pouvait pas créer son compte.
- Reste faux : à l'inscription classique, une adresse jetable reçoit le message « un compte existe déjà ».
- Anglais vu dans le Chrome du fondateur sur la page d'invitation, français dans le navigateur de l'application. Cause inconnue.
- À la création du super-admin, l'e-mail de bienvenue échoue sur une erreur Twig, sans effet sur le démarrage.

## Décisions à valider

1. Prix et quotas des trois plans : valeurs inventées, marquées `PROVISOIRE`.
2. Facturation, suppression et transfert réservés au propriétaire. Seul le propriétaire nomme un admin.
3. Sans droit actif : aucun nouveau membre, aucun quota consommé, lecture conservée, paiement possible.
4. Carte débitée 1 jour avant l'échéance, 3 essais. Rappel mobile money à 7 jours.
5. Jours restants perdus en changeant de plan, sans prorata.
6. Le lien d'invitation vaut preuve de l'adresse pour un compte créé par ce lien.
7. Un apprenant ne voit plus la liste de ses collègues.
8. Pas d'écran client pour les clés API, la liaison SSO, les coupons. Le reçu est une page imprimable.

## Reste à faire après le test

- Corriger ce que le test fera apparaître, puis fusionner les quatre Pull Requests dans l'ordre.
- Refaire le parcours avec le vrai mode test Paystack sur une adresse publique, pour les webhooks et les renouvellements.
- Brancher les quotas de stockage et de minutes sur les envois et les exécutions, aux lots suivants.
- Traiter les remboursements et les litiges, aujourd'hui coupés à la main.
- Contrôler le cron `CalculateMRR`, qui vise des classes inconnues selon phpstan. 46 erreurs anciennes restent figées dans une référence.
- Sous Windows, `bash` lancé depuis PowerShell peut être celui de WSL : `first-start.sh` doit se lancer avec Git Bash. Prévoir une commande de démarrage pour PowerShell.
- Ne pas démarrer Mailpit dans une pile de production.
- Limite de tentatives de connexion : `e2e.sh` relancé souvent peut bloquer le compte admin.
