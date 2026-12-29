import { ownPicture } from '../../base/safe-urls.js';
import { resolveVisualIcon } from './visual-icons.js';
import {
    DEFAULT_VISUAL_PALETTE,
    DEFAULT_VISUAL_STYLE,
    VISUAL_PALETTES,
    VISUAL_STYLES,
} from './visual-styles.js';
import {
    BRAND_KIT_PALETTE_ID,
    normalizeBrandKitSnapshot,
} from './visual-brand-kit.js';

export const VISUAL_ARCHETYPES = {
    'hub-spoke': {
        id: 'hub-spoke',
        name: 'Hub & Satellites',
        category: 'Structure',
        description: 'Concept central relié à ses composants clés',
    },
    'process-steps': {
        id: 'process-steps',
        name: 'Étapes / Processus',
        category: 'Processus',
        description: 'Séquence linéaire numérotée de gauche à droite',
    },
    'process-flow': {
        id: 'process-flow',
        name: 'Workflow connecté',
        category: 'Processus',
        description: 'Flux multi-blocs avec flèches directionnelles',
    },
    timeline: {
        id: 'timeline',
        name: 'Chronologie',
        category: 'Temps',
        description: 'Jalons alternés le long d’un axe temporel',
    },
    comparison: {
        id: 'comparison',
        name: 'Comparaison',
        category: 'Décision',
        description: 'Deux colonnes côte à côte (Avant / Après, Pour / Contre)',
    },
    cycle: {
        id: 'cycle',
        name: 'Cycle continu',
        category: 'Progression',
        description: 'Boucle circulaire d’étapes récurrentes',
    },
    pyramid: {
        id: 'pyramid',
        name: 'Pyramide',
        category: 'Hiérarchie',
        description: 'Niveaux hiérarchiques empilés de la base au sommet',
    },
    funnel: {
        id: 'funnel',
        name: 'Entonnoir',
        category: 'Progression',
        description: 'Étapes de filtrage ou de conversion progressive',
    },
    'matrix-2x2': {
        id: 'matrix-2x2',
        name: 'Matrice 2×2',
        category: 'Décision',
        description: 'Quatre quadrants structurés selon deux axes',
    },
    pillars: {
        id: 'pillars',
        name: 'Piliers clés',
        category: 'Structure',
        description: 'Colonnes verticales soutenant un thème fédérateur',
    },
};

export const VISUAL_ARCHETYPE_KEYS = Object.keys(VISUAL_ARCHETYPES);

let seq = 1;
export function makeVisualItemId() {
    seq += 1;
    return `vi_${Date.now().toString(36)}_${seq.toString(36)}`;
}

const COLOR_KEYS = ['fill', 'stroke', 'color', 'bgColor', 'textColor', 'iconColor', 'badgeColor'];
const NUMBER_KEYS = ['x', 'y', 'w', 'h', 'x1', 'y1', 'x2', 'y2', 'zIndex', 'strokeWidth', 'opacity', 'borderRadius', 'fontSize', 'subtitleSize', 'padding'];

