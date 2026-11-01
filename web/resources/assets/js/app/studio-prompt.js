'use strict';

/* Sans DOM : partagé par le Studio et les tests de parité avec le serveur (StudioPrompt). */

/** L'invite envoyée au modèle : la consigne, puis le rendu du style. */
export function composeStyledPrompt(prompt, style) {
    const base = (prompt || '').trim();
    const suffix = (style?.template || '').trim();

    if (!suffix) {
        return base || null;
    }

    if (!base) {
        return suffix;
    }

    // A remixed prompt already holds the style's text (r16): it is not added twice.
    if (base.includes(suffix)) {
        return base;
    }

    return `${base.replace(/[.\s]+$/, '')}. ${suffix}`;
}
