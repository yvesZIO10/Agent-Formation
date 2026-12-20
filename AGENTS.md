# Instructions Permanentes — Design System & Architecture UI (Agent-Formation / DemoBox)

Toute interface de ce projet suit strictement `docs/DESIGN.md` et le Design System commun de la suite (`web/resources/assets/css/design-system/tokens.css` et `tokens.json`).

## Règles UI non négociables (à appliquer sur toute vue existante et future)

1. **Jetons exclusifs (`--ds-*`) & zéro valeur en dur** :
   - Utiliser exclusivement les variables CSS `--ds-*` (et les utilitaires Tailwind mappés dans `web/resources/assets/css/product.css`) — **jamais** de couleur hexadécimale ni `rgba(...)` en dur dans les composants métier UI (les seules exceptions sont les données métier de contenu utilisateur : Brand Kit, `ColorPicker`, palettes de slides/diagrammes générés).
   - Support **clair + sombre** natif obligatoire partout (`data-theme="light" | "dark"` synchronisé avec `data-mode`).
   - L'accent identitaire de DemoBox est conservé dans le jeton `--ds-brand` (`#fa5d19`). L'action principale unique par zone utilise `--ds-fill-primary` (`#0b0b0b` clair / `#ffffff` sombre) ; `--ds-brand` marque l'identité DemoBox et les points d'attention/CTA de marque.

2. **Primitives canoniques obligatoires (`web/resources/assets/js/product/components/ui/`)** :
   - Surfaces & défilement : `FloatingHeader`, `FadeScrollView`, `Card`, `HeroBanner`, `TileCard`, `Divider`, `ToastBanner`.
   - Overlays & menus adaptatifs : `ClickOutsidePopover`, `AdaptiveContextMenu`, `MenuPanel`, `MenuRowItem`, `MenuDivider`, `MenuFooter`, `QuickReactionBar`, `AdaptiveHoverPill`, `ModalShell`.
   - Contrôles : `Button`, `IconButton`, `SearchBar`, `SegmentedControl`, `PillTabs`, `TintBadge`, `Switch`, `TaskLink`, `AvatarDot`, `RiskBadge`, `Icon`.
   - Ne jamais dupliquer une primitive ailleurs dans `pages/` ou `admin/` : enrichir `components/ui/`.

3. **Fondus de défilement obligatoires** :
   - Tout en-tête au-dessus d'un flux défilant est flottant (`48 px`) avec le fondu progressif `76 px` (`.ds-header-feather` / `FloatingHeader`) — **jamais** de bordure inférieure dure (`border-b`) sous un en-tête de page défilante.
   - Même fondu progressif `.ds-footer-feather` au-dessus d'un composer ou dock flottant.

4. **Ombres strictes** :
   - Les cartes posées dans le flux utilisent `Card` (`variant="flat"`, `--ds-shadow-card-flat` : filet `1 px` à `10 %`, **zéro ombre portée**).
   - Seuls les éléments flottants (popovers, menus, composers, modales, pilules flottantes) portent une ombre (`--ds-shadow-popover`, `--ds-shadow-composer`, `--ds-shadow-panel-sm`).

5. **Popovers & menus 100 % adaptatifs** :
   - Interdiction absolue de tout dropdown, dropup ou menu contextuel en `position: absolute` figé.
   - Tout passe par `ClickOutsidePopover` ou `AdaptiveContextMenu` (portail `position: fixed`, bascule automatique 4 directions, marge minimale `12 px` des bords, support `[data-popover-boundary="true"]`, fermeture clic extérieur / `Échap`).
   - Une seule grammaire de menu : `MenuPanel` (`border-radius: 14 px`, `padding: 6 px`) + `MenuRowItem` + `MenuDivider` + `MenuFooter`.
   - Prévoir le clic droit (`onContextMenu` → `AdaptiveContextMenu`) sur les cartes, lignes de liste/tableau et messages qui exposent un menu d'actions.

6. **Tuiles de galerie (`TileCard`)** :
   - Halo gris unifié `--ds-tile-halo-hover` (`5 %` clair / `6 %` sombre) englobant vignette + texte au survol.
   - Vignette pure **sans** voile sombre ni rebond vertical (`translateY`).
   - Bouton `•••` carré `28×28` sans bordure au survol + fondu droit progressif `.ds-fade-right` sur les titres tronqués.

7. **Typographie & Icônes** :
   - Polices auto-hébergées uniquement : `Inter` (`font-feature-settings: "cv02", "cv03", "cv04", "cv11"`, graisses `400/500/600`), `Newsreader` (éditorial) et `JetBrains Mono` (code/horodatages).
   - Bibliothèque d'icônes unique : **Tabler Icons** (`@tabler/icons-react`) avec `stroke={1.5}` partout. Interdiction absolue de `lucide-react` ou d'une épaisseur de trait incohérente.
   - Zéro attribut HTML natif `title=` sur les éléments interactifs (utiliser `Tooltip`).
   - Respect strict de `prefers-reduced-motion: reduce`.

8. **Vérifications obligatoires avant toute livraison front** :
   - `cd web && npm run build`
   - `cd web && node scripts/check-ui-primitives.mjs`
   - `cd web && node scripts/check-product-locale.mjs`
