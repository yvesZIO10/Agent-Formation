/**
 * Persistent Dual-Scope Visual Canvas Store:
 * - Document-scoped canvases (`Ce document`): instant `localStorage` + server sync via `sop_meta.visual_boards`
 * - Workspace library canvases (`Bibliothèque de l'espace`): instant `localStorage` + server sync via `/api/workspaces/{id}/visuals/boards`
 *
 * Pure JS (no JSX) so it is 100% unit-testable with `node --test`.
 */

import { makeId, normalizeSceneElement } from '../canvas/slide-deck.js';
import { canvasDimensions, compileVisualToDesignElements } from './visual-layouts.js';
import { normalizeVisualSpec, serializeVisualMarkdown } from './visual-spec.js';
import { getVisualStyle } from './visual-styles.js';

const DOC_PREFIX = 'demobox:visual-boards:doc:v1:';
const WS_PREFIX = 'demobox:visual-boards:ws:v1:';
const ACTIVE_PREFIX = 'demobox:visual-boards:active:v1:';
const MAX_DOC_BOARDS = 16;
const MAX_WS_BOARDS = 24;

export function createBlankBoard({
    name = 'Canevas 1',
    scope = 'document',
    aspectRatio = '16:9',
    contentMarkdown = '',
    sourceText = '',
    background = '#ffffff',
    spec = null,
    elements = [],
    dirtyLayout = false,
} = {}) {
    return {
        id: makeId('brd'),
        name: String(name || 'Canevas').trim().slice(0, 120) || 'Canevas',
        scope: scope === 'workspace' ? 'workspace' : 'document',
        contentMarkdown: String(contentMarkdown || '').slice(0, 180000),
        sourceText: String(sourceText || '').slice(0, 6000),
        aspectRatio: ['16:9', '4:3', '1:1'].includes(aspectRatio) ? aspectRatio : '16:9',
        background: typeof background === 'string' && background ? background : '#ffffff',
        spec: spec ? normalizeVisualSpec(spec) : null,
        elements: Array.isArray(elements) ? elements.map((el, i) => normalizeSceneElement(el, i)) : [],
        dirtyLayout: Boolean(dirtyLayout),
        updatedAt: Date.now(),
    };
}

/** Upgrade any legacy single-diagram board cleanly into an infinite Napkin notebook Markdown document. */
export function boardToNotebookMarkdown(board) {
    if (!board) return '';
    if (typeof board.contentMarkdown === 'string' && board.contentMarkdown.trim().length > 0) {
        return board.contentMarkdown;
    }
    const parts = [];
    if (typeof board.sourceText === 'string' && board.sourceText.trim()) {
        parts.push(board.sourceText.trim());
    }
    if (board.spec || (Array.isArray(board.elements) && board.elements.length > 0)) {
        const spec = normalizeVisualSpec({
            ...(board.spec || {}),
            aspectRatio: board.aspectRatio || board.spec?.aspectRatio || '16:9',
            sourceText: board.sourceText || board.spec?.sourceText || '',
            ...(Array.isArray(board.elements) && board.elements.length > 0 ? { elements: board.elements } : {}),
        });
        parts.push(serializeVisualMarkdown(spec));
    }
    return parts.join('\n\n');
}

export function normalizeBoard(raw, fallbackScope = 'document') {
    if (!raw || typeof raw !== 'object') return createBlankBoard({ scope: fallbackScope });
    const base = {
        id: typeof raw.id === 'string' && raw.id.trim() ? raw.id.trim().slice(0, 64) : makeId('brd'),
        name: String(raw.name || 'Canevas').trim().slice(0, 120) || 'Canevas',
        scope: raw.scope === 'workspace' || raw.scope === 'document' ? raw.scope : fallbackScope,
        contentMarkdown: typeof raw.contentMarkdown === 'string' ? raw.contentMarkdown.slice(0, 180000) : '',
        sourceText: typeof raw.sourceText === 'string' ? raw.sourceText.slice(0, 6000) : '',
        aspectRatio: ['16:9', '4:3', '1:1'].includes(raw.aspectRatio) ? raw.aspectRatio : '16:9',
        background: typeof raw.background === 'string' && raw.background ? raw.background : '#ffffff',
        spec: raw.spec && typeof raw.spec === 'object' ? normalizeVisualSpec(raw.spec) : null,
        elements: Array.isArray(raw.elements) ? raw.elements.slice(0, 160).map((el, i) => normalizeSceneElement(el, i)) : [],
        dirtyLayout: Boolean(raw.dirtyLayout),
        updatedAt: Number.isFinite(Number(raw.updatedAt)) ? Number(raw.updatedAt) : Date.now(),
    };
    if (!base.contentMarkdown && (base.sourceText || base.spec || base.elements.length > 0)) {
        base.contentMarkdown = boardToNotebookMarkdown(base);
    }
    return base;
}

