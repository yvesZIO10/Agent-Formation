'use strict';

/**
 * What an AI retouch changes in a passage, word by word (e17): the longest
 * common run of words is kept, the rest is removed or added. Spaces travel
 * with the word after them, so the text reads as it will once accepted.
 */
const MAX_WORDS = 1500;

const words = text => String(text || '').match(/\s*\S+/g) || [];

/** @returns {Array<{type: 'same'|'removed'|'added', text: string}>} or null when the passage is too long to compare */
export function wordDiff(before, after) {
    const a = words(before);
    const b = words(after);
    if (a.length > MAX_WORDS || b.length > MAX_WORDS) {
        return null;
    }

    const key = word => word.trim().toLowerCase();
    // lengths[i][j]: the longest common run of a[i..] and b[j..].
    const lengths = Array.from({ length: a.length + 1 }, () => new Uint16Array(b.length + 1));
    for (let i = a.length - 1; i >= 0; i -= 1) {
        for (let j = b.length - 1; j >= 0; j -= 1) {
            lengths[i][j] = key(a[i]) === key(b[j])
                ? lengths[i + 1][j + 1] + 1
                : Math.max(lengths[i + 1][j], lengths[i][j + 1]);
        }
    }

    const parts = [];
    const push = (type, text) => {
        const last = parts[parts.length - 1];
        if (last?.type === type) last.text += text;
        else parts.push({ type, text });
    };

    let i = 0;
    let j = 0;
    while (i < a.length && j < b.length) {
        if (key(a[i]) === key(b[j])) {
            push('same', b[j]);
            i += 1;
            j += 1;
        } else if (lengths[i + 1][j] >= lengths[i][j + 1]) {
            push('removed', a[i]);
            i += 1;
        } else {
            push('added', b[j]);
            j += 1;
        }
    }
    a.slice(i).forEach(word => push('removed', word));
    b.slice(j).forEach(word => push('added', word));

    return parts;
}

/**
 * Two versions of a page, block by block (e20), in the newer one's order: each
 * block added, changed (with what it was) or the same, and each removed one
 * where it stood. Blocks are matched by id.
 *
 * @returns {Array<{type: 'same'|'added'|'removed'|'changed', block: object, before?: object}>}
 */
export function blockChanges(before = [], after = []) {
    const key = (block, index) => block?.id || `#${index}`;
    const kept = new Set(after.map(key));
    const old = new Map(before.map((block, index) => [key(block, index), block]));
    // The removed blocks, after the kept block they followed (null: before any).
    const removedAfter = new Map();
    let anchor = null;
    before.forEach((block, index) => {
        if (kept.has(key(block, index))) {
            anchor = key(block, index);
        } else {
            removedAfter.set(anchor, [...(removedAfter.get(anchor) || []), block]);
        }
    });

    const rows = (removedAfter.get(null) || []).map(block => ({ type: 'removed', block }));
    after.forEach((block, index) => {
        const id = key(block, index);
        const was = old.get(id);
        if (!was) {
            rows.push({ type: 'added', block });
        } else if (was.type !== block.type || JSON.stringify(was.data) !== JSON.stringify(block.data)) {
            rows.push({ type: 'changed', block, before: was });
        } else {
            rows.push({ type: 'same', block });
        }
        (removedAfter.get(id) || []).forEach(removed => rows.push({ type: 'removed', block: removed }));
    });

    return rows;
}

/** The changes as the page shows them: removed words struck through, added ones underlined. */
export function wordDiffFragment(parts) {
    const fragment = document.createDocumentFragment();
    parts.forEach(({ type, text }) => {
        if (type === 'same') {
            fragment.append(text);
            return;
        }
        const element = document.createElement(type === 'removed' ? 'del' : 'ins');
        element.className = type === 'removed'
            ? 'text-content-dimmed line-through decoration-failure'
            : 'no-underline underline decoration-success decoration-2 underline-offset-2';
        element.textContent = text;
        fragment.append(element);
    });
    return fragment;
}
