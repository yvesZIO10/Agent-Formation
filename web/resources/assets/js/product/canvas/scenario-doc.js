/**
 * The scenario as a document of the canvas: plain Markdown the creator reads
 * and edits, written in a fixed way for the steps so that the platform reads
 * the gestures back (decision of 08/11). The agent only ever reads the gestures.
 *
 *   <introduction>
 *   ## Étape 1 · Clic sur « Nouvelle facture »
 *   Avant : … · Attendu : …
 *   <commentaire>
 *   ## Étape 2 · Saisir « Diallo SARL » dans « Client » (facultative)
 *   ---
 *   <conclusion>
 */

export const GESTURE = ['action', 'cible', 'valeur', 'avant', 'attendu', 'facultative', 'irreversible'];

export const ACTIONS = ['left_click', 'double_click', 'triple_click', 'right_click', 'type', 'key', 'left_click_drag'];

const CLICKS = { left_click: 'Clic sur', double_click: 'Double-clic sur', triple_click: 'Triple-clic sur', right_click: 'Clic droit sur' };
const KEYBOARD = 'Clavier';
const STEP = /^#{1,6}\s+Étape\b/i;
/** A heading that names a step further in: words stuck in front of it, the step must not vanish silently. */
const BURIED_STEP = /^#{1,6}\s+\S.*?Étape\s*\d*\s*·/i;
const PREVIEW = /^!\[Aperçu[^\]]*\]\([^)]*\)\s*$/;

/** The editor writes `\_` or `\*` for a plain character: a gesture is read without them. */
const plain = (text) => text.replace(/\\([\\`*_{}[\]()#+\-.!~|<>])/g, '$1');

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

/** The words of a step's heading for its gesture. */
function say(step) {
    const g = gesture(step);
    if (g.action === 'type') {
        // Typed straight into the page (a blank document): no field to name.
        return g.cible.trim() === '' ? `Saisir « ${g.valeur} »` : `Saisir « ${g.valeur} » dans « ${g.cible} »`;
    }
    if (g.action === 'key') {
        return g.cible === '' || g.cible === KEYBOARD ? `Touche « ${g.valeur} »` : `Touche « ${g.valeur} » sur « ${g.cible} »`;
    }
    if (g.action === 'left_click_drag') {
        return `Glisser de « ${g.cible} » vers « ${g.valeur} »`;
    }
    return `${CLICKS[g.action] || CLICKS.left_click} « ${g.cible} »`;
}

/** The gesture read back from a heading, or null when it is not written the fixed way. */
function hear(heading) {
    let text = plain(heading).replace(STEP, '').replace(/^\s*\d*\s*[·:.\-–—]?\s*/, '').trim();
    const flags = { facultative: false, irreversible: false };
    for (;;) {
        const flag = text.match(/\s*\((facultative|irréversible)\)\s*$/i);
        if (!flag) {
            break;
        }
        flags[flag[1].toLowerCase() === 'facultative' ? 'facultative' : 'irreversible'] = true;
        text = text.slice(0, flag.index).trim();
    }
    let m = text.match(/^Saisir\s+«\s?(.*)\s?»\s+dans\s+«\s?(.*?)\s?»$/i);
    if (m) {
        return { action: 'type', valeur: m[1].trim(), cible: m[2].trim(), ...flags };
    }
    m = text.match(/^Saisir\s+«\s?(.*)\s?»$/i);
    if (m) {
        return { action: 'type', valeur: m[1].trim(), cible: '', ...flags };
    }
    m = text.match(/^Glisser\s+de\s+«\s?(.*?)\s?»\s+vers\s+«\s?(.*?)\s?»$/i);
    if (m) {
        return { action: 'left_click_drag', cible: m[1].trim(), valeur: m[2].trim(), ...flags };
    }
    m = text.match(/^Touche\s+«\s?(.*?)\s?»(?:\s+sur\s+«\s?(.*?)\s?»)?$/i);
    if (m) {
        return { action: 'key', valeur: m[1].trim(), cible: (m[2] || KEYBOARD).trim(), ...flags };
    }
    for (const [action, words] of Object.entries(CLICKS)) {
        m = text.match(new RegExp(`^${words}\\s+«\\s?(.*?)\\s?»$`, 'i'));
        if (m) {
            return { action, valeur: '', cible: m[1].trim(), ...flags };
        }
    }
    return null;
}

/**
 * A version of the scenario as the document of the canvas. `preview(n)` gives
 * the address of step n's screenshot, if there is one: it shows when reading.
 */
export function toMarkdown(version, preview = () => null) {
    const parts = [];
    if ((version.introduction || '').trim()) {
        parts.push(version.introduction.trim());
    }
    (version.etapes || []).forEach((step, i) => {
        const g = gesture(step);
        const flags = `${g.facultative ? ' (facultative)' : ''}${g.irreversible ? ' (irréversible)' : ''}`;
        const lines = [`## Étape ${i + 1} · ${say(step)}${flags}`];
        const details = [g.avant && `Avant : ${g.avant}`, g.attendu && `Attendu : ${g.attendu}`].filter(Boolean).join(' · ');
        if (details) {
            lines.push(details);
        }
        const url = preview(i + 1);
        if (url) {
            lines.push('', `![Aperçu de l'étape ${i + 1}](${url})`);
        }
        if ((step.commentaire || '').trim()) {
            lines.push('', step.commentaire.trim());
        }
        parts.push(lines.join('\n'));
    });
    if ((version.conclusion || '').trim()) {
        parts.push('---', version.conclusion.trim());
    }
    return parts.join('\n\n');
}