/** A color, or null: it is written into the markup of the slides, the printed page and the drawings. */
export function safeColor(value) {
    return typeof value === 'string' && /^[#\w\s(),.%/-]{1,80}$/.test(value) && !/url|expression/i.test(value) ? value : null;
}

/** An element whose colors, sizes and fonts are ones: a drawing can be written by anyone invited to edit the document. */
export function safeElementValues(el) {
    if (!el || typeof el !== 'object') return el;
    const out = { ...el };
    for (const key of COLOR_KEYS) {
        if (out[key] !== undefined && out[key] !== null) out[key] = safeColor(out[key]);
    }
    for (const key of NUMBER_KEYS) {
        if (out[key] === undefined || out[key] === null) continue;
        if (Number.isFinite(Number(out[key]))) out[key] = Number(out[key]);
        else delete out[key];
    }
    if (typeof out.customFontFamily === 'string') out.customFontFamily = out.customFontFamily.replace(/[<>{};()\\]/g, '');
    if (out.fontWeight !== undefined && !/^\w{1,12}$/.test(String(out.fontWeight))) delete out.fontWeight;
    return out;
}

/** Normalize any partial or AI-generated visual object into a clean, safe VisualSpec v1. */
export function normalizeVisualSpec(raw) {
    const src = raw && typeof raw === 'object' ? raw : {};
    const archetype = VISUAL_ARCHETYPES[src.archetype] ? src.archetype : 'hub-spoke';
    const style = VISUAL_STYLES[src.style] ? src.style : DEFAULT_VISUAL_STYLE;
    const brandKit = normalizeBrandKitSnapshot(src.brandKit);
    const palette = (src.palette === BRAND_KIT_PALETTE_ID && brandKit)
        ? BRAND_KIT_PALETTE_ID
        : (VISUAL_PALETTES[src.palette] ? src.palette : DEFAULT_VISUAL_PALETTE);
    const aspectRatio = ['16:9', '4:3', '1:1'].includes(src.aspectRatio) ? src.aspectRatio : '16:9';

    const isBlank = Boolean(src.blank);
    const rawItems = Array.isArray(src.items) ? src.items : [];
    const items = rawItems
        .filter((it) => it && typeof it === 'object')
        .slice(0, 8)
        .map((it, idx) => ({
            id: typeof it.id === 'string' && it.id.trim() ? it.id.trim() : makeVisualItemId(),
            label: String(it.label || it.title || `Élément ${idx + 1}`).trim().slice(0, 120),
            description: String(it.description || it.detail || '').trim().slice(0, 260),
            icon: resolveVisualIcon(it.icon || `${it.label || ''} ${it.description || ''}`, idx),
            metric: String(it.metric || it.badge || '').trim().slice(0, 32),
            color: typeof it.color === 'string' && /^#[0-9a-f]{3,8}$/i.test(it.color) ? it.color : null,
        }));

    if (items.length === 0 && !isBlank) {
        items.push(
            { id: 'n1', label: 'Point d’entrée', description: 'Déclencheur initial du processus.', icon: 'inbox', metric: '01', color: null },
            { id: 'n2', label: 'Traitement clé', description: 'Analyse et structuration de la valeur.', icon: 'sparkles', metric: '02', color: null },
            { id: 'n3', label: 'Résultat livré', description: 'Sortie validée et partagée.', icon: 'check-circle', metric: '03', color: null },
        );
    }

    const validIds = new Set(items.map((it) => it.id));
    const edges = Array.isArray(src.edges)
        ? src.edges
            .filter((e) => e && validIds.has(e.from) && validIds.has(e.to) && e.from !== e.to)
            .slice(0, 16)
            .map((e) => ({
                from: e.from,
                to: e.to,
                label: String(e.label || '').trim().slice(0, 40),
                dashed: typeof e.dashed === 'boolean' ? e.dashed : null,
            }))
        : [];

    const suggestions = Array.isArray(src.suggestions)
        ? [...new Set(src.suggestions.filter((k) => Boolean(VISUAL_ARCHETYPES[k])))]
        : [];

    const customElements = Array.isArray(src.elements) && (src.elements.length > 0 || isBlank)
        ? src.elements.slice(0, 160).map((el) => (el?.type === 'image' ? { ...el, src: ownPicture(el.src) } : el))
        : null;

    return {
        version: 1,
        title: String(src.title || 'Schéma visuel').trim().slice(0, 140),
        subtitle: String(src.subtitle || '').trim().slice(0, 200),
        centerLabel: String(src.centerLabel || '').trim().slice(0, 60),
        centerIcon: src.centerIcon ? resolveVisualIcon(src.centerIcon, 0) : resolveVisualIcon(src.title, 0),
        archetype,
        style,
        palette,
        aspectRatio,
        items,
        edges,
        suggestions: suggestions.length ? suggestions : suggestArchetypesForSpec({ title: src.title, items }),
        sourceText: typeof src.sourceText === 'string' ? src.sourceText.slice(0, 4000) : '',
        ...(brandKit && palette === BRAND_KIT_PALETTE_ID ? { brandKit } : {}),
        ...(isBlank ? { blank: true } : {}),
        ...(customElements ? { elements: customElements } : {}),
    };
}

/** Rank the best 6 archetypes heuristically for a given item list and text intent. */
export function suggestArchetypesForSpec({ title = '', items = [], sourceText = '' } = {}) {
    const count = items.length || 3;
    const text = `${title} ${sourceText} ${items.map((i) => `${i.label} ${i.description}`).join(' ')}`
        .toLowerCase()
        .normalize('NFD').replace(/[\u0300-\u036f]/g, '');

    const ranked = [];
    const push = (key) => {
        if (VISUAL_ARCHETYPES[key] && !ranked.includes(key)) ranked.push(key);
    };

    if (/etape|step|workflow|process|flux|pipeline|suivant|ensuite|puis/.test(text)) {
        push('process-steps');
        push('process-flow');
    }
    if (/avant|apres|versus|vs|pour|contre|avantage|inconvenient|compar/.test(text)) {
        push('comparison');
        push('matrix-2x2');
    }
    if (/cycle|boucle|continu|iterat|recurrent|tour|feedback/.test(text)) {
        push('cycle');
        push('hub-spoke');
    }
    if (/chrono|semaine|mois|jour|phase|jalon|roadmap|calendrier|q1|q2|q3|q4/.test(text)) {
        push('timeline');
        push('process-steps');
    }
    if (/entonnoir|funnel|conversion|prospect|lead|filtre|taux/.test(text)) {
        push('funnel');
        push('pyramid');
    }
    if (/pyramide|hierarch|niveau|socle|fondation|sommet/.test(text)) {
        push('pyramid');
        push('pillars');
    }
    if (count === 4) {
        push('hub-spoke');
        push('matrix-2x2');
        push('process-steps');
        push('pillars');
        push('cycle');
        push('timeline');
    } else if (count === 2) {
        push('comparison');
        push('process-steps');
        push('pillars');
        push('hub-spoke');
        push('timeline');
        push('process-flow');
    } else {
        push('hub-spoke');
        push('process-steps');
        push('process-flow');
        push('pillars');
        push('timeline');
        push('cycle');
        push('pyramid');
        push('funnel');
        push('comparison');
        push('matrix-2x2');
    }

    for (const key of VISUAL_ARCHETYPE_KEYS) push(key);
    return ranked.slice(0, 6);
}

/**
 * Fast client-side heuristic extractor (used for instant offline preview or fallback
 * if an LLM call fails or before AI refinement).
 * Handles:
 * - Headings (`# ...`) + bulleted/numbered lists
 * - `Label : description` / `Label — description` lines
 * - Paired short title line + lowercase/detail description line (e.g. "Capturer\ncollecter le besoin")
 * - Paragraph blocks separated by blank lines
 */
export function buildVisualFromText(rawText, options = {}) {
    const clean = String(rawText || '').replace(/\r\n/g, '\n').trim();
    const rawLines = clean.split('\n').map((l) => l.trim()).filter(Boolean);

    let title = '';
    const candidates = [];

    const stripMd = (s) => s
        .replace(/^([-*+]\s+\[[ xX]\]|[-*+]|\d+[.)])\s+/, '')
        .replace(/[*_`]+/g, '')
        .trim();

    const isShortHeadingLike = (s) => {
        if (!s || s.length > 44) return false;
        const words = s.split(/\s+/);
        if (words.length > 5) return false;
        if (/[.!?]$/.test(s)) return false;
        return /^[A-ZÀ-ÖØ-Þ0-9]/.test(s);
    };

    const isDetailContinuation = (s) => {
        if (!s) return false;
        // Lowercase start (e.g. "collecter le besoin") or noticeably longer explanatory line
        if (/^[a-zà-öø-ÿ]/.test(s)) return true;
        if (s.length > 44 || /[.!?]$/.test(s)) return true;
        return false;
    };

    const strippedLines = [];
    for (const line of rawLines) {
        const headingMatch = line.match(/^#{1,4}\s+(.+)$/);
        if (headingMatch && !title) {
            title = headingMatch[1].replace(/[*_`]+/g, '').trim();
            continue;
        }
        const st = stripMd(line);
        if (st) strippedLines.push(st);
    }

    // Detect opening title line when there are ≥ 3 lines and the first line has no `:` separator
    let startIdx = 0;
    if (!title && strippedLines.length >= 3) {
        const first = strippedLines[0];
        const firstHasSep = /^([^:—–-]{2,60}?)\s*(?::|—|–|\s-\s)\s*(.+)$/.test(first);
        if (!firstHasSep && first.length <= 72) {
            title = first;
            startIdx = 1;
        }
    }

    for (let i = startIdx; i < strippedLines.length; i += 1) {
        const cur = strippedLines[i];
        const sepMatch = cur.match(/^([^:—–-]{2,60}?)\s*(?::|—|–|\s-\s)\s*(.+)$/);
        if (sepMatch) {
            candidates.push({ label: sepMatch[1].trim(), description: sepMatch[2].trim() });
            continue;
        }
        const next = strippedLines[i + 1];
        const nextHasSep = next && /^([^:—–-]{2,60}?)\s*(?::|—|–|\s-\s)\s*(.+)$/.test(next);
        if (next && !nextHasSep && isShortHeadingLike(cur) && isDetailContinuation(next)) {
            candidates.push({ label: cur, description: next });
            i += 1;
            continue;
        }
        candidates.push({
            label: cur.slice(0, 56),
            description: cur.length > 56 ? cur : '',
        });
    }

    if (candidates.length === 0 && clean) {
        const sentences = clean
            .split(/(?<=[.!?])\s+/)
            .map((s) => s.trim())
            .filter(Boolean);
        sentences.slice(0, 5).forEach((s, idx) => {
            const words = s.split(/\s+/);
            const label = words.slice(0, 5).join(' ').replace(/[.,;:!?]+$/, '');
            candidates.push({
                label: label || `Point ${idx + 1}`,
                description: words.length > 5 ? s : '',
            });
        });
    }

    const items = candidates.slice(0, 6).map((c, idx) => ({
        id: `n${idx + 1}`,
        label: c.label,
        description: c.description,
        icon: resolveVisualIcon(`${c.label} ${c.description}`, idx),
        metric: `${idx + 1}`,
        color: null,
    }));

    const finalTitle = title || (items[0]?.label ? `Vue d’ensemble : ${items[0].label}` : 'Schéma visuel');
    const suggestions = suggestArchetypesForSpec({ title: finalTitle, items, sourceText: clean });

    return normalizeVisualSpec({
        title: finalTitle,
        subtitle: '',
        archetype: options.archetype && VISUAL_ARCHETYPES[options.archetype] ? options.archetype : suggestions[0],
        style: options.style || DEFAULT_VISUAL_STYLE,
        palette: options.palette || DEFAULT_VISUAL_PALETTE,
        items,
        suggestions,
        sourceText: clean,
    });
}

