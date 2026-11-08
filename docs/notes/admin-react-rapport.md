# Refonte du super-admin en React

Travail commencé le 07/11/2026, à la demande du fondateur : l'admin doit reprendre l'ADN et les composants du produit. Il est réécrit dans le même bundle React que le produit, en trois PR enchaînées après la PR 17.

## PR 1 : le socle (`feat/admin-react-socle`)

**Le cadre**
- Le cadre du produit est extrait dans `Frame` (`product/shell.jsx`) : barre latérale pliable (Ctrl+B), logo, thème, menu du compte, largeur téléphone. L'app et l'admin s'en servent tous les deux.
- Le menu de l'admin regroupe Facturation, Comptes et Plateforme, avec « Retour à l'application » en bas.
- Un seul compte sert aux deux espaces, comme dans Avatawork. Un super-admin garde son entreprise.
  - Le menu du compte affiche « Administration de la plateforme » dans l'app et « Passer à l'application » dans l'admin.
  - Ctrl+Maj+U passe de l'un à l'autre. Il ne marche que pour un super-admin.
- Côté serveur, `AdminProductView` sert `product.twig` pour `/admin` et les six listes, derrière le même garde : un non-admin est renvoyé vers `/app`.

**Les écrans**
- **Tableau de bord**
  - La liste de mise en route : forfaits, paiement, entreprise, Claude. `GET /admin/api/dashboard` ne renvoie que des oui ou non, jamais une clé.
  - Quatre compteurs.
  - Les cinq derniers utilisateurs, abonnements et commandes.
- **Six listes** : utilisateurs, entreprises, forfaits, abonnements, commandes, coupons.
  - Recherche, filtres et tri, gardés dans l'adresse.
  - Le total, et un bouton « Afficher plus ».
  - L'export, sur les listes où il existait.
  - Une confirmation avant chaque suppression.
- **Modèles d'IA** : le même comportement qu'avant. Retirer un modèle passe désormais par une confirmation.

**Supprimé** : les 8 pages Twig remplacées, leurs fragments, trois scripts Alpine et deux contrôleurs PHP.

**Tests**
- `AdminScreensTest` vérifie trois choses :
  - chaque écran est servi par React ;
  - un client est renvoyé vers `/app` ;
  - le tableau de bord ne répond que par des booléens, et un client y reçoit une 401.
- Les nouvelles routes sont classées automatiquement par `WorkspaceIsolationTest` et `AuthorizationMiddlewareCoverageTest`.
- Résultats : phpunit (1 117 tests), phpstan, phpcs et `check-product-locale` passent.
- Lors d'un des passages complets, deux échecs sont apparus, l'un dans `AdminScreensTest`, l'autre dans le test de limitation des connexions. Ils ne se sont pas reproduits sur trois relances.

**Reste à faire après la PR 1**
- Les fiches et formulaires (PR 2).
- Les paramètres et le statut (PR 3).
- D'ici là, les liens vers ces pages rechargent l'ancien admin en Twig.

## PR 2 : les fiches (`feat/admin-react-fiches`)

Les sept fiches sont regroupées dans `product/admin/records.jsx`. Chacune a un fil de retour vers sa liste, et une adresse inconnue affiche « Cette page n'existe pas ».

**Les écrans**
- **Utilisateur (nouveau ou modification)**
  - Champs : profil, téléphone, nombre d'entreprises possédées (vide pour illimité), entreprises (propriétaire ou membre).
  - Le rôle et le statut ne partent que s'ils changent. Ils sont masqués sur sa propre fiche, pour qu'un admin ne se verrouille pas par erreur.
- **Entreprise**
  - On peut la renommer et changer son type. Passer en « personnelle » demande une confirmation, car Microsoft 365 et SharePoint sont coupés aussitôt.
  - On peut lui attribuer un forfait. La fenêtre prévient que l'abonnement en cours prend fin.
  - La fiche montre l'équipe avec son propriétaire, les invitations, l'historique et les trois dernières commandes.
- **Forfait (nouveau, modification ou copie)**
  - Le prix se saisit en unités et part en unités mineures. Le stockage se saisit en Go.
  - « Appliquer aux abonnements en cours » envoie `update_snapshots`.
  - Une copie inverse le cycle mensuel ou annuel et part inactive.