export class ScenarioError extends Error {
    constructor(line, text) {
        super(`Ligne ${line} : « ${text} » n'est pas une étape lisible. Écrivez par exemple « ## Étape 1 · Clic sur « Nouvelle facture » ».`);
        this.line = line;
    }
}

/**
 * The document back into a version of the scenario: its introduction, its
 * steps with their words, its conclusion. A step heading the platform cannot
 * read throws a ScenarioError naming its line, rather than losing a gesture.
 */
export function fromMarkdown(markdown) {
    const lines = (markdown || '').replace(/\r\n/g, '\n').split('\n');
    const intro = [];
    const steps = [];
    let fence = false;
    lines.forEach((line, index) => {
        if (/^\s*(```|~~~)/.test(line)) {
            fence = !fence;
        }
        if (!fence && !STEP.test(line) && BURIED_STEP.test(plain(line))) {
            throw new ScenarioError(index + 1, line.trim());
        }
        if (!fence && STEP.test(line)) {
            const heard = hear(line);
            if (!heard) {
                throw new ScenarioError(index + 1, line.trim());
            }
            steps.push({ heard, body: [] });
            return;
        }
        (steps.length ? steps[steps.length - 1].body : intro).push(line);
    });

    // What follows the last divider of the last step is the conclusion.
    let conclusion = '';
    const last = steps[steps.length - 1];
    if (last) {
        const divider = last.body.findLastIndex((l) => /^\s*(-{3,}|\*{3,}|_{3,})\s*$/.test(l));
        if (divider >= 0) {
            conclusion = last.body.slice(divider + 1).join('\n').trim();
            last.body = last.body.slice(0, divider);
        }
    }

    return {
        introduction: intro.join('\n').trim(),
        conclusion,
        etapes: steps.map(({ heard, body }) => {
            let rest = body.filter((l) => !PREVIEW.test(l.trim()));
            const first = rest.findIndex((l) => l.trim() !== '');
            const details = { avant: '', attendu: '' };
            if (first >= 0 && /^(Avant|Attendu)\s*:/i.test(rest[first].trim())) {
                for (const part of plain(rest[first]).split(/\s+·\s+/)) {
                    const m = part.trim().match(/^(Avant|Attendu)\s*:\s*(.*)$/i);
                    if (m) {
                        details[m[1].toLowerCase() === 'avant' ? 'avant' : 'attendu'] = m[2].trim();
                    }
                }
                rest = rest.slice(first + 1);
            }
            const commentaire = rest.join('\n').trim();
            return { ...gesture({ ...heard, ...details }), ...(commentaire ? { commentaire } : {}) };
        }),
    };
}

/** The same words and the same gestures: nothing to save. */
export function sameScenario(a, b) {
    const words = (d) => JSON.stringify([
        (d.introduction || '').trim(),
        (d.conclusion || '').trim(),
        (d.etapes || []).map((s) => (s.commentaire || '').trim()),
    ]);
    return sameGestures(a.etapes, b.etapes) && words(a) === words(b);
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
