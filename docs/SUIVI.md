# Agent-Formation : le suivi du projet

Le seul document de suivi. Je le mets à jour à chaque PR fusionnée et à chaque décision.

Dernière mise à jour : 18/11/2026, avec la PR 110.

**Les états :** ☑ fait · ◐ en cours · ☐ à faire · ⏸ ta décision.

## 1. En un coup d'œil

- **En cours** : le lot 7, l'assistant des apprenants. Les 5 PR sont faites, en revue (PR 106 à 110).
- **Prochaine étape** : la fusion des PR 106 à 110, une fois la CI de GitHub débloquée (section 3), puis ton test du lot 7.
- **En parallèle** : ton test du palier 7 du lot 6 (section 3).
- **Ce qui t'attend** : 8 choses à faire, dont la CI de GitHub ; 5 décisions, 4 tests à jouer (section 3).

## 2. Maintenant : le lot 7, l'assistant des apprenants

Un salarié pose sa question ; l'assistant répond à partir des formations publiées de son entreprise, cite ses sources et ouvre la vidéo au bon chapitre. Ce que rien ne couvre remonte au créateur comme idée de tuto.

| | PR | Contenu |
| --- | --- | --- |
| ☑ | Plan | Validé le 18/11 |
| ◐ | 1. L'index (PR 106) ← en revue | Qdrant dans Docker ; les fragments des formations publiées (présentation, étapes des tutos avec leur temps, leçons texte, jamais un quiz ni un brouillon) gardés dans MySQL avec leur vecteur ; leur sens par OpenAI et leurs mots ; la mise à jour chaque minute ; l'état de l'index et « Reconstruire » dans Statut |
| ◐ | 2. L'assistant des salariés (PR 107) ← en revue | « Assistant » dans le menu de chacun, et « Demander à l'assistant » à côté de chaque leçon : la réponse s'écrit au fil de l'eau, cite ses sources et ouvre la leçon au bon moment ; « je ne sais pas » quand rien ne couvre la question. 30 questions par jour et par personne ; les modèles et la limite dans Réglages, Claude (Haiku, Sonnet pour les questions qui mêlent trois formations ou plus) ; chaque question gardée avec son coût |
| ◐ | 3. Les questions sans réponse (PR 108) ← en revue | Dans Inspiration, l'onglet « Demandé par vos salariés » : Haiku range chaque question avec celles qui demandent la même chose, dite autrement (« congé » et « vacances » ensemble, « maladie » à part), chaque groupe une idée de tuto ; « En faire un tuto » ouvre une conversation pré-remplie et le groupe passe « en cours » ; « Écarter », « Rouvrir ». Anonymes par défaut, l'entreprise peut montrer les noms (Entreprise, Assistant des apprenants). Dans la conversation du créateur, l'outil qui les liste, sans noms |
| ◐ | 4. Documents et vidéos envoyées (PR 109) ← en revue | Les pages des PDF (pdftotext, ajouté à l'image) et le texte des fichiers Word, leçon ou pièce jointe ; ce qui est dit dans les vidéos et les sons envoyés, transcrit par OpenAI avec ses temps (0,006 $ la minute). Chaque fichier lu une seule fois, son coût gardé ; ce qui ne se lit pas est mis de côté ; sans clé OpenAI, les sons attendent |
| ◐ | **5. Les acheteurs** (PR 110) ← en revue | « Demander à l'assistant » à côté de chaque leçon d'une formation achetée : l'assistant ne lit que ce que l'acheteur a payé de cette entreprise (jamais remboursé) ; ses sources ouvrent ses achats. Sa question sans réponse va à l'entreprise qui vend : comptée (« dont 1 acheteur »), jamais nommée |

**Ton test du lot** : Awa demande « Comment mettre un texte en gras ? » : la réponse cite le tuto et ouvre la vidéo au bon chapitre. Puis une question que rien ne couvre : l'assistant dit qu'il ne sait pas, et la question apparaît chez toi.

## 3. Ce qui t'attend

### À faire, dans cet ordre

| | Quoi | Pourquoi |
| --- | --- | --- |
| ☐ | **Paystack** : garder l'argent sur ton solde au lieu de le verser sur ton compte bancaire | Sinon les virements aux entreprises échouent faute de fonds |
| ☐ | **Paystack** : désactiver le code par SMS des virements, s'il est actif | Pour que les reversements partent seuls |
| ☐ | **Paystack** : réactiver le compte « en sommeil » par un paiement réussi | Même raison |
| ☐ | Saisir de nouveau les clés de test Paystack et OpenRouter | Pour les essais de paiement en mode test |
| ☐ | Dans Réglages, Facturation : la commission, le délai de remboursement, le rythme des reversements | Sinon : 20 %, 14 jours, chaque mois |
| ☐ | Fixer les vrais prix des sièges et de la minute en plus | Les prix actuels sont provisoires |
| ☐ | **GitHub** : régler le paiement ou le plafond de dépense des Actions (Settings, Billing & plans) | Depuis le 18/11, la CI ne démarre plus : « recent account payments have failed or your spending limit needs to be increased ». Sans elle, rien ne se fusionne |
| ☐ | Mettre à jour l'agent de ton PC | Il a encore l'ancienne version |

### À décider

| | Question | Aujourd'hui |
| --- | --- | --- |
| ⏸ | Les frais de chaque virement Paystack vers une entreprise : la plateforme ou l'entreprise ? | La plateforme les paie. Les frais de l'encaissement, eux, sont déjà retirés à l'entreprise |
| ⏸ | Comment le client obtient l'installateur de l'agent | Aucune page de téléchargement |
| ⏸ | Le fournisseur du stockage des vidéos en service réel | À choisir avant la mise en ligne |
| ⏸ | Le plafond de dépense de Claude | Aucun |
| ⏸ | Supprimer les données d'essai locales (« Essai visuel », Moussa Essai et ses achats, le coupon ESSAI30, le compte de reversement fictif, le super-admin fictif « Support Essai » et son entreprise) | Je les supprime sur ton accord. Les consultations inscrites au journal d'audit, elles, ne s'effacent pas |

### À tester

| | Test | Ce que tu vérifies |
| --- | --- | --- |
| ☐ | Lot 6, palier 1 : construire et publier | Tu crées une formation et tu la publies |
| ☐ | Lot 6, palier 2 : apprendre | Un salarié suit la formation jusqu'au bout |
| ☐ | Lot 6, palier 6 : place de marché | Mise en vente, achat, coupon, remboursement, reversement |
| ☐ | Lot 6, palier 7, à la fin du palier | Le tableau de bord montre ton entreprise ; tu masques un avis signalé ; tu changes l'attestation par défaut ; un responsable ne voit que son équipe ; un salarié voit ton logo et ton mot d'accueil ; tu ouvres ton entreprise en lecture seule et tu vois la consultation dans « Entreprise » |
| ⏸ | Lot 5 : le test client des 10 tutos, et la reprise du guide PDF | Mis de côté par toi le 11/11 ; quand tu le décides |

## 4. La feuille de route

| | Lot | En bref |
| --- | --- | --- |
| ☑ | 0. Preuve du rejeu | L'agent refait une tâche à l'identique (58 sur 60) |
| ☑ | 1. Socle SaaS | Inscription, abonnement en francs CFA par Paystack, rôles, équipes, cloisonnement par entreprise |
| ☑ | 2. Agent local | Le programme Windows qui pilote les logiciels et filme ; appairage, actions interdites, journal signé, installateur |
| ☑ | 3. Conversation du créateur | Demander et corriger un tuto en conversation, canevas du scénario, confirmations par bouton |
| ☑ | 4. Envoi et lecture | La vidéo part sur la plateforme et se lit en streaming chiffré |
| ◐ | 5. Montage automatique | Tout est codé ; reste ton test client (section 3) |
| ◐ | 6. Système e-learning | Les 7 paliers faits ; reste ton test du palier 7 (détail ci-dessous) |
| ◐ | **7. Assistant des apprenants** | Un salarié pose sa question ; l'assistant répond à partir des contenus de son entreprise et ouvre la vidéo au bon chapitre (section 2) |
| ☐ | 8. Mise à jour automatique | Quand un logiciel change, seuls les chapitres touchés sont refilmés, validés par toi |
| ☐ | 9. Industrialisation | Installateur MSI signé, supervision des postes, sauvegardes, export SCORM et xAPI, stockage des vidéos en service réel |
| ⏸ | Fonctions C1 à C13 | Seulement quand tu les demandes |

**Le lot 6, palier par palier**

| | Palier | PR | Ton test |
| --- | --- | --- | --- |
| ☑ | 1. Construire et publier | 58 à 63 | À jouer |
| ☑ | 2. Apprendre | 65 à 68 | À jouer |
| ☑ | 3. Quiz et règles | 70 à 73, 75 | Joué le 14/11 |
| ☑ | 4. Attribuer, suivre, attester | 77 à 81, 83 | Joué le 15/11 |
| ☑ | 5. Communauté | 85 à 88 | Joué le 15/11 |
| ☑ | 6. Place de marché | 89 à 97 | À jouer |
| ◐ | 7. Super-admin et finitions | 98 à 105 | À jouer |

**L'ordre de la suite** : le lot 7, puis le 8 et le 9. Au début de chaque lot, je te soumets son plan et je ne code rien avant ton accord.

## 5. De mon côté, hors palier

- Trois failles signalées dans `@remix-run/router` : une mise à jour à faire à part.
- L'administration : retirer l'ancien style d'Avatawork (Alpine) et vérifier l'affichage sur téléphone.
- Les tests de parcours dans le navigateur (e2e) à corriger.
- Une exploration n'a envoyé aucun aperçu (vu le 09/11).
- Le nettoyage des fichiers de cours envoyés puis abandonnés.
- Les PR 69 et 76, et les PR 1 et 2 du dépôt de capture : ouvertes, en attente de ton accord.

## 6. Les décisions qui comptent

**Produit**
- Un seul standard pour tous les logiciels : l'agent ouvre n'importe quel logiciel installé et juge à l'écran.
- Des PC indépendants, et des sièges comme Claude Team : un siège Créateur et un siège Apprenant à petit prix.
- La voix off d'OpenAI (« coral »). Pas de floutage : on filme avec des données non sensibles.
- Aucun composant natif : nos propres primitives (date, nombre, case à cocher, liste…). Jamais de lien en texte nu.

**E-learning**
- C'est la formation qui se publie. Un salarié voit tout le catalogue de son entreprise.
- Quiz à 80 % par défaut ; chronomètre, essais et déblocage progressif en option.
- Communauté : notes, annonces, avis et forum, avec modération.
- Le responsable d'équipe est une marque posée dans l'équipe ; elle ajoute des droits sans en retirer. Il attribue à ses équipes et à leurs membres, jamais à toute l'entreprise.
- Le super-admin modère toute la plateforme en tant que « la plateforme » : les entreprises ne voient pas son nom. Tout visiteur, même sans compte, peut signaler une formation de la vitrine (5 signalements par heure au plus par connexion).
- Le support ouvre une entreprise en lecture seule, dans le super-admin, avec un motif choisi dans une liste ; sans inscription au journal d'audit, rien ne s'ouvre. L'entreprise voit quand et pourquoi, signé « La plateforme ».

**Assistant des apprenants**
- Il ne répond qu'à partir des formations publiées que la personne peut lire, et le dit quand il ne sait pas ; jamais un quiz, jamais un brouillon, jamais une autre entreprise.
- L'index : Qdrant, à côté de MySQL qui garde les fragments et leurs vecteurs (l'index se reconstruit sans rien payer de nouveau). Le sens par OpenAI (text-embedding-3-small, la clé de la voix off), les mots en plus.
- Il lit les tutos, les leçons texte, les documents joints et les vidéos envoyées, transcrites.
- L'acheteur de la place de marché l'a sur ses seuls achats.

