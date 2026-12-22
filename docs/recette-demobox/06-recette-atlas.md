# DemoBox • Qualification Atlas du 20 décembre 2026

[Contexte et campagne Orion](05-recette-orion.md)

## Décision du 20 décembre 2026

**Les quatre réserves fonctionnelles d’Orion sont levées sur la version locale testée.** Avis favorable pour le passage en production sur ce périmètre fonctionnel. Les essais de création se sont déroulés dans **Yves Sieni Business**. Les tests d’inscription utilisent le routeur et une base MySQL isolée. La campagne ne mesure pas la capacité sous charge d’une infrastructure distante. Aucun déploiement n’a été effectué.

| Réserve | Vérification décisive | Résultat |
|---|---|---|
| Réponses vocales | Deux clients connectés au relais réel, questions de synthèse simultanées, écoute et contrôle des pages | La priorité à la couverture déchirée est respectée. Pages 2 puis 4 annoncées et affichées. |
| Fidélité visuelle | Image par image sur une nouvelle copie RVB téléchargée | Quatre teintes de la charte présentes sur les 240 images du WebM. Le MP4 compressé reste destiné à la diffusion. |
| Stabilité du parcours | Deux cohortes, changement d’ordre, retrait et reprise, suppression d’une étape encore requise | Ordre et acquis conservés. Pas de certification anticipée. Leçon nécessaire protégée. Les droits restent vérifiés. |
| Conditions réelles | Générations payantes, réimport, correction du quiz, coupures plus longues que la validité des liens et reçu interne | Le [cours final](http://127.0.0.1:8000/app/courses/01a293a1-e2d1-7111-8040-0ad11f02603a/preview) correspond au [tutoriel](http://127.0.0.1:8000/app/chat/01a2939e-cb53-7152-b142-4dc1ff7d5df1). Échec et réussite du quiz vérifiés. Un seul ajustement de crédit. |

L’exemple à montrer en priorité est **Visites du musée**. Une vidéo de 12 secondes et une seule question suffisent ici pour apprendre à orienter deux groupes. Le guide et la diapositive reprennent les horaires. L’auteur voit le plan avant l’assemblage. L’apprenant obtient l’explication adaptée à sa réponse. Les essais rejetés ci-dessous retracent les défauts détectés avant les corrections.

## 1. Agents Live

**Critères.** Le renvoi doit désigner le passage imprimé qui justifie la décision. Une exception doit prévaloir sur la règle générale. Une référence absente ne doit pas être inventée. Deux participants doivent recevoir la même émission et pouvoir poser deux questions distinctes sans mélange de leurs microphones.

| Création | Situation réelle | Constat |
|---|---|---|
| [A1 • Caisses](http://127.0.0.1:8000/app/webinars/01a29255-2f8a-71ff-ab83-64f27cd35c0c) | Scellé rompu et bordereau turquoise, puis registre du lot | Dans Chrome, Clara a lu page 3 et zone violette, puis page 4 et registre bleu. Sur deux micros simultanément connectés, la première référence est arrivée pendant la réponse à la deuxième personne. Essai rejeté. |
| [A2 • Mallettes](http://127.0.0.1:8000/app/webinars/01a2925b-5af7-7277-be17-781f6ee7ddef) | Lou puis Ana | Page 3 et bureau six puis page 2 et casier rouge. 34,76 secondes d’émission identique. |
| [A3 • Enveloppes](http://127.0.0.1:8000/app/webinars/01a2925d-f348-72e4-8a6c-190e0bc50cec) | Ana puis Lou, sans demander de numéro | Page 2 et corbeille jaune puis page 4 et tiroir onze. 38,18 secondes d’émission identique. Autre essai écrit en cours d’exposé, la page 3 était citée dans le texte mais la scène restait sur la première page et la voix continuait le script. Essai écrit rejeté. |
| [A4 • Musée](http://127.0.0.1:8000/app/webinars/01a29265-835c-723d-9b86-a98e7868b1ea) | Retour en décembre et rabat déchiré | 38,58 secondes communes. Page 4 et vitrine dorée puis page 2 et salle bleue entendues. Sur question écrite, l’annonce du coffre argenté a projeté la page 3. Un autre cas a renvoyé un faux refus. Après correction, trois questions via le service réel donnent la salle bleue et la page 2 en décembre comme en juillet et un refus pour le prix absent du PDF. |
| [A5 • Livres](http://127.0.0.1:8000/app/webinars/01a2926a-8a27-7002-b04d-10c2f8093d71) | Retour de novembre avec couverture déchirée | L’écrit et la transcription intégrale donnent la page 2, le relieur et la salle orange. La scène a basculé sur la deuxième page. L’enregistrement de la sortie Chrome couvre le début de la phrase. |

**Réserve levée sur le périmètre testé.** L’essai simultané final A5 a donné 38,76 secondes communes, écoutées en intégralité. Lou a obtenu la page 2 et le relieur en salle orange. Ana a obtenu la page 4 et le panier bleu, à droite du guichet. Aucune des deux questions ne demandait de numéro. Les événements de scène indiquent 2, 4 puis 1 au retour à la présentation.

Le service utilisait le mauvais champ des résultats de recherche. Il respecte désormais les sélections vides et retrouve la page à partir des mots effectivement imprimés. Un extrait identique sur des pages distinctes ne désigne pas une page unique. Le contexte vocal reçoit les extraits même quand l’agent dispose de notes. L’interface distingue réponse écrite et lecture. Le relais compare le numéro et les mots de la transcription, peut redemander une fois la lecture puis signale une lecture non confirmée. Le suivi de la scène utilise les commandes du présentateur, le numéro prononcé et, à défaut, des termes propres à une seule page.

Le [test à deux participants](atlas-live.mjs) utilise le vrai relais local, le service vocal configuré et deux connexions WebSocket distinctes en répétition privée. Les deux questions sont produites par synthèse vocale française locale et transmises en temps réel à 24 kHz. Chaque client demande la parole au même moment. Une trame du client en attente doit être écartée. Les pistes reçues sont comparées octet par octet aux questions d’origine et la diffusion de l’animateur est comparée entre les deux clients. Ce test couvre l’arbitrage des micros et le son reçu, sans faire intervenir deux personnes physiques. Le rapprochement de la transcription par le produit est une aide, seule l’écoute vérifie ce qui est prononcé.

## 2. Brand Kit et atelier de films

**Critères.** Commander un film sans saisir les codes couleur. Vérifier les rôles dans le scénario, puis mesurer les pixels du fichier final par un autre chemin que l’encodeur. Tester le téléchargement et la lecture avec le son. L’espace conserve sa charte.

Le scénario fixe les couleurs par rôle. Une retouche garde cette référence même si la charte a changé. Le MP4 de diffusion reste disponible. La copie RVB facultative, au format WebM VP9 sans perte en mode GBR, rapproche les pixels dont les trois composantes sont chacune à six niveaux au plus d’une couleur de la charte. Les autres restent inchangés par rapport au MP4 décodé. Les couleurs très voisines d’un élément photographique peuvent donc aussi être corrigées. Cet export est destiné en priorité aux illustrations en aplats. L’audio est réencodé. Aucun modèle payant n’intervient dans la copie.

### Premier film et corrections

Le [casier B, B1](http://127.0.0.1:8000/app/chat/01a2927e-d855-70eb-a92a-3970a0d8dc05) coûte 1 176,029470 crédits de film. Le titre, les traits, l’enveloppe et le casier reprennent les couleurs prévues. L’écoute de chaque fichier donne une voix seule et une seule consigne. Le sous-titre va de 0,90 à 5,00 secondes. La lecture Windows de cette copie signale un avertissement de lecture d’en-tête Opus avec FFmpeg 8.0.1, sans interruption ni erreur de sortie. Le décodeur du serveur lit les 401 trames audio sans avertissement.

| Copie de B1 | Poids | 0,8 s | 4 s | 7,2 s |
|---|---:|---:|---:|---:|
| MP4 | 234 775 octets | 0/4 | 1/4 | 1/4 |
| WebM RVB | 1 462 401 octets | 3/4 | 4/4 | 4/4 |

[Comptage indépendant](atlas-rgb.mjs) sur les 192 images en 1 920 × 1 080. Le bleu est présent sur 188 images, le bleu nuit sur 192, l’orange sur 166 et le fond sur 192. Le contrôle local de Chrome concorde aux trois instants. Deux écarts justifient un nouvel essai. L’ouverture n’inclut pas encore le repère orange. Le lien vers le stockage a été bloqué par Chrome malgré une lecture réussie de l’objet par le serveur. L’application sert désormais la pièce jointe à la même adresse que le lecteur avec reprise par plages d’octets. Le compteur mesure également la présence simultanée des teintes. Le studio reçoit une consigne de contrôle sur l’ouverture et la fin du film quand l’auteur demande des teintes permanentes.

### Deuxième film

[Quai cinq, B2](http://127.0.0.1:8000/app/chat/01a292dd-79e1-72a8-896b-3a0ad8e9c525) a coûté 355,679940 crédits de scénario et 507,040930 de fabrication. La navette bleue se dirige vers le panneau orange. La typographie bleu nuit reste lisible et le cadran marque bien 14 h 20. Une voix féminine indique le quai et l’heure. Le sous-titre est visible dans le lecteur à partir de 0,5 s. Après rechargement, le lien a transmis 4 250 052 octets en HTTP 200, exactement la taille en stockage. Une seule opération de copie et aucun nouveau débit de film.

Le MP4 de 292 531 octets conserve seulement l’orange à l’identique aux trois mesures Chrome. Le WebM réunit les quatre couleurs sur chacune des 192 images. Le comptage indépendant retrouve exactement les volumes de l’atelier, soit 5 720 502 pixels bleus, 47 479 162 bleu nuit, 42 276 227 orange et 297 290 524 de fond. À 0,8, 4 et 7,2 s, le Brand Kit donne 4/4. Le même avertissement du décodeur Windows sur la fin de piste Opus a conduit à vérifier un autre encodage audio compatible WebM, Vorbis.

### Troisième film et reprise de téléchargement

[Rendre le badge, B3](http://127.0.0.1:8000/app/chat/01a292e5-7831-73d9-8499-935ce4989ffe) a coûté 1 267,209900 crédits film. Les deux fichiers de 9 secondes donnent une consigne en deux temps, retour du badge au comptoir trois et signature du registre. Les sous-titres vont de 0,40 à 2,95 puis de 3,05 à 4,90 secondes. Le MP4 pèse 551 718 octets et le WebM 12 095 793. La lecture Vorbis est complète et sans avertissement sur le poste. Les quatre couleurs sont présentes ensemble sur les 270 images à 30 images par seconde. Le contrôle indépendant retrouve 55 552 847 pixels bleus, 8 845 250 bleu nuit, 7 335 779 orange et 478 233 206 pour le fond. Chrome confirme les quatre couleurs à 0,9, 4,5 et 8,1 secondes.

Deux requêtes de téléchargement ont été interrompues après 7 644 210 et 4 063 232 octets, malgré un statut HTTP 200. Le lecteur contrôle désormais les plages de 4 Mio, relance la plage interrompue et vérifie la longueur avant de proposer l’enregistrement. Le nouvel essai dans Chrome a transféré 4 194 304, 4 194 304 et 3 707 185 octets avec trois réponses 206, soit le poids exact. Les tests automatisés couvrent également la plage incohérente, la coupure et le refus d’accès. Pour les fichiers de plus de 96 Mio, le lecteur écrit directement dans le fichier sur les navigateurs compatibles ou délègue le transfert au navigateur.

### Quatrième film après correction du transfert

[La valise bleue, B4](http://127.0.0.1:8000/app/chat/01a292f5-9418-7305-b2fb-ed48a220240a) a coûté 1 280,746280 crédits film pour dix secondes. Le reçu et la valise portent le même numéro 27. Le rapprochement des deux objets est lisible au milieu de la scène. La coche précède la remise de la valise. La voix est seule sur les deux pistes écoutées. Les quatre sous-titres, de 0,70 à 8,90 s, suivent la consigne au guichet six et sa condition.

| Fichier | Taille en octets | Mesures Chrome à 1, 5 et 9 s | Décompte indépendant sur les 240 images |
|---|---:|---|---|
| MP4 H.264 de diffusion | 1 264 042 | 0/4, 0/4, 0/4 | Quelques pixels orange, aucun bleu, bleu nuit ou fond exact |
| WebM VP9 RVB et Vorbis | 24 350 174 | 4/4, 4/4, 4/4 | Les quatre teintes ensemble sur chaque image |

Le nouveau téléchargement donne cinq blocs de 4 194 304 octets puis un de 3 378 654, tous en 206. Chrome annonce la réception complète. Les fichiers relus pour la mesure indépendante proviennent du stockage de DemoBox. Le décompte retrouve exactement les chiffres de l’atelier sur le WebM, avec 14 802 024 pixels bleus, 39 995 466 bleu nuit, 37 399 368 orange et 388 103 552 de fond. Les mesures du MP4 dépendent du décodage. Un pixel orange isolé ne suffit pas à valider l’aplat.

**Réserve levée pour la copie RVB.** Utiliser ce fichier pour un livrable exigeant les codes couleur exacts. Le MP4 et le flux de diffusion restent compressés. Le contrôle ne certifie ni l’apparence sur un écran mal calibré ni la fidélité après réencodage par un autre service.

## 3. Parcours

**Critères.** La liste, l’ordre, les prérequis, les intitulés, la durée, le nombre d’étapes, la progression et l’attestation doivent rester cohérents avec le programme accepté par chaque personne. La simple consultation n’inscrit personne. Un retrait d’accès doit être respecté.

### Créations dans l’espace actuel

Le [fil de création](http://127.0.0.1:8000/app/chat/01a29301-975e-719a-be8e-103a57fd5290) a produit [Vérifier le reçu](http://127.0.0.1:8000/app/courses/01a29302-7f0a-712c-856d-e83769a59e80) et [Remettre le manteau](http://127.0.0.1:8000/app/courses/01a29302-a3c1-70a8-a0c0-2486d3ebb53c). La première leçon oppose 0482 et 0428 en conservant le zéro initial. La seconde refuse de rendre le manteau 0351 sur présentation du reçu 0315, fait prévenir la responsable et fournit un cas d’accord. La correction permet d’agir. Deux confirmations de création ont été présentées et validées.

- [C1 • Consigne au théâtre](http://127.0.0.1:8000/app/paths/01a29302-b1ca-7067-aaf2-c72a59924938) a été assemblé par le chat. L’écran et la base confirment deux cours en ordre imposé, contrôle puis remise.
- [C2 • Accueil de soirée](http://127.0.0.1:8000/app/paths/01a29302-284b-706c-8671-b1a5925d1c25) a été créé manuellement. J’ai saisi une description, activé l’ordre, ajouté les cours en sens inverse et remonté le premier. Après rechargement, la description, la position de chaque formation et le réglage sont conservés. L’éditeur annonce quels inscrits seront concernés par les modifications. Il bloque la publication en expliquant le prérequis manquant.

Les quatre objets sont restés en brouillon, sans inscription ni envoi aux membres.

[C3 • Bénévoles du festival](http://127.0.0.1:8000/app/paths/01a29368-a0a5-71fb-8c45-008d066b34af) a été créé après le dernier correctif de protection des leçons. Il réunit les deux nouveaux cours sur les portes et les lanternes. Le rechargement restitue l’ordre imposé, trois leçons de chaque côté et 11 puis 12 secondes de vidéo. La commande de publication reste désactivée tant que ces cours sont en brouillon.

[C4 • Accueil et horaires des ateliers](http://127.0.0.1:8000/app/paths/01a2938c-348d-7174-88c5-66d6775932ad) a été créé après le correctif d’archivage temporaire. J’ai ajouté le cours des portes puis le nouveau cours des horaires. À la réouverture, le verrouillage de l’ordre est actif. Deux fois trois leçons et 11 secondes par formation. Le parcours et ses deux cours restent en brouillon.

### Vérifications sur le routeur et MySQL isolé

Les [scénarios de recette](../../web/tests/Integration/MySql/LearningPathsTest.php) créent à chaque exécution des sociétés, personnes, cours, leçons et parcours. Ils passent par les requêtes de l’application. Les courriels de test restent capturés.

| Cas | Observation après correction |
|---|---|
| Guichet puis Billetterie | Deux personnes inscrites avant et après réorganisation ont chacune leurs cours, titre, ordre et certificat. Réduire le parcours à un cours ne donne pas une attestation anticipée. L’accès direct à une étape encore verrouillée renvoie 403. |
| Affectation à l’équipe | L’ajout d’une seconde vidéo porte le programme courant de 9 à 18 secondes. L’inscrit conserve 9 secondes. Terminer la nouvelle leçon ne remplace pas l’ancienne. Après retrait d’un cours, l’accès direct répond 404, le titre est masqué et la progression reste à 1 sur 2. Après réouverture, la progression atteint 2 sur 2 avec une date et le titre d’origine dans le suivi. |
| Salle de cinéma | Les cours suivis avant la publication étaient initialement oubliés. Après correction, les acquis sont reconnus dès la publication et à l’ajout d’une formation. Après archivage et republication, les trois profils voient les versions 1, 2 et 3 attendues. |
| Suppression d’une leçon requise | Après retrait du cours de la liste courante, la suppression d’une leçon encore requise par un inscrit à 1 sur 2 répondait 200. Elle est désormais refusée avec un motif et le code 422, de même que la suppression de sa section ou de la formation repassée en brouillon. Un ajout facultatif reste supprimable. La protection prend fin une fois l’étape acquise, sans effacer la progression. |
| Retrait temporaire et reprise | Le défaut se reproduisait aussi si le créateur archivait le parcours avant de supprimer la leçon. Sur un nouveau cas, l’API répond 422 pendant l’archivage, en brouillon et pendant la suspension temporaire du membre. À la republication, l’inscrit conserve ses deux cours et son avancement de 1 sur 2. La suppression définitive du parcours de test répond 204 puis celle de la leçon 200. |
| Reprise d’une base existante | Les requêtes de reprise de la migration ont été rejouées sur des données anciennes simulées. L’inscrit avec une formation terminée et le destinataire d’une affectation en attente retrouvent chacun leur progression. Une personne extérieure avec une inscription au seul cours reste exclue du parcours interne. |

**Réserve levée sur les changements de composition.** Le programme est enregistré par personne à l’inscription effective ou à l’affectation. Les corrections de contenu effectuées à l’intérieur d’une formation restent soumises à son propre versionnage. Les médias, les réponses et les droits ne sont pas dupliqués. Pour un historique antérieur à la [migration](../../web/migrations/Version20261220101000.php), la composition disponible à la migration sert de point de départ. Une ancienne liste déjà écrasée ne peut pas être reconstruite. Aucun inscrit par formation à reprendre dans les parcours publiés de l’espace examiné.

## 4. Inspiration, Chat et livrables en conditions réelles

### De la galerie au premier tutoriel

Dans [Inspiration](http://127.0.0.1:8000/app/inspiration), la galerie de cet espace montrait initialement six extraits et 94 images fixes, pour 99 styles du catalogue et une variante de l’entreprise. Chaque style sans film propose maintenant une animation illustrative de cinq secondes, identifiable comme telle. Elle illustre la composition et le mouvement. Le résultat généré dépendra du sujet. Les couleurs sont dérivées du visuel de référence, la variante utilise son style de base. Un vrai extrait, quand il existe, est prioritaire et limité à six secondes. Si son fichier ne répond plus, la démo est proposée. L’aperçu local n’utilise aucun crédit.

L’essai Chrome couvre la lecture, la pause, le déplacement, la reprise, le choix du style, le retour à la carte par Échap et les animations réduites. L’ouverture seule n’engage aucune fabrication. Le [contrôle sur l’application compilée](../../web/tests/e2e/recette-atlas.mjs) a ouvert et mesuré les 99 animations, dont un échantillon revu visuellement dans les différentes familles. Le même programme teste l’indisponibilité d’un extrait et deux tailles d’écran, avec des données de catalogue isolées. Il ne fabrique pas 99 vidéos.

[La passerelle, D1](http://127.0.0.1:8000/app/chat/01a29311-ca5c-7099-94c3-9b9cb8ea8f77) a été lancée depuis Plan de métro, après un choix manuel du style. Le MP4 de 735 102 octets dure 10 s à 30 images/s en 1 920 × 1 080. La voix invite à prendre la ligne bleue à Rivage vers Jardin. Le repère s’arrête bien à Musée. Le film a coûté 1 162,096430 crédits. En rouvrant la galerie, l’animation a fait place au film réel. L’extrait s’est arrêté à 6 s sur 10.

Le [premier réimport](http://127.0.0.1:8000/app/chat/01a2931a-c2bf-7172-958c-7946521de78a) a coûté 315,832000 crédits. Une seule voix est audible de bout en bout en HLS, avec deux répliques sous-titrées. Le guide de cinq pages, les sept diapositives, les six captures, les six boucles muettes et les six questions sont exploitables techniquement. J’ai refusé le résultat pédagogique. Six étapes et dix repères sonores pour une seule correspondance obligent le lecteur à reconstituer la consigne. La question sur le rôle d’un point orange mesure la mémoire du dessin.

### Deuxième dossier après simplification

[La ligne du port, D2](http://127.0.0.1:8000/app/chat/01a29322-3d90-738d-ab0a-95684af9c795) utilise un trajet et des noms différents. Le MP4 de 309 297 octets dure 10 s à 24 images/s en 1 920 × 1 080. Une voix, deux répliques, position finale à Théâtre, fond sans musique. Le scénario et la fabrication ont coûté 822,894270 crédits. Le [deuxième réimport](http://127.0.0.1:8000/app/chat/01a29324-6acf-7288-be1d-c09190afda92) a coûté 148,329720 crédits et a réussi en une tentative.

| Sur dix secondes | D1 | D2 |
|---|---:|---:|
| Étapes et captures d’étape | 6 | 1 |
| Questions | 6 | 1 |
| Pages du guide | 5 | 1 |
| Diapositives | 7 | 1 |
| Répliques de la piste HLS | 2 | 3 |
| Pistes audio réécoutées par vidéo | 1 | 1 |

Sur D2, la capture à 7 s montre les trois arrêts. Le rappel imprimé et la diapositive distinguent Port, la direction, de Théâtre, le premier arrêt. Même distinction dans la question à trois choix. La bonne réponse est de prendre la ligne orange vers Port et de descendre au premier arrêt. La narration de la source et le flux HLS concordent à l’écoute. Le moteur de formation élimine désormais les indices de réponse invalides et les choix identiques avant de convertir le quiz. Par défaut, il regroupe les gestes en une étape jusqu’à 15 s et deux au plus jusqu’à 30 s. Un découpage multiple demandé explicitement est prioritaire. Le reste de la vidéo et sa transcription demeurent entiers.

Deux défauts supplémentaires ont motivé la suite des essais. La boucle de six secondes s’arrêtait avant le repère à 7 s. Le guide anime désormais la fenêtre qui contient le geste et son résultat. La fiche de vigilance répétait les pauses de la voix et ajoutait une ponctuation incohérente. Les consignes d’analyse et le format de la fiche ont été corrigés. Un choix explicite de mise en page conserve le modèle complet.

### Du film à l’apprenant

L’[aperçu du brouillon D2](http://127.0.0.1:8000/app/courses/01a2933b-72b1-727e-8a9f-2bf5c84eb267/preview) présente trois leçons dans l’ordre vidéo, texte, quiz. Après une seule confirmation, le lien du média en base pointe vers le tutoriel et non vers le premier film. Aucun inscrit. La leçon vidéo dure 10 s, son chapitre et le bouton du guide ramènent au début. Sur Chrome, la piste française apparaît. Choisir Port rend 0 % avec le bon arrêt et son explication. Une seconde tentative avec le premier arrêt rend 100 % sur un seuil de 80 %. Ces essais de prévisualisation ne sont pas comptés.

Le premier dossier D2 conserve les formulations antérieures de la fiche, dont les pauses décrites par le modèle. La capture mobile de l’éditeur montrait quatre actions hors écran. La section et les lignes ont été adaptées. Le lien vers l’aperçu est maintenant au niveau du programme dans l’éditeur. Le lecteur ne répète plus le titre initial du texte si c’est celui de la leçon. Une question et une tentative s’affichent au singulier.

### Vérification du lecteur sous coupure réseau

La piste VTT est extérieure au flux. Si elle arrivait la première, le gestionnaire HLS supprimait ses deux répliques en attachant la vidéo. Le contrôle des sous-titres restait activé. Le [test de chargement à froid](../../web/tests/e2e/atlas-playback.mjs) reproduit ce résultat avant correction et vérifie les deux séquences après correction. Les deux lecteurs partagent la même gestion des liens et de la position. Une action permet de réessayer sur erreur.

Le [test du flux réel](atlas-hls.php) fournit au navigateur de test isolé les listes de lecture générées par le service et la piste du film D2. Les segments sont lus sur le stockage local. L’interface de test ne reprend pas le compte connecté. Seul ce navigateur de test est coupé. Les liens ont une durée de vie de 300 s. Le premier essai à 315 s a révélé une superposition de deux phrases malgré une bonne position de reprise. La réinstallation d’une piste encore valide laissait l’ancien texte visible dans Chrome.

Lors du deuxième essai de **315 secondes sans réseau**, le lecteur a obtenu de nouveaux liens. Après 316,114 s, il était à nouveau en pause à 1,75 s à vitesse 1,25×. Deux répliques et une seule lecture du fichier VTT. La capture à la reprise sur la deuxième phrase porte uniquement « Descendez au premier arrêt, Théâtre. » La lecture va jusqu’à la fin. Aucun incident provoqué dans la session connectée.

### Troisième dossier sur deux gestes

[Les tirages de l’atelier, D3](http://127.0.0.1:8000/app/chat/01a29337-6c87-714b-9ff7-d82c71735298) utilise le style Tableau noir à la craie après sélection dans la galerie. Le scénario coûte 532,117960 crédits. Le total du film, scénario compris, est de 1 845,428420 crédits. Le fichier de 808 774 octets dure 20 s, en 1 920 × 1 080 à 30 images/s. Il montre les deux numéros 42 puis un coin déchiré et le bac orange « Atelier ». La voix donne les deux contrôles, avec de légers sons de craie et de gomme. Le studio a retravaillé le dessin pendant la même fabrication.

Le [réimport D3](http://127.0.0.1:8000/app/chat/01a29347-c166-7140-9dcf-56e6049b85f9) coûte 177,733600 crédits et réussit en une tentative. Le flux reconstitué dure 20,032 s. Une seule voix, même texte et mêmes effets à l’écoute, cinq répliques sous-titrées. Les deux étapes commencent à 0 et 10 s. Les captures retenues parmi les quatre images sources correspondent aux repères de 6,5 et 14,5 s. Les deux fichiers muets de 1 280 × 800 montrent les intervalles 2,5–8,5 s et 10,5–16,5 s. On voit bien le tirage dans le bac à la fin de la deuxième boucle. Sur la page du guide et les deux diapositives, la même phrase sur la suspension de la remise apparaît deux fois. La fiche de vigilance ne confond plus les pauses et les consignes.

L’[aperçu D3](http://127.0.0.1:8000/app/courses/01a2934b-6f52-72c8-8668-8f170c5e6661/preview) s’ouvre en un clic dans l’éditeur. Avec le reçu 42 et le tirage 43, il faut suspendre la remise. Si les numéros correspondent mais qu’un coin est déchiré, il faut mettre le tirage dans le bac de l’atelier. Résultat de 100 % sur un seuil de 80 %. Les corrections sont justes mais l’assemblage par le chat a reformulé une partie de la fiche et des explications du quiz.

Sur le film D3, une nouvelle coupure de 315 secondes en cours de lecture du HLS réel a donné une reprise après 316,105 s, en pause à 1,75 s et à 1,25×. Deux listes de lecture, dix réponses de segments, un chargement des quatre répliques de la source et une rotation des liens. La lecture se termine normalement.

### Quatrième dossier et contrôle du contenu enregistré

[Le retour des lanternes, D4](http://127.0.0.1:8000/app/chat/01a29351-55dd-723a-a784-0f83150ef989) a été créé à partir de l’animation Papier découpé rétroéclairé. Le fichier de 550 595 octets dure 12 s en 1 920 × 1 080 à 30 images/s. Il coûte 1 392,538180 crédits. À gauche, la boîte bleue porte le mot « Réserve ». À droite, la boîte orange porte le mot « Atelier ». La déchirure reste visible pendant et après le dépôt. La voix est seule. Un léger son de bouche est audible à la reprise de la deuxième phrase de la source et de la copie. Le sens reste clair. Le film conserve les trois repères de sous-titre demandés.

Le [réimport D4](http://127.0.0.1:8000/app/chat/01a2935c-0941-702e-af34-030352c9926b) aboutit en une tentative pour 125,740120 crédits. Un chapitre et une question. Les deux images sources sont distinguées de la capture de l’étape à 8 s. Tous les exports sont actifs. La boucle de 6 secondes montre le mouvement jusqu’à l’arrêt dans la boîte orange. L’écoute du HLS reconstitué et la lecture des trois sous-titres confirment les deux consignes. Le guide d’une page et la diapositive contiennent chacun 68 mots, avec une seule consigne et un repère utile. La boîte bleue reste vide. Une condition, un nombre ou une négation différente n’est pas assimilé à un doublon.

Le raccourci d’assemblage reprend les contenus de la dernière analyse liée à la vidéo du fil. Une demande écrite librement continue d’utiliser le modèle. La [comparaison en lecture seule](atlas-course.php) valide les onze contrôles du [brouillon D4](http://127.0.0.1:8000/app/courses/01a2935e-baff-72c1-9ed4-311890a5c59c/preview), dont le média, la fiche intégrale, le seuil, le type, la question, chaque choix dans l’ordre, la réponse et l’explication. Aucun inscrit, aucune leçon supplémentaire. L’aperçu montre un seul titre de fiche. Choisir « Atelier » donne 100 % pour un seuil de 80 %.

J’ai rejeté le premier essai d’assemblage en direct. La carte « Confirmer » n’apparaissait qu’en rouvrant le fil. Le serveur envoyait la proposition comme un avis sans contrôles. L’événement est maintenant un message, la confirmation désigne son message par identifiant. Le [test du service](../../web/tests/Integration/MySql/VideoCourseProposalTest.php) contrôle aussi les deux tentatives de double clic, le refus, le remplacement ou l’archivage, une pièce d’un autre fil et l’absence de quiz valable. Le [test Chrome](../../web/tests/e2e/recette-atlas.mjs) intercale un avis de fin de tâche entre les deux événements et vérifie une confirmation unique.

Sur D4, le troisième essai long a donné une reprise après 316,168 s, en pause à 4,70 s et à 1,25×. Le lecteur conserve les trois répliques avec un seul chargement de la piste, deux listes de lecture, cinq réponses de segments et une rotation de lien. Après reprise, l’image montre la lanterne abîmée du côté orange avec la seule indication « mettez la lanterne dans la boîte orange de l’atelier ». La lecture se termine normalement.

### Confirmation immédiate et vérification des deux réponses du quiz

Le [film D5 sur les portes du théâtre](http://127.0.0.1:8000/app/chat/01a29366-3a48-71fe-873e-c42160991bbb) dure 11 s, soit 264 images en 1 920 × 1 080 à 24 images/s. Le MP4 pèse 1 581 195 octets. Le film coûte 1 606,319880 crédits, dont 611,513210 pour le scénario. Le billet « Balcon » et la flèche orange désignent la porte 3. La porte 5 est réservée au parterre.

Le [réimport D5](http://127.0.0.1:8000/app/chat/01a29376-4f33-71d0-aa51-b12ed8573036) coûte 101,513720 crédits et réussit en une tentative. La voix est conservée dans le flux de 11,029 s. La boucle muette de 6 s montre la flèche se dessiner en direction de la porte 3. La capture à 6 s, l’aide-mémoire d’une page et la diapositive montrent le même billet, la même flèche et les deux panneaux sans obstruction. Les deux documents contiennent 77 mots chacun, dont le titre et la signature.

La confirmation est apparue dès le clic dans le chat et le lien vers la formation dès la validation. Les onze comparaisons du [brouillon D5](http://127.0.0.1:8000/app/courses/01a29378-9687-71c3-9066-e8b147701a05/preview) ont réussi. La vidéo, la fiche et le quiz reprennent les données du dossier. Dans l’aperçu, proposer les deux portes indifféremment donne 0 %. Un nouvel essai avec la porte 3 donne 100 %. Le corrigé explique à qui sert la porte 5.

### Ressources du studio

Pendant la fabrication D5, le premier rendu à deux processus a atteint le plafond mémoire de 3 Gio. Le système a arrêté un processus. Docker Desktop a également cessé de répondre par moments pendant une exécution concurrente de la suite PHP. Le film a finalement été livré sans seconde commande du client. J’ai séparé les campagnes lourdes de la fabrication et limité le nombre de processus [selon la définition et la mémoire disponible](../../film-studio/concurrence.mjs). Le [point d’entrée](../../film-studio/entree-rendu.mjs) applique la limite même si le moteur demande davantage de processus.

Sur le même projet D5 isolé du réseau, deux processus demandés donnent un processus effectif. Rendu de 41 secondes, pic de 2 320 932 864 octets et décodage complet des 264 images H.264. Aucun dépassement du plafond, aucun arrêt par manque de mémoire.

### Fidélité des sous-titres

J’ai refusé le calage automatique de D5. Le dernier sous-titre de l’analyse disparaît à 8,360 s, environ 0,73 s avant la fin de la voix à 9,088 s. Les fichiers D2 à D5 réimportés étaient strictement identiques à leurs originaux. Deux analyses avaient aussi changé le nombre de répliques.

Le [rapprochement des pistes](../../web/src/Conversation/Application/SourceCaptions.php) ne s’applique qu’à un film prêt du même auteur et du même espace, avec la même empreinte SHA-256 calculée sur le fichier reçu, la même taille et une durée concordante à 100 ms près. Une version écartée, un tutoriel archivé ou une piste incohérente laissent la main à l’analyse. Les repères sont repris en bloc et ne sont lus que sur le son original sans changement de durée significatif. Le [test d’intégration](../../web/tests/Integration/MySql/SourceCaptionsTest.php) couvre aussi le changement d’auteur, d’espace et de voix. Les anciens dossiers restent en l’état pour pouvoir comparer.

### Nouvel original après limitation de la mémoire

[Les horaires de la gravure, D6](http://127.0.0.1:8000/app/chat/01a2937b-638c-73f7-81c2-28c9eefb9905) est un nouveau film demandé dans le même style et dans le même format que D5. Le studio a livré au premier essai 264 images H.264 à 24 images/s et une piste AAC de 11 s, pour 611 847 octets. La création coûte 1 537,618610 crédits film, dont 634,643020 pour le scénario. Le compteur du conteneur donne un pic de 2 401 726 464 octets sur 3 Gio, sans dépassement ni arrêt pour manque de mémoire.

À l’écran, le premier trait orange se dessine sous « Débutants · 9 h » puis le second sous « Avancés · 15 h ». Les deux horaires restent visibles ensemble sur la dernière image. La narration française est nette, sans musique ni superposition. Avec un seuil de silence de −42 dB sur 240 ms, les deux phrases occupent les intervalles 0,529–4,921 s et 5,253–7,846 s. Les sous-titres originaux les couvrent de 0,500 à 5,100 s et de 5,200 à 8,400 s. Ils laissent les deux horaires visibles.

Le [nouveau tutoriel D6](http://127.0.0.1:8000/app/chat/01a2938b-8347-7117-be44-c3b0e341e3bd) a nécessité une tentative d’analyse et une de préparation. Coût de l’analyse de 107,418520 crédits. La reconnaissance seule proposait 0,480–4,900 s et 5,260–7,900 s. Le fichier réellement fourni à l’apprenant est strictement identique au WebVTT du film, octet par octet sur les 188 octets. La fiche précise de vérifier son groupe avant de retenir l’heure. La capture à 9,5 s et la fin de la boucle de six secondes montrent les deux créneaux soulignés.

Le menu Exporter est resté ouvert jusqu’à l’activation des quatre actions. La confirmation et le lien vers le cours sont arrivés sans rechargement. Les onze comparaisons du [cours D6](http://127.0.0.1:8000/app/courses/01a2938d-e0fc-73c7-99bb-0aa163e52bb4/preview) sont positives. Les trois leçons, la correction et le seuil de 80 % concordent. En aperçu, choisir 15 h pour le groupe avancé donne 100 %. La justification réserve bien 9 h aux débutants.

Sur le **tutoriel réimporté** cette fois, une coupure de 315 s a conduit à une reprise en 316,198 s, à 1,75 s en pause et à la vitesse 1,25×. Six réponses de segments, deux listes, un renouvellement de lien et un seul chargement du fichier de sous-titres. L’image après reprise porte uniquement la deuxième phrase sur le groupe avancé. L’audio HLS reconstitué de 11,029 s reprend les deux phrases d’origine sans voix concurrente.

### Lisibilité des livrables

Les deux supports de D6 comptent 72 mots et donnent le bon horaire pour chaque niveau. En projetant l’unique diapositive, le point d’interrogation du titre passait seul sur la ligne suivante. Dans le lecteur, la pastille de l’unique chapitre mordait sur le haut du mot « Débutants ». J’ai reproduit ces défauts dans le [contrôle PDF](atlas-assets.py) et le [test du lecteur compilé](../../web/tests/e2e/atlas-playback.mjs).

Le [gabarit court](../../web/resources/guide/reminder.php) équilibre désormais les titres et relie les signes de ponctuation, guillemets et heures aux mots associés. L’échappement est conservé et le texte pédagogique enregistré reste intact. Le [lecteur](../../web/resources/assets/js/product/media/Player.jsx) conserve la navigation sous la vidéo et n’affiche l’indicateur superposé qu’à partir de deux chapitres. Les contrôles à froid et après interruption passent sur les deux configurations.

J’ai réimprimé le cas de D6 avec le nouveau gabarit et le moteur Chromium local, en partant du même tutoriel. La diapositive et la feuille A4 tiennent chacune sur une page. La comparaison du texte après normalisation des espaces confirme le même contenu. Le titre tient sur deux lignes équilibrées, avec « niveau ? » sur la seconde. Les deux images sont bien présentes sur chaque support. Cet essai produit une nouvelle impression sans réécrire la version de documents déjà enregistrée.

Dans la [Bibliothèque](http://127.0.0.1:8000/app/library), la recherche « gravure » donne deux entrées de 11 s, le film et le tutoriel, zéro archive et zéro mise à jour. Le lecteur ne couvre plus le haut du billet avec le chapitre. Son bouton reste accessible sous la vidéo. La lecture va au bout. Le guide écrit ouvert depuis la fiche reprend les deux horaires. À la fermeture, le filtre et les deux résultats sont conservés.

### Du langage courant au cours du musée

Le [nouveau film D7](http://127.0.0.1:8000/app/chat/01a29396-9790-7125-91e9-16d8f41297cb) dure 12 s, soit 288 images en 1 920 × 1 080 à 24 images/s pour 1 217 026 octets. La création coûte 1 591,190370 crédits film dont 666,124690 pour le scénario. La voix énonce deux horaires sans musique ni bruitages. Le trait orange souligne « Familles » à 10 h puis « Adultes » à 16 h. Les deux restent visibles ensemble. Les sous-titres couvrent les intervalles 0,500–4,400 et 4,700–8,700 s. La fin du premier signal vocal est mesurée à 4,463 s, soit un écart de moins de deux images. À l’écoute, les deux horaires sont entiers.

J’ai créé le [tutoriel D7](http://127.0.0.1:8000/app/chat/01a2939e-cb53-7152-b142-4dc1ff7d5df1) en demandant simplement une vidéo pour les bénévoles, une capture, les deux supports, un petit quiz et son corrigé. Aucun nom d’outil ni paramètre technique dans la consigne. Le bon traitement a été sélectionné. Une tentative d’analyse à 128,547320 crédits et une tentative de préparation. Les deux fichiers de sous-titres de 188 octets sont identiques octet par octet. Le flux reconstitué de 12,032 s restitue la même voix. La capture à 9 s montre les deux billets complets. L’extrait muet de six secondes montre le soulignement du second horaire.

Le titre demandé « Visites du musée : à quelle heure accueillir chaque groupe ? » est repris à l’identique. Le PDF A4 et la diapositive ont 75 mots chacun. Le titre occupe deux lignes équilibrées en A4 et une ligne sur écran. Les deux noms restent visibles dans le lecteur avec les commandes ouvertes. L’écran apprenant place l’étape à 659 px du haut alors que la vidéo se termine à 573 px.

Les quatre exports sont actifs. Le bouton d’assemblage donne immédiatement le plan, puis une seule confirmation ouvre l’accès au [brouillon D7](http://127.0.0.1:8000/app/courses/01a293a1-e2d1-7111-8040-0ad11f02603a/preview). Les onze contrôles du contrat réussissent sur le cours enregistré. La fiche conseille de vérifier l’intitulé au-dessus de l’heure. Le quiz met le bénévole face à deux visiteurs adultes. Répondre 10 h donne 0 % et l’explication réserve ce créneau aux familles. Au nouvel essai, 16 h donne 100 % pour un seuil de 80 %. Aucun résultat d’aperçu n’est enregistré comme une réussite de salarié.

Enfin, sur le dossier du musée, le lecteur compilé a gardé les deux répliques après 315 s sans réseau. Le délai total mesuré est de 316,059 s, avec deux listes, six réponses de segments, une rotation de lien et un seul chargement de la piste. Le lecteur reste en pause à 1,75 s et à 1,25×. Les deux intitulés du haut sont entièrement lisibles, commandes visibles. Après la reprise, seule la phrase de la visite des adultes s’affiche. La lecture se termine normalement.

**Réserve levée sur les conditions d’usage reproduites.** Le contrôle des cinq reprises longues réussies porte sur les flux de trois films et de deux tutoriels. Il isole la coupure dans le navigateur d’essai. La session connectée de l’espace est restée disponible. Les captures de coupure viennent du lecteur compilé relié au flux réel. Dans l’aperçu connecté, la capture d’écran automatisée a parfois expiré. Le placement de l’étape a également été mesuré dans la page réelle.

### Reçu de configuration

Sur le compte d’administration local de l’espace courant, j’ai effectué un ajustement interne **R1 de +1 crédit**, autorisé pour la recette. Le solde affiché a évolué de 65 276,29 à 65 277,29. Le reçu conserve les valeurs précises de 65 276,290496 et 65 277,290496, ainsi que les 109 caractères du motif. Une seule écriture est présente. Pendant le ralentissement de Docker, le bouton de validation est resté désactivé jusqu’à la réponse. Le motif est encore lisible après rechargement.

Le [test Chrome isolé](../../web/tests/e2e/recette-orion.mjs) complète ce contrôle par une réponse perdue après soumission puis une reprise avec le même identifiant. Le vrai compte n’a subi ni double manipulation ni achat. Les consommations liées aux générations sont comptabilisées séparément.

## 5. Vérifications et reprise du code

| Vérification | Dernier résultat |
|---|---|
| PHP et MySQL 8.4 sur une base éphémère neuve | 2 495 tests, 22 920 assertions, aucune erreur en 4 min 04 s. Le contrôle inclut la correspondance entre les entités et les migrations. |
| Composants web | 49 tests Node réussis. `npm run build`, `node scripts/check-ui-primitives.mjs` et `node scripts/check-product-locale.mjs` réussis depuis `web`. Vite signale des fichiers JavaScript supérieurs à 500 ko après minification. |
| Relais et studio | 10 tests Node réussis sur les citations, les teintes, le transfert des films et le nombre de processus. |
| Chrome, écrans de 390 et 1 320 pixels | Mode sombre avec mouvement réduit et mode clair. Les 99 animations de catalogue s’ouvrent et sont mesurées. Confirmation unique avec et sans quiz, avis intercalé, affichage de la fiche, seuil et prérequis. |
| Non-régression Orion | Les deux commandes d’export de présentation produisent chacune un PDF de 38 093 octets. Récupération du reçu, du chat, du document, du scénario et de la vidéo. Livraison différée et changement de version vérifiés. La palette utilisée par le test isolé est différente de la charte de l’espace. |
| Relecture multimédia | FFprobe et décodage FFmpeg, lecture des fichiers complets de contrôle, écoute, comparaison des pistes et des repères. Vérification du nombre de pages, des images, des limites d’impression, du texte, de la ponctuation isolée et de la structure des quiz. |

Le [contrôle du verrou de traitement vidéo](../../web/tests/Integration/MySql/VideoLeaseTest.php) a révélé une course dans le test. Il questionnait le processus avant que MySQL ait fini de libérer la connexion interrompue. Le test observe maintenant la libération effective, dans une limite de cinq secondes, avant le premier contrôle. Douze passages ciblés consécutifs ont réussi, puis la suite entière. Une autre passe avait été interrompue pendant la saturation de D5. Les exécutions interrompues ne comptent pas comme succès.

### Périmètre technique

L’application locale, le relais et le studio utilisent les changements de cette campagne. Le studio a repris la couche locale de sa bibliothèque pour éviter de retélécharger les modèles. Son point d’entrée et ses fichiers de production figurent dans le [Dockerfile](../../film-studio/Dockerfile). L’application et le relais ont été reconstruits. L’image web la plus récente est `sha256:d268fc4b5f9362bbd2a9ee9bed57b0eaf9cae0c2bcb22961f456f2f976cb560e`.

Au contrôle de clôture, les neuf services locaux sont démarrés et la vérification de disponibilité renvoie HTTP 200. Le studio, le relais et l’application affichent zéro redémarrage sur les conteneurs actifs. Les bases et les conteneurs PHP d’essai ont été arrêtés.

Les migrations Atlas ajoutent la [copie RVB](../../web/migrations/Version20261220080000.php), les [programmes à l’inscription](../../web/migrations/Version20261220101000.php), l’[index de suivi](../../web/migrations/Version20261220111300.php) et les [index de recherche des fichiers et des leçons en attente](../../web/migrations/Version20261220125000.php). La base locale est à jour, avec zéro migration en attente. La reprise d’un historique existant doit partir de la composition disponible avant déploiement. Revenir en arrière en supprimant ces tables effacerait les programmes enregistrés. Conserver les données lors d’un retour à l’image applicative précédente.

Les liens d’objets de ce rapport ouvrent le service local et demandent la session de l’espace. Les résultats décrivent cette version. Les supports déjà enregistrés avant chaque correction restent disponibles pour comparaison. Aucune publication externe, aucun envoi à des membres et aucun déploiement en production.

### Activité de l’espace pendant Atlas

Sur la période ouverte à 07 h 16 min 21 s UTC, le journal de l’espace contient 22 débits film pour 14 544,792680 crédits, 127 débits texte et analyses pour 6 819,390050, 20 débits voix pour 2 743,897750 et 16 débits fichiers pour 0,043076. Le total brut de **24 108,123556 crédits** est un relevé de l’espace sur le créneau. Il peut englober d’éventuels usages simultanés. Il ne constitue pas un prix en euros. Après l’ajout interne de 1 crédit, le solde observé est de **59 339,686406 crédits**.

L’inventaire en lecture seule confirme 11 films prêts, 7 tutoriels prêts, 4 copies RVB prêtes, 5 agents en brouillon, 8 formations en brouillon sans inscription et 4 parcours en brouillon.