/** Hydrate a VisualSpec into a full board with live manipulable DesignCanvas elements. */
export function compileSpecIntoBoard(board, rawSpec, { keepName = false } = {}) {
    const spec = normalizeVisualSpec(rawSpec);
    const dims = canvasDimensions(spec.aspectRatio || board.aspectRatio || '16:9');
    const style = getVisualStyle(spec.style);

    const elements = Array.isArray(spec.elements) && spec.elements.length > 0
        ? spec.elements.map((el, i) => normalizeSceneElement(el, i))
        : compileVisualToDesignElements(spec, { x: 0, y: 0, w: dims.width, h: dims.height }).elements;

    const autoName = !keepName && (!board.name || /^Canevas \d+$/i.test(board.name)) && spec.title && spec.title !== 'Schéma visuel'
        ? spec.title.slice(0, 48)
        : board.name;

    const nextSource = spec.sourceText || board.sourceText || '';
    const compiledSpec = { ...spec, elements };
    const nextMarkdown = [
        nextSource.trim(),
        serializeVisualMarkdown(compiledSpec),
    ].filter(Boolean).join('\n\n');

    return {
        ...board,
        name: autoName || board.name || 'Canevas 1',
        contentMarkdown: nextMarkdown,
        sourceText: nextSource,
        aspectRatio: spec.aspectRatio || board.aspectRatio || '16:9',
        background: style.bg || '#ffffff',
        spec: { ...spec, elements: undefined },
        elements,
        dirtyLayout: false,
        updatedAt: Date.now(),
    };
}

/** Merge server and local board lists keeping whichever version of each board has the latest `updatedAt`. */
export function mergeBoardsByFreshness(serverBoards = [], localBoards = [], scope = 'document') {
    const map = new Map();
    for (const b of serverBoards || []) {
        const nb = normalizeBoard(b, scope);
        map.set(nb.id, nb);
    }
    for (const b of localBoards || []) {
        const nb = normalizeBoard(b, scope);
        const existing = map.get(nb.id);
        if (!existing || (nb.updatedAt || 0) >= (existing.updatedAt || 0)) {
            map.set(nb.id, nb);
        }
    }
    const max = scope === 'workspace' ? MAX_WS_BOARDS : MAX_DOC_BOARDS;
    return [...map.values()]
        .sort((a, b) => (b.updatedAt || 0) - (a.updatedAt || 0))
        .slice(0, max);
}

function safeReadJson(key) {
    try {
        if (typeof window === 'undefined' || !window.localStorage) return null;
        const raw = window.localStorage.getItem(key);
        return raw ? JSON.parse(raw) : null;
    } catch {
        return null;
    }
}

function safeWriteJson(key, value) {
    try {
        if (typeof window === 'undefined' || !window.localStorage) return;
        window.localStorage.setItem(key, JSON.stringify(value));
    } catch {
        // Ignore private mode / quota errors gracefully
    }
}

export function loadLocalDocBoards(workspaceId, docKey) {
    if (!docKey) return [];
    const data = safeReadJson(`${DOC_PREFIX}${workspaceId || 'ws'}:${docKey}`);
    return Array.isArray(data) ? data.map((b) => normalizeBoard(b, 'document')) : [];
}

export function saveLocalDocBoards(workspaceId, docKey, boards) {
    if (!docKey) return;
    safeWriteJson(`${DOC_PREFIX}${workspaceId || 'ws'}:${docKey}`, (boards || []).slice(0, MAX_DOC_BOARDS));
}

export function loadLocalWorkspaceBoards(workspaceId) {
    if (!workspaceId) return [];
    const data = safeReadJson(`${WS_PREFIX}${workspaceId}`);
    return Array.isArray(data) ? data.map((b) => normalizeBoard(b, 'workspace')) : [];
}

export function saveLocalWorkspaceBoards(workspaceId, boards) {
    if (!workspaceId) return;
    safeWriteJson(`${WS_PREFIX}${workspaceId}`, (boards || []).slice(0, MAX_WS_BOARDS));
}

