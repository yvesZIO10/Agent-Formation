# Design System & Règles Visuelles — ADN de la Suite (DemoBox / Agent-Formation)

Ce document est la **source unique de vérité visuelle et ergonomique** pour toutes les vues de cette application (SPA `/app/*`, `/admin/*`, vitrine publique, extension Chrome/Edge Copilote, `/verifier` et e-mails transactionnels).
Toute vue existante ou future **doit** consommer exclusivement les jetons (`web/resources/assets/css/design-system/tokens.css`, `tokens.json`) et les primitives de `web/resources/assets/js/product/components/ui/`, en appliquant les règles ci-dessous sans exception.

---

## 1. Principes ADN (non négociables)

1. **Clarté et retenue.** Fonds quasi blancs (`#fcfcfc` / `#ffffff`) en clair et anthracite profond (`#151515` / `#202020`) en sombre. La hiérarchie repose sur les **opacités d'encre** (`5 %`, `7 %`, `10 %`, `20 %`), jamais sur des cadres épais.
2. **Une seule action principale par zone + identité DemoBox orange.** L'action principale standard est un bouton plein noir en clair (`#0b0b0b`) / blanc en sombre (`#ffffff`) via `--ds-fill-primary` ; les alternatives sont en `secondary`, `outline` ou `ghost`. L'orange identitaire DemoBox est porté exclusivement par le jeton `--ds-brand` (`#fa5d19`, emphasis `#e54e0d` / `#fb783c`) pour le logo, les accents de marque et les CTA vitrine (`variant="brand"`).
3. **Zéro coupure franche au défilement.** Tout en-tête au-dessus d'un flux défilant est **flottant** (`48 px`) avec le fondu progressif `76 px` (`.ds-header-feather` / `FloatingHeader` / `FadeScrollView`). On ne pose **jamais** de bordure inférieure dure sous un en-tête de page défilante. Même fondu `.ds-footer-feather` au-dessus d'un composer ou dock flottant.
4. **Ombres réservées à ce qui flotte.** Les cartes posées dans le flux utilisent `Card` (`variant="flat"`, `--ds-shadow-card-flat` : filet interne `1 px` à `10 %`, **aucune ombre portée**). Seuls les éléments flottants (`composer`, `popover`, `menu`, `modal`, pilules flottantes) portent une ombre.
5. **Tous les menus et popovers sont adaptatifs.** Aucun dropdown/dropup ni menu contextuel n'utilise un `position: absolute` figé : tout passe par `ClickOutsidePopover` ou `AdaptiveContextMenu` (portail `fixed`, bascule automatique haut/bas et gauche/droite, marge minimale `12 px`, respect `[data-popover-boundary="true"]`, fermeture clic extérieur / `Échap`).
6. **Une seule famille de menus dans toute l'application.** Chaque menu (clic gauche `•••`, `+`, filtres, export, clic droit) utilise `MenuPanel` (`border-radius: 14 px`, `padding: 6 px`) + `MenuRowItem` + `MenuDivider` + `MenuFooter`.
7. **Icônes fines et homogènes.** Bibliothèque unique : **Tabler Icons** (`@tabler/icons-react`), trait **`stroke={1.5}`** partout.

---

## 2. Jetons de design (`tokens.css` & `tokens.json`)

Les jetons vivent dans `web/resources/assets/css/design-system/tokens.css` (et `tokens.json`), importés en tête de `web/resources/assets/css/product.css` et mappés dans `@theme inline` (Tailwind CSS 4). Le thème bascule via `document.documentElement.dataset.theme = 'light' | 'dark'` (synchronisé avec `dataset.mode`).

### 2.1 Surfaces & Textes

| Rôle | Variable CSS | Clair | Sombre |
| --- | --- | --- | --- |
| Fond de page / cadre | `--ds-surface-0` | `#f9f9f9` | `#0b0b0b` |
| Feuille principale | `--ds-surface-1` | `#fcfcfc` | `#151515` |
| Surface élevée / carte blanche | `--ds-surface-2` | `#ffffff` | `#1a1a1a` |
| Popover / Menu / Modale | `--ds-surface-popover` | `#ffffff` | `#202020` |
| Barre latérale | `--ds-surface-sidebar` | `#fafafa` | `#111111` |
| Bulle assistant / neutre | `--ds-surface-bubble-assistant` | `rgba(11,11,11,0.05)` | `rgba(255,255,255,0.08)` |
| Bulle utilisateur | `--ds-surface-bubble-user` | `#efeae6` | `#2e2521` |
| Bannière héro | `--ds-surface-hero` | `rgba(251,179,21,0.125)` | `rgba(251,179,21,0.085)` |
| Texte principal | `--ds-text-primary` | `#0b0b0b` | `#efefef` |
| Texte secondaire | `--ds-text-secondary` | `#515151` | `#c2c2c2` |
| Texte discret / métadonnées | `--ds-text-muted` | `#666666` | `#878787` |
| Texte sur primaire | `--ds-text-on-primary` | `#ffffff` | `#0b0b0b` |

