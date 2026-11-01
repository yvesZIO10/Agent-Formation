'use strict';

/**
 * The text a reader believes they selected.
 *
 * `Range.toString()` concatenates the data of every text node in the range and
 * ignores CSS entirely. Anything present in the DOM but not on screen comes
 * along — which is how quoting a sentence produced:
 *
 *     tiser sa productioninstagram+1instagramDormir Au Courant on Instagram…
 *
 * That is the citation chip's label, then the whole of its hover card, which is
 * hidden with `visibility` rather than `display` so it can animate and stay
 * reachable by keyboard.
 *
 * This walks the range instead and keeps only what is rendered, dropping the
 * attribution chips too: they are interface, not prose, and nobody means to
 * quote them.
 */

/** Interface that sits inside prose and must never be quoted as prose. */
const NOT_PROSE = '.watch-cite, [aria-hidden="true"]';

function isRendered(element) {
    const style = getComputedStyle(element);

    return style.display !== 'none' && style.visibility !== 'hidden';
}

/**
 * @param {Range} range
 * @returns {string}
 */
export function selectionText(range) {
    if (!range || range.collapsed) {
        return '';
    }

    const scope = range.commonAncestorContainer;
    const root = scope.nodeType === Node.TEXT_NODE ? scope.parentElement : scope;

    if (!root) {
        return '';
    }

    const walker = (root.ownerDocument || document).createTreeWalker(
        root,
        NodeFilter.SHOW_ELEMENT | NodeFilter.SHOW_TEXT,
        {
            acceptNode(node) {
                if (node.nodeType === Node.ELEMENT_NODE) {
                    // REJECT drops the whole subtree, which is the point: one
                    // hidden wrapper hides everything beneath it.
                    return isRendered(node) && !node.matches(NOT_PROSE)
                        ? NodeFilter.FILTER_SKIP
                        : NodeFilter.FILTER_REJECT;
                }

                return range.intersectsNode(node)
                    ? NodeFilter.FILTER_ACCEPT
                    : NodeFilter.FILTER_REJECT;
            },
        }
    );

    let text = '';

    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
        // The first and last nodes are only partly inside the selection.
        const from = node === range.startContainer ? range.startOffset : 0;
        const to = node === range.endContainer ? range.endOffset : node.data.length;

        text += node.data.slice(from, to);
    }

    return normalise(text);
}

/**
 * Removing a chip leaves the space that preceded it against the punctuation
 * that followed. Collapse runs, but keep the paragraph breaks — a quote of two
 * paragraphs should still read as two.
 */
function normalise(text) {
    return text
        .replace(/[^\S\n]+/g, ' ')
        .replace(/ ?\n ?/g, '\n')
        .replace(/\n{3,}/g, '\n\n')
        .replace(/ +([,.;:!?…»)\]])/g, '$1')
        .trim();
}
