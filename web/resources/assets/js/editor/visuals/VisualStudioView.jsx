import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { EditorContent, useEditor } from '@tiptap/react';
import { Placeholder } from '@tiptap/extensions';
import { IconArrowLeft as ArrowLeft, IconArrowRight as ArrowRight, IconCheck as Check, IconChevronDown as ChevronDown, IconCircle as Circle, IconDiamond as Diamond, IconFileText as FileText, IconWorld as Globe, IconHighlight as Highlighter, IconPhoto as ImageIcon, IconLoader2 as Loader2, IconMinus as Minus, IconPencil as Pencil, IconPencil as PenTool, IconPlus as Plus, IconRectangle as RectangleHorizontal, IconArrowForwardUp as Redo2, IconSearch as Search, IconShare as Share2, IconSparkles as Sparkles, IconVectorSpline as Spline, IconSquare as Square, IconTrash as Trash2, IconTypography as Type, IconArrowBackUp as Undo2, IconWand as Wand2, IconX as X, IconBolt as Zap } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { host } from '../host.js';
import { cn } from '../../product/lib/ui.js';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '../../product/ui/dropdown-menu';
import { Tooltip } from '../../product/ui/tooltip';
import { markdown, wordExtensions } from '../extensions.js';
import {
    createConnectorElement,
    createIconElement,
    createImageElement,
    createShapeElement,
    createTextElement,
    makeId,
} from '../slide-deck.js';
import { VisualRenderer } from './VisualRenderer.jsx';
import { canvasDimensions, compileVisualToDesignElements } from './visual-layouts.js';
import {
    VISUAL_ARCHETYPES,
    VISUAL_ARCHETYPE_KEYS,
    buildVisualFromText,
    normalizeVisualSpec,
    serializeVisualJson,
} from './visual-spec.js';
import {
    DEFAULT_VISUAL_PALETTE,
    DEFAULT_VISUAL_STYLE,
} from './visual-styles.js';
import {
    boardToNotebookMarkdown,
    createBlankBoard,
    loadLastActiveBoardId,
    loadLocalDocBoards,
    loadLocalWorkspaceBoards,
    mergeBoardsByFreshness,
    nextCanvasName,
    resolveInitialBoard,
    saveLastActiveBoardId,
    saveLocalDocBoards,
    saveLocalWorkspaceBoards,
} from './visual-boards-store.js';
import { visualText } from './visual-node.jsx';
import { NapkinPageContext, NapkinVisualCodeBlock } from './NapkinVisualNode.jsx';
import { CanvasZoomControl } from '../CanvasZoomControl.jsx';

const napkinMd = markdown();