### 2.2 Opacités interactives & Sémantique

| Rôle | Variable CSS | Clair | Sombre |
| --- | --- | --- | --- |
| Bordure standard | `--ds-border` / `--ds-border-divider` | `rgba(11,11,11,0.10)` | `rgba(255,255,255,0.10)` |
| Bordure accentuée | `--ds-border-strong` | `rgba(11,11,11,0.20)` | `rgba(255,255,255,0.20)` |
| Survol fantôme / halo tuile | `--ds-fill-ghost-hover` / `--ds-tile-halo-hover` | `rgba(11,11,11,0.05)` | `rgba(255,255,255,0.075)` / `0.06` |
| Sélection / survol menu | `--ds-fill-ghost-selected` | `rgba(11,11,11,0.10)` | `rgba(255,255,255,0.15)` |
| Nav active | `--ds-fill-nav-active` | `rgba(11,11,11,0.07)` | `rgba(255,255,255,0.10)` |
| Marque DemoBox | `--ds-brand` / `--ds-brand-emphasized` | `#fa5d19` / `#e54e0d` | `#fa5d19` / `#fb783c` |
| Lien inline | `--ds-accent` | `#1757ac` | `#6aabf1` |
| Pastille non lu | `--ds-blue-dot` | `#257de0` | `#257de0` |
| États (succès / attention / alerte / danger) | `--ds-green`, `--ds-yellow`, `--ds-orange`, `--ds-danger` | `#006c10`, `#895902`, `#90370f`, `#a42528` | `#53c556`, `#e49c06`, `#f39e77`, `#f49090` |
| Teintes pastel | `--ds-tint-{blue,orange,aqua,yellow,violet}-{bg,fg,tile}` | clair | sombre |

### 2.3 Typographie (auto-hébergée via `@fontsource-variable/*`)
- **Interface (`--ds-font-ui`)** : `Inter Variable` (`cv02`, `cv03`, `cv04`, `cv11`), graisses `400`, `500`, `600`.
- **Éditorial / Documents (`--ds-font-serif`)** : `Newsreader Variable`.
- **Code / Horodatages (`--ds-font-mono`)** : `JetBrains Mono Variable`.

---

## 3. Catalogue complet des primitives (`web/resources/assets/js/product/components/ui/`)

- **Surfaces & Défilement** : `FloatingHeader`, `FadeScrollView`, `Card`, `HeroBanner`, `TileCard`, `Divider`, `ToastBanner`.
- **Contrôles & Saisie** : `Button`, `IconButton`, `PillTabs`, `SegmentedControl`, `Switch`, `SearchBar`, `TintBadge`, `TaskLink`, `AvatarDot`, `RiskBadge`.
- **Overlays & Menus** : `ClickOutsidePopover`, `AdaptiveContextMenu`, `createContextAnchor`, `MenuPanel`, `MenuRowItem`, `MenuDivider`, `MenuFooter`, `QuickReactionBar`, `AdaptiveHoverPill`, `ModalShell`.
- **Icônes & Indicateurs** : `Icon` (Tabler `stroke={1.5}` + 5 icônes signature), `TaskRing`, `TaskLinkBubbleIcon`, `BriefingSketchIcon`.
- **Champs (`product/ui/`)** : `Slider`, `TimeInput`, `Disclosure`, `Select`, `DatePicker`, `NumberInput` : jamais leur équivalent natif.
- **Zones et tailles** : classe `.hit` sur toute action plus petite que `32 px` (`44 px` au doigt) ; aucun texte sous `12 px`.
- **Vidéo en fabrication** : `VideoProgressCard` + `FilmFrame`, une seule carte par film dans le fil, du scénario au lecteur ; `product/work.js` dit l'état de tout travail (« En cours », accueil, barre latérale).

---

## 4. Interdits absolus (vérifiés par `node scripts/check-ui-primitives.mjs`)

- ❌ Écrire une couleur hexadécimale ou `rgba(...)` en dur dans un composant UI hors données métier (Brand Kit / ColorPicker / palettes de documents utilisateur).
- ❌ Créer un menu déroulant custom en `position: absolute` hors `ClickOutsidePopover` / `AdaptiveContextMenu` ou hors `MenuPanel` + `MenuRowItem`.
- ❌ Poser une bordure basse dure sous un en-tête de page défilante au lieu de `FloatingHeader` / `.ds-header-feather`.
- ❌ Appliquer un voile gris ou un `translateY` de rebond sur une tuile `TileCard` au survol.
- ❌ Utiliser `lucide-react` ou une épaisseur de trait incohérente (`≠ 1.5`).
- ❌ Utiliser un attribut HTML natif `title=` sur un élément interactif (utiliser `<Tooltip>`).
