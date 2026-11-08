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

**Reste à faire**
- Les fiches et formulaires (PR 2).
- Les paramètres et le statut (PR 3).
- D'ici là, les liens vers ces pages rechargent l'ancien admin en Twig.
