# Agent-Formation : le suivi du projet

**C'est le seul document de suivi.** Il dit où on en est, ce qu'on fait maintenant, ce qui vient après et ce que tu as à faire. Je le mets à jour à chaque PR fusionnée et à chaque décision.

Dernière mise à jour : 17/11/2026, après la PR 99.

**Les états :** ☑ fait · ◐ en cours · ☐ à faire · ⏸ en attente de ta décision.

## Le produit en une phrase

Une entreprise demande un tuto en une phrase. L'agent installé sur un PC le filme seul, avec voix off, sous-titres et guide écrit. La plateforme en fait des formations pour les salariés, avec quiz, suivi et attestations, et l'entreprise peut les vendre au public sur une place de marché commune.

## Où on en est

| | Lot | En bref |
| --- | --- | --- |
| ☑ | **0. Preuve du rejeu** | L'agent refait une tâche à l'identique (58 sur 60). Clos le 01/11 |
| ☑ | **1. Socle SaaS** | Inscription, abonnement en francs CFA par Paystack, rôles, équipes, invitations, cloisonnement par entreprise |
| ☑ | **2. Agent local** | Le programme Windows qui pilote les logiciels et filme ; appairage, actions interdites, journal signé, installateur |
| ☑ | **3. Conversation du créateur** | Demander et corriger un tuto en conversation, avec le canevas du scénario et les confirmations par bouton |
| ☑ | **4. Envoi et lecture** | La vidéo part sur la plateforme et se lit en streaming chiffré. Test passé le 09/11 |
| ◐ | **5. Montage automatique** | Voix off, sous-titres, zooms, guide mis en scène, corrections en conversation, web en arrière-plan, logiciels de bureau, PC indépendants et sièges : tout est fait. Restent ton test client des 10 tutos et la reprise du guide PDF, mis de côté par toi le 11/11 |
| ◐ | **6. Système e-learning** | Paliers 1 à 6 faits ; palier 7 en cours (détail ci-dessous) |
| ☐ | **7. Assistant des apprenants** | Un salarié pose sa question ; l'assistant répond à partir des contenus de son entreprise et ouvre la vidéo au bon chapitre |
| ☐ | **8. Mise à jour automatique** | Quand un logiciel change, les scénarios se rejouent et seuls les chapitres touchés sont refilmés, validés par toi |
| ☐ | **9. Industrialisation** | Installateur MSI signé, supervision des postes, sauvegardes, export SCORM et xAPI, stockage des vidéos en service réel |
| ⏸ | **Fonctions C1 à C13** | Seulement quand tu les demandes (tableau de bord de la valeur, annuaire d'entreprise, traduction, mode essai…) |

### Le lot 6, palier par palier

| | Palier | État |
| --- | --- | --- |
| ☑ | 1. Construire et publier | PR 58 à 63. **Ton test reste à jouer** |
| ☑ | 2. Apprendre | PR 65 à 68. **Ton test reste à jouer** |
| ☑ | 3. Quiz et règles | PR 70 à 73 et 75. Test joué le 14/11 |
| ☑ | 4. Attribuer, suivre, attester | PR 77 à 81 et 83. Test joué le 15/11 |
| ☑ | 5. Communauté | PR 85 à 88. Test joué le 15/11 |
| ☑ | 6. Place de marché | PR 89 à 97 : mise en vente, vitrine `/formations`, achat, panier, coupons, remboursements, reversements par Paystack Transfers. **Ton test reste à jouer** |
| ◐ | 7. Super-admin et finitions | Voir ci-dessous |

## Ce qu'on fait maintenant : le palier 7

| | PR | Contenu |
| --- | --- | --- |
| ☑ | Plan (PR 98) | Validé le 17/11 |
| ☑ | 1. Tableau de bord (PR 99) | Les chiffres de la plateforme et de chaque entreprise |
| ☐ | **2. Modération du super-admin** | Les signalements de toutes les entreprises ; « Signaler cette formation » sur la vitrine. **C'est la suivante** |
| ☐ | 3. Modèles par défaut | L'attestation et les relances par défaut, réglées par le super-admin |
| ☐ | 4. Responsable d'équipe | Une marque posée dans l'équipe : il ne voit et n'attribue qu'à ses équipes |
| ☐ | 5. Apparence | Le logo, la couleur et le mot d'accueil de l'espace des salariés |
| ☐ | 6. Support | Ouvrir une entreprise en lecture seule, chaque ouverture inscrite au journal d'audit, et l'écran de ce journal |

**Ton test du palier** :
1. Le tableau de bord montre ton entreprise.
2. Tu masques un avis signalé depuis le super-admin.
3. Tu changes l'attestation par défaut.
4. Un responsable ne voit que son équipe.
5. Un salarié voit le logo et le mot d'accueil de ton entreprise.

## La suite, dans l'ordre

1. Finir le palier 7 (PR 2 à 6), puis ton test du palier.
2. Tes tests restants du lot 6 : paliers 1, 2 et 6.
3. Le reste du lot 5, quand tu le décides : le test client des 10 tutos et la reprise du guide PDF.
4. Le lot 7, puis le 8, puis le 9. Au début de chacun, je te soumets son plan, et je ne code rien avant ton accord.

## Ce que tu as à faire

| | Quoi | Pourquoi |
| --- | --- | --- |
| ☐ | **Chez Paystack** : demander que l'argent reste sur ton solde au lieu d'être versé sur ton compte bancaire | Sans cela, les virements aux entreprises échouent faute de fonds |
| ☐ | **Chez Paystack** : désactiver le code par SMS des virements, s'il est actif ; réactiver le compte « en sommeil » par un paiement réussi | Pour que les reversements partent seuls |
| ☐ | Dans Réglages, Facturation : la commission, le délai de remboursement, le rythme des reversements | Sinon s'appliquent 20 %, 14 jours, chaque mois |
| ☐ | Fixer les vrais prix des sièges et de la minute en plus | Les prix actuels sont provisoires |
| ☐ | Saisir de nouveau les clés de test Paystack et OpenRouter | Pour les essais de paiement réels en mode test |
| ⏸ | Les frais de chaque virement Paystack : payés par la plateforme, ou retirés aux entreprises ? | Aujourd'hui, la plateforme les paie |
| ⏸ | Comment le client obtient l'installateur de l'agent | Aucune page de téléchargement aujourd'hui |
| ⏸ | Le fournisseur du stockage des vidéos en service réel (HTTPS, CORS) | Avant la mise en ligne |
| ⏸ | Le plafond de dépense de Claude | Toujours ouvert |
| ☐ | Mettre à jour l'agent de ton PC | Il a encore l'ancienne version |
| ⏸ | Supprimer les données d'essai locales : « Essai visuel », Moussa Essai et ses achats, le coupon ESSAI30, le compte de reversement fictif | Je les supprime sur ton accord |

## Ce qui reste de mon côté, hors palier

- Trois failles signalées dans `@remix-run/router` : mise à jour à faire à part.
- L'administration : retirer l'ancien style d'Avatawork (Alpine) et vérifier l'affichage sur téléphone.
- Corriger les tests de parcours dans le navigateur (e2e).
- Une exploration n'a envoyé aucun aperçu (vu le 09/11).
- Le nettoyage des fichiers de cours envoyés puis abandonnés.
- Les PR 69 et 76, et les PR 1 et 2 du dépôt de capture : ouvertes, en attente de ton accord.

## Les décisions qui comptent

**Produit**
- Un seul standard pour tous les logiciels : l'agent ouvre n'importe quel logiciel installé et juge à l'écran.
- Des PC indépendants, et la facturation par sièges comme Claude Team : un siège Créateur et un siège Apprenant à petit prix.
- La voix off d'OpenAI, choisie à l'écoute (« coral »). Pas de floutage : on filme avec des données non sensibles.
- Aucune fenêtre ni aucun composant natif : nos propres primitives (date, nombre, case à cocher, liste…). Jamais de lien en texte nu.

**E-learning (lot 6)**
- C'est la formation qui se publie. Un salarié voit tout le catalogue de son entreprise.
- Quiz à 80 % par défaut ; chronomètre, essais et déblocage progressif en option.
- Communauté : notes, annonces, avis et forum, avec modération.
- Le responsable d'équipe est une marque posée dans l'équipe ; les modèles par défaut couvrent l'attestation et les relances.

**Place de marché**
- La plateforme encaisse, garde sa commission et reverse par Paystack Transfers ; les frais Paystack sont à la charge de l'entreprise.
- Chaque formation est validée par le super-admin avant sa mise en ligne.
- L'acheteur a un compte sans entreprise, et son espace est dans la vitrine. Il ne voit que la formation achetée.
- Le panier ; des coupons de 1 à 90 % ; des remboursements dans le délai, tant que moins de la moitié est suivie, avec l'attestation révoquée.

## Comment on travaille

- Je ne passe jamais à l'étape suivante sans ton accord explicite. Toute idée nouvelle, divergence ou ambiguïté, je te la signale avec une proposition.
- Une branche courte et une PR par étape ; aucune fusion sans ton « Fusionne » et une CI verte ; aucun secret commité.
- À chaque PR : les tests (cloisonnement entre entreprises, accès aux vidéos, actions interdites, confirmations), un essai à l'écran, et la mise à jour de ce document.
- Avatawork reste en lecture seule. Tes mots de passe et tes clés, je ne les saisis ni ne les répète jamais.

## Les autres documents, qui ne sont pas du suivi

- `docs/BRIEF.md` : ton brief d'origine.
- `docs/DESIGN.md` : la charte du design, à laquelle le code renvoie.
- `docs/notes/api-agent.md` : le contrat entre la plateforme et l'agent, auquel le code renvoie.

L'historique complet des anciens plans et rapports reste dans l'historique de Git.