export function loadLastActiveBoardId(workspaceId, docKey) {
    const val = safeReadJson(`${ACTIVE_PREFIX}${workspaceId || 'ws'}:${docKey || 'default'}`);
    return typeof val === 'string' && val ? val : null;
}

export function saveLastActiveBoardId(workspaceId, docKey, boardId) {
    if (!boardId) return;
    safeWriteJson(`${ACTIVE_PREFIX}${workspaceId || 'ws'}:${docKey || 'default'}`, boardId);
}

/** Generate the next sequential default canvas name (`Canevas 1`, `Canevas 2`, ...). */
export function nextCanvasName(boards) {
    const used = new Set((boards || []).map((b) => b.name));
    for (let i = 1; i <= 99; i += 1) {
        const candidate = `Canevas ${i}`;
        if (!used.has(candidate)) return candidate;
    }
    return `Canevas ${(boards?.length || 0) + 1}`;
}

/**
 * Decide which board to show when opening the Atelier Visuel:
 * - Preserves existing canvases without ever destroying prior work.
 * - If `seedText` comes from a text selection, finds a matching board or creates a new one.
 * - If opened directly (no selection), restores the exact last active canvas!
 */
export function resolveInitialBoard({
    docBoards = [],
    wsBoards = [],
    lastActiveId = null,
    seedText = '',
    initialSpec = null,
} = {}) {
    const trimmedSeed = String(seedText || '').trim();

    // Case 1: Editing an existing embedded visual block/element
    if (initialSpec) {
        const base = createBlankBoard({
            name: initialSpec.title || nextCanvasName(docBoards),
            scope: 'document',
            sourceText: initialSpec.sourceText || trimmedSeed,
        });
        const compiled = compileSpecIntoBoard(base, initialSpec, { keepName: false });
        return {
            docBoards: [compiled, ...docBoards].slice(0, MAX_DOC_BOARDS),
            activeBoardId: compiled.id,
            needsGenerate: false,
        };
    }

    // Case 2: Opened from a fresh text selection in a document or slide -> append cleanly on the infinite Napkin page
    // or seed a fresh blank page (NEVER destroying any existing visual or prose!)
    if (trimmedSeed) {
        const matchingDoc = docBoards.find((b) => (b.contentMarkdown || b.sourceText || '').includes(trimmedSeed));
        if (matchingDoc) {
            const hasVisual = /```visual\b/.test(matchingDoc.contentMarkdown || '') || (matchingDoc.elements?.length || 0) > 0;
            return {
                docBoards,
                activeBoardId: matchingDoc.id,
                needsGenerate: !hasVisual,
                seedToGenerate: !hasVisual ? trimmedSeed : '',
            };
        }
        const emptyBoard = docBoards.find((b) => !(b.contentMarkdown || '').trim() && !b.sourceText.trim() && b.elements.length === 0);
        if (emptyBoard) {
            const updated = { ...emptyBoard, contentMarkdown: trimmedSeed, sourceText: trimmedSeed, updatedAt: Date.now() };
            return {
                docBoards: docBoards.map((b) => (b.id === emptyBoard.id ? updated : b)),
                activeBoardId: updated.id,
                needsGenerate: true,
                seedToGenerate: trimmedSeed,
            };
        }
        const fresh = createBlankBoard({
            name: nextCanvasName(docBoards),
            scope: 'document',
            contentMarkdown: trimmedSeed,
            sourceText: trimmedSeed,
        });
        return {
            docBoards: [fresh, ...docBoards].slice(0, MAX_DOC_BOARDS),
            activeBoardId: fresh.id,
            needsGenerate: true,
            seedToGenerate: trimmedSeed,
        };
    }

    // Case 3: Opened directly via "Visuel" button -> restore exact last state!
    const allBoards = [...docBoards, ...wsBoards];
    if (lastActiveId && allBoards.some((b) => b.id === lastActiveId)) {
        return { docBoards, activeBoardId: lastActiveId, needsGenerate: false, seedToGenerate: '' };
    }
    if (docBoards.length > 0) {
        return { docBoards, activeBoardId: docBoards[0].id, needsGenerate: false, seedToGenerate: '' };
    }
    if (wsBoards.length > 0) {
        return { docBoards, activeBoardId: wsBoards[0].id, needsGenerate: false, seedToGenerate: '' };
    }

    // First-ever open: start with a crisp blank infinite Napkin page ready to write or draw
    const first = createBlankBoard({ name: 'Canevas 1', scope: 'document' });
    return { docBoards: [first], activeBoardId: first.id, needsGenerate: false, seedToGenerate: '' };
}
