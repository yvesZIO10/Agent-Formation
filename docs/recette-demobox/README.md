# DemoBox • décision de recette du 20 décembre 2026

**[Décision finale et preuves de la campagne Atlas](06-recette-atlas.md)**

**[Qualification de charge avant mise en production](07-recette-charge.md)**

**[Clôture de recette — IA/vocal, stockage R2 et sauvegarde/restauration](08-cloture-recette.md)**

**[Clôture de recette — IA/vocal, stockage R2 et sauvegarde/restauration](08-cloture-recette.md)**

Les quatre réserves fonctionnelles d’Orion ont été levées sur l’application locale. Aucun déploiement en production. Les constats plus anciens documentent les défauts qui ont motivé ces corrections.

[Campagne Orion et réserves initiales](05-recette-orion.md)

**[Lire la contre-recette Nova après corrections](04-contre-recette-nova.md)** pour le détail de la première série de corrections.

## Diagnostic initial avant corrections

**Je ne validerais pas encore une mise en vente autonome du parcours complet de création.** L’utilisateur peut produire une procédure claire, un cours court et un quiz utilisable. Au moment de livrer, il peut aussi obtenir un PDF inutilisable, projeter une page blanche, entendre deux narratrices ou perdre l’accès à un film effectivement terminé. Les quatre incidents ont été reproduits sur les créations neuves de cette session. La panne de dépôt est spécifique à la configuration locale testée.

[Observations et simplifications par module](01-parcours-utilisateur.md) · [Diagnostic et contre-recette](02-controles.md) · [Analyse image, son et documents](03-medias.md) · [Inventaire contrôlé](integrite-apres.csv)

## Les cinq décisions prioritaires

| Ordre | Ce qui arrive réellement | Critère de clôture |
|---|---|---|
| 1. Livrer le film | Le studio fabrique un MP4 de 21,7 s et un SRT. Les deux dépôts échouent, le chat demande de tout refaire. | Tester le stockage avant calcul. Reprendre un dépôt sans régénérer, obtenir un seul film lisible et un coût explicite. |
| 2. Supprimer la double voix | Le réimport du même MP4 crée un tutoriel de 53,45 s. Les sept étapes conservent leur voix source sous une nouvelle voix. | Aligner les trois modes audio. Le [test ciblé](verifier-audio.php) doit passer sur un nouveau rendu et une seule parole doit être audible. |
| 3. Fiabiliser la scène Live | Quatre pages blanches en répétition, même avec le bon PDF. L’oral et l’écrit divergent sur le traitement d’un effectif inconnu. | Montrer une page avant la prise de parole. Utiliser la même réponse vérifiée dans les deux canaux, sans promesse de rappel inventée. |
| 4. Corriger le premier export | Le menu du titre donne `[object CustomEvent]`. **En attendant, utiliser Options de présentation → Exporter en PDF (16:9)**. | Les deux menus doivent restituer les quatre mêmes pages et leurs titres. |
| 5. Rendre les états fiables | Un brouillon à zéro segment dit « Indexé ». Le chat annonce un clic avant montage qui n’a pas été nécessaire. Une répétition conserve les réponses précédentes. | Afficher l’état opérationnel, la version et les actions possibles. Séparer chaque session, signaler les sorties encore en préparation. |

## Mon verdict de nouvel utilisateur

| Module | Est-ce que je sais quoi faire ? | Le résultat justifie-t-il le prix ? |
|---|---|---|
| Formations | Catalogue lisible, aperçu trop caché dans Publication. | **Oui pour l’initiation.** Renforcer la preuve de maîtrise sur un cas différent. |
| Agents Live | Test facile à démarrer, préparation des sources ambiguë. | **Non pour cette présentation.** Voix claire, support invisible, réponse écrite parfois infidèle. |
| Parcours | Assemblage simple, dépendance au cours publié trop tardive. | **Partiellement.** L’obligation persiste. La diffusion effective reste à qualifier. |
| Base de connaissances | Création guidée, vocabulaire SOP persistant dans les slides. | **Oui pour la procédure, partiellement pour les présentations.** |
| Brand Kit | La palette se trouve vite. Ce qui sera appliqué reste à deviner. | **Partiellement.** Trois couleurs conformes sur l’infographie, fond et liaisons à corriger. |
| Bibliothèque | Retrouver un élément prêt est simple. Les échecs sont invisibles dans la liste. | **Partiellement.** Le réimport fournit de nombreuses ressources, leur qualité varie. |
| Inspiration | Le modèle et le style ouvrent directement le chat. | **Oui pour démarrer.** Le modèle doit pouvoir être retiré sans laisser d’instructions. |
| Configuration | Les sections sont repérables. Les compteurs demandent une vérification manuelle. | **Partiellement.** Expirations mal regroupées et erreur de recharge avec motif long. |
| Chat | Saisie intuitive. Après rechargement, il faut parfois retrouver la carte exacte. | **Oui pour structurer.** La promesse d’exécution et les sorties finales restent à fiabiliser. |

Le jugement porte sur l’utilité et la quantité de retouches qu’un client devrait faire. Sans tarif de référence ni comparaison commerciale, il ne s’agit pas d’une estimation de rentabilité.