- **Copie de forfait (instantané)**
  - Elle montre les limites, le contenu et les dernières commandes.
  - « Aligner sur le forfait » demande une confirmation.
  - L'API expose désormais aussi les limites de stockage et de minutes de vidéo.
- **Abonnement** : le détail et la commande liée. La résiliation demande une confirmation.
- **Commande** : le détail et le montant. Une commande en attente peut être refusée après confirmation. Le bouton « Approuver » n'est pas repris, comme décidé.
- **Coupon (nouveau ou modification)**
  - Le code est généré, avec la possibilité d'en tirer un autre ; on peut ensuite le copier.
  - Le type et le montant sont figés une fois le coupon créé.
  - On peut limiter le coupon à un forfait ou à un cycle, fixer des dates de validité, un nombre de paiements remisés et un nombre d'utilisations.
  - La fiche montre les dernières utilisations.

**Côté serveur**
- Quatre lectures par identifiant : `GET /admin/api/workspaces|subscriptions|orders|plan-snapshots/{id}`, avec les mêmes inclusions que les anciennes pages.
- `GET /admin/api/users/{id}` renvoie maintenant les entreprises de la personne.
- `AdminProductView` sert les nouvelles adresses.

**Pas repris**
- Le « lien de paiement » des forfaits : il menait à `/app/billing/checkout/{id}`, qui n'existe pas dans le produit.
- La carte OpenStreetMap de l'utilisateur, qui lisait une IP que l'API ne fournit pas. Elle aurait aussi envoyé la position de la personne à un service tiers.

**Supprimé** : 7 pages Twig, 7 scripts Alpine, 7 contrôleurs de vue et 2 fragments.

**Tests**
- `AdminScreensTest` vérifie quatre choses :
  - chaque nouvelle adresse est servie par React ;
  - chaque fiche se lit par son identifiant, et une fiche inconnue renvoie 404 ;
  - un client reçoit 401 sur les fiches, qu'elles soient de son entreprise ou d'une autre ;
  - l'approbation à la main reste fermée.
- `tests/e2e/parcours.spec.js` ajoute un parcours admin à la fin du parcours client : supprimer un compte, attribuer un forfait, puis résilier, chaque fois après confirmation. Ce parcours est écrit mais pas encore lancé.
- Résultats : phpunit (1 135 tests), phpstan, phpcs et `check-product-locale` passent.
- Le test intermittent de la PR 1 est réapparu une fois : une redirection 302 au lieu de 200 sur un écran de l'admin, seulement dans la suite complète. Il ne se reproduit pas isolé, et je n'en ai pas trouvé la cause. Le message d'échec donne désormais la destination de la redirection.

**Vérifié à l'écran** (Chrome, compte super-admin)
- Toutes les fiches se sont affichées.
- La fiche du compte connecté ne montre ni rôle ni statut.
- Le thème sombre est correct et la console ne montre aucune erreur.
- Aucune action n'a été enregistrée pendant ce passage.
- La largeur téléphone n'a pas été vérifiée.

**Reste à faire** : la PR 3, paramètres et statut.

**Parcours e2e lancé après la PR 2** : la partie admin du début est passée. C'est la saisie de la clé Paystack de test et la modification du stockage en Go sur la nouvelle fiche forfait.

Le parcours client a échoué avant la partie admin, pour deux raisons sans lien avec cette refonte :
- Sur ordinateur, les forfaits locaux « PROVISOIRE » coûtent 0 F CFA. Le paiement est donc sauté, alors que le test attend la page Paystack.
- Sur téléphone, la session retombe sur la connexion au moment d'ouvrir les invitations.

Le script remplace aussi la clé Paystack de la base locale par une fausse clé de test. Il faut ressaisir la vraie clé de test après chaque lancement.

## PR 3 : paramètres et statut (`feat/admin-react-parametres`)

**Côté serveur**
- `GET /admin/api/settings` remplace les trois lectures prévues. Il renvoie :
  - les options, filtrées par le même `OptionViewDataSanitizer` que les pages Twig, donc chaque secret vaut le marqueur `__SECRET_CONFIGURED__` et n'apparaît jamais en clair ;
  - les listes des menus déroulants : devises, fournisseurs de taux, moteurs de taxes, stockages ;
  - le manifeste PWA et la version de conservation du serveur ;
  - les langues avec leur avancement.
