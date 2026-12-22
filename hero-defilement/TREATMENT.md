# Héros au défilement — DemoBox

Style : Dark Tech Keynote, habillé de l'identité DemoBox (fond, surfaces et textes des jetons de `product.css`, un seul accent `#fa5d19`, Source Serif 4 pour le titre, Inter pour l'interface, capitales monospace pour les étiquettes, rails de 1 px, crochets aux coins). Pas un film : une page `render(t)` dont le `t` vient du défilement. Muet, donc pas de partition, de voix ni de mixage.

## 1. Trois structures

- **A. Un seul trajet.** Une demande → l'agent travaille sur le poste → il enregistre et découpe → quatre productions → une équipe formée. La cause et l'effet se lisent dans l'ordre du défilement.
- **B. Une échelle de zoom.** Un clic → une étape → une vidéo → un cours → toute une équipe ; la caméra recule d'un cran à chaque palier.
- **C. Avant / après en écran partagé.** À gauche l'ancienne façon (filmer, monter, rédiger : des semaines), à droite une phrase. Fort, mais la moitié du héros parle de ce que DemoBox n'est pas.

**Choix : A, filmé avec la caméra de B.** Le trajet donne le sens, le recul continu donne l'échelle : chaque chapitre devient un petit morceau du suivant. C est écarté : le comparatif existe déjà plus bas sur la page.

## 2. Logline et arc

Une phrase tapée devient, sous vos yeux, un tutoriel, un guide, un cours et une équipe formée.

- Mise en place : le héros d'aujourd'hui, titre et zone de saisie, une demande écrite.
- Bascule : la demande part ; le curseur orange de l'agent prend la main sur un logiciel.
- Fin : quatre productions s'alignent d'un coup, la caméra recule sur l'équipe qui apprend, une attestation s'allume. Retour au titre : « en un prompt ».

## 3. Repères

Apprendre : les films de lancement où l'interface est la vedette (une idée par écran, un seul accent, tout tombe sur la grille). Ne pas apprendre : la démo en direct du produit. Ce sont des illustrations marketing : barres à la place du texte, un logiciel inventé, aucun vrai écran de l'app.

## 4. Plans

| # | t | Cadre | Mouvement | Pourquoi |
|---|---|---|---|---|
| 1 | 0–1,6 | plan moyen, titre + saisie centrés | fixe, puis léger avancement | ouvrir sur le héros connu ; rien n'est perdu |
| 2 | 1,6–2,2 | gros plan sur le bouton d'envoi | poussée | l'instant avant l'envoi |
| 3 | 2,2–4,6 | plan large sur une fenêtre de logiciel | quasi fixe, balayage de lumière | présenter le terrain de travail ; le curseur orange est le héros |
| 4 | 4,6–6,6 | la fenêtre se replie en vidéo, rail de chapitres dessous | travelling latéral sur le rail | l'ordre des étapes se lit de gauche à droite |
| 5 | 6,6–8,4 | grille 2×2 des productions | recul brusque en un temps | cause et effet vus d'un coup |
| 6 | 8,4–10 | catalogue + apprenants, une attestation | recul continu, puis arrêt | l'échelle : une demande, toute une équipe |

Transitions : chaque changement est un élément d'interface qui s'ouvre ou se replie. Rien ne fond au noir.

## 5. Découpage seconde par seconde (t = défilement, 10 unités ≈ 400 vh)

