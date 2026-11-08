# Décisions du fondateur

Réponses du 30/10/2026 aux questions de l'étape 3. Elles priment sur les recommandations des notes précédentes.

| Sujet | Décision |
| --- | --- |
| Poste du test de faisabilité | La machine du fondateur, comme un utilisateur final |
| Logiciel cible | Suite Office, Word pour commencer |
| Budget du test | Aucun plafond fixé. Le coût est mesuré après coup |
| OpenScreen | Installation autorisée sur cette machine |
| Socle | Option A réduite. Le fondateur déclare détenir tous les droits. Sujet clos, ainsi que celui de la cession |
| Contenus quittant le poste | Captures vers le fournisseur du modèle et dépôt temporaire chiffré des aperçus, supprimé après validation. Captures brutes conservées sur le poste. Différenciateur 3 à reformuler |
| Stockage en production | Compatible S3, fournisseur configurable |
| Voix off | ElevenLabs, voix OpenAI et Piper, au choix dans le back-office du produit |
| Abonnement | Prix par entreprise avec quotas, apprenants inclus, trois plans, en francs CFA |
| Paiement | Paystack comme passerelle native |

Écart avec les recommandations : le fournisseur de stockage n'est pas nommé, et les voix OpenAI s'ajoutent.

## Compléments du 30/10/2026

| Sujet | Décision |
| --- | --- |
| Langages | Socle web repris d'Avatawork, en PHP (option A réduite). Agent de bureau et chaîne média en Rust. PHP 8.5.12 pour le socle, compatibilité des dépendances à vérifier à l'extraction |
| Interface | Écrans du produit en React avec shadcn/ui, sur le socle Tailwind et Vite. Le back-office super-admin reste en Twig au départ |
| Tests | Le fondateur teste chaque étape dans les conditions du client final, avec les mêmes installateurs et les mêmes parcours, sans raccourci de développement. Impératif |
| Poste d'enregistrement | Machine dédiée, physique ou virtuelle, par défaut. PC de l'utilisateur pour l'essai et les petites équipes. Choix fait par Claude à la demande du fondateur |
| Agent et fork d'OpenScreen | Agent dans un processus séparé |
| Brief | Sections 2, 13 et différenciateurs corrigés |
| Périmètre | Le produit pilote aussi les applications web, en plus du bureau |
| Concurrence | Pas d'achat pour tester Auto Capture. Limite assumée du rapport |
| Ordre des lots | Plan de `docs/PLAN.md` validé, avec ses quatre changements |
| Pays de lancement | Côte d'Ivoire |
| Paiement récurrent | Carte en renouvellement automatique, mobile money en période prépayée, avec rappel et coupure à l'échéance. À confirmer avec Paystack |
| Dépôt | `yvesZIO10/Agent-Formation`, privé. Nom du projet : Agent-Formation |
| Logiciels du lot 0 | ChatGPT, Access, Excel, WinSCP et l'ERPNext du fondateur à la place de la démo Odoo, sous réserve de son accord sur les données de cette instance |
| Fonctions ajoutées | P1, P2, P3, P5, P6, P7 et P8 deviennent C14 à C20 |
| Échec d'exécution | Aucun quota consommé quand l'échec vient de notre côté |
| Signature | Préférence pour une solution gratuite. Choix définitif après le test du lot 2 |
| Banc de l'étape 0 | Aucune restriction d'accès sur la machine du fondateur, pour refléter un poste réel. Seul l'arrêt par Ctrl+Alt+Q reste, car le brief l'exige du produit |

## Lot 0, 01/11/2026

- Le rejeu à l'aveugle est abandonné (17 sur 90). Le rejeu guidé atteint 58 sur 60, validé par le fondateur.
- Validé : le brief passe au rejeu guidé, car Haiku 5.5 regarde chaque étape du rejeu (environ 0,003 $ par rejeu) et des captures partent chez Anthropic à chaque rejeu.

## Lot 2, 02/11/2026

| Sujet | Décision |
| --- | --- |
| Lot 1 | Fusionné sans paiement réel réussi. Le paiement Paystack reste un point ouvert du lot 1 |
| Clé Claude | Gardée par la plateforme. L'agent passe par elle, les captures y transitent sans y être stockées. Les aperçus réduits d'une répétition sont gardés, chiffrés, jusqu'au film (08/11). Touche le critère 11 et le différenciateur n° 3 |
| Demande avant le lot 3 | Page simple de la plateforme, remplacée par la conversation au lot 3 |
| Machine dédiée | Machine virtuelle Hyper-V sur le PC du fondateur |
| Signature | Essai du Microsoft Store d'abord, certificat local pour les tests |
