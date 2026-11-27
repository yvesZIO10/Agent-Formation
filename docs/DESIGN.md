# Design d'Agent-Formation

Source de vérité du design de la plateforme. Les valeurs vivent dans `web/resources/assets/css/product.css` ; ce fichier dit ce qu'elles veulent dire et comment s'en servir.

**Origine.** Structure, mesures et interactions relevées le 06/11/2026 sur l'interface de chat de Kimi, à la demande du fondateur, par lecture de la page dans son navigateur. On reprend un langage : neutres en opacités de noir, police système, grands rayons, ombres très douces, survols par remplissage. On ne reprend pas l'identité de Kimi : ni son logo, ni sa mascotte, ni son nom, ni son bleu. **L'accent est le vert d'Agent-Formation, et lui seul.**

## Principes

1. **Une seule encre.** Tout le texte est du noir (du blanc en sombre) à quatre opacités. Pas de gris inventés.
2. **Les surfaces se posent sur un fond.** Le fond de l'appli est blanc cassé, le contenu est une feuille blanche aux coins arrondis.
3. **La couleur est rare.** Le vert marque l'action principale et l'état actif fort. Le reste est neutre.
4. **Le survol remplit, il ne colore pas.** Un élément survolé prend le remplissage suivant.
5. **Doux et rapide.** Transitions de 150 ms, 300 ms pour ce qui se déplace (barre latérale, zone de saisie).

## Primitives (tokens de base)

| Token | Clair | Sombre | Rôle |
| --- | --- | --- | --- |
| `--ground` | `#fbfaf9` | `#181817` | Fond de l'appli, barre latérale |
| `--surface` | `#ffffff` | `#121212` | Feuille de contenu, cartes, zone de saisie |
| `--surface-2` | `#f5f5f5` | `#1f1f1f` | Bulle de l'utilisateur, zones secondaires |
| `--label-1` | noir 90 % | blanc 84 % | Texte principal |
| `--label-2` | noir 60 % | blanc 56 % | Texte secondaire, icônes |
| `--label-3` | noir 45 % | blanc 42 % | Titres de section, aides, raccourcis |
| `--label-4` | noir 30 % | blanc 26 % | Texte indicatif, désactivé |
| `--fill-1` | noir 3 % | blanc 5 % | Survol |
| `--fill-2` | noir 5 % | blanc 10 % | Actif, sélectionné |
| `--fill-3` | noir 15 % | blanc 18 % | Bouton désactivé |
| `--fill-4` | noir 25 % | blanc 25 % | Fort |
| `--hairline` | noir 5 % | blanc 8 % | Bord de la feuille de contenu |
| `--stroke` | noir 9 % | blanc 12 % | Bords courants : cartes, zone de saisie |
| `--separator` | noir 13 % | blanc 16 % | Bords marqués : champs, bouton bordé |
| `--accent` | `#1d4b3e` | `#9fd0b9` | Action principale, vert Agent-Formation |
| `--danger` | `#c0392b` | `#ec8a78` | Destruction, erreur |
| `--success` | `#16a34a` | `#86cfa9` | Réussite |
| `--warning` | `#b45309` | `#e0b35a` | Attention |

Chaque remplissage a ses états : `--fill-1-hover` (noir 6 %), `--fill-2-hover` (noir 8 %), et la surface `--surface-hover` (`#f7f7f7`).

**Écart voulu avec Kimi :** le texte secondaire courant (`muted-foreground`) est `--label-2` (60 %) et non 45 %. À 45 %, un petit texte sur blanc ne passe pas le contraste AA.

## Tokens sémantiques (shadcn)

Les composants n'utilisent pas les primitives directement mais les noms habituels de shadcn, branchés dessus :

| Sémantique | Primitive |
| --- | --- |
| `background`, `sidebar` | `--ground` |
| `card`, `popover` | `--surface` |
| `muted`, `bubble` | `--surface-2` |
| `secondary`, `accent` (survol) | `--fill-2` |
| `foreground` | `--label-1` |
| `muted-foreground` | `--label-2` |
| `border` | `--stroke` |
| `input` | `--separator` |
| `primary` | `--accent` |
| `ring` | `--label-1` (contour de focus net, comme Kimi) |

Les utilitaires Tailwind `bg-fill-1`, `bg-fill-2`, `text-label-3`, `border-hairline`, `bg-surface`, `bg-ground` exposent les primitives quand un composant en a besoin.

