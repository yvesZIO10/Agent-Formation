# Lot 6, palier 7 : le super-admin et les finitions

Le palier 7 clôt le lot 6. Il donne au super-admin la vue d'ensemble des entreprises, la modération de toute la plateforme et les modèles par défaut. Côté entreprise, il ajoute le responsable d'équipe et l'apparence de l'espace des salariés.

Le test du palier, tiré du backlog : tu modères un avis et tu changes le modèle d'attestation.

## Ce qui existe déjà (inventaire du 17/11)

| Module | Déjà là | Ce qui manque |
| --- | --- | --- |
| **Tableau de bord du super-admin** | Une liste de mise en route, quatre totaux (utilisateurs, entreprises, abonnements actifs, commandes) et les cinq derniers inscrits, abonnements et commandes | Aucun chiffre par entreprise : formations, apprenants actifs, formations terminées, ventes ; aucun chiffre de la place de marché |
| **Modération** | La modération de chaque entreprise : signaler un avis, une question ou une réponse ; la file « À modérer » ; masquer, garder, rétablir ; le journal. Côté place de marché : valider, refuser, retirer une formation | Aucune file transverse pour le super-admin ; une formation en vente ne peut pas être signalée ; un visiteur ne peut rien signaler |
| **Modèles par défaut** | Le modèle d'attestation de chaque entreprise et ses relances, réglables par elle ; les textes de départ sont écrits dans le code | Le super-admin ne règle aucun modèle : ni l'attestation par défaut, ni les relances par défaut, ni le texte des e-mails |
| **Responsable d'équipe** | Les équipes, les attributions à une équipe, le suivi filtré par équipe dans le navigateur | Aucune notion de responsable ; un créateur voit le suivi de toute l'entreprise ; aucun filtre côté serveur |
| **Apparence** | Le logo de l'entreprise (guides, attestations, vitrine) ; le style des guides (fond, couleurs, coins, ombre) | Le logo, une couleur et un mot d'accueil dans l'espace des salariés (accueil, catalogue, menu) |
| **Support** (section 9 de la conception) | Le journal d'audit infalsifiable (chaîne de hachage) ; la fiche d'une entreprise : membres, abonnement | Voir le contenu d'une entreprise en lecture seule ; lire le journal d'audit à l'écran |

## Ce que je propose

**Validé le 17/11** : le responsable d'équipe est une marque par équipe ; les modèles par défaut couvrent l'attestation et les relances ; l'apparence réunit le logo, la couleur et le mot d'accueil ; le support entre dans ce palier.

| Sujet | Ma proposition |
| --- | --- |
| **Tableau de bord** | Pour toute la plateforme : entreprises actives, apprenants actifs sur 30 jours, formations terminées, ventes, commission, reversements dus. Puis un tableau par entreprise, triable, qui ouvre la fiche de l'entreprise |
| **Modération du super-admin** | Une file « Modération » dans le super-admin : les signalements de toutes les entreprises, ceux que l'entreprise n'a pas traités depuis 7 jours remontant en tête ; le super-admin masque, garde ou rétablit, avec un motif. Sur la vitrine, « Signaler cette formation », ouvert à tous, avec un motif ; ces signalements arrivent chez le super-admin, qui peut retirer la formation de la vente |
| **Modèles par défaut** | Le super-admin règle l'attestation par défaut (titre, phrase, signataire) et les relances par défaut (sujet et texte, avant et après l'échéance). Une entreprise qui n'a rien changé suit ces modèles ; une entreprise qui a modifié les siens les garde |
| **Le texte des e-mails** | Validé : seulement l'attestation et les relances ; les 12 autres e-mails gardent leur texte |
| **Responsable d'équipe** | Validé : une marque « responsable » sur un membre d'une équipe, posée par l'admin ou le propriétaire. Il garde son rôle et son siège, peut mener plusieurs équipes, voit le suivi de ses équipes et leur attribue des formations, sans voir le reste de l'entreprise |
| **Apparence** | Le logo de l'entreprise en tête de l'espace des salariés, une couleur d'accent et un mot d'accueil sur leur accueil, réglés dans « Entreprise » |
| **Support** | Validé, dans ce palier : le super-admin ouvre une entreprise en lecture seule (formations, équipes, suivi), chaque ouverture inscrite au journal d'audit ; un écran lit le journal |

## Le découpage

| PR | Contenu |
| --- | --- |
| **1. Le tableau de bord** | Les chiffres de la plateforme et le tableau par entreprise ; la fiche d'une entreprise enrichie de ses chiffres |
| **2. La modération du super-admin** | La file transverse, les signalements en retard ; « Signaler cette formation » sur la vitrine ; le journal du super-admin |
| **3. Les modèles par défaut** | L'attestation et les relances par défaut |
| **4. Le responsable d'équipe** | La marque par équipe ; le suivi, les attributions et les relances limités à ses équipes, contrôlés côté serveur |
| **5. L'apparence** | Le logo, la couleur et le mot d'accueil de l'espace des salariés |
| **6. Le support** | L'entreprise en lecture seule, chaque ouverture journalisée ; l'écran du journal d'audit |

À chaque PR :
- **les tests d'isolation**, renforcés :
  - le responsable n'atteint que ses équipes ;
  - le super-admin seul voit la file transverse et le tableau de bord ;
  - une entreprise n'atteint jamais les signalements d'une autre ;
  - le support n'écrit rien ;
- phpunit, phpstan, phpcs, la compilation du front et les traductions ;
- un essai réel à l'écran, en clair, en sombre et sur mobile ;
- une note de ce qui reste.

Aucune fusion sans « fusionne » et une CI verte.

## Ton test du palier

1. Dans le super-admin, le tableau de bord montre ton entreprise avec ses formations, ses apprenants et ses ventes.
2. Un salarié signale un avis ; ton entreprise ne le traite pas ; tu le masques depuis la modération du super-admin, avec un motif.
3. Tu changes l'attestation par défaut ; une entreprise qui n'a pas touché à la sienne délivre la nouvelle.
4. Tu nommes un responsable d'équipe ; il ne voit que le suivi de son équipe et lui attribue une formation.
5. Tu règles le logo, la couleur et le mot d'accueil de ton entreprise ; un salarié les voit sur son accueil.
