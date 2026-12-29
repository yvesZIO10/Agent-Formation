/** What a server reads and writes of a shared presentation, without a browser nor React: `@.../editor/slides` in the package. */
export { deckDrawings, deckFromHtml, deckText, deckToHtml, drawDeck, isSharedDeck, readDeck, redrawDeck, sharedFromDeck, withoutDeck } from './shared-deck.js';
export { frameOps, opsToSvg, slideOps } from './slide-ops.js';
export { deckToPptx } from './slide-pptx.js';
