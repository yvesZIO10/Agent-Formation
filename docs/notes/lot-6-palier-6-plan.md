# Lot 6, palier 6 : la place de marché

Le palier 6 ouvre les formations au public. Une entreprise met une formation en vente ; le super-admin la valide ; un acheteur extérieur la trouve sur la vitrine commune, la paie, la suit et obtient son attestation. La plateforme encaisse, garde sa commission et reverse le reste à l'entreprise.

Le test du palier, tiré du backlog : tu vends une formation à un compte extérieur, et le reversement apparaît.

## Ce qui est déjà décidé (11/11)

- **La plateforme encaisse**, puis reverse à l'entreprise, avec une **commission** sur chaque vente.
- **Le taux de commission et le rythme des reversements** se règlent dans le super-admin.
- **Une formation mise en vente est validée par le super-admin** avant d'être en ligne.
- **L'acheteur est hors sièges** : un compte d'acheteur, pas une place dans l'entreprise.
- **Une place de marché commune** à toutes les entreprises ; la vitrine interne de chacune reste privée.
- **Forum et annonces pour les acheteurs** : une option de la formation, ouverte ou fermée par le créateur.
- **Remboursements** : une option du super-admin (un délai, ou aucun).
- **Ce que l'acheteur a** : la formation achetée, ses quiz, son attestation, ses notes, son avis. Pas le catalogue de l'entreprise, ni les parcours, les attributions, le suivi ou l'assistant.
- **Le paiement** passe par Paystack, en francs CFA, comme les abonnements.

## Ce qui existe déjà

- **Paystack** pour les abonnements : la page de paiement, la vérification, le webhook (références `ord-` et `ren-`), les coupons. La commande d'abonnement est liée à une entreprise et à un plan : une vente aura sa propre table, sur le même Paystack.
- **Le lecteur, les quiz, les attestations, les avis, le forum** : ils servent tels quels à l'acheteur, une fois la nouvelle règle d'accès posée.
- **Les catégories** de chaque entreprise ; la vitrine commune aura les siennes, tenues par le super-admin.

## Une divergence à trancher

**Aujourd'hui, toute inscription crée une entreprise « Personal ».** Un acheteur qui s'inscrit en aurait donc une, avec ses menus d'entreprise. Je propose un **compte acheteur sans entreprise** : il s'inscrit depuis la vitrine et ne voit que « Mes achats », le lecteur et ses attestations. S'il veut un jour créer son entreprise, il le fait depuis son compte.

## Ce que je propose, à valider

**Validé le 15/11** : le compte acheteur sans entreprise ; **le panier** dès ce palier ; **le reversement automatique par Paystack** ; **les frais Paystack à la charge de l'entreprise**. Les autres lignes restent à confirmer.

| Sujet | Ma proposition |
| --- | --- |
| **Le compte acheteur** | Sans entreprise (voir ci-dessus). Un même e-mail peut être salarié d'une entreprise et acheteur ailleurs : ses achats s'ajoutent dans « Mes achats » |
| **Qui met en vente** | Le créateur prépare la fiche de vente ; le propriétaire ou l'admin la soumet. Les coordonnées de reversement : le propriétaire seul, comme l'abonnement |
| **La fiche de vente** | Le prix en francs CFA ; un texte de vitrine (repris de la formation, modifiable) ; les leçons en aperçu libre ; l'option « forum et annonces ouverts aux acheteurs » ; la catégorie de la vitrine |
| **La validation** | Soumise, puis validée ou refusée avec un motif par le super-admin. Une fois en ligne, le contenu reste vivant, comme pour les salariés ; un changement de prix ne repasse pas en validation. Le super-admin peut retirer une formation de la vente, avec un motif |
| **Le panier** (validé) | « Ajouter au panier » et « Acheter maintenant » ; plusieurs formations, d'une ou de plusieurs entreprises, en un seul paiement Paystack. Le panier d'un visiteur non connecté est gardé dans son navigateur et rejoint son compte à l'inscription |
| **Les frais Paystack** (validé) | À la charge de l'entreprise : elle reçoit le prix moins la commission et moins les frais Paystack, lus sur la transaction. Pour un panier, les frais sont partagés au prorata du prix de chaque formation |
| **Les reversements** (validé) | **Automatiques par Paystack Transfers** : à chaque échéance (le rythme du super-admin), une fois le délai de remboursement passé, la plateforme envoie le virement au compte de l'entreprise. Le super-admin voit chaque virement, son état (envoyé, réussi, échoué) et le relance s'il échoue. **À vérifier avant le code** : Transfers doit être activé sur ton compte Paystack, pour les francs CFA et les moyens de ton pays (banque, mobile money). S'il ne l'est pas, je te le dis et l'on garde « marquer payé » en secours |
| **Les coordonnées de reversement** | Saisies par le propriétaire : banque ou mobile money, titulaire. Paystack les vérifie et en fait un « destinataire » ; nous ne gardons que sa référence et les quatre derniers chiffres |
| **Les remboursements** | Dans le délai réglé par le super-admin, demandés par l'acheteur et accordés par le super-admin ; remboursés par Paystack ; l'accès est retiré et la vente sort du prochain reversement |
| **Les avis sur la vitrine** | Ceux des acheteurs seulement. Les avis des salariés restent internes |
| **L'attestation de l'acheteur** | Au modèle de l'entreprise qui vend, avec sa page publique `/verifier/{code}` |
| **Les coupons de vente** | Un code, un pourcentage, une date de fin et un nombre d'utilisations, par formation. Dans la dernière PR |
| **Les taxes** | Un prix affiché tout compris, sans calcul de TVA dans ce palier. À revoir avec ton comptable |
| **Dans la conversation** | Rien de nouveau dans ce palier : mettre en vente reste un geste de l'écran, avec la validation du super-admin |