### Trois simplifications transversales

1. **Au premier écran**, remplacer les « + » seuls par un libellé contextualisé sur ordinateur et un bouton accessible sur mobile. Une seule action dominante par zone. À solde nul, deux avertissements avec l’en-tête occupent environ 290 px sur plusieurs écrans. Consolider les alertes et montrer le blocage dans le chat avant l’envoi.
2. **Après création**, afficher une carte par résultat, nommée et cliquable, avec aperçu, version, sources, coût et prochaine action. Relier directement présentation → répétition et tutoriel → formation. Garder les actions secondaires dans les menus adaptatifs du design system.
3. **Avant diffusion**, présenter les blocages avec un lien direct vers leur résolution. Distinguer le document enregistré, la version diffusée, la version indexée et la dernière version testée par un apprenant. Réemployer les primitives et jetons du projet, en clair et sombre.

## Retrouver les preuves

Tous les liens pointent vers l’espace local utilisé pour la recette. Ils nécessitent sa session habituelle.

- [Mémo et demandes de création](http://127.0.0.1:8000/app/chat/01a2915c-3583-738e-913a-05768ff3af3f), [aperçu de formation](http://127.0.0.1:8000/app/courses/01a2916e-4bfe-7134-ae8b-d549fd62652c/preview), [parcours](http://127.0.0.1:8000/app/paths/01a2916e-54c2-731c-bdbd-a39821b3d275) et [studio de Clara](http://127.0.0.1:8000/app/webinars/01a2916e-b23d-731c-8cdd-f4f3327b1c4d).
- [Procédure](http://127.0.0.1:8000/app/knowledge/sop/01a2916f-1993-72fb-885f-eaf5c9b98ef1), [présentation](http://127.0.0.1:8000/app/knowledge/sop/01a29173-1b17-7125-bf9f-0c5a6239d1b9) et [infographie](http://127.0.0.1:8000/app/chat/01a29182-c1bc-726e-b2c0-ff55209acbf3).
- [Film déclaré en échec](http://127.0.0.1:8000/app/chat/01a29170-bcea-702e-b116-adbb86018f89) et [tutoriel obtenu par réimport](http://127.0.0.1:8000/app/chat/01a29185-22d6-70bd-aede-90064d50f9c8). Dans la [bibliothèque](http://127.0.0.1:8000/app/library), chercher « Le bon réflexe ».
- Dans l’archive locale jointe, comparer `Lumen.mp4` et `Lumen-lecture.mp4` à partir de 8 s sur le second. `Lumen-atelier.pdf` a servi à la répétition. `Lumen-slides.pdf` est le résultat du moteur de tutoriels. `Lumen-procedure.pdf` provient du moteur d’export du SOP. `Lumen-guide.pdf` accompagne le tutoriel. Les fiches, clips, textes et planches de contrôle permettent de rejouer la revue sans relancer la génération.

## Effets dans l’espace et limites

- Espace Yves Sieni Business uniquement. Recharge manuelle via administration de **100 000 crédits locaux**. Au relevé, 63 débits depuis 03 h 00, soit **2 547,644748 crédits**, solde **97 452,355252**. Détail du journal de l’espace, texte 1 380,998410, voix 572,993476, fichiers 0,011352 et film 593,641510. La ligne film est antérieure au rendu final. Elle ne prouve pas une facturation du dépôt échoué. Ces montants ne donnent pas la facture des prestataires. Aucun achat effectué.
- Créations et traces de test conservées pour permettre la vérification. Aucune activation de l’agent, publication de cours, de parcours ou de SOP, invitation, achat ou modification de la charte. Le PDF importé a bien été indexé dans la base active et le tutoriel est dans la bibliothèque. Ces ressources de test peuvent donc apparaître dans les recherches de l’espace.
- La validation automatique a refusé d’enregistrer une restriction des sources de Clara, car elle aurait retiré des autorisations sans accord spécifique sur ce périmètre. Le choix temporaire a été abandonné. Les essais ont gardé le périmètre d’origine. Le test d’accès limité à un document reste à faire séparément.
- Parcours visuel des neuf entrées en bureau clair et mobile sombre simulé 390 × 844. Aucun débordement horizontal global relevé dans les vues principales. Certains onglets restent à faire défiler. Les opérations complexes ont surtout été testées sur ordinateur. Il ne s’agit pas d’une validation complète sur appareils physiques ou avec lecteur d’écran.
- Chrome est devenu indisponible après l’envoi du MP4 de réimport. Le contrôle du résultat a été poursuivi sur les services métier, le flux du lecteur et les fichiers produits. Le dernier trajet bibliothèque → ajout à la formation Lumen → aperçu de la leçon vidéo n’a pas été validé visuellement. Les anciens contenus sont isolés du verdict actuel.
- **Périmètre restant avant validation exhaustive**. Parcours multi-cours et progression réelle d’un second compte, certification neuve, activation et diffusion live multi-participants, démo commerciale et onboarding complets, import d’une nouvelle charte partagée, permissions ciblées, invitations et scénarios de panne réseau en environnement isolé. Aucun de ces points ne reçoit un succès par déduction. Les défauts sont documentés, le code produit n’a pas été corrigé dans cette recette.
