/**
 * The scenario of a version and the document of the canvas, one into the
 * other. The document reads: the introduction, one `etape` node per step
 * (its gesture in attributes, its commentaire as content), the conclusion.
 * The words go as Markdown; the agent only ever reads the gestures.
 */

export const GESTURE = ['action', 'cible', 'valeur', 'avant', 'attendu', 'facultative', 'irreversible'];

export const ACTIONS = ['left_click', 'double_click', 'triple_click', 'right_click', 'type', 'key'];

/** The gesture of a step, every field present: two equal gestures are the same film. */
export function gesture(step = {}) {
    return Object.fromEntries(GESTURE.map((field) => [
        field,
        field === 'facultative' || field === 'irreversible' ? step[field] === true : String(step[field] ?? ''),
    ]));
}

export function sameGestures(a, b) {
    return JSON.stringify((a || []).map(gesture)) === JSON.stringify((b || []).map(gesture));
}

/** The same words and the same gestures: nothing to save. */
export function sameDocument(document, version) {
    const words = (d) => JSON.stringify([
        (d.introduction || '').trim(),
        (d.conclusion || '').trim(),
        (d.etapes || []).map((s) => (s.commentaire || '').trim()),
    ]);
    return sameGestures(document.etapes, version.etapes) && words(document) === words(version);
}

/** Blocks of Markdown, none for an empty text. */
function blocks(markdown, md) {
    const text = (markdown || '').trim();
    return text ? (md.parse(text).content || []) : [];
}

/** A version from the server into the document of the editor. */
export function toDoc(version, md) {
    const content = [
        ...blocks(version.introduction, md),
        ...(version.etapes || []).map((step) => ({
            type: 'etape',
            attrs: gesture(step),
            // At least a line: the words of a step are always there to write in.
            content: blocks(step.commentaire, md).length ? blocks(step.commentaire, md) : [{ type: 'paragraph' }],
        })),
        ...blocks(version.conclusion, md),
    ];
    return { type: 'doc', content: content.length ? content : [{ type: 'paragraph' }] };
}

/**
 * The document back into what the server takes. A block between two steps
 * belongs to the step above it: the words follow the gesture they explain.
 */
export function fromDoc(doc, md) {
    const nodes = doc.content || [];
    const first = nodes.findIndex((n) => n.type === 'etape');
    const last = nodes.findLastIndex((n) => n.type === 'etape');
    const text = (list) => (list.length ? md.serialize({ type: 'doc', content: list }).trim() : '');

    if (first === -1) {
        return { introduction: text(nodes), conclusion: '', etapes: [] };
    }

    const etapes = [];
    let loose = [];
    for (const node of nodes.slice(first, last + 1)) {
        if (node.type === 'etape') {
            if (etapes.length) {
                etapes[etapes.length - 1].more.push(...loose);
            }
            loose = [];
            etapes.push({ attrs: node.attrs, own: node.content || [], more: [] });
        } else {
            loose.push(node);
        }
    }

    return {
        introduction: text(nodes.slice(0, first)),
        conclusion: text(nodes.slice(last + 1)),
        etapes: etapes.map(({ attrs, own, more }) => {
            const commentaire = text([...own, ...more]);
            return { ...gesture(attrs), ...(commentaire ? { commentaire } : {}) };
        }),
    };
}

/**
 * Claude's tool input while it is still being written: the JSON cut anywhere,
 * closed so that what is already there can be shown. `null` when nothing
 * readable is there yet.
 */
export function parsePartial(json) {
    if (!json) {
        return null;
    }
    const stack = [];
    let inString = false;
    let escaped = false;
    for (const ch of json) {
        if (inString) {
            if (escaped) {
                escaped = false;
            } else if (ch === '\\') {
                escaped = true;
            } else if (ch === '"') {
                inString = false;
            }
            continue;
        }
        if (ch === '"') {
            inString = true;
        } else if (ch === '{' || ch === '[') {
            stack.push(ch === '{' ? '}' : ']');
        } else if (ch === '}' || ch === ']') {
            stack.pop();
        }
    }

    let text = json;
    if (inString) {
        // A cut escape would make the closing quote part of the text.
        text = text.replace(/\\(u[0-9a-fA-F]{0,3})?$/, '') + '"';
    }
    // Repeatedly drop what cannot end a value (a dangling key, colon or comma) and try again.
    for (let attempt = 0; attempt < 6; attempt++) {
        try {
            return JSON.parse(text + stack.slice().reverse().join(''));
        } catch {
            text = text
                .replace(/,\s*$/, '')
                .replace(/,?\s*"[^"]*"\s*:\s*$/, '')
                .replace(/,?\s*"[^"]*"\s*$/, (m) => (stack[stack.length - 1] === '}' ? '' : m))
                .replace(/:\s*$/, '')
                .replace(/[,\s]*(t|tr|tru|f|fa|fal|fals|n|nu|nul|-?\d*\.?)$/, '');
        }
    }
    return null;
}
