# De la commande au tutoriel • preuve Lumen

[Décision](README.md) · [Recette par module](01-parcours-utilisateur.md) · [Code et contrôles](02-controles.md)

## 1. [Commande du film](http://127.0.0.1:8000/app/chat/01a29170-bcea-702e-b116-adbb86018f89)

**Attente.** Une capsule de 20 à 25 secondes, trois scènes, 16:9, voix française, sous-titres, charte, L-42 et sa correction. L’atelier a été accepté après l’indisponibilité du moteur 2D court dans ce chat. Le style choisi est « Encre Sieni ». Le scénario est apparu sans ses images. Le projet a été conservé pendant l’actualisation du conteneur et la fabrication a été confirmée dans l’interface après vérification des fichiers du nouveau moteur.

**Résultat côté utilisateur.** « Le film n'a pas pu être fabriqué : fetch failed. Redemandez-le pour le refaire. » Le catalogue est resté à 38, sans Lumen. Le travail n’est pas livré. Demander une nouvelle génération reviendrait à refaire un travail déjà produit.

**Résultat côté studio.** Projet `01a29172-4984-73a1-a01e-fac24952b301`. MP4, SRT et affiche dans le répertoire de livraison. Deux tentatives, échec du dépôt, état final `failed` à 03 h 35 et durée déclarée de zéro. La seconde a réutilisé le rendu. J’ai vérifié que la copie MP4 et le SRT de contrôle sont identiques aux fichiers de livraison par leurs empreintes SHA-256. Aucune réécriture de statut. Le fichier observé sur le disque du studio ne constitue pas un succès de livraison dans DemoBox.

| Mesure | Film brut du studio | Tutoriel dérivé |
|---|---|---|
| Fichier de contrôle | `Lumen.mp4`, 8 442 454 octets | `Lumen-lecture.mp4`, copie locale du flux HLS pour lecture, sans réencodage |
| Durée | 21,700 s audio et 21,667 s vidéo | 53,450 s annoncées, 53,433 s vidéo |
| Image | 1920 × 1080, H.264, 24 i/s, 520 images décodées | 1920 × 1080, H.264, 30 i/s, 1 603 images |
| Audio | AAC, −14,0 LUFS intégrés, crête vraie −1,5 dB, plage 1,5 LU | AAC, −16,2 LUFS intégrés, crête vraie −0,4 dB, plage 13,5 LU |
| Sous-titres | 7 entrées SRT séparées | 13 entrées WebVTT séparées |
| Jugement | Base utilisable après retouche du rythme | **À refuser en diffusion à cause des voix superposées** |

**Écoute sur toute la durée et lecture visuelle par échantillonnage.** Les voix sont en français. Sur l’original, la musique et les sons brefs de feutre donnent une identité, mais les attaques répétées concurrencent les nombres. « Cas L-42 » se lie à l’oreille. Tester la diction « Ticket, lettre L, quarante-deux ». La mention fictive est discrète. Le contraste des grandes lettres et le code orange du P1 sont efficaces. L’écriture simultanée de plusieurs feutres couvre temporairement ce qu’il faut lire.

| Temps film | Ce que je vois et entends | Changement à demander au moteur |
|---|---|---|
| 0 à 4,6 s | Seuil P1, délai et accusé corrects. Les marqueurs cachent une partie du texte en cours d’écriture. | Afficher d’abord le seuil, puis une seule action à la fois. Prononcer « accusé de réception » dès la première règle. |
| 4,7 à 8 s | P2 et deux heures sont audibles. Vers 6,96 s le travelling floute déjà le délai à peine terminé. | Déclencher le déplacement après la fin de l’écriture, de la phrase et une pause lisible. |
| 8,1 à 12,6 s | L’inconnu et la bonne action sont là. À 11,5 s, la consigne soulignée quitte déjà le cadre. | Garder « Demander le nombre » entièrement visible pendant au moins une seconde après le dernier trait. |
| 12,65 à 21,7 s | L-42, 09 h 05, 3 clients, P1, 09 h 15 et la trace dans le ticket sont cohérents. Vers 20 s le feutre écrit encore « ticket ». À 21,25 s la coche est visible. | Prolonger l’arrêt final de 1,5 à 2 s, dans le budget des 25 s. Découper la dernière entrée SRT en alerte puis trace. |

L’analyseur du second passage a lui-même signalé le problème de lecture de P2 dans sa fiche de vigilance. C’est une bonne détection qui n’a pas empêché sa reproduction dans les captures du guide.

## 2. [Réimport manuel du même MP4](http://127.0.0.1:8000/app/chat/01a29185-22d6-70bd-aede-90064d50f9c8)

Le nouveau chat a reçu le MP4, sans la procédure, sans le SRT et sans redonner les règles. Demande de tutoriel français commenté avec guide, diapositives et contrôle de synchronisation. Le chat annonce que le montage ne démarrera qu’au clic. Aucune deuxième confirmation n’a été donnée. L’analyse du fichier puis le montage et les documents se sont enchaînés côté serveur.