## Typographie

Police principale : **Inter Variable** auto-hébergée (`@fontsource-variable/inter`, graisses `100–900`, taille optique `opsz 14–32`, droit + italique) avec `font-optical-sizing: auto` et les variantes stylistiques UI (`cv02`, `cv03`, `cv04`, `cv11`).

| Rôle | Taille / interligne | Graisse | Usage |
| --- | --- | --- | --- |
| Message | 16 / 26 | 400 | Texte des messages (`text-message`) |
| Titre 1 | 22 / 36 | 600 | Titre de page, titre Markdown |
| Titre 2 | 20 / 32 | 600 | |
| Titre 3 | 18 / 28 | 600 | |
| Interface | 14 / 20 | 400 | Menus, boutons, champs (`text-sm`) |
| Légende | 12 / 18 | 400 | Aides, horodatages (`text-xs`) |

Le gras vaut 600, jamais 700.

## Formes

| Rayon | Valeur | Usage |
| --- | --- | --- |
| `rounded-sm` | 6 px | Badges, raccourcis clavier |
| `rounded-md` | 10 px | Boutons, champs, éléments de menu |
| `rounded-lg` | 12 px | Cartes, feuille de contenu, bulles, conversations du menu |
| `rounded-2xl` | 24 px | Zone de saisie |
| `rounded-full` | | Bouton d'envoi, pastilles |

**Ombres.** `shadow-float` pour ce qui flotte au-dessus du contenu, comme la zone de saisie ou les menus : deux couches très douces, `0 4px 12px` à 3 % et `0 5px 16px -4px` à 7 %. Rien d'autre n'a d'ombre.

**Hauteurs.** Élément de menu 36 px, bouton 36 px, bouton-icône 28 à 36 px, bouton « Nouvelle conversation » 42 px, en-tête de page 52 px.

## Barres de défilement (primitive)

Toute zone défilante hérite de la primitive définie à la racine dans `web/resources/assets/css/product.css` (vérifiée automatiquement en CI par `node scripts/check-ui-primitives.mjs`) :

- **Zéro flèche native** (`*::-webkit-scrollbar-button { display: none }`).
- **Pouce en pilule flottant** : `width: 10px`, `border: 2.5px solid transparent`, `background-clip: content-box`, `border-radius: 9999px`, `min-height: 28px` — un trait visuel de 5 px toujours décollé de 2,5 px de la bordure, avec ses deux extrémités arrondies intactes.
- **Dégagement automatique des coins arrondis** : `::-webkit-scrollbar-track` applique automatiquement une marge adaptée au rayon de la boîte (`rounded-sm`: 5 px, `rounded-md`: 8 px, `rounded-lg`: 10 px, `rounded-xl`: 14 px, `rounded-2xl`: 18 px ; `--scroll-inset` personnalisable si le conteneur défilant est imbriqué à l’intérieur d’une enveloppe arrondie).
- **Variantes uniques autorisées** : `chat-scroll` (discrète au repos, visible au survol — menus, popdowns, chats, barre latérale), `subtle-scroll` (doucement visible — dialogues, tiroirs, zones de texte, panneaux), `no-scrollbar` (bandes d’onglets horizontales) ou le composant `<ScrollArea>` (`ui/scroll-area.jsx`). Les surcharges ad hoc `[scrollbar-*]` ou `[&::-webkit-scrollbar*]` en JSX sont interdites.

## Mise en page

- La barre latérale fait 240 px, sur `--ground`, sans bord. Elle se replie par le bouton en haut à droite, en 300 ms.
- Le contenu est une feuille `--surface`, posée à 6 px des bords, avec des coins de 12 px et un filet `--hairline`. Sur mobile, elle prend tout l'écran.
- Le fil de conversation et la zone de saisie font 768 px de large au plus, centrés.
- Sans message, la zone de saisie est centrée dans la page. Dès le premier message, elle se cale en bas.

## Interactions

| Élément | Repos | Survol | Actif / sélectionné | Focus clavier |
| --- | --- | --- | --- | --- |
| Élément de menu | transparent | `fill-1` | `fill-2` | contour 1,5 px `label-1` |
| Bouton-icône | transparent, `label-2` | `fill-1` | `fill-1-hover` | contour 1,5 px `label-1` |
| Bouton principal | `accent` | `accent` à 90 % | | anneau `ring` |
| Bouton bordé | `surface`, bord `separator` | `surface-hover` | | anneau `ring` |
| Zone de saisie | bord `stroke`, `shadow-float` | | bord `separator` quand on écrit | |
| Bouton d'envoi | `fill-3`, désactivé | `accent` dès qu'il y a du texte | | |