- 0,0 héros : étiquette « 01 VOUS DEMANDEZ », titre « Former vos équipes / en un prompt. », zone de saisie avec la demande.
- 0,4–1,4 la demande se tape (le texte complet est déjà là en gris, il s'éclaire lettre à lettre au défilement).
- 1,6 le bouton orange s'enfonce ; 1,8 la zone se replie en bulle qui monte ; le titre se range.
- 2,2 « 02 L'AGENT TRAVAILLE SUR VOTRE POSTE » ; une fenêtre « ERP — Avoirs » s'allume sous le balayage.
- 2,8 / 3,3 / 3,8 / 4,3 quatre clics du curseur orange ; à chaque clic une pastille numérotée tombe sur le rail de droite ; point REC.
- 4,6 « 03 IL ENREGISTRE ET EXPLIQUE » ; la fenêtre se replie en cadre vidéo 16:9 ; les pastilles glissent sur la frise et deviennent des chapitres.
- 5,0–6,4 la tête de lecture avance ; l'onde de voix se dessine en orange ; un sous-titre en bulle change à chaque chapitre.
- 6,6 « 04 VOUS OBTENEZ » ; recul : la vidéo rejoint en un temps trois sœurs volantes — guide PDF, cours avec quiz, capsule animée — en grille 2×2.
- 8,4 « 05 VOS ÉQUIPES APPRENNENT » ; la grille rétrécit en une carte de catalogue ; des rangées d'apprenants, leurs barres de progression se remplissent.
- 9,3 une attestation s'allume en orange ; 9,6 la ligne « Une demande. Une formation complète. »
- 10 fin, la page reprend.

## 6. Repères de rythme

Pas de musique : la grille de temps est celle des chapitres (2 unités chacun). Chaque arrivée se cale sur un demi-chapitre ; les apparitions durent 0,2–0,3 unité avec un léger dépassement (`back`), jamais de dérive.

## 7. Son

Aucun : un héros de landing est muet.

## 8. Titres et étiquettes

Étiquettes de chapitre en capitales monospace, numéro en orange. Titre en Source Serif 4, la seconde ligne en italique. Sous-titres de la vidéo en bulle (composant d'interface). Toutes les chaînes viennent d'un objet `TEXT` pour que la landing les traduise avec `__()`.

---

# Son (03/12/2026)

Voix off et bruitages, produits avec Lemo-Opuscar.
- Voix : Yves, `fr-FR-YvesNeural` ; Andrew en anglais.
- Bruitages : `core/audio/sfx.py`, sans musique.
- Texte : `web/resources/assets/js/product/pages/welcome/story/voice/script.json`. L'histoire est racontée depuis le début, pour un visiteur qui ne connaît rien au produit. Pendant que le héros est encore immobile, elle dit le sujet et la douleur : « Former vos équipes à un nouveau logiciel prend des semaines. Il faut tout filmer, tout monter, tout rédiger. » Puis vient la bascule, pendant que la demande s'écrit : « Avec DemoBox… une seule phrase suffit. » Ensuite, une phrase par action, et une fin en écho : « Une phrase. Une équipe formée. ». Les trois phrases d'ouverture s'enchaînent toujours en entier, même si le visiteur défile vite.

**C'est le défilement qui mène, la voix suit son rythme** (troisième version du 03/12/2026). Les deux premières versions ne tenaient pas. Quand le défilement faisait avancer la voix, les phrases étaient coupées. Quand la voix donnait l'heure, elle parlait sans que le visiteur ait défilé, et il ne suivait plus.
- **L'ouverture a son propre défilement et sa propre image.** Avant que la demande ne s'écrive, un planning de trois semaines se remplit à côté du titre, sur les mots « semaines », « filmer », « monter » et « rédiger ». Il est barré sur « Avec DemoBox… ».
- **Une phrase ne part que quand le visiteur a défilé jusqu'à elle.** La voix ne dit jamais ce qui n'est pas encore à l'écran.
- **Pendant qu'une phrase joue, l'image suit le défilement**, mais jamais à plus de quelques mots d'avance sur la voix. Si le visiteur pousse, la voix accélère, jusqu'à 1,5 fois, sans changer de hauteur. S'il s'arrête, l'image suit la voix jusqu'à la fin de la phrase.
- **Aucune phrase n'est coupée en avançant.** La suivante part à la fin de la précédente. Si le visiteur est loin devant, on saute au temps fort atteint, sauf pour les trois phrases d'ouverture, jamais sautées.
- **Remonter coupe la voix**, et le temps fort se rejoue en redescendant.
- **Chaque phrase reçoit une part de défilement égale à sa durée.** À un rythme de lecture, image et voix arrivent donc ensemble sans accélérer.

Le son est actif par défaut et démarre au premier clic, toucher ou touche, comme l'exigent les navigateurs. Le bouton sert à couper.

## Accueil, intro et mode film (03/12/2026, suite)

- **L'accueil, avant l'histoire.**
  - Un titre court : « La formation, *en une phrase.* » en français, « Weeks of training, *in one sentence.* » en anglais. Le fondateur trouvait le titre français encombrant.
  - Au-dessus, la mention « DemoBox · Formation sur tout logiciel ».
  - Un petit bouton orange « Écouter l'histoire », et en dessous « ou faites simplement défiler ».
  - Autour du titre, les quatre productions : vidéo, guide PDF, cours avec quiz, capsule.
- **L'intro, jouée par des personnages** (grammaire Stick-figure Explainer de Lemo : tête ronde, membres d'un seul trait, pas de visage, la manager en orange).
  - Une équipe arrive devant un « Nouveau logiciel » et des « ? » apparaissent ; un calendrier passe à la semaine 3 sur le mot « semaines ».
  - La manager filme, monte et rédige seule, et une semaine passe à chaque mot.
  - Ensuite seulement arrivent le vrai titre et le formulaire.
- **« Défilez lentement »** : en haut, discret, avec une souris dont la molette roule. L'alerte s'affiche à l'arrivée, quand la voix attend le défilement, et quand on défile trop vite (« Plus lentement, pour suivre l'histoire »).
- **Le mode film.** Le bouton joue toute l'histoire d'un trait, comme une vidéo : la voix donne l'heure et la page défile avec elle. La molette, un toucher ou une touche rendent la main (« Défilez pour reprendre la main »).
- **Le son.**
  - Si le navigateur l'autorise déjà, il est actif dès l'arrivée, mais la voix attend le défilement ou le bouton.
  - Sinon, il démarre au premier geste.
  - Quand une phrase emmène l'histoire plus loin que le défilement, la page s'y cale en douceur.

