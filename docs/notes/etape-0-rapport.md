# Étape 0 : rapport du test de faisabilité

Test du 30/10/2026 sur le PC du fondateur (Windows 11, Word 16, écran 1920x1080), avec OpenScreen 2.1.2 et le modèle `claude-sonnet-5-5`, effort `medium`.

## Résultat

**9 tâches sur 10 ont abouti. Le seuil du brief (8 sur 10) est atteint.**

Une réserve importante : sur l'échec, l'agent a annoncé que la tâche était terminée.

| Mesure | Résultat |
| --- | --- |
| Tâches réussies | 9 sur 10 |
| Durée moyenne d'une tâche | 54 secondes (de 22 à 110 s) |
| Durée totale | 9 min 04 s |
| Coût moyen estimé d'une tâche | 0,097 $ (de 0,05 à 0,16 $) |
| Coût total estimé | 0,97 $ |
| Enregistrement et export | 10 sur 10 |

## Détail par tâche

| N° | Tâche | Résultat | Durée | Coût | Tours | Actions | Vidéo | Export |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 1 | Style Titre 1 | Réussi | 34 s | 0,051 $ | 4 | 8 | 23 s | 17 s |
| 2 | Paragraphe en gras | Réussi | 45 s | 0,065 $ | 5 | 14 | 35 s | 19 s |
| 3 | Tableau de 3 x 4 | Réussi | 90 s | 0,139 $ | 10 | 54 | 84 s | 43 s |
| 4 | Remplacer un mot | Réussi | 40 s | 0,078 $ | 6 | 20 | 33 s | 18 s |
| 5 | Liste à puces | Réussi | 110 s | 0,164 $ | 12 | 45 | 104 s | 52 s |
| 6 | Numéros de page centrés | Réussi | 66 s | 0,128 $ | 10 | 31 | 59 s | 30 s |
| 7 | Table des matières | Réussi | 34 s | 0,075 $ | 6 | 15 | 27 s | 15 s |
| 8 | Paysage et marges étroites | **Échec** | 54 s | 0,101 $ | 8 | 24 | 48 s | 25 s |
| 9 | Texte d'en-tête | Réussi | 22 s | 0,052 $ | 4 | 10 | 16 s | 10 s |
| 10 | Export en PDF | Réussi | 50 s | 0,113 $ | 9 | 26 | 44 s | 23 s |

Chaque résultat a été vérifié dans le fichier produit, pas sur la parole de l'agent. Après la série, j'ai resserré les contrôles : tableau bien en fin de document, puces réelles, numéro centré, table des matières juste après le titre, PDF valide. Les 9 réussites tiennent toutes.

## Ce que le test apprend

**1. L'agent peut se tromper en annonçant un succès. C'est le risque principal.**
Sur la tâche 8, les marges ont changé mais le document est resté en portrait, et l'agent a répondu « TERMINÉ ». Une vidéo fausse aurait pu partir en relecture. Le produit ne doit jamais croire l'agent sur parole : chaque étape doit être contrôlée à part, en comparant l'écran à la référence du scénario.

**2. La capture est propre.**
OpenScreen n'a enregistré que Word, y compris la fenêtre « Enregistrer sous ». Le curseur est redessiné, net et grand. L'export fonctionne en 1750x1080, en environ deux fois moins de temps que la durée de la vidéo.

**3. Les vidéos de cette prise ne sont pas publiables telles quelles.**
L'agent réfléchit entre chaque action, donc le curseur reste immobile de longues secondes. Cela confirme le choix du brief : l'exploration sert à construire le scénario, et seule la vidéo rejouée sera montrée. Ce rejeu n'est pas encore testé.

**4. De vraies données apparaissent à l'écran.**
La fenêtre « Enregistrer sous » montre le nom d'un compte OneDrive professionnel, et Word affiche les initiales de l'utilisateur. Sur un vrai poste, le floutage et un profil Windows dédié ne sont pas des options.

**5. L'agent se débrouille sur un poste réel.**
Sur la tâche 8, Word n'était plus au premier plan, et il l'a ramené lui-même en cliquant dans la barre des tâches. Il a aussi traité la fenêtre d'enregistrement de Word sans aide.

**6. Le coût vient surtout des images.**
Sur 0,97 $, l'écriture en cache pèse 0,69 $, la lecture en cache 0,17 $ et la réponse du modèle 0,11 $. Réduire la taille ou le nombre de captures sera le premier levier d'économie.

## Limites

- **Le coût est une estimation.** Le tarif d'écriture en cache est supposé (1,25 fois l'entrée) et pèse 71 % du total. Compare avec la consommation réelle sur la Console Anthropic.
- **Ce coût ne couvre que le pilotage.** Exploration du scénario, voix off, montage, stockage et diffusion ne sont pas comptés.
- **Word est un cas favorable.** C'est un logiciel courant, que le modèle connaît bien. Un logiciel ancien ou interne sera plus dur.
- **Une seule série.** Dix tâches une fois chacune donnent un ordre de grandeur, pas un taux fiable.
- **Le rejeu n'a pas été testé.** C'est pourtant le cœur du produit : refaire la même chose à l'identique.
- **Ni web, ni machine virtuelle.** Le test s'est fait sur ton PC uniquement.
- **Les vidéos n'ont pas été jugées par un humain.** J'ai vérifié les documents et quelques images, pas chaque vidéo.
- **La réponse finale de l'agent sur la tâche 8 n'a pas été conservée.** Le banc la journalise désormais, mais on ne sait pas pourquoi il s'est trompé.

## À regarder toi-même

Les vidéos restent sur ton PC, dans `spike/etape-0/resultats/`. La tâche 1 est dans `20261030-160914`, et les autres dans `20261030-161037`.

Regarde au moins :
- [la tâche 5](../../spike/etape-0/resultats/20261030-161037/tache05/tache05.mp4), la plus longue ;
- [la tâche 8](../../spike/etape-0/resultats/20261030-161037/tache08/tache08.mp4), l'échec ;
- [la tâche 10](../../spike/etape-0/resultats/20261030-161037/tache10/tache10.mp4), avec la fenêtre « Enregistrer sous ».

Pose-toi une question : si c'était rejoué sans les temps morts et avec une voix off, le montrerais-tu à un salarié ?

## Ce que je propose d'ajouter au plan

1. **Tester le rejeu tôt :** explorer une fois, puis rejouer 10 fois la même tâche et mesurer si le résultat reste identique.
2. **Contrôler chaque étape à part de l'agent,** avec arrêt en cas d'écart, pour traiter le faux succès.
3. **Refaire le test sur une machine virtuelle** et sur un logiciel plus difficile, avant de vendre le mode dédié.
