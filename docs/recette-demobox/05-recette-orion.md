# DemoBox • Recette Orion du 20 décembre 2026

[Recette initiale](README.md) · [Corrections Nova](04-contre-recette-nova.md)

La [campagne Atlas](06-recette-atlas.md) a repris chacune des quatre réserves ci-dessous avec de nouvelles créations. Elle donne la décision à jour.

## Décision à la fin d’Orion

**Clôture locale avec réserves sur les scénarios vérifiés.** Les quatre blocages de Nova restent levés sur le périmètre testé. Les réserves sur la voix, la fidélité graphique, la continuité des parcours et les essais en conditions réelles empêchent une validation générale de production.

La campagne vérifie le parcours créateur local dans **Yves Sieni Business**. Les générations réelles portent sur Orion. Les inscriptions, ajustements financiers, deux participants et pannes réseau ont été testés avec des données éphémères. Les tests Chrome automatisés utilisent les composants compilés et une API simulée. Les tests PHP utilisent le routeur et MySQL isolé. Ces deux groupes complètent les essais manuels sur le service réel.

Le cas de contrôle impose trois règles. Dès trois colis, prévenir le quai sous douze minutes et noter son accord. Pour un ou deux colis, ranger sous une heure. Demander la quantité si elle manque. La note O17 est fictive et reste indexée dans la base partagée. Le périmètre du nouvel agent est restreint à cette seule note. Aucune invitation, publication, mise en ligne publique, modification de la charte ou recharge réelle pendant Orion.

## Verdict par module

