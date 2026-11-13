# Lot 6, palier 3 : quiz et règles

Le palier 3 ajoute les quiz aux formations et le déblocage progressif : une leçon ne s'ouvre qu'une fois la précédente terminée, ou son quiz réussi.

## Ce qui existe aujourd'hui

- Une leçon a six types : tuto, texte, lien, audio, PDF et document, vidéo téléversée. Il n'y a pas de quiz.
- Toutes les leçons d'une formation publiée sont ouvertes : l'apprenant peut sauter à la dernière.
- La conversation sait trouver des tutos, assembler une formation et la publier (`find_tutorials`, `build_course`, `publish_course`). Elle n'écrit pas de quiz.
- Haiku écrit déjà du texte structuré hors conversation (les voix off, `VoiceOverTexts`). Le quiz suivra le même chemin.

## Le quiz

- **Un type de leçon de plus : Quiz.** Le créateur le place où il veut dans le programme, comme les autres leçons. C'est le choix de la conception validée le 11/11 au soir. Il remplace « un quiz par tuto », décidé le matin.
- **Quatre types de questions** :
  - choix unique ;
  - choix multiple ;
  - vrai ou faux ;
  - texte à trous, où la réponse est comparée sans tenir compte des majuscules, des accents ni des espaces en trop.
- **Chaque question a une explication**, montrée dans la correction.
- **Les réglages du quiz** :
  - un seuil de réussite, de 80 % par défaut ;
  - un chronomètre, en option ;
  - un nombre d'essais, illimité par défaut.
- **Écrit par l'IA** : « Écrire le quiz avec l'IA » propose de 5 à 10 questions, que le créateur modifie ensuite. Haiku les écrit depuis les leçons qui précèdent le quiz dans sa section :
  - pour un tuto : le scénario filmé et la voix off réellement dite ;
  - pour une leçon de texte : son texte.
- **Les leçons sans texte lisible** (vidéo téléversée, audio, PDF, lien) ne nourrissent pas l'IA. Pour elles, le créateur écrit les questions à la main.

## Le déblocage progressif

- **C'est une option de la formation**, désactivée par défaut. Le créateur l'active dans la fiche.
- **Quand elle est active**, une leçon s'ouvre quand la précédente est terminée. Une leçon de quiz est terminée quand le quiz est réussi.
- **Le programme montre un cadenas** sur les leçons fermées.
- **Le serveur refuse le contenu d'une leçon fermée**, même si on tape son adresse. La règle couvre aussi la vidéo, l'audio, le PDF et les ressources de la leçon.
- **Le créateur, dans l'aperçu, voit tout ouvert.**

## Ce que l'apprenant voit

- **Une question à la fois**, avec le chronomètre s'il y en a un.
- **À la fin** : le score, réussi ou non, puis la correction question par question, avec l'explication.
- **« Nouvel essai »**, s'il en reste.
- **Les essais épuisés sans réussite** : le quiz est échoué et la suite reste fermée. Au palier 4, l'admin pourra accorder un essai de plus depuis le suivi.
- **La sécurité du quiz** :
  - le navigateur ne reçoit jamais les bonnes réponses avant la remise de l'essai ;
  - la note est calculée par le serveur ;
  - le serveur vérifie aussi le chronomètre, avec une marge de quelques secondes.
- **Un quiz modifié après un essai réussi** reste réussi pour cet apprenant.

## La conversation

| Outil | Ce qu'il fait | Confirmation |
| --- | --- | --- |
| `write_quiz` | Écrit ou modifie le quiz d'une leçon, avec ses réglages | Par bouton si la formation est publiée, car les apprenants le voient tout de suite ; sans bouton si elle est en brouillon |
| `set_course_rules` | Active ou coupe le déblocage progressif | Même règle |

## Les tables

| Table | Contenu |
| --- | --- |
| `quiz` | Rattachée à une leçon de type quiz : seuil, durée en option, nombre d'essais en option |
| `quiz_question` | Le type, l'énoncé, les choix, la ou les bonnes réponses, l'explication, l'ordre |
| `quiz_attempt` | Une personne, un quiz : le début, la remise, les réponses, le score, réussi ou non |

Plus une colonne `progressive` sur `course`. Les trois tables sont rattachées à l'entreprise. Elles entrent dans le filtre d'isolation et dans l'effacement des données. `quiz_attempt` porte déjà ce dont le suivi du palier 4 aura besoin.

## Le découpage en quatre PR

| PR | Contenu |
| --- | --- |
| **1. Le quiz et son éditeur** | Les tables ; la leçon de quiz ; l'éditeur dans le constructeur (quatre types, explication, réglages) |
| **2. Écrit par l'IA et dans la conversation** | « Écrire le quiz avec l'IA » ; les outils `write_quiz` et `set_course_rules` |
| **3. Passer le quiz** | Une question à la fois, chronomètre, note par le serveur, correction, nouvel essai ; la leçon de quiz terminée quand il est réussi |
| **4. Le déblocage progressif** | L'option de la formation ; les cadenas ; le refus du serveur, contenus compris |

À chaque PR :
- les tests des droits, de l'isolation entre entreprises, de l'accès aux contenus, des confirmations de la conversation et de la sécurité du quiz ;
- `phpunit`, `phpstan`, `phpcs`, la compilation du front et les traductions ;
- une note de ce qui reste.

Aucune fusion sans « fusionne » et une CI verte.

**Hors de ce palier** :
- les résultats des quiz par personne et par équipe (palier 4, suivi) ;
- le déblocage d'un essai de plus par l'admin (palier 4) ;
- la leçon en aperçu libre (palier 6, place de marché).

## Ton test du palier

1. Dans une formation, tu ajoutes un quiz après un tuto et tu le fais écrire par l'IA, puis tu corriges une question.
2. Tu actives le déblocage progressif et tu publies.
3. En salarié, la leçon qui suit le quiz porte un cadenas, et son adresse ne donne rien.
4. Tu rates le quiz : tu vois la correction et tu recommences. Tu le réussis : la leçon suivante s'ouvre.
5. Tu demandes à la conversation d'ajouter une question au quiz : le bouton de confirmation apparaît, puisque la formation est publiée.