/** Parse a fenced ```visual JSON block safely. */
export function parseVisualJson(raw) {
    try {
        const parsed = typeof raw === 'string' ? JSON.parse(raw) : raw;
        return normalizeVisualSpec(parsed);
    } catch {
        return normalizeVisualSpec({});
    }
}

/** Serialize a VisualSpec into a compact JSON string (suitable for ```visual Markdown fences). */
export function serializeVisualJson(spec) {
    return JSON.stringify(normalizeVisualSpec(spec));
}

/** Serialize a VisualSpec into a Markdown fenced code block (` ```visual ... ``` `). */
export function serializeVisualMarkdown(spec) {
    return `\`\`\`visual\n${serializeVisualJson(spec)}\n\`\`\``;
}

/** What the diagram of a block is made from: its text and, for a heading, everything written under it. */
export function textForVisual(doc, node, pos) {
    const own = node.textContent.trim();
    if (node.type.name !== 'heading') return own;
    const under = [];
    let on = true;
    doc.forEach((block, at) => {
        if (at <= pos || !on) return;
        if (block.type.name === 'heading' && block.attrs.level <= node.attrs.level) on = false;
        else if (block.textContent.trim()) under.push(block.textBetween(0, block.content.size, '\n', '\n'));
    });
    return under.length ? `# ${own}\n${under.join('\n')}` : own;
}