| Module | Création ou situation rejouée | Résultat et portée |
|---|---|---|
| [Formations](http://127.0.0.1:8000/app/courses/01a29228-9196-7143-be54-bdd9c6f9d745/preview) | [Orion] Réception, deux leçons de texte, cinq questions | Aperçu visible sur la carte. Le statut indique Brouillon. Deux leçons lues. 5/5 pour un seuil de 80 %. Les exemples couvrent le seuil, la preuve et la quantité inconnue. Le parcours d’un véritable inscrit de test a été joué séparément sur MySQL. |
| [Agents Live](http://127.0.0.1:8000/app/webinars/01a29228-6be7-70a1-8063-5d4767255457) | Alex, note O17, quatre cas de calcul et plusieurs répétitions | En passant à Sources choisies, 25 sources deviennent zéro, puis une après indexation. Le tarif Odoo absent est refusé. 09 h 55 donne 10 h 07. 23 h 56 donne 00 h 08 le lendemain. La reprise T31 restaure les échanges sur le bon écran. Le compteur de temps redémarre. Deux participants de test ont des votes distincts dans une même salle. |
| [Parcours](http://127.0.0.1:8000/app/paths/01a29229-2dc5-7082-9bd1-470a6dfd6e27) | [Orion] Quai, puis parcours de test avec deux cours vidéo | Publication du brouillon bloquée avec motif. Deux vidéos de 9 secondes donnent 18 secondes côté apprenant. Refus du deuxième cours, déblocage après le premier, puis progression complète. Test complémentaire de conservation du certificat v1 et de la recertification v2. Une modification de la composition du parcours reste dynamique. Le produit ne fige pas une copie intégrale du parcours à chaque inscription. |
| [Base de connaissances](http://127.0.0.1:8000/app/knowledge/sop/01a29229-7b77-7271-a62f-1c33a0082bc2) | Trois pages de présentation en brouillon et une présentation neuve par exécution Chrome | Les trois pages sont lisibles et conformes à la consigne. Les deux menus envoient un contenu identique au moteur d’impression. Les PDF ont une signature valide. Le test de tracé crée cinq cartes et vérifie les deux sens d’une flèche verticale. Les ports manuels sont conservés. Aucun algorithme ne garantit un chemin libre si les obstacles ferment tous les passages testés. |
| [Brand Kit](http://127.0.0.1:8000/app/brand-kit) | Capture, nouveau PDF et MP4 dans le contrôle local. MP4 aussi testé avec la charte réelle | Le test interroge les pixels et signale les approximations. Sur le film, zéro teinte exacte sur quatre à 0,8 s, 4 s et 7,2 s. À 7,2 s les plus proches sont #2867E5, #0F1629, #EA5C08 et #F8FBFD. La proximité ne prouve ni l’origine de la substitution, ni l’application au bon rôle graphique. |
| [Bibliothèque](http://127.0.0.1:8000/app/library) | Film Orion et deux nouveaux médias de test dont un archivé | Avant livraison, pages 1 à 18 et 19 à 36 sur 45. Recherche Orion vide avant livraison, puis 1 actif et 0 archivé après livraison. Les mots saisis, le tri, les onglets et les compteurs s’appliquent avant pagination côté serveur. Seules les vignettes de la page sont signées. La projection du catalogue entier reste en mémoire PHP pendant le filtrage. |
| [Inspiration](http://127.0.0.1:8000/app/inspiration) | Style Encre Sieni, nouveau film puis extrait mesuré, question fictive de salarié | 15, 30 et 60 secondes estimées à 1 375, 2 750 et 5 500 crédits par le moteur de confirmation. L’extrait du nouveau film s’arrête à 6,024 s sur 8 s. Les styles sans vidéo dans la bibliothèque montrent un aperçu fixe identifié. Le test navigateur vérifie la présence du sujet et l’ordre de création du fil puis du passage en traitement. Le test serveur vérifie le regroupement, la mise de côté et la réouverture. |
| Configuration | Reçus synthétiques, panne simulée après soumission | Le journal conserve le motif complet et les soldes de recharges avant et après, indépendamment du forfait. Les essais répétés avec la même opération ne créent qu’une écriture. Après perte de la réponse et rechargement du même onglet, Chrome renvoie le même montant, motif et identifiant. Les anciens mouvements restent sans reçu rétroactif. |
| [Chat](http://127.0.0.1:8000/app/chat/01a29227-d08e-7267-b89e-2dfc5cbf5d4f) | Document v1, formation, agent, parcours, présentation puis trois types de canevas en coupure simulée | Le premier document est resté dans le chat. Une deuxième demande explicite a produit le SOP avec deux confirmations. Le test coupe le réseau sur les canevas document, scénario et vidéo puis vérifie une nouvelle lecture des ressources. Les modifications locales en cours ne sont pas remplacées automatiquement. Les coûts de film et de visionnage sont lus côté serveur. |


## Contrôle des nouvelles créations

Le [film Orion](http://127.0.0.1:8000/app/chat/01a29228-35f4-70a9-8a67-4a318f6276b0) dure huit secondes en 1 920 × 1 080 à 24 images/s. Les trois colis et les deux horaires sont lisibles sur le papier dessiné. Une seule voix féminine dit « Trois colis à neuf heures cinquante-cinq. Prévenir le quai avant dix heures sept. » Les deux opérations de 454,141820 et 662,364120 crédits correspondent au montant affiché de 1 116,50594 crédits pour le montage v1.

Le film remplit sa fonction de rappel court. Il ne suffit pas à enseigner toute la procédure. « Avant 10 h 07 » dans la consigne vidéo exclut 10 h 07 dans le quiz, alors que « sous douze minutes » dans O17 peut inclure cette minute. Avant de diffuser, retenir une formulation unique, par exemple « au plus tard à 10 h 07 », dans le brief, la voix et les réponses attendues.

| Nouvelle analyse | Crédits | Contrôle |
|---|---:|---|
| [U1](http://127.0.0.1:8000/app/chat/01a29233-fcd1-70b2-ae32-77d95542e900) | 273,002400 | Réimport du film. Trois exports sur quatre restaient désactivés jusqu’au rechargement. Le chat continue désormais de vérifier les documents une fois la vidéo prête et borne les nouvelles tentatives en cas d’erreur. |
| [U2](http://127.0.0.1:8000/app/chat/01a2923e-36ce-7067-905c-37cd1fecf205) | 257,616920 | Réimport du résultat U1. Les trois actions indisponibles se sont activées dans le menu resté ouvert. Les quatre actions étaient utilisables sans actualisation. |
| [U3](http://127.0.0.1:8000/app/chat/01a29244-0f8f-738d-aebf-c61965680b95) | 260,547320 | Réimport U2 après séparation de la version des documents et de celle du montage. Analyse et rendu en une tentative chacun. La mention Documents v1 est apparue sans rechargement. Le menu s’est refermé pendant la transition. À sa réouverture les quatre exports étaient actifs. |

Les trois lectures HLS reconstituées ont été écoutées intégralement. Les deux sous-titres reprennent les horaires. Aucun doublage concurrent audible. Les contrôles portent aussi sur des images à 0, 2,5, 5 et 7,5 secondes, cinq étapes, cinq captures, cinq extraits, cinq pages de guide, six de diaporama et six questions par analyse. Le texte est présent sur chaque page. Pour huit secondes de contenu, ces supports sont répétitifs. Un rappel et une question de mise en situation suffiraient pour cet usage.

### Contrôle vocal

Dans T33, six colis reçus à 16 h 53 donnent 17 h 05 à l’écrit pendant l’introduction. Dans la répétition suivante avec O17, quatre colis à 07 h 52 donnent 08 h 04 et la consigne de noter l’accord du quai. L’écoute de la sortie audio et la réponse écrite concordent. Une seule transcription finale apparaît. L’accueil peut encore évoquer la prise en main d’un logiciel pour ce cas logistique.

La question sur la capitale du Pérou obtenait un score trompeur de 50 %. Le simulateur corrigé ne renvoie plus de source pour ce cas. Alex utilise une note et la scène indique correctement l’absence de PDF. Le numéro de page est transmis lorsqu’il existe et la consigne demande de le citer. La citation orale d’une page précise et deux interlocuteurs audio simultanés restent à démontrer.

## Vérifications reproductibles

- [Scénarios Chrome](../../web/tests/e2e/recette-orion.mjs) sur le produit compilé. Depuis le dossier web, lancer `node tests/e2e/recette-orion.mjs` avec la variable ORION_MP4 pointant vers le film local pour inclure le contrôle vidéo. Les deux PDF de présentation font chacun 36 813 octets. Le cas de capture retrouve deux couleurs sur trois. Le contrôle PDF passe après correction de la libération des ressources PDF.js.
- Les coupures simulées couvrent la récupération des données et du rendu. Le lecteur signale aussi les erreurs de chargement du module HLS. Le test du canevas simulé ne reproduit pas une panne prolongée d’un flux HLS réel.
- Le test VideoLeaseTest prend un verrou MySQL depuis une autre connexion. Après 90 et 150 secondes, la tâche protégée reste intacte. Une fois le verrou libéré après cinq interruptions, elle est déclarée en échec sans nouveau débit. La reprise des tâches abandonnées intervient à partir de 120 secondes au lieu de 900, selon la fréquence du planificateur.
- La compilation Vite, les contrôles des primitives et de traduction et les 24 tests Node ont réussi.

- La suite PHP finale compte 2 470 tests réussis et 22 599 assertions.

## Coûts observés

Les quatre créations vidéo représentent 1 907,672580 crédits de film et d’analyse, hors échanges annexes. Sur l’espace entier entre 06 h 32 et 07 h 08 min 39 s UTC, le journal totalise 4 183,823666 crédits consommés, dont les opérations de texte, fichiers et voix. Ce relevé peut inclure d’autres usages. Le solde observé est de 83 446,809962 crédits.

## Environnement

La migration [Version20261220062000](../../web/migrations/Version20261220062000.php) a été appliquée localement. L’image de l’application a été reconstruite à partir de l’image locale précédente avec les ressources compilées. L’ancienne version reste disponible sous `demobox-local/agent-formation-app:before-orion`. Le conteneur applicatif a été recréé avec ses volumes. Une synchronisation SOP a rencontré une erreur 502 transitoire au redémarrage puis a repris. Aucune mise en production.

Les scénarios ont été rejoués par groupe de corrections fonctionnelles. Les tests isolés de panne, de concurrence et de comptabilité utilisent des données neuves sans provoquer ces incidents sur l’espace partagé. Il n’y a pas eu de création réelle indépendante après chaque modification de code.