/** Count how many live visual frames exist in a Napkin notebook Markdown string. */
function countVisualsInBoard(board) {
    const md = board?.contentMarkdown || '';
    const matches = md.match(/```visual\b/g);
    if (matches) return matches.length;
    return board?.elements?.length > 0 ? 1 : 0;
}

/**
 * Resolve the contiguous prose section around a top-level ProseMirror child index
 * (stopping at any visual codeBlock, horizontalRule, or subsequent top-level heading),
 * matching Napkin AI's exact section-level blue margin spark behavior.
 */
function resolveProseSection(doc, targetIndex) {
    const isVisualBlock = (node) => node.type.name === 'codeBlock' && String(node.attrs?.language || '').toLowerCase() === 'visual';
    const isBreakNode = (node) => isVisualBlock(node) || node.type.name === 'horizontalRule';

    const count = doc.childCount;
    if (targetIndex < 0 || targetIndex >= count) return null;
    const anchor = doc.child(targetIndex);
    if (isBreakNode(anchor) || !anchor.textContent.trim()) return null;

    let startIdx = targetIndex;
    let endIdx = targetIndex;

    // Expand upward while contiguous prose (stopping at a visual, divider, opening heading, or 2+ blank lines)
    while (startIdx > 0) {
        const prev = doc.child(startIdx - 1);
        if (isBreakNode(prev)) break;
        if (!prev.textContent.trim()) {
            const prev2 = startIdx >= 2 ? doc.child(startIdx - 2) : null;
            if (!prev2 || isBreakNode(prev2) || !prev2.textContent.trim()) break;
        }
        startIdx -= 1;
        if (prev.type.name === 'heading') break;
    }

    // Expand downward while contiguous prose (stopping before next heading, visual block, divider, or 2+ blank lines)
    while (endIdx + 1 < count) {
        const next = doc.child(endIdx + 1);
        if (isBreakNode(next)) break;
        if (next.type.name === 'heading') break;
        if (!next.textContent.trim()) {
            const next2 = endIdx + 2 < count ? doc.child(endIdx + 2) : null;
            if (!next2 || isBreakNode(next2) || next2.type.name === 'heading' || !next2.textContent.trim()) break;
        }
        endIdx += 1;
    }

    // Trim trailing/leading blank paragraphs from the measured bounds
    while (startIdx < endIdx && !doc.child(startIdx).textContent.trim()) startIdx += 1;
    while (endIdx > startIdx && !doc.child(endIdx).textContent.trim()) endIdx -= 1;

    // Compute exact ProseMirror offsets & clean multiline text
    let pos = 0;
    let fromPos = 0;
    let toPos = 0;
    const lines = [];
    for (let i = 0; i < count; i += 1) {
        const child = doc.child(i);
        const childEnd = pos + child.nodeSize;
        if (i === startIdx) fromPos = pos;
        if (i >= startIdx && i <= endIdx) {
            const txt = child.textBetween(0, child.content.size, '\n', '\n').trim();
            if (txt) lines.push(txt);
            toPos = childEnd;
        }
        pos = childEnd;
    }

    const text = lines.join('\n').trim();
    if (!text) return null;
    return { startIdx, endIdx, fromPos, toPos, text };
}

/** What a page says: a drawing counts for its words, never for its code. */
const wordsOf = (editor) => editor?.getText({
    textSerializers: { codeBlock: ({ node }) => (node.attrs.language === 'visual' ? visualText(node.textContent) : node.textContent) },
}) || '';

/**
 * True Infinite Napkin Notebook Page ("Atelier Visuel"):
 * - Continuous ruled notebook TipTap page where prose and unlimited live DesignCanvas visuals live together
 * - Hovering or selecting ANY passage highlights it with Napkin's sky-blue vertical margin line & round blue ⚡ button
 * - Clicking ⚡ generates a live, atomic, 100% dissociable DesignCanvas diagram directly below that exact passage
 * - Create as many text blocks and diagrams as you want on ONE infinite scrollable page
 * - Dual-scope persistent library: Document pages (`Ce document`) + Workspace library (`Bibliothèque de l'espace`) + `+ Nouveau`
 * - Docked left `Suggestions IA` layout rail (on demand, zero overlap) + centered Napkin floating bottom dock
 */
export function VisualStudioView({
    workspaceId = null,
    docKey = 'default',
    mode = 'slides', // 'slides' | 'document'
    backLabel = null,
    insertLabel = null,
    isEditingExisting = false,
    initialText = '',
    initialSpec = null,
    autoGenerate = false,
    serverDocBoards = null,
    onSaveDocBoards = null,
    onUploadImage = null,
    onClose,
    onInsert, // ({ elements, spec, width, height, background, asNewSlide }) => void
}) {
    const initialBoot = useMemo(() => {
        const localDoc = loadLocalDocBoards(workspaceId, docKey);
        const mergedDoc = mergeBoardsByFreshness(serverDocBoards || [], localDoc, 'document');
        const localWs = loadLocalWorkspaceBoards(workspaceId);
        const lastId = loadLastActiveBoardId(workspaceId, docKey);
        const resolved = resolveInitialBoard({
            docBoards: mergedDoc,
            wsBoards: localWs,
            lastActiveId: lastId,
            seedText: initialText,
            initialSpec,
        });
        return {
            docBoards: resolved.docBoards,
            wsBoards: localWs,
            activeBoardId: resolved.activeBoardId,
            needsGenerate: resolved.needsGenerate || Boolean(autoGenerate && initialText?.trim() && !initialSpec),
            seedToGenerate: resolved.seedToGenerate || (autoGenerate ? String(initialText || '').trim() : ''),
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const [docBoards, setDocBoards] = useState(initialBoot.docBoards);
    const [wsBoards, setWsBoards] = useState(initialBoot.wsBoards);
    const [activeBoardId, setActiveBoardId] = useState(initialBoot.activeBoardId);

    const [activeFrameId, setActiveFrameId] = useState(null);
    const [activeTool, setActiveTool] = useState('select'); // 'select' | 'pen' | 'highlighter'
    const [penSettings, setPenSettings] = useState({ stroke: '#1f2328', strokeWidth: 3.5, highlighter: false });

    const [aiRailOpen, setAiRailOpen] = useState(false);
    const [archetypeSearch, setArchetypeSearch] = useState('');
    const [showAllArchetypes, setShowAllArchetypes] = useState(false);
    const [generating, setGenerating] = useState(false);
    const [renamingBoard, setRenamingBoard] = useState(false);
    const [renameDraft, setRenameDraft] = useState('');
    const [savedPulse, setSavedPulse] = useState(false);
    const [canvasZoom, setCanvasZoom] = useState(1); // 0.5..2.2 smooth real-layout zoom

    const stepCanvasZoom = useCallback((delta) => {
        setCanvasZoom((prev) => Math.round(Math.max(0.5, Math.min(2.2, prev + delta)) * 100) / 100);
    }, []);
    const resetCanvasZoom = useCallback(() => setCanvasZoom(1), []);

    // Napkin left-margin sky-blue bar + ⚡ spark state (tracks hovered OR selected prose passage!)
    const [sparkAnchor, setSparkAnchor] = useState(null); // { top, height, text, insertPos } | null

    const framesMapRef = useRef(new Map());
    const [frameListTick, setFrameListTick] = useState(0);
    const studioRootRef = useRef(null);
    const pageScrollRef = useRef(null);
    const sheetRef = useRef(null);
    const fileInputRef = useRef(null);
    const pendingImageTargetRef = useRef(null); // { frameId, elementId } | null
    const docSyncTimerRef = useRef(null);
    const wsSyncTimerRef = useRef(null);
    const autoGenRanRef = useRef(false);
    const suppressEditorSyncRef = useRef(false);

    const activeBoard = useMemo(() => {
        return docBoards.find((b) => b.id === activeBoardId)
            || wsBoards.find((b) => b.id === activeBoardId)
            || docBoards[0]
            || wsBoards[0]
            || createBlankBoard();
    }, [docBoards, wsBoards, activeBoardId]);

    const activeBoardRef = useRef(activeBoard);
    activeBoardRef.current = activeBoard;

    const library = host.useBoards(workspaceId);

    // Fetch the shared library of pages on mount & merge by freshness
    useEffect(() => {
        if (!library) return undefined;
        let alive = true;
        library.load()
            .then((remote) => {
                if (!alive) return;
                if (Array.isArray(remote) && remote.length > 0) {
                    setWsBoards((prev) => {
                        const merged = mergeBoardsByFreshness(remote, prev, 'workspace');
                        saveLocalWorkspaceBoards(workspaceId, merged);
                        return merged;
                    });
                }
            })
            .catch(() => {});
        return () => { alive = false; };
    }, [library, workspaceId]);

    useEffect(() => {
        if (activeBoard?.id) {
            saveLastActiveBoardId(workspaceId, docKey, activeBoard.id);
        }
    }, [workspaceId, docKey, activeBoard?.id]);

    const persistDocBoards = useCallback((nextBoards) => {
        saveLocalDocBoards(workspaceId, docKey, nextBoards);
        setSavedPulse(true);
        if (onSaveDocBoards) {
            clearTimeout(docSyncTimerRef.current);
            docSyncTimerRef.current = setTimeout(() => {
                onSaveDocBoards(nextBoards);
            }, 900);
        }
    }, [workspaceId, docKey, onSaveDocBoards]);

    const persistWsBoards = useCallback((nextBoards) => {
        saveLocalWorkspaceBoards(workspaceId, nextBoards);
        setSavedPulse(true);
        if (library) {
            clearTimeout(wsSyncTimerRef.current);
            wsSyncTimerRef.current = setTimeout(() => {
                library.save(nextBoards).catch(() => {});
            }, 900);
        }
    }, [library, workspaceId]);

    useEffect(() => () => {
        clearTimeout(docSyncTimerRef.current);
        clearTimeout(wsSyncTimerRef.current);
    }, []);

    const updateActiveBoard = useCallback((updater) => {
        const cur = activeBoardRef.current;
        if (!cur) return;
        const nextBoard = typeof updater === 'function' ? updater(cur) : { ...cur, ...updater };
        const stamped = { ...nextBoard, updatedAt: Date.now() };
        activeBoardRef.current = stamped;

        if (stamped.scope === 'workspace') {
            setWsBoards((prev) => {
                const next = prev.map((b) => (b.id === stamped.id ? stamped : b));
                persistWsBoards(next);
                return next;
            });
        } else {
            setDocBoards((prev) => {
                const next = prev.map((b) => (b.id === stamped.id ? stamped : b));
                persistDocBoards(next);
                return next;
            });
        }
    }, [persistDocBoards, persistWsBoards]);

    /* -----------------------------------------------------------------------
     * 1. INFINITE NAPKIN NOTEBOOK TIPTAP EDITOR
     * --------------------------------------------------------------------- */
    const initialNotebookMd = useMemo(
        () => boardToNotebookMarkdown(activeBoard),
        // Only compute for initial mount; board switches explicitly call setContent below
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [],
    );

    const editor = useEditor({
        extensions: [
            ...wordExtensions({ codeBlock: false }),
            NapkinVisualCodeBlock,
            Placeholder.configure({
                placeholder: __('Write or paste your ideas freely on this infinite page, then click the blue ⚡ in the margin to turn any section into an editable visual…'),
            }),
        ],
        content: napkinMd.parse(initialNotebookMd || ''),
        immediatelyRender: true,
        editorProps: {
            attributes: {
                class: 'napkin-notebook-prose prose-thread min-h-[58vh] outline-none pb-28',
                'data-testid': 'napkin-notebook-editor',
            },
        },
        onUpdate: ({ editor: e }) => {
            if (suppressEditorSyncRef.current) return;
            const serialized = napkinMd.serialize(e.getJSON());
            const firstLine = wordsOf(e).split('\n').map((l) => l.trim()).find(Boolean) || '';
            updateActiveBoard((b) => {
                const autoName = (!b.name || /^Canevas \d+$/i.test(b.name)) && firstLine
                    ? firstLine.slice(0, 46)
                    : b.name;
                return {
                    ...b,
                    name: autoName || b.name,
                    contentMarkdown: serialized,
                    sourceText: wordsOf(e).trim().slice(0, 6000),
                };
            });
        },
    });

    const editorRef = useRef(editor);
    editorRef.current = editor;

    // Sync editor document cleanly when switching between saved Napkin pages
    const loadBoardIntoEditor = useCallback((board) => {
        const ed = editorRef.current;
        if (!ed || ed.isDestroyed) return;
        suppressEditorSyncRef.current = true;
        const md = boardToNotebookMarkdown(board);
        ed.commands.setContent(napkinMd.parse(md || ''), { emitUpdate: false });
        setTimeout(() => { suppressEditorSyncRef.current = false; }, 0);
    }, []);

    /* -----------------------------------------------------------------------
     * 2. NAPKIN MARGIN SKY-BLUE BAR + ROUND BLUE ⚡ SPARK TRACKER
     * --------------------------------------------------------------------- */
    const measureSectionDomBounds = useCallback((ed, startIdx, endIdx) => {
        const sheetEl = sheetRef.current;
        const pmEl = ed?.view?.dom;
        if (!sheetEl || !pmEl) return null;
        const children = [...pmEl.children];
        const firstEl = children[startIdx];
        const lastEl = children[endIdx] || firstEl;
        if (!firstEl || !lastEl) return null;
        const sheetRect = sheetEl.getBoundingClientRect();
        const r1 = firstEl.getBoundingClientRect();
        const r2 = lastEl.getBoundingClientRect();
        const top = Math.max(8, r1.top - sheetRect.top);
        const bottom = Math.max(top + 28, r2.bottom - sheetRect.top);
        return { top, height: bottom - top };
    }, []);

    const updateSparkFromSelection = useCallback(() => {
        const ed = editorRef.current;
        if (!ed || ed.isDestroyed || !ed.view) return;
        const { from, to } = ed.state.selection;
        const doc = ed.state.doc;

        // If user selected an explicit text range -> highlight that exact range!
        if (from !== to) {
            const selectedText = doc.textBetween(from, to, '\n', '\n').trim();
            if (selectedText) {
                const $from = doc.resolve(from);
                const $to = doc.resolve(to);
                const startIdx = $from.depth >= 1 ? $from.index(0) : 0;
                const endIdx = $to.depth >= 1 ? $to.index(0) : startIdx;
                const insertPos = $to.depth >= 1 ? $to.after(1) : doc.content.size;
                const bounds = measureSectionDomBounds(ed, startIdx, endIdx);
                if (bounds) {
                    setSparkAnchor({ ...bounds, text: selectedText, insertPos });
                    return;
                }
            }
        }

        // Otherwise resolve the contiguous prose section around the caret!
        const $pos = doc.resolve(from);
        const idx = $pos.depth >= 1 ? $pos.index(0) : 0;
        const sec = resolveProseSection(doc, idx);
        if (sec) {
            const bounds = measureSectionDomBounds(ed, sec.startIdx, sec.endIdx);
            if (bounds) {
                setSparkAnchor({ ...bounds, text: sec.text, insertPos: sec.toPos });
                return;
            }
        }
        setSparkAnchor(null);
    }, [measureSectionDomBounds]);

    useEffect(() => {
        if (!editor) return undefined;
        const onSel = () => updateSparkFromSelection();
        editor.on('selectionUpdate', onSel);
        editor.on('update', onSel);
        // Initial placement if text is already present on the page
        const t = setTimeout(onSel, 60);
        return () => {
            clearTimeout(t);
            editor.off('selectionUpdate', onSel);
            editor.off('update', onSel);
        };
    }, [editor, updateSparkFromSelection, canvasZoom]);

    // Ctrl + Mouse Wheel (and trackpad pinch) smooth zoom anywhere over Atelier Visuel
    useEffect(() => {
        const onWheel = (e) => {
            if (!e.ctrlKey && !e.metaKey) return;
            const root = studioRootRef.current;
            if (!root || !root.contains(e.target)) return;
            e.preventDefault();
            e.stopPropagation();
            const dir = e.deltaY < 0 ? 1 : -1;
            const step = Math.abs(e.deltaY) < 25 ? 0.06 : 0.12;
            stepCanvasZoom(dir * step);
        };
        window.addEventListener('wheel', onWheel, { passive: false, capture: true });
        return () => window.removeEventListener('wheel', onWheel, { capture: true });
    }, [stepCanvasZoom]);

    const handleSheetMouseMove = useCallback((e) => {
        const ed = editorRef.current;
        if (!ed || ed.isDestroyed || !ed.view) return;
        // Don't override an explicit non-empty text selection
        if (ed.state.selection.from !== ed.state.selection.to) return;
        // Ignore hover inside visual frames or spark button itself
        if (e.target.closest?.('[data-testid="napkin-visual-frame"], [data-testid="napkin-margin-spark"]')) return;

        const pmEl = ed.view.dom;
        // Keep current section locked when user moves pointer into the left margin gutter to click ⚡
        const pmRect = pmEl.getBoundingClientRect();
        if (e.clientX < pmRect.left) return;
        const children = [...pmEl.children];
        let hitIdx = -1;
        for (let i = 0; i < children.length; i += 1) {
            const rect = children[i].getBoundingClientRect();
            if (e.clientY >= rect.top - 6 && e.clientY <= rect.bottom + 6) {
                hitIdx = i;
                break;
            }
        }
        if (hitIdx === -1) return;
        const sec = resolveProseSection(ed.state.doc, hitIdx);
        if (!sec) return;
        const bounds = measureSectionDomBounds(ed, sec.startIdx, sec.endIdx);
        if (bounds) {
            setSparkAnchor({ ...bounds, text: sec.text, insertPos: sec.toPos });
        }
    }, [measureSectionDomBounds]);

    /* -----------------------------------------------------------------------
     * 3. FRAME REGISTRY & GENERATION ON THE INFINITE PAGE
     * --------------------------------------------------------------------- */
    const registerFrame = useCallback((id, handle) => {
        framesMapRef.current.set(id, handle);
        setActiveFrameId((prev) => prev || id);
        setFrameListTick((t) => t + 1);
    }, []);

    const unregisterFrame = useCallback((id) => {
        framesMapRef.current.delete(id);
        setActiveFrameId((prev) => {
            if (prev !== id) return prev;
            const remaining = [...framesMapRef.current.keys()];
            return remaining[remaining.length - 1] || null;
        });
        setFrameListTick((t) => t + 1);
    }, []);

    const getActiveFrameHandle = useCallback(() => {
        if (activeFrameId && framesMapRef.current.has(activeFrameId)) {
            return framesMapRef.current.get(activeFrameId);
        }
        const all = [...framesMapRef.current.values()];
        return all[all.length - 1] || null;
    }, [activeFrameId]);

    /** Insert a new live DesignCanvas visual block directly on the infinite Napkin page at `insertPos`. */
    const insertVisualNodeOnPage = useCallback((spec, insertPos = null) => {
        const ed = editorRef.current;
        if (!ed || ed.isDestroyed) return;
        const dims = canvasDimensions(spec.aspectRatio || '16:9');
        const compiled = Array.isArray(spec.elements)
            ? spec
            : {
                ...spec,
                elements: (spec.blank || spec.archetype === 'blank')
                    ? []
                    : compileVisualToDesignElements(spec, { x: 0, y: 0, w: dims.width, h: dims.height }).elements,
            };

        const nodeJson = {
            type: 'codeBlock',
            attrs: { language: 'visual' },
            content: [{ type: 'text', text: serializeVisualJson(compiled) }],
        };
        const pos = typeof insertPos === 'number'
            ? Math.max(0, Math.min(insertPos, ed.state.doc.content.size))
            : ed.state.doc.content.size;

        ed.chain().insertContentAt(pos, [nodeJson, { type: 'paragraph' }]).run();

        // Focus the newly mounted frame on the next tick so AI rail & bottom dock target it immediately!
        setTimeout(() => {
            const ids = [...framesMapRef.current.keys()];
            if (ids.length > 0) {
                setActiveFrameId(ids[ids.length - 1]);
            }
        }, 40);
    }, []);

    /** Ensure there is a focused visual frame (creating a crisp blank one at cursor/bottom if none exists yet). */
    const ensureFrameForDirectTool = useCallback((callback) => {
        const existing = getActiveFrameHandle();
        if (existing) {
            callback(existing);
            return;
        }
        const blankSpec = normalizeVisualSpec({
            title: 'Canevas libre',
            blank: true,
            style: DEFAULT_VISUAL_STYLE,
            palette: DEFAULT_VISUAL_PALETTE,
            aspectRatio: '16:9',
            elements: [],
        });
        insertVisualNodeOnPage(blankSpec);
        setTimeout(() => {
            const created = getActiveFrameHandle();
            if (created) callback(created);
        }, 70);
    }, [getActiveFrameHandle, insertVisualNodeOnPage]);

    /** Generate a live editable visual directly beneath the clicked/selected passage (or update active frame!). */
    const runGenerateVisual = useCallback(async ({
        text = '',
        insertPos = null,
        targetFrameId = null,
        instruction = '',
    } = {}) => {
        const ed = editorRef.current;
        const rawText = String(text || sparkAnchor?.text || wordsOf(ed) || '').trim();
        if (!rawText) {
            toast.error(__('Write or paste text first to generate a diagram.'));
            return;
        }

        const targetHandle = targetFrameId ? framesMapRef.current.get(targetFrameId) : null;
        const baseSpec = targetHandle?.getSpec?.();
        const style = baseSpec?.style || DEFAULT_VISUAL_STYLE;
        const palette = baseSpec?.palette || DEFAULT_VISUAL_PALETTE;
        const aspectRatio = baseSpec?.aspectRatio || '16:9';

        setGenerating(true);
        setAiRailOpen(true);

        const heuristic = buildVisualFromText(rawText, { style, palette });
        heuristic.aspectRatio = aspectRatio;

        const applyResult = (specObj) => {
            if (targetHandle) {
                targetHandle.applySpec(specObj, { recompile: true });
                setActiveFrameId(targetFrameId);
            } else {
                const pos = typeof insertPos === 'number'
                    ? insertPos
                    : (sparkAnchor?.insertPos ?? ed?.state.doc.content.size ?? 0);
                insertVisualNodeOnPage(specObj, pos);
            }
        };

        if (!workspaceId || !host.generateVisual) {
            applyResult(heuristic);
            setGenerating(false);
            return;
        }

        try {
            const generated = await host.generateVisual(workspaceId, {
                text: rawText,
                instruction: instruction || '',
                style,
                palette,
                aspectRatio,
            });
            if (generated && typeof generated === 'object') {
                const normalized = normalizeVisualSpec({
                    ...generated,
                    style,
                    palette,
                    aspectRatio,
                    sourceText: rawText,
                });
                applyResult(normalized);
            } else {
                applyResult(heuristic);
            }
        } catch {
            applyResult(heuristic);
        } finally {
            setGenerating(false);
        }
    }, [workspaceId, sparkAnchor, insertVisualNodeOnPage]);

    // Auto-generate once when launched from a fresh text selection in a Slide or SOP!
    useEffect(() => {
        if (!editor || autoGenRanRef.current || !initialBoot.needsGenerate) return;
        const seed = initialBoot.seedToGenerate || wordsOf(editor).trim();
        if (!seed) return;
        autoGenRanRef.current = true;
        runGenerateVisual({ text: seed, insertPos: editor.state.doc.content.size });
    }, [editor, initialBoot.needsGenerate, initialBoot.seedToGenerate, runGenerateVisual]);

    /* -----------------------------------------------------------------------
     * 4. BOARD MANAGEMENT (Dual-scope: Ce document + Bibliothèque de l'espace)
     * --------------------------------------------------------------------- */
    const switchBoard = (boardId) => {
        const target = docBoards.find((b) => b.id === boardId) || wsBoards.find((b) => b.id === boardId);
        if (!target) return;
        framesMapRef.current.clear();
        setActiveFrameId(null);
        setActiveTool('select');
        setAiRailOpen(false);
        setSparkAnchor(null);
        setActiveBoardId(boardId);
        loadBoardIntoEditor(target);
    };

    const createNewBlankCanvas = (scope = 'document') => {
        const list = scope === 'workspace' ? wsBoards : docBoards;
        const fresh = createBlankBoard({
            name: nextCanvasName(list),
            scope,
            contentMarkdown: '',
        });
        if (scope === 'workspace') {
            const next = [fresh, ...wsBoards];
            setWsBoards(next);
            persistWsBoards(next);
        } else {
            const next = [fresh, ...docBoards];
            setDocBoards(next);
            persistDocBoards(next);
        }
        framesMapRef.current.clear();
        setActiveFrameId(null);
        setActiveTool('select');
        setAiRailOpen(false);
        setSparkAnchor(null);
        setActiveBoardId(fresh.id);
        loadBoardIntoEditor(fresh);
        setTimeout(() => editorRef.current?.commands?.focus?.('start'), 30);
        toast.success(__('New blank canvas created.'));
    };

    const shareBoardToWorkspace = () => {
        const cur = activeBoardRef.current;
        if (!cur) return;
        const copy = createBlankBoard({
            name: cur.name,
            scope: 'workspace',
            contentMarkdown: boardToNotebookMarkdown(cur),
            sourceText: cur.sourceText,
            aspectRatio: cur.aspectRatio,
            background: cur.background,
            spec: cur.spec,
            elements: cur.elements,
        });
        const next = [copy, ...wsBoards];
        setWsBoards(next);
        persistWsBoards(next);
        setActiveBoardId(copy.id);
        toast.success(__('Canvas saved to workspace library.'));
    };

    const deleteActiveBoard = () => {
        const cur = activeBoardRef.current;
        if (!cur) return;
        if (cur.scope === 'workspace') {
            const nextWs = wsBoards.filter((b) => b.id !== cur.id);
            setWsBoards(nextWs);
            persistWsBoards(nextWs);
            const fallback = docBoards[0] || nextWs[0];
            if (fallback) switchBoard(fallback.id);
            else createNewBlankCanvas('document');
        } else {
            const remaining = docBoards.filter((b) => b.id !== cur.id);
            if (remaining.length > 0) {
                setDocBoards(remaining);
                persistDocBoards(remaining);
                switchBoard(remaining[0].id);
            } else {
                const fresh = createBlankBoard({ name: 'Canevas 1', scope: 'document', contentMarkdown: '' });
                setDocBoards([fresh]);
                persistDocBoards([fresh]);
                framesMapRef.current.clear();
                setActiveFrameId(null);
                setActiveBoardId(fresh.id);
                loadBoardIntoEditor(fresh);
            }
        }
    };

    /* -----------------------------------------------------------------------
     * 5. INSERT ACTIVE VISUAL INTO SLIDE OR DOCUMENT
     * --------------------------------------------------------------------- */
    const insertFrameIntoDocument = useCallback((frameId = null, { asNewSlide = false } = {}) => {
        const handle = frameId
            ? framesMapRef.current.get(frameId)
            : getActiveFrameHandle();
        if (!handle) {
            toast.error(__('Add or generate a visual before inserting.'));
            return;
        }
        const payload = handle.getInsertPayload();
        if (!payload?.elements?.length) {
            toast.error(__('Add or generate a visual before inserting.'));
            return;
        }
        onInsert?.({ ...payload, asNewSlide });
    }, [getActiveFrameHandle, onInsert]);

    const handleImageUpload = async (file) => {
        if (!file) return;
        let url = '';
        if (onUploadImage) {
            url = await onUploadImage(file);
        } else {
            url = await new Promise((resolve, reject) => {
                const reader = new FileReader();
                reader.onload = () => resolve(String(reader.result || ''));
                reader.onerror = () => reject(new Error('Image non lisible'));
                reader.readAsDataURL(file);
            });
        }
        if (!url) return;
        const target = pendingImageTargetRef.current;
        pendingImageTargetRef.current = null;
        if (target?.frameId && target?.elementId) {
            const h = framesMapRef.current.get(target.frameId);
            if (h) {
                const els = h.getInsertPayload().elements.map((e) => (
                    e.id === target.elementId ? { ...e, src: url, alt: file.name.replace(/\.[^.]+$/, '') } : e
                ));
                h.applySpec({ elements: els }, { recompile: false });
            }
            return;
        }
        ensureFrameForDirectTool((handle) => {
            const d = handle.getDims();
            handle.addElement(createImageElement({
                x: Math.round(d.width * 0.2),
                y: Math.round(d.height * 0.16),
                w: Math.round(d.width * 0.56),
                h: Math.round(d.height * 0.56),
                src: url,
                alt: file.name.replace(/\.[^.]+$/, ''),
                fit: 'contain',
            }));
        });
    };

    /* -----------------------------------------------------------------------
     * 6. KEYBOARD SHORTCUTS (Canvas manipulation when elements are selected)
     * --------------------------------------------------------------------- */
    useEffect(() => {
        const onKeyDown = (e) => {
            const mod = e.ctrlKey || e.metaKey;
            const key = e.key.toLowerCase();

            // Zoom shortcuts work everywhere inside Atelier Visuel (even while typing!)
            if (mod && !e.altKey && (e.key === '+' || e.key === '=' || e.code === 'NumpadAdd')) {
                e.preventDefault();
                stepCanvasZoom(0.15);
                return;
            }
            if (mod && !e.altKey && (e.key === '-' || e.key === '_' || e.code === 'NumpadSubtract')) {
                e.preventDefault();
                stepCanvasZoom(-0.15);
                return;
            }
            if (mod && !e.altKey && (e.key === '0' || e.code === 'Numpad0')) {
                e.preventDefault();
                resetCanvasZoom();
                return;
            }

            const target = e.target;
            const isTyping = target && (
                target.tagName === 'INPUT'
                || target.tagName === 'TEXTAREA'
                || target.isContentEditable
                || target.closest?.('.ProseMirror')
            );
            const handle = getActiveFrameHandle();
            const hasCanvasSel = Boolean(handle?.hasSelection?.());

            if (isTyping && !hasCanvasSel) return;
            if (!handle) return;

            if (mod && key === 'c' && hasCanvasSel) { e.preventDefault(); handle.copyElements(); return; }
            if (mod && key === 'x' && hasCanvasSel) { e.preventDefault(); handle.copyElements(); handle.deleteSelected(); return; }
            if (mod && key === 'v' && !isTyping) { if (handle.pasteElements()) { e.preventDefault(); return; } }
            if (mod && key === 'd' && hasCanvasSel) { e.preventDefault(); handle.duplicateSelected(); return; }
            if (mod && key === 'g' && !e.shiftKey && hasCanvasSel) { e.preventDefault(); handle.handleGroup(); return; }
            if (mod && e.shiftKey && key === 'g' && hasCanvasSel) { e.preventDefault(); handle.handleUngroup(false); return; }
            if ((e.key === 'Delete' || e.key === 'Backspace') && hasCanvasSel && !isTyping) {
                e.preventDefault();
                handle.deleteSelected();
                return;
            }
            if (e.key === 'Escape') {
                if (activeTool !== 'select') { setActiveTool('select'); return; }
                if (hasCanvasSel) { handle.clearSelection(); return; }
                if (aiRailOpen) { setAiRailOpen(false); return; }
            }
            if (hasCanvasSel && !isTyping && ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(e.key)) {
                e.preventDefault();
                const step = e.shiftKey ? 16 : 2;
                const dx = e.key === 'ArrowLeft' ? -step : e.key === 'ArrowRight' ? step : 0;
                const dy = e.key === 'ArrowUp' ? -step : e.key === 'ArrowDown' ? step : 0;
                handle.nudgeSelected(dx, dy);
            }
        };
        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, [getActiveFrameHandle, activeTool, aiRailOpen, stepCanvasZoom, resetCanvasZoom]);

    /* Active frame spec for the left docked `Suggestions IA` rail */
    const activeFrameHandle = getActiveFrameHandle();
    const activeFrameSpec = useMemo(() => {
        const s = activeFrameHandle?.getSpec?.();
        if (s && !s.blank && s.archetype !== 'blank') return s;
        const txt = sparkAnchor?.text || wordsOf(editor).trim() || 'Processus en 3 étapes\nCapturer\ncollecter le besoin\nStructurer\norganiser les idées\nPartager\ndiffuser un visuel';
        return buildVisualFromText(txt, { style: DEFAULT_VISUAL_STYLE, palette: DEFAULT_VISUAL_PALETTE });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [activeFrameHandle, frameListTick, sparkAnchor?.text]);

    const visibleArchetypes = useMemo(() => {
        const q = archetypeSearch.trim().toLowerCase();
        if (q) {
            return VISUAL_ARCHETYPE_KEYS.filter((k) => {
                const meta = VISUAL_ARCHETYPES[k];
                return `${k} ${meta.name} ${meta.category} ${meta.description}`.toLowerCase().includes(q);
            });
        }
        if (showAllArchetypes) return VISUAL_ARCHETYPE_KEYS;
        const suggested = activeFrameSpec.suggestions?.length ? activeFrameSpec.suggestions : VISUAL_ARCHETYPE_KEYS.slice(0, 6);
        return suggested.slice(0, 6);
    }, [archetypeSearch, showAllArchetypes, activeFrameSpec.suggestions]);

    const resolvedBackLabel = backLabel || (mode === 'slides' ? __('Back to slide') : __('Back to document'));
    const resolvedInsertLabel = insertLabel || (
        isEditingExisting
            ? __('Update visual')
            : (mode === 'slides' ? __('Insert on slide') : __('Insert into document'))
    );

    const contextValue = useMemo(() => ({
        activeFrameId,
        activeTool,
        penSettings,
        aiRailOpen,
        insertLabel: resolvedInsertLabel,
        canInsertAsNewSlide: mode === 'slides' && !isEditingExisting,
        onUploadImage,
        setActiveTool,
        setPenSettings,
        registerFrame,
        unregisterFrame,
        focusFrame: (id) => setActiveFrameId(id),
        insertFrame: insertFrameIntoDocument,
        openVariationsForFrame: (id) => {
            setActiveFrameId(id);
            setAiRailOpen(true);
        },
        pickImageForElement: (frameId, elementId) => {
            pendingImageTargetRef.current = { frameId, elementId };
            fileInputRef.current?.click();
        },
    }), [
        activeFrameId,
        activeTool,
        penSettings,
        aiRailOpen,
        resolvedInsertLabel,
        mode,
        isEditingExisting,
        onUploadImage,
        registerFrame,
        unregisterFrame,
        insertFrameIntoDocument,
    ]);

    return (
        <NapkinPageContext.Provider value={contextValue}>
            <div
                ref={studioRootRef}
                className="relative flex min-h-0 flex-1 flex-col overflow-hidden bg-[var(--ds-surface-1)]"
                data-testid="visual-studio-view"
            >
                {/* 1. CLAUDE-MINIMAL 44px TOP BAR (strictly single-line dropdowns, zero wrapping!) */}
                <div className="flex h-11 shrink-0 items-center justify-between gap-2 border-b border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]/95 px-3 backdrop-blur-sm">
                    {/* Left: Back + Dual-Scope Infinite Page Switcher + New Blank Page */}
                    <div className="flex min-w-0 items-center gap-1.5">
                        <button
                            type="button"
                            onClick={onClose}
                            data-testid="visual-studio-back"
                            className="inline-flex hit h-8 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-lg px-2.5 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                        >
                            <ArrowLeft className="size-3.5 shrink-0" />
                            <span>{resolvedBackLabel}</span>
                        </button>

                        <span className="h-4 w-px shrink-0 bg-[var(--ds-border-divider)]" />

                        {renamingBoard ? (
                            <form
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    const trimmed = renameDraft.trim();
                                    if (trimmed) updateActiveBoard({ name: trimmed });
                                    setRenamingBoard(false);
                                }}
                                className="flex items-center gap-1"
                            >
                                <input
                                    type="text"
                                    autoFocus
                                    value={renameDraft}
                                    onChange={(e) => setRenameDraft(e.target.value)}
                                    onBlur={() => {
                                        const trimmed = renameDraft.trim();
                                        if (trimmed) updateActiveBoard({ name: trimmed });
                                        setRenamingBoard(false);
                                    }}
                                    onKeyDown={(e) => e.key === 'Escape' && setRenamingBoard(false)}
                                    className="h-7 w-44 rounded-md border border-[var(--ds-brand)] bg-[var(--ds-surface-1)] px-2 text-xs font-medium text-[var(--ds-text-primary)] outline-none"
                                />
                            </form>
                        ) : (
                            <DropdownMenu modal={false}>
                                <DropdownMenuTrigger
                                    data-testid="visual-board-switcher"
                                    className="inline-flex h-8 max-w-[230px] items-center gap-1.5 whitespace-nowrap rounded-lg px-2 text-xs font-medium text-[var(--ds-text-primary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)]"
                                >
                                    {activeBoard.scope === 'workspace'
                                        ? <Globe className="size-3.5 shrink-0 text-[var(--ds-brand)]" />
                                        : <FileText className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" />}
                                    <span className="truncate">{activeBoard.name}</span>
                                    <ChevronDown className="size-3 shrink-0 text-[var(--ds-text-muted)]" />
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="start" className="w-auto min-w-[280px]">
                                    <DropdownMenuLabel className="flex items-center justify-between whitespace-nowrap">
                                        <span>{__('This document')}</span>
                                        <span className="text-[12px] font-normal text-[var(--ds-text-muted)]">{docBoards.length}</span>
                                    </DropdownMenuLabel>
                                    {docBoards.map((b) => (
                                        <DropdownMenuItem key={b.id} onSelect={() => switchBoard(b.id)} className="gap-2 whitespace-nowrap">
                                            <FileText className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" />
                                            <span className="max-w-[210px] flex-1 truncate whitespace-nowrap">{b.name}</span>
                                            <span className="shrink-0 text-[12px] tabular-nums text-[var(--ds-text-muted)]">{countVisualsInBoard(b)}</span>
                                            {b.id === activeBoard.id && <Check className="size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                                        </DropdownMenuItem>
                                    ))}
                                    <DropdownMenuItem onSelect={() => createNewBlankCanvas('document')} data-testid="visual-new-doc-board" className="whitespace-nowrap">
                                        <Plus className="size-3.5 shrink-0 text-[var(--ds-brand)]" />
                                        <span className="whitespace-nowrap font-medium text-[var(--ds-brand)]">{__('New blank canvas')}</span>
                                    </DropdownMenuItem>

                                    <DropdownMenuSeparator />
                                    <DropdownMenuLabel className="flex items-center justify-between whitespace-nowrap">
                                        <span>{__('Workspace library')}</span>
                                        <span className="text-[12px] font-normal text-[var(--ds-text-muted)]">{wsBoards.length}</span>
                                    </DropdownMenuLabel>
                                    {wsBoards.length === 0 ? (
                                        <div className="whitespace-nowrap px-2 py-1.5 text-[12px] text-[var(--ds-text-muted)]">
                                            {__('No shared canvas yet.')}
                                        </div>
                                    ) : wsBoards.map((b) => (
                                        <DropdownMenuItem key={b.id} onSelect={() => switchBoard(b.id)} className="gap-2 whitespace-nowrap">
                                            <Globe className="size-3.5 shrink-0 text-[var(--ds-brand)]" />
                                            <span className="max-w-[210px] flex-1 truncate whitespace-nowrap">{b.name}</span>
                                            <span className="shrink-0 text-[12px] tabular-nums text-[var(--ds-text-muted)]">{countVisualsInBoard(b)}</span>
                                            {b.id === activeBoard.id && <Check className="size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                                        </DropdownMenuItem>
                                    ))}
                                    <DropdownMenuItem onSelect={() => createNewBlankCanvas('workspace')} data-testid="visual-new-ws-board" className="whitespace-nowrap">
                                        <Plus className="size-3.5 shrink-0 text-[var(--ds-text-secondary)]" />
                                        <span className="whitespace-nowrap">{__('New shared canvas')}</span>
                                    </DropdownMenuItem>

                                    <DropdownMenuSeparator />
                                    <DropdownMenuItem onSelect={() => { setRenameDraft(activeBoard.name); setRenamingBoard(true); }} className="whitespace-nowrap">
                                        <Pencil className="size-3.5 shrink-0" /><span className="whitespace-nowrap">{__('Rename canvas')}</span>
                                    </DropdownMenuItem>
                                    {activeBoard.scope === 'document' && (
                                        <DropdownMenuItem onSelect={shareBoardToWorkspace} data-testid="visual-share-to-library" className="whitespace-nowrap">
                                            <Share2 className="size-3.5 shrink-0" /><span className="whitespace-nowrap">{__('Save to workspace library')}</span>
                                        </DropdownMenuItem>
                                    )}
                                    <DropdownMenuItem onSelect={deleteActiveBoard} className="whitespace-nowrap text-[var(--ds-danger)] focus:text-[var(--ds-danger)]">
                                        <Trash2 className="size-3.5 shrink-0" /><span className="whitespace-nowrap">{__('Delete canvas')}</span>
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        )}

                        <Tooltip label={__('New blank canvas')} side="bottom">
                            <button
                                type="button"
                                onClick={() => createNewBlankCanvas('document')}
                                aria-label={__('New blank canvas')}
                                data-testid="visual-board-new"
                                className="grid hit size-7 shrink-0 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                            >
                                <Plus className="size-4" />
                            </button>
                        </Tooltip>
                    </div>

                    {/* Right: Page-level Undo/Redo (each visual frame carries its own compact [✓] insert icon on its micro-rail) */}
                    {editor && (
                        <div className="flex shrink-0 items-center gap-1">
                            <Tooltip label={__('Undo')} side="bottom">
                                <button
                                    type="button"
                                    disabled={!editor.can().undo()}
                                    onClick={() => editor.chain().focus().undo().run()}
                                    aria-label={__('Undo')}
                                    className="grid hit size-8 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] disabled:opacity-30"
                                >
                                    <Undo2 className="size-4" />
                                </button>
                            </Tooltip>
                            <Tooltip label={__('Redo')} side="bottom">
                                <button
                                    type="button"
                                    disabled={!editor.can().redo()}
                                    onClick={() => editor.chain().focus().redo().run()}
                                    aria-label={__('Redo')}
                                    className="grid hit size-8 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] disabled:opacity-30"
                                >
                                    <Redo2 className="size-4" />
                                </button>
                            </Tooltip>
                        </div>
                    )}
                </div>

                {/* 2. WORKSPACE: DOCKED LEFT AI SUGGESTIONS RAIL + TRUE INFINITE NAPKIN NOTEBOOK SHEET */}
                <div className="relative flex min-h-0 flex-1 overflow-hidden">
                    {aiRailOpen && (
                        <aside
                            data-testid="visual-ai-rail"
                            className="flex w-[276px] shrink-0 flex-col overflow-hidden border-r border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]/98"
                        >
                            <div className="flex h-10 shrink-0 items-center justify-between border-b border-[var(--ds-border-divider)] px-3">
                                <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-[var(--ds-text-primary)]">
                                    <Zap className="size-3.5 fill-current text-sky-500" />
                                    <span>{host.generateVisual ? __('AI Suggestions') : __('Layouts')}</span>
                                </span>
                                <button
                                    type="button"
                                    onClick={() => setAiRailOpen(false)}
                                    aria-label={__('Close')}
                                    className="grid hit size-6 place-items-center rounded-md text-[var(--ds-text-muted)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                >
                                    <X className="size-3.5" />
                                </button>
                            </div>

                            <div className="relative shrink-0 px-2.5 pt-2.5">
                                <Search className="pointer-events-none absolute left-5 top-[18px] size-3.5 text-[var(--ds-text-muted)]" />
                                <input
                                    type="text"
                                    value={archetypeSearch}
                                    onChange={(e) => setArchetypeSearch(e.target.value)}
                                    placeholder={__('Search layout (Cycle, Timeline…)')}
                                    className="h-7 w-full rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/60 pl-7 pr-2 text-xs text-[var(--ds-text-primary)] outline-none placeholder:text-[var(--ds-text-muted)] focus:border-[var(--ds-brand)] focus:bg-[var(--ds-surface-1)]"
                                />
                            </div>

                            <div className="chat-scroll min-h-0 flex-1 overflow-y-auto p-2.5">
                                <div className="grid grid-cols-2 gap-2">
                                    {visibleArchetypes.map((key) => {
                                        const meta = VISUAL_ARCHETYPES[key];
                                        const active = activeFrameSpec.archetype === key;
                                        const thumbSpec = { ...activeFrameSpec, archetype: key };
                                        return (
                                            <button
                                                key={key}
                                                type="button"
                                                onClick={() => {
                                                    const handle = getActiveFrameHandle();
                                                    if (handle) {
                                                        handle.applySpec({ ...activeFrameSpec, archetype: key }, { recompile: true });
                                                    } else {
                                                        insertVisualNodeOnPage({ ...activeFrameSpec, archetype: key });
                                                    }
                                                }}
                                                data-testid={`visual-archetype-${key}`}
                                                className={cn(
                                                    'group flex flex-col overflow-hidden rounded-xl border bg-[var(--ds-surface-1)] p-1.5 text-left transition-all',
                                                    active
                                                        ? 'border-[var(--ds-brand)] ring-2 ring-[var(--ds-brand)]/25'
                                                        : 'border-[var(--ds-border-divider)] hover:border-[var(--ds-border)] hover:shadow-2xs',
                                                )}
                                            >
                                                <div className="pointer-events-none aspect-video w-full overflow-hidden rounded-lg border border-[var(--ds-border-divider)]/70 bg-[var(--ds-surface-1)]">
                                                    <VisualRenderer spec={thumbSpec} compact />
                                                </div>
                                                <span className={cn(
                                                    'mt-1.5 truncate px-0.5 text-[12px]',
                                                    active ? 'font-semibold text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-secondary)] group-hover:text-[var(--ds-text-primary)]',
                                                )}>
                                                    {meta.name}
                                                </span>
                                            </button>
                                        );
                                    })}
                                </div>
                                {!archetypeSearch.trim() && (
                                    <button
                                        type="button"
                                        onClick={() => setShowAllArchetypes((v) => !v)}
                                        className="mt-2.5 w-full rounded-lg py-1.5 text-center text-[12px] font-medium text-[var(--ds-text-muted)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                    >
                                        {showAllArchetypes ? __('Show top 6') : __('Show all 10 layouts')}
                                    </button>
                                )}
                            </div>
                        </aside>
                    )}

                    {/* INFINITE SCROLLABLE & ZOOMABLE NAPKIN NOTEBOOK SHEET (ruled paper + vertical sky-blue margin + unlimited prose & visuals!) */}
                    <div
                        ref={pageScrollRef}
                        className="chat-scroll relative min-h-0 flex-1 overflow-auto bg-[var(--ds-surface-1)]"
                        data-testid="napkin-infinite-page"
                        style={{
                            backgroundImage: 'repeating-linear-gradient(to bottom, transparent 0px, transparent 31px, rgba(148, 163, 184, 0.13) 31px, rgba(148, 163, 184, 0.13) 32px)',
                        }}
                        onMouseMove={handleSheetMouseMove}
                        onMouseDown={(e) => {
                            if (!e.target.closest?.('.ProseMirror, [data-testid="napkin-visual-frame"], [data-testid="napkin-margin-spark"], button, input')) {
                                getActiveFrameHandle()?.clearSelection?.();
                                editor?.commands?.focus?.('end');
                            }
                        }}
                    >
                        <div
                            ref={sheetRef}
                            style={{
                                width: canvasZoom > 1 ? `${Math.round(960 * canvasZoom)}px` : '100%',
                                maxWidth: canvasZoom <= 1 ? `${Math.round(960 * canvasZoom)}px` : 'none',
                                fontSize: `${Math.round(16 * Math.min(1.35, Math.max(0.8, canvasZoom)))}px`,
                            }}
                            className="relative mx-auto min-h-full pb-32 pl-16 pr-6 pt-8 transition-[max-width,width] duration-75 ease-out sm:pl-24 sm:pr-10"
                        >
                            {/* Napkin Vertical Left Margin Rule */}
                            <div
                                aria-hidden="true"
                                className="pointer-events-none absolute bottom-0 left-12 top-0 w-px bg-sky-300/45 sm:left-16"
                            />

                            {/* Napkin Active Section Sky-Blue Highlight Bar + Round Blue ⚡ Spark Trigger */}
                            {sparkAnchor && (
                                <div
                                    className="pointer-events-none absolute left-12 z-20 sm:left-16"
                                    style={{
                                        top: `${sparkAnchor.top}px`,
                                        height: `${Math.max(32, sparkAnchor.height)}px`,
                                    }}
                                >
                                    {/* Vertical sky-blue line along the active passage */}
                                    <div
                                        aria-hidden="true"
                                        className="absolute bottom-0 left-[-1px] top-0 w-[3px] rounded-full bg-sky-400"
                                    />
                                    {/* Iconic circular blue ⚡ button */}
                                    <Tooltip label={__('Generate visual for this section')} side="right">
                                        <button
                                            type="button"
                                            disabled={generating}
                                            data-testid="napkin-margin-spark"
                                            onMouseDown={(e) => e.preventDefault()}
                                            onClick={() => runGenerateVisual({
                                                text: sparkAnchor.text,
                                                insertPos: sparkAnchor.insertPos,
                                            })}
                                            style={{ top: `${Math.max(0, sparkAnchor.height / 2 - 18)}px` }}
                                            className={cn(
                                                'pointer-events-auto absolute -left-11 grid hit size-9 place-items-center rounded-full bg-[#0ea5e9] text-white shadow-[var(--ds-shadow-tile-more)] transition-all hover:scale-105 hover:bg-[#0284c7] active:scale-95 disabled:opacity-60',
                                                generating && 'animate-pulse',
                                            )}
                                        >
                                            {generating
                                                ? <Loader2 className="size-4 animate-spin" />
                                                : <Zap className="size-4 fill-current" />}
                                        </button>
                                    </Tooltip>
                                </div>
                            )}

                            {/* Live Generating Pill */}
                            {generating && (
                                <div className="mb-3 inline-flex items-center gap-2 rounded-full border border-sky-200 bg-sky-50 px-3 py-1 text-xs font-medium text-sky-700 dark:border-sky-800 dark:bg-sky-950/60 dark:text-sky-300">
                                    <Loader2 className="size-3.5 animate-spin" />
                                    <span>{__('Generating visual diagram…')}</span>
                                </div>
                            )}

                            {/* Infinite TipTap Prose + Inline Interactive DesignCanvas Visuals */}
                            {editor && <EditorContent editor={editor} />}
                        </div>
                    </div>
                </div>

                {/* Quiet bottom-right floating Zoom Control + Saved indicator (Ctrl+Scroll / Ctrl+± / Ctrl+0) */}
                <div className="pointer-events-none absolute bottom-3.5 right-4 z-20 hidden items-center gap-2.5 sm:flex">
                    {savedPulse && (
                        <div className="inline-flex items-center gap-1 text-[12px] font-medium text-emerald-600 dark:text-emerald-400">
                            <span className="grid size-3.5 place-items-center rounded-full bg-emerald-500 text-white">
                                <Check className="size-2 stroke-[3]" />
                            </span>
                            <span>{__('Saved')}</span>
                        </div>
                    )}
                    <CanvasZoomControl
                        zoom={canvasZoom}
                        min={0.5}
                        max={2.2}
                        isFit={Math.abs(canvasZoom - 1) < 0.01}
                        onZoomIn={() => stepCanvasZoom(0.15)}
                        onZoomOut={() => stepCanvasZoom(-0.15)}
                        onSetZoom={(z) => setCanvasZoom(z)}
                        onFit={resetCanvasZoom}
                        presets={[0.5, 0.75, 1, 1.25, 1.5, 2]}
                        testIdPrefix="visual-zoom"
                    />
                </div>

                {/* 3. NAPKIN CENTERED FLOATING BOTTOM 4-TOOL DOCK (strictly single-line dropdowns!) */}
                <div className="pointer-events-none absolute inset-x-0 bottom-3.5 z-20 flex justify-center px-4">
                    <div
                        className="pointer-events-auto inline-flex items-center gap-1 rounded-2xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)]/95 p-1.5 backdrop-blur-md"
                        role="toolbar"
                        aria-label={__('Canvas tools')}
                        data-testid="visual-studio-dock"
                    >
                        {/* 1. Spark / Generate Visual */}
                        <Tooltip label={host.generateVisual ? __('AI layouts & variations') : __('Layouts')} side="top">
                            <button
                                type="button"
                                onClick={() => {
                                    if (sparkAnchor?.text && framesMapRef.current.size === 0) {
                                        runGenerateVisual({ text: sparkAnchor.text, insertPos: sparkAnchor.insertPos });
                                    } else {
                                        setAiRailOpen((v) => !v);
                                    }
                                }}
                                data-testid="visual-dock-ai"
                                className={cn(
                                    'grid size-9 place-items-center rounded-xl transition-colors',
                                    aiRailOpen
                                        ? 'bg-sky-500 text-white'
                                        : 'text-sky-600 hover:bg-sky-500/10 dark:text-sky-400',
                                )}
                            >
                                <Zap className="size-[18px] fill-current" />
                            </button>
                        </Tooltip>

                        {/* 2. Text / Add Label inside visual */}
                        <Tooltip label={__('Add text')} side="top">
                            <button
                                type="button"
                                onClick={() => ensureFrameForDirectTool((handle) => {
                                    const d = handle.getDims();
                                    handle.addElement(createTextElement({
                                        x: Math.round(d.width * 0.28),
                                        y: Math.round(d.height * 0.42),
                                        w: 360,
                                        h: 72,
                                        fontSize: 24,
                                        fontFamily: 'hand',
                                        placeholder: __('Type text…'),
                                    }), { editImmediately: true });
                                })}
                                data-testid="visual-dock-text"
                                className="grid hit size-9 place-items-center rounded-xl text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                            >
                                <Type className="size-[18px]" />
                            </button>
                        </Tooltip>

                        {/* 3. Shapes, Icons & Connectors */}
                        <DropdownMenu modal={false}>
                            <Tooltip label={__('Add shape')} side="top">
                                <DropdownMenuTrigger
                                    data-testid="visual-dock-shape"
                                    className="inline-flex h-9 items-center gap-0.5 rounded-xl px-2 text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)]"
                                >
                                    <Square className="size-[17px]" />
                                    <ChevronDown className="size-3 text-[var(--ds-text-muted)]" />
                                </DropdownMenuTrigger>
                            </Tooltip>
                            <DropdownMenuContent side="top" align="center" sideOffset={10} className="w-auto min-w-[235px]">
                                <DropdownMenuItem
                                    className="whitespace-nowrap"
                                    onSelect={() => ensureFrameForDirectTool((handle) => {
                                        const cardGrp = makeId('card');
                                        const d = handle.getDims();
                                        const fx = Math.round(d.width * 0.35);
                                        const fy = Math.round(d.height * 0.34);
                                        handle.addElements([
                                            createShapeElement('rounded', {
                                                groupId: cardGrp, x: fx, y: fy, w: 250, h: 136,
                                                fill: '#ffffff', stroke: '#1f2328', strokeWidth: 2.2, sketch: true,
                                            }),
                                            createIconElement('sparkles', {
                                                groupId: cardGrp, x: fx + 107, y: fy + 18, w: 36, h: 36, color: '#1f2328',
                                            }),
                                            createTextElement({
                                                groupId: cardGrp, x: fx + 16, y: fy + 62, w: 218, h: 58,
                                                html: '<p><strong>Nouvelle idée</strong></p>',
                                                fontFamily: 'hand', fontSize: 19, align: 'center', valign: 'middle', color: '#1f2328',
                                            }),
                                        ]);
                                    })}
                                >
                                    <Wand2 className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Sketch card')}</span>
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    className="whitespace-nowrap"
                                    onSelect={() => ensureFrameForDirectTool((handle) => {
                                        const d = handle.getDims();
                                        handle.addElement(createIconElement('sparkles', {
                                            x: Math.round(d.width * 0.48),
                                            y: Math.round(d.height * 0.44),
                                            w: 44,
                                            h: 44,
                                            color: '#1f2328',
                                        }));
                                    })}
                                >
                                    <Sparkles className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Icon')}</span>
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    className="whitespace-nowrap"
                                    onSelect={() => ensureFrameForDirectTool((handle) => {
                                        const d = handle.getDims();
                                        handle.addElement(createConnectorElement({
                                            x1: Math.round(d.width * 0.34),
                                            y1: Math.round(d.height * 0.5),
                                            x2: Math.round(d.width * 0.64),
                                            y2: Math.round(d.height * 0.5),
                                            stroke: '#3f3f46',
                                            sketch: true,
                                        }));
                                    })}
                                >
                                    <Spline className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Add connector')}</span>
                                </DropdownMenuItem>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => ensureFrameForDirectTool((h) => h.addElement(createShapeElement('rounded', { x: 400, y: 240, w: 240, h: 120, fill: '#ffffff', stroke: '#1f2328', sketch: true })))}>
                                    <RectangleHorizontal className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Rounded rectangle')}</span>
                                </DropdownMenuItem>
                                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => ensureFrameForDirectTool((h) => h.addElement(createShapeElement('ellipse', { x: 420, y: 240, w: 200, h: 130, fill: '#ffffff', stroke: '#1f2328', sketch: true })))}>
                                    <Circle className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Ellipse')}</span>
                                </DropdownMenuItem>
                                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => ensureFrameForDirectTool((h) => h.addElement(createShapeElement('diamond', { x: 420, y: 230, w: 200, h: 140, fill: '#ffffff', stroke: '#1f2328', sketch: true })))}>
                                    <Diamond className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Diamond')}</span>
                                </DropdownMenuItem>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => ensureFrameForDirectTool((h) => h.addElement(createShapeElement('line', { x: 340, y: 310, w: 320, h: 24, stroke: '#1f2328', sketch: true })))}>
                                    <Minus className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Line')}</span>
                                </DropdownMenuItem>
                                <DropdownMenuItem className="whitespace-nowrap" onSelect={() => ensureFrameForDirectTool((h) => h.addElement(createShapeElement('arrow', { x: 340, y: 310, w: 320, h: 24, stroke: '#1f2328', sketch: true })))}>
                                    <ArrowRight className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Arrow')}</span>
                                </DropdownMenuItem>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem
                                    className="whitespace-nowrap"
                                    onSelect={() => {
                                        const blankSpec = normalizeVisualSpec({
                                            title: 'Canevas libre',
                                            blank: true,
                                            style: DEFAULT_VISUAL_STYLE,
                                            palette: DEFAULT_VISUAL_PALETTE,
                                            aspectRatio: '16:9',
                                            elements: [],
                                        });
                                        insertVisualNodeOnPage(blankSpec);
                                    }}
                                >
                                    <Plus className="size-4 shrink-0 text-[var(--ds-brand)]" /><span className="whitespace-nowrap font-medium text-[var(--ds-brand)]">{__('Blank visual frame')}</span>
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>

                        {/* 4. Freehand Pen & Highlighter */}
                        <DropdownMenu modal={false}>
                            <Tooltip label={__('Freehand draw')} side="top">
                                <DropdownMenuTrigger
                                    data-testid="visual-dock-pen"
                                    className={cn(
                                        'inline-flex h-9 items-center gap-0.5 rounded-xl px-2 text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)]',
                                        activeTool !== 'select' && 'bg-[var(--ds-brand)]/12 text-[var(--ds-brand)]',
                                    )}
                                >
                                    {activeTool === 'highlighter' ? <Highlighter className="size-[18px]" /> : <PenTool className="size-[18px]" />}
                                    <ChevronDown className="size-3 text-[var(--ds-text-muted)]" />
                                </DropdownMenuTrigger>
                            </Tooltip>
                            <DropdownMenuContent side="top" align="center" sideOffset={10} className="w-auto min-w-[225px]">
                                <DropdownMenuItem
                                    className="whitespace-nowrap"
                                    onSelect={() => ensureFrameForDirectTool((handle) => {
                                        handle.clearSelection();
                                        setActiveTool('pen');
                                        setPenSettings({ stroke: '#1f2328', strokeWidth: 3.5, highlighter: false });
                                    })}
                                >
                                    <PenTool className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Freehand pen')}</span>
                                    {activeTool === 'pen' && <Check className="ml-auto size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    className="whitespace-nowrap"
                                    onSelect={() => ensureFrameForDirectTool((handle) => {
                                        handle.clearSelection();
                                        setActiveTool('highlighter');
                                        setPenSettings({ stroke: '#facc15', strokeWidth: 20, highlighter: true });
                                    })}
                                >
                                    <Highlighter className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Highlighter')}</span>
                                    {activeTool === 'highlighter' && <Check className="ml-auto size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                                </DropdownMenuItem>
                                {activeTool !== 'select' && (
                                    <>
                                        <DropdownMenuSeparator />
                                        <DropdownMenuItem className="whitespace-nowrap" onSelect={() => setActiveTool('select')}>
                                            <X className="size-4 shrink-0" /><span className="whitespace-nowrap">{__('Back to select')}</span>
                                        </DropdownMenuItem>
                                    </>
                                )}
                            </DropdownMenuContent>
                        </DropdownMenu>

                        {/* 5. Image */}
                        <Tooltip label={__('Add image')} side="top">
                            <button
                                type="button"
                                onClick={() => { pendingImageTargetRef.current = null; fileInputRef.current?.click(); }}
                                data-testid="visual-dock-image"
                                className="grid hit size-9 place-items-center rounded-xl text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                            >
                                <ImageIcon className="size-[18px]" />
                            </button>
                        </Tooltip>
                    </div>
                </div>

                <input
                    ref={fileInputRef}
                    type="file"
                    accept="image/png,image/jpeg,image/webp,image/gif,image/svg+xml"
                    className="hidden"
                    onChange={(e) => {
                        const file = e.target.files?.[0];
                        e.target.value = '';
                        if (file) handleImageUpload(file);
                    }}
                />
            </div>
        </NapkinPageContext.Provider>
    );
}