## Le découpage en six PR

| PR | Contenu |
| --- | --- |
| **1. Mettre en vente** | Table `listing` (formation, prix, texte, état : brouillon, soumise, en ligne, refusée, retirée ; motif). Leçons en aperçu libre ; option communauté des acheteurs. Un onglet Vente dans le constructeur. Côté super-admin : les formations à valider, valider ou refuser avec un motif, retirer ; le taux de commission, le délai de remboursement, le rythme des reversements ; les catégories de la vitrine |
| **2. La vitrine publique** | Sans connexion : l'accueil de la place de marché, la recherche, les catégories, la page d'une formation (présentation, programme, leçons en aperçu, avis d'acheteurs, l'entreprise qui vend, le prix) |
| **3. Le compte acheteur et l'achat** | L'inscription acheteur sans entreprise ; « Acheter maintenant » puis Paystack (référence `buy-`), vérification et webhook ; tables `purchase` et `purchase_item` (le prix, la commission et la part des frais de chaque formation) ; « Mes achats », le lecteur, les quiz et l'attestation de l'acheteur ; le forum et les annonces si l'option est ouverte. **La nouvelle règle d'accès** : un achat payé ouvre ces formations, et elles seules, à leur acheteur |
| **4. Le panier** | Ajouter, retirer, voir le total ; le panier du visiteur gardé dans son navigateur, rejoint à l'inscription ; un seul paiement pour tout le panier ; une formation déjà achetée ou retirée de la vente sort du panier |
| **5. Revenus et reversements** | Côté entreprise : les ventes, les revenus nets de commission et de frais, les reversements à venir et passés, les coordonnées de reversement (le destinataire Paystack). Le virement automatique à chaque échéance par Paystack Transfers, suivi par son webhook. Côté super-admin : les virements, leur état, la relance d'un échec ; les demandes de remboursement, accordées ou refusées. Tables `payout` et `payout_account` |
| **6. Les coupons** | Table `listing_coupon` ; un code saisi avant de payer ; le prix réduit vu par l'acheteur, compté dans les revenus |

À chaque PR :
- **les tests de cloisonnement**, renforcés : l'acheteur n'atteint que la formation achetée (ni les autres formations de l'entreprise, ni ses membres, ni son suivi) ; une formation non validée, retirée ou remboursée est fermée ; une entreprise ne voit pas les ventes d'une autre ; seul le super-admin valide et marque payé ;
- **l'accès aux vidéos** : la vidéo d'une leçon en aperçu est lisible sans achat, les autres non ;
- phpunit, phpstan, phpcs, la compilation du front et les traductions ;
- un essai réel à l'écran, en clair, en sombre et sur mobile ;
- une note de ce qui reste.

Aucune fusion sans « fusionne » et une CI verte.

**Le modèle laisse la place**, sans les construire, aux taxes, aux formations vendues en lot, et aux litiges du super-admin (palier 7).

## Ton test du palier

1. Tu mets une formation en vente, avec un prix et deux leçons en aperçu, et tu la soumets.
2. En super-admin, tu la valides : elle apparaît sur la vitrine publique.
3. Sans être connecté, tu ouvres sa page et tu regardes une leçon en aperçu ; les autres restent fermées.
4. Un compte acheteur s'inscrit, met deux formations au panier, paie les deux en une fois par Paystack en mode test, suit l'une et obtient son attestation. Il ne voit rien d'autre de ton entreprise.
5. Dans Vente, les ventes apparaissent, avec ton revenu net de commission et de frais Paystack.
6. À l'échéance, le virement part par Paystack (mode test) ; le super-admin le voit réussi, et ton entreprise le voit reçu.

**À préparer** : les clés de test Paystack sont à ressaisir dans l'administration pour les étapes 4 et 6, et Transfers est à activer sur ton compte Paystack. D'ici là, la pile de test garde son faux Paystack.