## Voix off des quatre épisodes des productions (04/12/2026)

Chaque onglet a sa voix, avec Yves en français et Andrew en anglais, produite par Lemo. Il y a une phrase par temps, et chaque mot-clé tombe sur son action :
- **Tuto logiciel**
  - « Un tuto sur votre logiciel ? Une phrase suffit. »
  - « L'agent ouvre le logiciel, fait la saisie, et filme chaque étape. »
  - « Vous recevez la vidéo sous-titrée, le guide PDF et le quiz. »
- **Capsule**
  - « Une capsule pour accueillir vos recrues ? »
  - « L'agent écrit les scènes, vous validez, puis il anime, avec la voix et la musique. »
  - « Vous recevez la capsule, en trois formats. »
- **Webinaire**
  - « Une session en direct, chaque jour ? »
  - « L'agent anime en direct, voit une main levée, et donne la parole. »
  - « Inscription, invitation, rappels et replay : tout est prêt. »
- **Formation complète**
  - « Toute une formation pour vos comptables ? »
  - « L'agent bâtit les modules, les leçons et les quiz. »
  - « Vous recevez le cours complet, et une attestation vérifiable. »

**Comment ça marche**
- La voix donne l'heure à l'épisode.
- Une phrase qui suit de près la précédente démarre dès la fin de celle-ci.
- L'onglet tourne environ 2 secondes après la dernière phrase, jamais au milieu d'une phrase.
- Le minuteur de l'onglet suit l'épisode.
- Une petite icône de son dans l'en-tête de la scène partage le choix du héros.
- Sans son (coupé, pas encore autorisé par le navigateur, ou mouvement réduit), l'épisode suit l'horloge comme avant.

## Corrections de vente (04/12/2026)

Ces corrections suivent l'analyse « à la Ogilvy / Halbert » de la landing.
- **Le héros vend une seule chose.** Le titre : « Vos tutos logiciels, *filmés par une IA.* ». Le sous-titre : « Sans tournage, sans montage : décrivez la tâche, l'agent ouvre votre logiciel, la filme et écrit le guide. »
- **Les cartes autour du titre** montrent ce que donne un tuto : vidéo avec voix off, guide PDF, quiz de validation, chapitres et sous-titres. Elles sont masquées en portrait.
- **Deux boutons à l'accueil** : le bouton unique (« Voir la démo en direct », ou « Inscrivez votre entreprise » si aucune démo n'est réglée) et « Voir l'histoire (30 s) », qui lance le mode film.
- **Le titre qui suit l'intro** devient « Décrivez le tuto. *L'agent le filme.* ». Le formulaire s'ouvre sur « Tuto filmé ».
- **La voix du héros ne change pas.**