- **Infobulles** sur les boutons-icônes, en fondu de 300 ms, sous le bouton.
- **Actions d'une réponse** : une rangée de boutons-icônes sous chaque réponse terminée. Pour l'instant, seul « Copier » existe.
- **Raccourci** : Ctrl+K (⌘K) ouvre une nouvelle conversation, et le raccourci est affiché dans le bouton.
- **Carte de confirmation** : `surface`, bord `stroke`, `rounded-lg`. Annuler à gauche, Confirmer, en vert, à droite.

## Interactions de la conversation

Relevées le 06/11/2026 en manipulant l'interface de référence : menus, sous-menus, envoi d'un message, survols.

| Élément | Comportement |
| --- | --- |
| Menus et popovers | Apparaissent en 150 ms, de l'échelle 0,85 à 1 avec un fondu. Courbe `cubic-bezier(0, 0, 0.2, 1)` à l'ouverture, `cubic-bezier(0.4, 0, 1, 1)` à la fermeture. Ils partent de leur bouton. |
| Sous-menus | S'ouvrent au survol d'une ligne qui porte « › », à côté du menu. |
| Infobulle | Fond sombre, petit texte, raccourci clavier éventuel en petites pastilles (« Replier le menu Ctrl B »). Elle s'affiche à droite des boutons de la barre latérale et au-dessus des actions du bas. |
| Bouton « + » | Ouvre un panneau sous la zone de saisie, de même largeur : chaque ligne a une icône, un nom et une description grise. Le « + » devient « × ». |
| « / » en début de saisie | Ouvre le même panneau, filtré par ce qu'on tape : chez nous, les modèles de demandes. Les flèches et Entrée choisissent. |
| Choix du modèle | Menu ancré à droite : chaque modèle avec une description d'une ligne, et une pastille pour le modèle choisi. Ensuite « Plus de modèles › », puis « Effort de réflexion › » (Standard, Élevé). |
| Envoi | La page passe au fil aussitôt. Pendant la réponse, le bouton d'envoi devient un carré noir pour arrêter la réponse, et l'indication dit « Continuez, vos messages seront envoyés à la suite ». |
| Titre | Il est généré en quelques mots après la première réponse. Un clic dessus ouvre un menu : Épingler, Renommer, Supprimer. |
| Message du créateur | Au survol, apparaît sous la bulle une rangée de textes discrets : Modifier, Copier. |
| Réponse | Une rangée d'actions sous chaque réponse terminée, avec infobulle au-dessus : Copier, Régénérer, Ouvrir dans le canevas, J'aime, Je n'aime pas. Depuis le 09/11, elle n'apparaît qu'au survol, sauf sur la dernière réponse, qui la garde visible. La lecture à voix haute et le partage viendront plus tard. |
| Note de la plateforme | Ce que la plateforme écrit quand l'agent travaille est une carte à part, avec filet et icône : coche verte (prêt, réussi, terminé), alerte rouge (échec), info sinon. Ce n'est jamais la voix de Claude. Le lecteur vidéo suit la note « La vidéo est prête ». |
| Outil utilisé | Une ligne discrète au-dessus de la réponse : coche verte, ou roue pendant l'appel, avec le nom de l'outil en petit texte. Une carte à confirmer reste encadrée ; une fois décidée, elle se replie en une ligne. |
| Sous la zone de saisie | L'avancement de la demande et les réponses suggérées tiennent sur une seule ligne de pastilles. Le choix du dossier est dans la zone, à côté du « + ». |
| Conversation dans le menu | Au survol, « ⋯ » apparaît à droite, avec le même menu que le titre. La conversation épinglée passe en tête. |
| Nouveau message | Il entre en glissant de 8 px vers le haut, avec un fondu de 300 ms. |
| Raccourcis | Ctrl+K pour une nouvelle conversation, Ctrl+B pour replier le menu. |

## À faire

- Les autres écrans (Postes, Demandes, Membres) prennent les tokens d'office, mais leur mise en page n'a pas été revue pièce par pièce.
- Les icônes restent celles de Lucide, en 18 px dans les menus.
- Il n'y a pas encore de page de référence qui montre chaque composant dans chaque état.