- Traitement `01a29186-9e3b-701c-8d87-702bbb173178`, mode formation, une tentative. De 03 h 37 min 28 à 03 h 39 min 25, soit 117 secondes pour l’analyse. Coût de celle-ci, 360,4832 crédits déjà inclus dans les écritures de texte.
- Média `01a29188-5d37-72e2-ab67-a2bae8e254f7`. Premier état prêt sur 21,7 s avec sept repères et documents en attente. Puis montage à 53,45 s avec treize repères. Puis disponibilité des documents. Le statut prêt recouvre donc plusieurs niveaux de finition.
- Titre de catalogue **Panne P1 ou P2 ? Le bon réflexe pour classer et traiter un incident**. Le service de bibliothèque a retourné 39 entrées, et sa méthode de sélection renvoie bien ce média. Le nom généré ne contient ni « Lumen » ni « RECETTE ». Conserver les termes du brief dans les métadonnées de recherche.
- Trois variantes, 42 segments et 65 objets vérifiés pour cet élément. Le champ d’export MP4 autonome est vide. La copie de lecture est une vérification du flux utilisateur côté serveur. Elle ne valide aucun bouton de téléchargement.

### Pourquoi le mix est à refaire

L’introduction présente la formation sur un écran de marque et une voix seule. Le passage à la source change brutalement le niveau et fait intervenir deux narratrices. À environ 8,3 s les deux attaques de « Trois clients » se recouvrent. Entre 12,45 et 16,8 s on entend à la fois le référent et deux formulations de l’accusé. Même problème vers 17,5 s pour P2, 23,7 s pour le nombre inconnu, 29,4 s pour L-42 et 34,65 s pour l’heure limite. Vers 39–42 s la trace est répétée. La fin redevient intelligible vers 42,9 s mais la formulation de « réception » mérite une réécoute. Le carton final reprend le titre au lieu de montrer les trois réflexes récités. Les silences et coupures de la musique fragmentent l’ensemble.

**La source est déjà parlée.** Préserver cette voix seule ou la remplacer intégralement, selon le choix du créateur. Réserver le mixage aux ambiances et signaux utiles. Proposer une écoute comparative de six secondes sur la première règle. Le dernier VTT occupe un seul bloc de plus de dix secondes. Segmenter sur la respiration, viser deux lignes par écran, caler le texte sur la voix effectivement audible, vérifier les nombres et éviter d’ajouter une autre voix pour corriger un sous-titre.

**Deux chronologies coexistent.** La fiche de vigilance indique 0,3 s pour le premier seuil, 12,7 s pour L-42 et 17,8 s pour la dernière trace. La vidéo montée les place à 8,3 s, 29,4 s et 39 s. Étiqueter ces temps « source » ou les convertir sur le montage final pour les utilisateurs. Afficher la génération et la version du montage dans les ressources.

### Les autres livrables

| Support | Contrôle effectué | Valeur et correctif |
|---|---|---|
| Guide PDF | Six pages. Couverture avec la réponse L-42, sommaire puis étape 1, étapes 2–3, 4–5, 6–7, conclusion. | Style éditorial propre, mais la réponse est révélée d’entrée. Dernière page presque vide. Compacter la conclusion, présenter les règles comme un choix et réserver la correction pour la fin. |
| Slides automatiques | Huit pages, couverture et sept étapes, relues séparément des quatre pages créées dans le studio. | Même gabarit avec loupe, titres longs et peu de place pour l’action. Utiliser une comparaison P1/P2, une exception et un cas. Éviter deux résumés redondants par page. |
| Sept images PNG | Toutes inspectées. Sur la 1, P1 est encore en cours d’écriture. Sur la 2 et la 7 la loupe coupe des mots. Sur la 6 elle montre P1 alors qu’on attend l’heure limite. | Détecter les lettres stabilisées et les mots complets. Adapter le cadrage à la règle, retirer curseur simulé et loupe s’ils ne montrent aucune commande. |
| Sept clips | Sept flux sans piste sonore, de 1,48 à 4,48 s à 25 i/s. Décodage complet, contrôle visuel début/milieu/fin. Sur 2 à 7, zone centrale noire uniquement à la première image, soit 40 ms. Le premier clip se termine avant la fin du dessin P1. | Mauvaise vignette possible et flash entre extraits. Aligner les horodatages initiaux avant composition et prolonger la dernière image utile. Annoncer « Animation muette ». |
| Fiche de vigilance | Trois prérequis, onze repères sonores, sept mises en garde et astuces. Identifie la différence entre prévenir et résoudre, le seuil exact et la coche illustrative. | Très bonne base de contrôle. Distinguer la piste source et la piste montée. Une alerte de lisibilité doit déclencher une correction ou demander validation. |
| Quiz issu de l’analyse | Six questions relues avec choix, bonnes réponses et explications. Trois clients, actions P1 à choix multiple, deux clients, effectif inconnu, calcul 09 h 15, fausse affirmation sur la trace. Seuil 80 %. | Meilleure couverture que le premier QCM. Valider la compréhension sur un cas inédit. Le JSON a été contrôlé, ce quiz secondaire n’a pas été passé dans une formation. |

## 3. Critère de sortie proposé

Une seule validation du scénario doit produire une URL de lecture et des fichiers ouvrables. Vérifier depuis la bibliothèque et en aperçu apprenant que les horodatages suivent la version montée, qu’un seul discours est intelligible, que la zone du délai reste lisible et qu’aucune image initiale du sujet n’est noire. Un échec de transfert doit proposer la reprise du dépôt sans refaire payer le rendu. Comparer l’original et le résultat dérivé avant de déclarer la régression corrigée.