- `GET /admin/api/status` donne les faits du serveur, la version et l'état du cron. Pour le cron, il réutilise `SchedulerHealthProbe`.
- `POST /admin/api/options` refuse la clé `env` avec une 422. L'administration n'écrit plus jamais dans `.env` : le code de `Easy\Menv` est retiré du contrôleur.
- Il refuse aussi `locale` et `pwa`, à la demande du fondateur. Ces réglages passent par `/options/locale` et `/options/pwa`, qui gardent leurs règles : au moins une langue activée, et un manifeste qui reste celui de la mise en production.
- `AdminProductView` sert `/admin/settings/**` et `/admin/status`.

**Côté écran** (`product/admin/settings.jsx`)
- Les pages qui ne sont que des champs sont des déclarations lues par un `SettingsForm` générique.
  - Types de champs : texte, zone de texte, nombre, interrupteur, liste, secret, couleur, fichier, modes, copie.
  - Un champ peut dépendre d'un autre et n'apparaître que s'il est activé.
  - L'envoi suit l'ancien protocole : multipart, clés entre crochets, `'1'`/`'0'`, champs masqués non envoyés (la fusion garde leur valeur).
- Les secrets : un champ vide garde la valeur enregistrée, « Supprimer cette valeur » envoie `''`.
- Pages concernées :
  - général, comptes, apparence, logo, facturation, Paystack, CurrencyAPI ;
  - e-mail, SMTP (l'enregistrement teste la connexion), politiques, coordonnées publiques ;
  - reCAPTCHA, stockage, Claude, OpenRouter ;
  - les 4 fournisseurs d'identité et les 4 balises de script.
- Trois pages ont leur propre écran : les langues (`/options/locale`), la PWA (seul l'interrupteur se modifie, le manifeste est affiché) et le statut.
- Le statut est en lecture seule. Le débogage et le cache s'affichent sans interrupteur. « Vider le cache » est gardé.
- L'index des paramètres est une liste de cartes groupées, avec l'état activé ou désactivé des pages qui en ont un.

**Pas repris**
- Les pages « Moteurs de taxes » et « Stockages cloud », qui affichaient seulement « Non disponible ».
- Les index d'une seule carte : Paystack et CurrencyAPI sont reliés directement.
- Le bloc « AI watch » du statut, qui lisait une variable et des routes inexistantes.
- Les composants Alpine morts (`models`, `llm`, `recharged`).
- Le chargement de tous les forfaits sur chaque page.

**Supprimé**
- Les 31 pages de paramètres, le statut et la page CurrencyAPI du module de facturation, ainsi que leurs contrôleurs.
- Tout `resources/assets/js/admin/` et l'entrée `admin` de Vite.
- `layouts/main.twig` et 17 sections et fragments que plus rien n'incluait.
- Deux tests qui vérifiaient ces gabarits : le menu du compte en Twig et la barre latérale Alpine.

**Tests**
- `AdminScreensTest` vérifie :
  - les paramètres et le statut sont servis par React ;
  - aucun secret ne revient en clair (Paystack, Anthropic, OpenRouter, reCAPTCHA) ;
  - la clé `env` est refusée et rien n'est stocké ;
  - le statut n'a pas d'écriture ;
  - un client reçoit 401 sur les paramètres, le statut et l'enregistrement des options.
- Résultats : phpunit (1 137 tests), phpstan, phpcs et `check-product-locale` passent.
- `parcours.spec.js` vise le nouveau champ Paystack.

**Vérifié à l'écran** (Chrome, sans rien enregistrer) : l'index, Facturation, Paystack, Langues, Apparence, Google et Statut s'affichent, et la console ne montre aucune erreur.

**À signaler, non corrigé**
- Le registre PHP du menu (`Shared/Infrastructure/Navigation`) ne sert plus à aucun gabarit. Il enregistre pourtant les fonctions `__()` de traduction au passage, donc je l'ai laissé. Son retrait demande de déplacer cet enregistrement.
- Alpine et les CSS d'Avatawork servent encore à `base.twig` (page des politiques). Leur retrait est la PR 4 proposée.