**Place de marché**
- La plateforme encaisse, garde sa commission et reverse aux entreprises par Paystack Transfers.
- Chaque formation est validée par le super-admin avant sa mise en ligne.
- L'acheteur a un compte sans entreprise ; il ne voit que ce qu'il achète.
- Le panier ; des coupons de 1 à 90 % ; le remboursement dans le délai, tant que moins de la moitié est suivie, et l'attestation est alors révoquée.

## 7. Comment on travaille

- Rien ne passe à l'étape suivante sans ton accord. Une idée nouvelle, une divergence ou une ambiguïté, je te la signale avec une proposition.
- Une branche et une PR par étape ; aucune fusion sans ton « Fusionne » et une CI verte ; aucun secret commité.
- À chaque PR : les tests (cloisonnement entre entreprises, accès aux vidéos, actions interdites, confirmations), un essai à l'écran, et la mise à jour de ce document.
- Avatawork reste en lecture seule. Tes mots de passe et tes clés, je ne les saisis ni ne les répète jamais.

**Les autres documents** (pas du suivi) : `docs/BRIEF.md` (ton brief), `docs/DESIGN.md` (la charte du design), `docs/notes/api-agent.md` (le contrat de l'API de l'agent). Les anciens plans et rapports restent dans l'historique de Git.
