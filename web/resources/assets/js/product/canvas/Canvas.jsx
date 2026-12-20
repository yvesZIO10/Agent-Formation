import { Suspense, lazy, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { EditorContent, useEditor, useEditorState } from '@tiptap/react';
import { Placeholder } from '@tiptap/extensions';
import { IconBook as BookOpen, IconCheck as Check, IconChevronDown as ChevronDown, IconCopy as Copy, IconDownload as Download, IconFileText as FileText, IconMovie as Film, IconSchool as GraduationCap, IconHistory as History, IconPhoto as ImageIcon, IconChecklist as ListChecks, IconPlaylist as ListVideo, IconLoader2 as Loader2, IconArrowsMaximize as Maximize2, IconMessage as MessageSquare, IconArrowsMinimize as Minimize2, IconMinus as Minus, IconDots as MoreHorizontal, IconPencil as Pencil, IconPlayerPlay as Play, IconArrowForwardUp as Redo2, IconSparkles as Sparkles, IconTable as TableIcon, IconTrash as Trash2, IconTypography as Type, IconArrowBackUp as Undo2, IconX as X, IconBolt as Zap } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { getCsrfToken } from '../../helpers';
import { announceCreditsExhausted, api, cn, humanError, isCreditsExhaustedCode, requestHeaders } from '../lib';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { IconButton } from '../ui/icon-button';
import { Tooltip } from '../ui/tooltip';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '../ui/dropdown-menu';
import { CommentMarks, commentMarksKey } from './comment-marks.js';
import { markdown, wordExtensions } from './extensions.js';
import { BLOCKS, BlockHandle, BubbleBar, RoleMention, SlashCommand } from './menus.jsx';
import { refreshDeckMarkdown, stripSlideDeckBlock } from './slide-deck.js';
import { VisualCodeBlock } from '../visuals/visual-code-block.jsx';
import { VisualStudioView } from '../visuals/VisualStudioView.jsx';
import { serializeVisualJson } from '../visuals/visual-spec.js';
import { fromMarkdown, sameGestures, ScenarioError, toMarkdown } from './scenario-doc.js';
import { VideoCanvas } from './VideoCanvas.jsx';
import { OUTSIDE_IMAGE } from '../../base/safe-urls';

/** The statuses where the creator may change the scenario: the agent is not on it. */
const CORRECTABLE = ['proposed', 'validated'];
const FINISHED = ['completed', 'rejected', 'failed'];
const PREVIEW_LINE = /^!\[Aperçu[^\]]*\]\([^)]*\)\s*$/gm;
const MIN_WIDTH = 360;
const MIN_CHAT = 420;
const WIDTH_KEY = 'canvas-width';

const md = markdown();

// The player and hls.js come with the first video, not with the canvas.
const VideoSteps = lazy(() => import('../media/Player.jsx').then((m) => ({ default: m.VideoSteps })));

function sourceLabel(source) {
    return {
        agent: __('by the agent'),
        conversation: __('from the conversation'),
        assistant: __('by the assistant'),
        editor: __('edited by hand'),
    }[source] || source;
}

function rehearsalLabel(rehearsal) {
    return { succeeded: __('rehearsed'), failed: __('rehearsal failed'), pending: __('not rehearsed yet') }[rehearsal] || '';
}

/** The dot of a version: rehearsed, failed, waiting; nothing for a plain document. */
const STATE_DOT = { succeeded: 'bg-success', failed: 'bg-destructive', pending: 'bg-label-3' };

/** « Version 3 ● » that opens the list of versions: where each comes from, how its rehearsal went. */
function VersionPicker({ versions, shown, onShow }) {
    const current = versions.find((v) => v.number === shown) || versions[versions.length - 1];
    return (
        <DropdownMenu modal={false}>
            <DropdownMenuTrigger
                className="inline-flex h-7 items-center gap-1.5 rounded-lg border border-hairline bg-surface-2 px-2.5 text-xs font-medium text-label-1 transition-colors duration-150 hover:border-stroke hover:bg-fill-1 data-[state=open]:bg-fill-1"
                data-testid="canvas-version"
                aria-label={__('Version')}
            >
                {current.state && <span className={cn('size-1.5 rounded-full', STATE_DOT[current.state])} />}
                <span className="whitespace-nowrap">{__('Version :n', { n: current.number })}</span>
                {current.stateLabel && <span className="whitespace-nowrap font-normal text-label-3">{current.stateLabel}</span>}
                <ChevronDown className="-mr-0.5 size-3.5 text-label-3" />
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="w-72">
                <DropdownMenuLabel>{__('Versions')}</DropdownMenuLabel>
                {versions.slice().reverse().map((v) => (
                    <DropdownMenuItem key={v.number} onSelect={() => onShow(v.number)} className="h-auto py-2">
                        <span className={cn('size-2 shrink-0 rounded-full', v.state ? STATE_DOT[v.state] : 'bg-fill-3')} />
                        <span className="min-w-0 flex-1">
                            <span className="flex items-center gap-2 text-label-1">
                                {__('Version :n', { n: v.number })}
                                {v.current && <span className="rounded-md bg-fill-2 px-1.5 py-0.5 text-[11px] font-medium text-label-2">{__('Current')}</span>}
                            </span>
                            <span className="block text-xs text-label-3">{[v.source, v.stateLabel].filter(Boolean).join(' · ')}</span>
                        </span>
                        {v.number === current.number && <Check className="text-primary" />}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/**
 * The page of a document: the block editor itself, read only, so that what
 * is read is laid out exactly as what is edited (the founder, 08/11).
 */
function Page({ content, onZoom }) {
    const editor = useEditor({
        extensions: [...wordExtensions({ codeBlock: false }), VisualCodeBlock],
        content: md.parse((content || '').replace(OUTSIDE_IMAGE, '')),
        editable: false,
        immediatelyRender: true,
        editorProps: { attributes: { class: 'prose-thread canvas-doc py-5 pl-16 pr-5 outline-none sm:py-6 sm:pl-[68px] sm:pr-8', 'data-testid': 'canvas-page' } },
    });
    useEffect(() => {
        if (editor && !editor.isDestroyed) {
            editor.commands.setContent(md.parse((content || '').replace(OUTSIDE_IMAGE, '')), { emitUpdate: false });
        }
    }, [editor, content]);

    return (
        <div onClick={(e) => e.target.tagName === 'IMG' && onZoom?.(e.target.getAttribute('src'))}>
            {editor && <EditorContent editor={editor} />}
        </div>
    );
}

/** « Ask the AI »: the passage rewritten by Claude, read as it comes. */
function useAssist(workspace, thread) {
    return useCallback(async (body, onText, signal) => {
        const response = await fetch(`/api/workspaces/${workspace.id}/conversations/${thread}/assist`, {
            method: 'POST',
            credentials: 'same-origin',
            signal,
            headers: requestHeaders({ 'Content-Type': 'application/json', Accept: 'text/event-stream' }),
            body: JSON.stringify(body),
        });
        if (!response.ok || !response.body) {
            let message = __('The AI could not answer.');
            try {
                const data = await response.json();
                if (response.status === 402 && isCreditsExhaustedCode(data?.code)) {
                    announceCreditsExhausted(data.code);
                }
                message = data?.code === 'subscription_required'
                    ? __('This company has no active subscription.')
                    : (data?.message || message);
            } catch {
                // An empty or HTML answer: the plain message.
            }
            throw new Error(message);
        }
        const reader = response.body.getReader();
        const decoder = new TextDecoder();
        let buffer = '';
        for (;;) {
            const { done, value } = await reader.read();
            if (done) {
                return;
            }
            buffer += decoder.decode(value, { stream: true });
            let end;
            while ((end = buffer.indexOf('\n\n')) !== -1) {
                const frame = buffer.slice(0, end);
                buffer = buffer.slice(end + 2);
                const event = frame.match(/^event: (.*)$/m)?.[1];
                const data = JSON.parse(frame.match(/^data: (.*)$/m)?.[1] || '{}');
                if (event === 'delta') {
                    onText(data.text || '');
                } else if (event === 'error') {
                    throw new Error(data.message || __('The AI could not answer.'));
                } else if (event === 'done') {
                    return;
                }
            }
        }
    }, [workspace.id, thread]);
}

/** The block editor on a Markdown document, as « Modify » opens it in Avatawork's canvas. */
export function DocumentEditor({
    content,
    onChange,
    onSave = null,
    workspaceId = null,
    docKey = 'doc',
    visualBoards = null,
    onSaveVisualBoards = null,
    onUploadImage = null,
    assist,
    scenario,
    autofocus = 'start',
    placeholder,
    pageClassName = '',
    pageStyle = undefined,
    pageHeader = null,
    pageFooter = null,
    mention = null,
    slashItems = null,
    onComment = null,
    comments = null,
    onOpenComment = null,
    hideTopBar = false,
    dock = null,
    onVisualStudioOpenChange = null,
}) {
    const change = useRef(onChange);
    change.current = onChange;
    const saveRef = useRef(onSave);
    saveRef.current = onSave;
    const commentRef = useRef(onComment);
    commentRef.current = onComment;
    const openCommentRef = useRef(onOpenComment);
    openCommentRef.current = onOpenComment;
    const mentionRef = useRef(mention);
    mentionRef.current = mention;
    const slashItemsRef = useRef(slashItems);
    slashItemsRef.current = slashItems;
    const [scrollEl, setScrollEl] = useState(null);
    const [visualStudio, setVisualStudio] = useState(null); // { initialText, initialSpec, autoGenerate, insertPos, onSave } | null
    const studioOpenChangeRef = useRef(onVisualStudioOpenChange);
    studioOpenChangeRef.current = onVisualStudioOpenChange;
    const isStudioOpen = Boolean(visualStudio);
    useEffect(() => {
        studioOpenChangeRef.current?.(isStudioOpen);
    }, [isStudioOpen]);
    useEffect(() => () => { studioOpenChangeRef.current?.(false); }, []);

    const openVisualGenerator = useCallback(({ text = '', spec = null, autoGenerate = false, insertPos = null, range = null, onSaveVisual = null } = {}) => {
        setVisualStudio({
            initialText: text,
            initialSpec: spec,
            autoGenerate,
            insertPos,
            range,
            onSaveVisual,
        });
    }, []);

    const openVisualRef = useRef(openVisualGenerator);
    openVisualRef.current = openVisualGenerator;

    const editor = useEditor({
        extensions: [
            ...wordExtensions({ codeBlock: false }),
            VisualCodeBlock.configure({
                onEditVisual: ({ spec, onSave: saveFn }) => openVisualRef.current({ spec, onSaveVisual: saveFn }),
                onResyncVisual: ({ spec, sourceText, onSave: saveFn }) => openVisualRef.current({
                    text: sourceText,
                    spec,
                    autoGenerate: true,
                    onSaveVisual: saveFn,
                }),
            }),
            Placeholder.configure({ placeholder: placeholder ?? __('Write, or type / for a block…') }),
            SlashCommand.configure({
                scenario,
                getExtraItems: () => [
                    {
                        key: 'visual-diagram',
                        group: __('Visuals'),
                        label: __('AI Visual diagram'),
                        description: __('Turn text into a hand-drawn or vector diagram'),
                        keywords: 'visual visuel schema diagramme napkin croquis mindmap workflow',
                        icon: Zap,
                        accent: true,
                        testId: 'slash-visual-diagram',
                        run: (ed, range) => {
                            if (range) ed.chain().focus().deleteRange(range).run();
                            openVisualRef.current({ insertPos: ed.state.selection.to });
                        },
                    },
                    ...(slashItemsRef.current || []),
                ],
            }),
            ...(mention ? [RoleMention.configure({
                getItems: () => mentionRef.current?.getItems?.() || [],
                onCreateRole: (name) => mentionRef.current?.onCreateRole?.(name),
            })] : []),
            CommentMarks.configure({ onOpen: (id) => openCommentRef.current?.(id) }),
        ],
        // The same page as when reading, screenshots included: they are left out when the scenario is read back.
        content: md.parse((content || '').replace(OUTSIDE_IMAGE, '')),
        immediatelyRender: true,
        autofocus,
        editorProps: {
            attributes: { class: cn('prose-thread canvas-doc py-5 pl-16 pr-5 outline-none sm:py-6 sm:pl-[68px] sm:pr-8', pageFooter ? 'min-h-[84px]' : 'min-h-full', dock && 'pb-24'), 'data-testid': 'canvas-editor' },
            handleKeyDown: (view, event) => {
                const mod = event.ctrlKey || event.metaKey;
                const key = event.key.toLowerCase();
                if (mod && !event.shiftKey && !event.altKey && key === 's') {
                    event.preventDefault();
                    saveRef.current?.();
                    return true;
                }
                if (mod && event.altKey && key === 'm' && commentRef.current) {
                    const { from, to } = view.state.selection;
                    const quote = view.state.doc.textBetween(from, to, ' ').trim();
                    if (quote) {
                        event.preventDefault();
                        const coords = view.coordsAtPos(from);
                        commentRef.current({ quote, rect: { top: coords.top, bottom: coords.bottom } });
                        return true;
                    }
                }
                return false;
            },
        },
        onCreate: ({ editor: e }) => {
            e.storage.parseMarkdown = (raw) => md.parse((raw || '').replace(OUTSIDE_IMAGE, ''));
        },
        onUpdate: ({ editor: e }) => change.current(md.serialize(e.getJSON())),
    });
    // The passages of the open comments, underlined in the page.
    const quoted = JSON.stringify((comments || []).filter((c) => c.quote).map((c) => ({ id: c.id, quote: c.quote })));
    useEffect(() => {
        if (editor && !editor.isDestroyed) {
            editor.view.dispatch(editor.state.tr.setMeta(commentMarksKey, JSON.parse(quoted)));
        }
    }, [editor, quoted]);
    const history = useEditorState({
        editor,
        selector: ({ editor: e }) => ({ undo: e?.can().undo() ?? false, redo: e?.can().redo() ?? false }),
    });

    if (!editor) {
        return null;
    }
    return (
        <>
            {!hideTopBar && !visualStudio && (
                <div className="shrink-0 border-b border-hairline bg-surface-2/35">
                    <div className={cn('flex h-10 items-center gap-1 px-4', pageClassName && cn(pageClassName, 'pl-16 pr-5 sm:pl-[68px] sm:pr-8'))}>
                        <IconButton size="sm" label={__('Undo')} disabled={!history.undo} onClick={() => editor.chain().focus().undo().run()}><Undo2 /></IconButton>
                        <IconButton size="sm" label={__('Redo')} disabled={!history.redo} onClick={() => editor.chain().focus().redo().run()}><Redo2 /></IconButton>
                        <span className="ml-2 min-w-0 truncate text-xs text-label-3">{assist ? __('Type / for a block, select text to ask the AI.') : __('Type / for a block, select text to format it.')}</span>
                    </div>
                </div>
            )}
            {/* A click anywhere on the page writes in it, not only on its first line. */}
            <div
                ref={setScrollEl}
                className={cn(
                    'chat-scroll relative min-h-0 flex-1 cursor-text overflow-y-auto overflow-x-hidden',
                    visualStudio && 'hidden',
                )}
                onMouseDown={(e) => {
                    // Ignore events bubbling through React portals (Radix DropdownMenu / Dialog / BubbleBar in document.body).
                    if (!e.currentTarget.contains(e.target)) {
                        return;
                    }
                    const own = e.target.closest('.ProseMirror, button, input, textarea, select, a, [role=menu], [role=dialog], [data-page-header], [data-sop-starter], [data-sop-dock]');
                    if (!own) {
                        e.preventDefault();
                        editor.commands.focus('end');
                    }
                }}
            >
                <div className={cn('relative min-h-full', pageClassName)} style={pageStyle}>
                    {pageHeader}
                    {!visualStudio && (
                        <>
                            <BubbleBar
                                editor={editor}
                                assist={assist}
                                onComment={onComment}
                                onGenerateVisual={workspaceId ? ({ text, range }) => {
                                    const $to = editor.state.doc.resolve(range.to);
                                    editor.commands.blur();
                                    openVisualGenerator({ text, autoGenerate: true, insertPos: $to.after(1) });
                                } : null}
                                scrollTarget={scrollEl}
                            />
                            <BlockHandle
                                editor={editor}
                                onGenerateVisual={workspaceId ? ({ text, insertPos }) => {
                                    editor.commands.blur();
                                    openVisualGenerator({ text, autoGenerate: true, insertPos });
                                } : null}
                            />
                        </>
                    )}
                    <EditorContent editor={editor} />
                    {pageFooter}
                </div>

                {/* Claude-Docs-style centered floating bottom dock (exact 7-item cadence: TT · Table · Image · Checklist · More · Comment · Ask AI) */}
                {dock && (
                    <div
                        className="pointer-events-none sticky bottom-4 z-20 flex justify-center px-2 pb-1 sm:px-4"
                        data-sop-dock
                    >
                        <div
                            className="no-scrollbar pointer-events-auto inline-flex max-w-[calc(100vw-1rem)] items-center gap-0.5 overflow-x-auto rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] p-1 shadow-[var(--ds-shadow-popover)]"
                            role="toolbar"
                            aria-label={__('Document tools')}
                            data-testid="sop-bottom-dock"
                        >
                            {/* 1. Text / Block style picker (TT) */}
                            <DropdownMenu modal={false}>
                                <Tooltip label={__('Text style')} side="top">
                                    <DropdownMenuTrigger
                                        aria-label={__('Text style')}
                                        data-testid="dock-text-style"
                                        onMouseDown={(e) => e.preventDefault()}
                                        className="grid size-8 place-items-center rounded-lg text-label-2 transition-colors hover:bg-fill-1 hover:text-label-1 data-[state=open]:bg-fill-1 data-[state=open]:text-label-1"
                                    >
                                        <Type className="size-4" />
                                    </DropdownMenuTrigger>
                                </Tooltip>
                                <DropdownMenuContent side="top" align="start" sideOffset={10} className="w-52">
                                    {BLOCKS().map((b) => (
                                        <DropdownMenuItem
                                            key={b.key}
                                            className="whitespace-nowrap"
                                            onSelect={() => b.apply(editor.chain().focus()).run()}
                                        >
                                            <b.icon /><span>{b.label}</span>
                                        </DropdownMenuItem>
                                    ))}
                                </DropdownMenuContent>
                            </DropdownMenu>

                            {/* 2. Insert Table */}
                            <Tooltip label={__('Table')} side="top">
                                <button
                                    type="button"
                                    aria-label={__('Table')}
                                    data-testid="dock-insert-table"
                                    onMouseDown={(e) => e.preventDefault()}
                                    onClick={() => editor.chain().focus().insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run()}
                                    className="grid size-8 place-items-center rounded-lg text-label-2 transition-colors hover:bg-fill-1 hover:text-label-1"
                                >
                                    <TableIcon className="size-4" />
                                </button>
                            </Tooltip>

                            {/* 3. Insert Image / Screenshot */}
                            {dock.onInsertImage && (
                                <Tooltip label={__('Insert screenshot')} side="top">
                                    <button
                                        type="button"
                                        aria-label={__('Insert screenshot')}
                                        data-testid="dock-insert-image"
                                        onMouseDown={(e) => e.preventDefault()}
                                        onClick={dock.onInsertImage}
                                        className="grid size-8 place-items-center rounded-lg text-label-2 transition-colors hover:bg-fill-1 hover:text-label-1"
                                    >
                                        <ImageIcon className="size-4" />
                                    </button>
                                </Tooltip>
                            )}

                            {/* 4. Insert Checklist */}
                            <Tooltip label={__('Checklist')} side="top">
                                <button
                                    type="button"
                                    aria-label={__('Checklist')}
                                    data-testid="dock-insert-checklist"
                                    onMouseDown={(e) => e.preventDefault()}
                                    onClick={() => editor.chain().focus().toggleTaskList().run()}
                                    className="grid size-8 place-items-center rounded-lg text-label-2 transition-colors hover:bg-fill-1 hover:text-label-1"
                                >
                                    <ListChecks className="size-4" />
                                </button>
                            </Tooltip>

                            {/* 4b. Generate Napkin-style AI Visual */}
                            <Tooltip label={__('Generate visual diagram')} side="top">
                                <button
                                    type="button"
                                    aria-label={__('Generate visual diagram')}
                                    data-testid="dock-insert-visual"
                                    onMouseDown={(e) => e.preventDefault()}
                                    onClick={() => {
                                        const { from, to } = editor.state.selection;
                                        const selected = from !== to ? editor.state.doc.textBetween(from, to, '\n').trim() : '';
                                        const $to = editor.state.doc.resolve(to);
                                        const insertPos = $to.depth >= 1 ? $to.after(1) : editor.state.doc.content.size;
                                        openVisualGenerator({
                                            text: selected,
                                            autoGenerate: Boolean(selected),
                                            insertPos,
                                        });
                                    }}
                                    className="grid size-8 place-items-center rounded-lg text-[var(--ds-brand)] transition-colors hover:bg-[var(--ds-tint-orange-bg)]"
                                >
                                    <Zap className="size-4 fill-current" />
                                </button>
                            </Tooltip>

                            {/* 5. More actions (...) — Undo, Redo, Divider + optional extra menu items */}
                            <DropdownMenu modal={false}>
                                <Tooltip label={__('More actions')} side="top">
                                    <DropdownMenuTrigger
                                        aria-label={__('More actions')}
                                        data-testid="dock-more"
                                        onMouseDown={(e) => e.preventDefault()}
                                        className="grid size-8 place-items-center rounded-lg text-label-2 transition-colors hover:bg-fill-1 hover:text-label-1 data-[state=open]:bg-fill-1 data-[state=open]:text-label-1"
                                    >
                                        <MoreHorizontal className="size-4" />
                                    </DropdownMenuTrigger>
                                </Tooltip>
                                <DropdownMenuContent side="top" align="center" sideOffset={10} className="w-auto min-w-[220px]">
                                    <DropdownMenuItem
                                        className="whitespace-nowrap"
                                        disabled={!history.undo}
                                        onSelect={() => editor.chain().focus().undo().run()}
                                    >
                                        <Undo2 /><span>{__('Undo')}</span>
                                        <span className="ml-auto pl-4 text-[11px] text-label-3">Ctrl+Z</span>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem
                                        className="whitespace-nowrap"
                                        disabled={!history.redo}
                                        onSelect={() => editor.chain().focus().redo().run()}
                                    >
                                        <Redo2 /><span>{__('Redo')}</span>
                                        <span className="ml-auto pl-4 text-[11px] text-label-3">Ctrl+Y</span>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem
                                        className="whitespace-nowrap"
                                        onSelect={() => editor.chain().focus().setHorizontalRule().run()}
                                    >
                                        <Minus /><span>{__('Divider')}</span>
                                    </DropdownMenuItem>
                                    {dock.moreItems}
                                </DropdownMenuContent>
                            </DropdownMenu>

                            {/* 6. Comments bubble */}
                            {dock.onOpenComments && (
                                <Tooltip label={__('Comments')} side="top">
                                    <button
                                        type="button"
                                        aria-label={__('Comments')}
                                        data-testid="dock-comments"
                                        onMouseDown={(e) => e.preventDefault()}
                                        onClick={dock.onOpenComments}
                                        className={cn(
                                            'inline-flex h-8 min-w-8 items-center justify-center gap-1 rounded-lg px-2 text-label-2 transition-colors hover:bg-fill-1 hover:text-label-1',
                                            dock.commentsOpen && 'bg-primary/12 text-primary',
                                        )}
                                    >
                                        <MessageSquare className="size-4" />
                                        {dock.commentsCount > 0 && (
                                            <span className="text-[11px] font-semibold tabular-nums">{dock.commentsCount}</span>
                                        )}
                                    </button>
                                </Tooltip>
                            )}

                            {/* 7. Ask AI pill button */}
                            {dock.onToggleAi && (
                                <button
                                    type="button"
                                    data-testid="dock-ask-ai"
                                    onMouseDown={(e) => e.preventDefault()}
                                    onClick={dock.onToggleAi}
                                    className={cn(
                                        'ml-0.5 inline-flex h-8 items-center gap-1.5 whitespace-nowrap rounded-lg px-3 text-xs font-medium transition-colors',
                                        dock.aiOpen
                                            ? 'bg-primary text-[var(--ds-on-brand)] hover:bg-brand-emphasized'
                                            : 'bg-fill-2 text-label-1 hover:bg-fill-2-hover',
                                    )}
                                >
                                    <span>{__('Ask the AI')}</span>
                                </button>
                            )}
                        </div>
                    </div>
                )}
            </div>

            {/* In-place Atelier Visuel view switch (zero modal — TipTap stays mounted preserving cursor & scroll!) */}
            {visualStudio && (
                <VisualStudioView
                    workspaceId={workspaceId}
                    docKey={docKey}
                    mode="document"
                    isEditingExisting={Boolean(visualStudio.onSaveVisual)}
                    initialText={visualStudio.initialText || ''}
                    initialSpec={visualStudio.initialSpec || null}
                    autoGenerate={Boolean(visualStudio.autoGenerate)}
                    serverDocBoards={visualBoards}
                    onSaveDocBoards={onSaveVisualBoards}
                    onUploadImage={onUploadImage}
                    onClose={() => setVisualStudio(null)}
                    onInsert={({ spec: nextSpec }) => {
                        if (visualStudio.onSaveVisual) {
                            visualStudio.onSaveVisual(nextSpec);
                        } else {
                            const nodeJson = {
                                type: 'codeBlock',
                                attrs: { language: 'visual' },
                                content: [{ type: 'text', text: serializeVisualJson(nextSpec) }],
                            };
                            const pos = typeof visualStudio.insertPos === 'number'
                                ? Math.min(visualStudio.insertPos, editor.state.doc.content.size)
                                : editor.state.doc.content.size;
                            editor.chain().focus().insertContentAt(pos, [nodeJson, { type: 'paragraph' }]).run();
                        }
                        setVisualStudio(null);
                        toast.success(visualStudio.onSaveVisual ? __('Visual updated.') : __('Editable visual inserted into document.'));
                    }}
                />
            )}
        </>
    );
}

/**
 * On the right of the thread, as in Avatawork: the document Claude wrote, read
 * first, then « Modify » opens the block editor, « Save » makes a new version.
 * `target` is `{ kind: 'document', id }` or `{ kind: 'scenario' }`, whose page
 * is read from the scenario and whose gestures are read back at the save.
 * Nothing here validates nor films: those stay the cards of the conversation.
 */
export function Canvas({ workspace, thread, target, request, live, onSaved, onSwitchTarget, onVideoReady, onAddToCourse, onClose }) {
    const base = `/api/workspaces/${workspace.id}/conversations/${thread}`;
    const isVideo = target?.kind === 'video';
    const scenario = target?.kind === 'scenario';
    const [data, setData] = useState(null);
    const [videoMeta, setVideoMeta] = useState(null);
    const [shown, setShown] = useState(null);
    const [mode, setMode] = useState('read');
    const [draft, setDraft] = useState(null);
    const [saving, setSaving] = useState(false);
    const [deleteDocOpen, setDeleteDocOpen] = useState(false);
    const [deletingDoc, setDeletingDoc] = useState(false);
    const [zoom, setZoom] = useState(null);
    const [wide, setWide] = useState(false);
    const [width, setWidth] = useState(() => {
        try {
            return Number(localStorage.getItem(WIDTH_KEY)) || Math.min(680, Math.max(520, Math.round(window.innerWidth * 0.48)));
        } catch {
            return 640;
        }
    });
    const assist = useAssist(workspace, thread);
    // The scenario, or the steps of its video, which play in the video of the thread (retours d'essai du 10/11).
    const video = scenario && request?.video?.id && request.video.status === 'ready' ? request.video : null;
    const [pane, setPane] = useState(target?.view === 'video' ? 'video' : 'scenario');
    useEffect(() => {
        setPane(target?.view === 'video' ? 'video' : 'scenario');
    }, [target?.view, target?.stamp]);
    const showVideo = Boolean(video) && pane === 'video';
    // What the guide exports (retours du 10/11): the A4 guide at once, the rest once rendered.
    const [exports, setExports] = useState(null);
    const [render, setRender] = useState(null);
    useEffect(() => {
        setExports(null);
        setRender(null);
        if (!video) return;
        let alive = true;
        let timer;
        let failures = 0;
        const read = async () => {
            try {
                const { data } = await api('GET', `/api/workspaces/${workspace.id}/media/${video.id}`);
                if (!alive) return;
                failures = 0;
                setExports(data.presentation?.exports || null);
                setRender(data.presentation?.render);
                if (data.presentation?.render === 'pending') timer = setTimeout(read, 3000);
            } catch {
                if (alive && ++failures <= 5) timer = setTimeout(read, 5000);
            }
        };
        read();
        return () => { alive = false; clearTimeout(timer); };
    }, [workspace.id, video?.id, video?.render, target?.stamp]);

    const load = useCallback(async () => {
        if (isVideo) {
            return;
        }
        try {
            if (scenario) {
                const { data: versions } = await api('GET', `${base}/request/versions`);
                setData({ scenario: versions });
            } else if (target?.id) {
                const { data: doc } = await api('GET', `${base}/documents/${target.id}${shown ? `?version=${shown}` : ''}`);
                setData({ document: doc });
            }
        } catch (e) {
            toast.error(humanError(e));
        }
    }, [base, isVideo, scenario, target?.id, shown]);

    useEffect(() => {
        if (mode === 'edit' || saving || live || isVideo) return;
        window.addEventListener('online', load);
        return () => window.removeEventListener('online', load);
    }, [load, mode, saving, live, isVideo]);

    // Another document, a new version (Claude, the agent, another tab), or a new state: read again.
    useEffect(() => {
        setMode('read');
        setDraft(null);
    }, [target?.kind, target?.id]);
    useEffect(() => {
        setShown(null);
    }, [target?.kind, target?.id]);
    useEffect(() => {
        if (mode !== 'edit') {
            load();
        }
    }, [load, request?.version, request?.status, target?.stamp]); // eslint-disable-line react-hooks/exhaustive-deps

    // One shape for both kinds: what the page shows, which version, what can be done.
    const view = useMemo(() => {
        if (scenario) {
            const versions = data?.scenario || [];
            const current = versions.find((v) => v.current) || null;
            const version = versions.find((v) => v.number === shown) || current;
            if (!version) {
                return null;
            }
            const previewUrl = (n) => (version.previews?.includes(n) && request
                ? `/api/workspaces/${workspace.id}/training-requests/${request.id}/previews/${version.number}/${n}`
                : null);
            const latest = version.number === current?.number;
            return {
                title: __('Scenario of the tutorial'),
                number: version.number,
                latest,
                content: toMarkdown(version, previewUrl),
                version,
                versions: versions.map((v) => ({ number: v.number, source: sourceLabel(v.source), state: v.rehearsal, stateLabel: rehearsalLabel(v.rehearsal), current: v.current })),
                editable: latest && Boolean(request && CORRECTABLE.includes(request.status)),
                note: latest && request && !CORRECTABLE.includes(request.status)
                    ? (FINISHED.includes(request.status)
                        ? __('This request is over: its scenario stays to read.')
                        : __('The agent is working on the request: the scenario can be changed again once it is done.'))
                    : null,
            };
        }
        const doc = data?.document;
        if (!doc || doc.id !== target?.id) {
            return null;
        }
        return {
            title: doc.title,
            number: doc.version,
            latest: doc.version === doc.latest,
            content: doc.content,
            layout: doc.layout || 'document',
            versions: doc.versions.map((v) => ({ number: v.number, source: sourceLabel(v.source), state: null, stateLabel: '', current: v.number === doc.latest })),
            editable: doc.version === doc.latest,
            latestNumber: doc.latest,
            note: null,
        };
    }, [scenario, data, shown, request, workspace.id, target?.id]);

    // What Claude is writing, as it comes: the page fills while it writes.
    const writing = useMemo(() => {
        if (!live?.input) {
            return null;
        }
        if (live.name === 'update_scenario') {
            const input = live.input;
            return {
                title: __('Scenario of the tutorial'),
                content: toMarkdown({
                    introduction: typeof input.introduction === 'string' ? input.introduction : '',
                    conclusion: typeof input.conclusion === 'string' ? input.conclusion : '',
                    // A step is shown once its gesture is named.
                    etapes: (Array.isArray(input.steps) ? input.steps : []).filter((s) => s && typeof s.action === 'string'),
                }),
            };
        }
        return {
            title: typeof live.input.title === 'string' ? live.input.title : '',
            content: typeof live.input.content === 'string' ? live.input.content : '',
            layout: live.input.layout === 'slides' ? 'slides' : 'document',
        };
    }, [live]);

    // For the scenario, the button says when the save also rehearses.
    const gesturesChanged = useMemo(() => {
        if (!scenario || draft === null || !view?.version) {
            return false;
        }
        try {
            return !sameGestures(fromMarkdown(draft).etapes, view.version.etapes);
        } catch {
            return true;
        }
    }, [scenario, draft, view]);

    const save = async (content) => {
        setSaving(true);
        try {
            if (scenario) {
                let parsed;
                try {
                    parsed = fromMarkdown(content);
                } catch (e) {
                    if (e instanceof ScenarioError) {
                        toast.error(e.message);
                        return false;
                    }
                    throw e;
                }
                const current = data.scenario.find((v) => v.current);
                const { data: saved } = await api('PUT', `${base}/request/scenario`, { ...parsed, base: current.number });
                toast.success(saved.rehearsed
                    ? __('Version :n saved: the agent rehearses it.', { n: saved.request.version })
                    : __('Saved.'));
                onSaved?.(saved.request);
            } else {
                const { data: saved } = await api('PUT', `${base}/documents/${target.id}`, { content, base: view.latestNumber });
                toast.success(__('Version :n saved.', { n: saved.version }));
            }
            setShown(null);
            setDraft(null);
            setMode('read');
            await load();
            return true;
        } catch (e) {
            if (e.code === 'scenario_changed' || e.code === 'document_changed') {
                toast.error(__('The document changed meanwhile: here is the latest version.'));
                await load();
            } else {
                toast.error(humanError(e));
            }
            return false;
        } finally {
            setSaving(false);
        }
    };

    const leave = () => {
        if (mode !== 'edit') {
            return;
        }
        if (draft !== null && !window.confirm(__('Leave without saving your changes?'))) {
            return;
        }
        setMode('read');
        setDraft(null);
    };

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(stripSlideDeckBlock(view?.content || '').replace(PREVIEW_LINE, '').replace(/\n{3,}/g, '\n\n'));
            toast.success(__('Copied'));
        } catch {
            toast.error(__('The text could not be copied.'));
        }
    };
    const download = () => {
        const blob = new Blob([stripSlideDeckBlock(view?.content || '').replace(PREVIEW_LINE, '')], { type: 'text/markdown;charset=utf-8' });
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = `${(view?.title || 'document').replace(/[\\/:*?"<>|]+/g, ' ').trim()}.md`;
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    };

    // The panel is as wide as the creator drags it, while the thread always keeps room to read.
    const resize = (event) => {
        event.preventDefault();
        const aside = event.currentTarget.parentElement;
        const container = aside?.parentElement;
        const startX = event.clientX;
        const startW = aside ? aside.getBoundingClientRect().width : width;
        const prevCursor = document.body.style.cursor;
        const prevSelect = document.body.style.userSelect;
        document.body.style.cursor = 'col-resize';
        document.body.style.userSelect = 'none';
        const move = (e) => {
            const containerW = container ? container.clientWidth : (window.innerWidth - 240);
            const maxW = Math.min(960, Math.max(MIN_WIDTH, containerW - Math.max(MIN_CHAT, 400)));
            setWidth(Math.round(Math.max(MIN_WIDTH, Math.min(maxW, startW + (startX - e.clientX)))));
        };
        const up = () => {
            document.body.style.cursor = prevCursor;
            document.body.style.userSelect = prevSelect;
            window.removeEventListener('pointermove', move);
            window.removeEventListener('pointerup', up);
            window.removeEventListener('pointercancel', up);
            setWidth((w) => {
                try {
                    localStorage.setItem(WIDTH_KEY, String(w));
                } catch {
                    // A private window: the width is for this visit only.
                }
                return w;
            });
        };
        window.addEventListener('pointermove', move);
        window.addEventListener('pointerup', up);
        window.addEventListener('pointercancel', up);
    };

    const editing = !isVideo && mode === 'edit' && view;
    const activeExports = isVideo ? videoMeta?.exports : exports;
    const title = isVideo
        ? (videoMeta?.title || request?.video?.title || request?.prompt || 'Vidéo studio')
        : (writing?.title || view?.title || '');

    const videoBadge = isVideo && videoMeta?.status ? {
        ready: { dot: 'bg-success', label: 'Prête' },
        rendering: { spin: true, label: 'Rendu…' },
        // A film of the film studio, before it can be played.
        queued: { dot: 'bg-label-3', label: "En file d'attente" },
        scenario: { spin: true, label: 'Scénario…' },
        review: { dot: 'bg-primary', label: 'Scénario à valider' },
        making: { spin: true, label: 'Fabrication…' },
        drafting: { spin: true, label: 'Création…' },
        preview: { dot: 'bg-primary', label: 'Aperçus' },
        failed: { dot: 'bg-destructive', label: 'Échec' },
    }[videoMeta.status] : null;

    return (
        <aside
            className={cn(
                'fixed inset-0 z-40 flex w-full flex-col bg-surface md:relative md:inset-auto md:z-auto md:max-w-[calc(100%-360px)] md:border-l md:border-hairline',
                wide ? 'md:w-[min(72vw,1200px)]' : 'md:w-[var(--canvas-width)]',
            )}
            style={{ '--canvas-width': `${width}px` }}
            aria-label={__('Canvas')}
            data-testid="canvas"
        >
            <div
                role="separator"
                aria-orientation="vertical"
                aria-label={__('Resize the canvas')}
                onPointerDown={resize}
                className="group absolute inset-y-0 -left-1 z-10 hidden w-2 cursor-col-resize touch-none select-none items-center justify-center focus-visible:outline-none md:flex"
            >
                <span className="h-full w-0.5 rounded-full bg-transparent transition-colors duration-150 group-hover:bg-stroke group-active:bg-primary/60" />
            </div>

            {/* Its own container: what fits is shown, what does not folds under « … », so every action stays within reach at any width. */}
            <div className="@container flex h-12 shrink-0 items-center gap-2 border-b border-hairline px-3.5">
                {isVideo
                    ? <Film className="size-4 shrink-0 text-label-2" aria-hidden />
                    : <FileText className="size-4 shrink-0 text-label-2" aria-hidden />}
                <Tooltip label={title} side="bottom">
                    <p className="min-w-0 flex-1 truncate text-sm font-semibold text-label-1">{title}</p>
                </Tooltip>
                {videoBadge && (
                    <span className="inline-flex shrink-0 items-center gap-1.5 px-1 text-xs text-label-3">
                        {videoBadge.spin
                            ? <Loader2 className="size-3 animate-spin text-primary" />
                            : <span className={cn('size-1.5 rounded-full', videoBadge.dot)} />}
                        <span className="hidden @[380px]:inline">{videoBadge.label}</span>
                    </span>
                )}
                {isVideo && request?.id && (videoMeta?.downloadUrl || request?.video?.status === 'ready') && onAddToCourse && (
                    <button
                        type="button"
                        onClick={() => onAddToCourse({ requestId: request.id, title: request.video?.title || title })}
                        className="hidden h-8 shrink-0 items-center gap-1.5 rounded-lg border border-hairline bg-surface px-2.5 text-xs font-medium text-label-1 transition-colors duration-150 hover:bg-fill-1 @[640px]:inline-flex [&_svg]:size-3.5 [&_svg]:text-label-2"
                        data-testid="canvas-add-to-course-btn"
                    >
                        <GraduationCap />{__('Add to a course')}
                    </button>
                )}
                {isVideo && videoMeta?.downloadUrl && (
                    <a
                        href={videoMeta.downloadUrl}
                        download
                        className="hidden h-8 shrink-0 items-center gap-1.5 rounded-lg border border-hairline bg-surface px-2.5 text-xs font-medium text-label-2 transition-colors duration-150 hover:bg-fill-1 hover:text-label-1 @[640px]:inline-flex [&_svg]:size-3.5"
                        data-testid="canvas-download-mp4"
                    >
                        <Download />MP4
                    </a>
                )}
                {activeExports && !editing && (
                    <DropdownMenu modal={false}>
                        <DropdownMenuTrigger
                            className={cn('h-8 shrink-0 items-center gap-1.5 rounded-lg border border-hairline bg-surface px-2.5 text-xs font-medium text-label-2 transition-colors duration-150 hover:border-stroke hover:bg-fill-1 hover:text-label-1 data-[state=open]:bg-fill-1 data-[state=open]:text-label-1 [&_svg]:size-3.5', isVideo ? 'hidden @[640px]:inline-flex' : 'inline-flex')}
                            data-testid="canvas-export"
                        >
                            <Download />{__('Export')}<ChevronDown className="-mr-0.5 text-label-3" />
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" className="w-auto min-w-[min(296px,calc(100vw-2rem))]" data-testid="canvas-export-menu">
                            {[
                                ['guide', __('Written guide (PDF, A4)')],
                                ['slides', __('Slides (PDF, 16:9)')],
                                ['steps', __('Captures (PNG, zip)')],
                                ['clips', __('Animations (MP4, zip)')],
                            ].map(([key, label]) => (activeExports[key]
                                ? (
                                    <DropdownMenuItem key={key} asChild className="whitespace-nowrap">
                                        <a href={activeExports[key]} download>{label}</a>
                                    </DropdownMenuItem>
                                )
                                : (
                                    <DropdownMenuItem key={key} disabled className="gap-3 whitespace-nowrap">
                                        <span>{label}</span>
                                        <span className="ml-auto shrink-0 whitespace-nowrap rounded-md bg-fill-1 px-1.5 py-0.5 text-[11px] font-medium text-label-3">
                                            {(isVideo ? videoMeta?.render : render) === 'pending' ? __('Being prepared') : 'Indisponible'}
                                        </span>
                                    </DropdownMenuItem>
                                )))}
                        </DropdownMenuContent>
                    </DropdownMenu>
                )}
                {isVideo && (videoMeta?.downloadUrl || activeExports || (request?.id && request?.video?.status === 'ready' && onAddToCourse)) && (
                    <DropdownMenu modal={false}>
                        <DropdownMenuTrigger
                            aria-label={__('More actions')}
                            data-testid="canvas-more"
                            className="grid size-8 shrink-0 place-items-center rounded-lg text-label-2 transition-colors duration-150 hover:bg-fill-1 hover:text-label-1 data-[state=open]:bg-fill-1 @[640px]:hidden [&_svg]:size-4"
                        >
                            <MoreHorizontal />
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" className="w-auto min-w-56" data-testid="canvas-more-menu">
                            {request?.id && (videoMeta?.downloadUrl || request?.video?.status === 'ready') && onAddToCourse && (
                                <DropdownMenuItem onSelect={() => onAddToCourse({ requestId: request.id, title: request.video?.title || title })}>
                                    <GraduationCap />{__('Add to a course')}
                                </DropdownMenuItem>
                            )}
                            {videoMeta?.downloadUrl && (
                                <DropdownMenuItem asChild>
                                    <a href={videoMeta.downloadUrl} download><Download />Télécharger le MP4</a>
                                </DropdownMenuItem>
                            )}
                            {activeExports && !editing && [
                                ['guide', __('Written guide (PDF, A4)')],
                                ['slides', __('Slides (PDF, 16:9)')],
                                ['steps', __('Captures (PNG, zip)')],
                                ['clips', __('Animations (MP4, zip)')],
                            ].filter(([key]) => activeExports[key]).map(([key, label]) => (
                                <DropdownMenuItem key={key} asChild className="whitespace-nowrap">
                                    <a href={activeExports[key]} download>{label}</a>
                                </DropdownMenuItem>
                            ))}
                        </DropdownMenuContent>
                    </DropdownMenu>
                )}
                {editing && (
                    <Button size="sm" busy={saving} disabled={draft === null} onClick={() => save(draft)} data-testid="canvas-save">
                        {gesturesChanged ? <><Play />{__('Save and rehearse')}</> : <><Check />{__('Save')}</>}
                    </Button>
                )}
                {isVideo && (
                    <IconButton size="sm" label={wide ? __('Narrow the canvas') : __('Widen the canvas')} onClick={() => setWide((w) => !w)} className="hidden md:inline-flex">
                        {wide ? <Minimize2 /> : <Maximize2 />}
                    </IconButton>
                )}
                {!isVideo && view && !writing && (
                    <>
                        <IconButton size="sm" label={__('Copy the text')} onClick={copy} data-testid="canvas-copy-btn">
                            <Copy />
                        </IconButton>
                        <DropdownMenu modal={false}>
                            <DropdownMenuTrigger
                                aria-label={__('More actions')}
                                className="grid size-8 place-items-center rounded-lg text-label-2 transition-colors duration-150 hover:bg-fill-1 hover:text-label-1 data-[state=open]:bg-fill-1 [&_svg]:size-4"
                            >
                                <MoreHorizontal />
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end" className="w-56">
                                <DropdownMenuItem onSelect={copy}><Copy />{__('Copy the text')}</DropdownMenuItem>
                                <DropdownMenuItem onSelect={download}><Download />{__('Download (.md)')}</DropdownMenuItem>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem onSelect={() => setWide((w) => !w)} className="hidden md:flex">
                                    {wide ? <Minimize2 /> : <Maximize2 />}{wide ? __('Narrow the canvas') : __('Widen the canvas')}
                                </DropdownMenuItem>
                                {!scenario && target?.id && (
                                    <>
                                        <DropdownMenuSeparator />
                                        <DropdownMenuItem
                                            className="text-destructive focus:text-destructive"
                                            onSelect={() => setDeleteDocOpen(true)}
                                            data-testid="canvas-delete-doc"
                                        >
                                            <Trash2 />{__('Delete document')}
                                        </DropdownMenuItem>
                                    </>
                                )}
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </>
                )}
                <IconButton size="sm" label={__('Close the canvas')} onClick={onClose}><X /></IconButton>
            </div>

            {isVideo ? (
                <VideoCanvas
                    workspace={workspace}
                    mediaId={target.mediaId || request?.video?.id || null}
                    request={request}
                    draftingTool={target.drafting || null}
                    stamp={target.stamp}
                    onSwitchScenario={request?.version ? () => onSwitchTarget?.({ kind: 'scenario', stamp: Date.now() }) : null}
                    onZoom={setZoom}
                    onVideoReady={onVideoReady}
                    onMeta={setVideoMeta}
                />
            ) : (
                <>
                    {/* What is shown, and what is done with it: read the version, or modify it. */}
                    {!writing && view && (
                        <div className="flex min-h-10 shrink-0 flex-wrap items-center gap-2 border-b border-hairline px-3.5 py-1.5" data-testid="canvas-doc-toolbar">
                            {video && !editing && (
                                <div className="inline-flex h-7 items-center gap-0.5 rounded-lg bg-fill-1/80 p-0.5 text-xs font-medium" role="group" aria-label={__('View')}>
                                    {onSwitchTarget && (
                                        <button
                                            type="button"
                                            onClick={() => onSwitchTarget({ kind: 'video', mediaId: video.id, stamp: Date.now() })}
                                            data-testid="canvas-pane-open-video"
                                            className="inline-flex h-6 items-center gap-1.5 rounded-md px-2.5 text-label-2 transition-colors duration-150 hover:text-label-1 [&_svg]:size-3.5"
                                        >
                                            <Film />Vidéo
                                        </button>
                                    )}
                                    {[['scenario', FileText, __('Scenario')], ['video', ListVideo, __('Steps')]].map(([key, Icon, label]) => (
                                        <button
                                            key={key}
                                            type="button"
                                            aria-pressed={pane === key}
                                            onClick={() => setPane(key)}
                                            data-testid={`canvas-pane-${key}`}
                                            className={cn(
                                                'inline-flex h-6 items-center gap-1.5 rounded-md px-2.5 transition-colors duration-150 [&_svg]:size-3.5',
                                                pane === key ? 'bg-surface-2 text-label-1 shadow-[var(--ds-shadow-tile)]' : 'text-label-2 hover:text-label-1',
                                            )}
                                        >
                                            <Icon />{label}
                                        </button>
                                    ))}
                                </div>
                            )}
                            {!editing && !showVideo && <VersionPicker versions={view.versions} shown={view.number} onShow={setShown} />}
                            {!showVideo && <div className="inline-flex h-7 items-center gap-0.5 rounded-lg bg-fill-1/80 p-0.5 text-xs font-medium" role="group" aria-label={__('Display')}>
                                {[['read', BookOpen, __('Reading')], ['edit', Pencil, __('Modify')]].map(([key, Icon, label]) => {
                                    const locked = key === 'edit' && !view.editable;
                                    return (
                                        <Tooltip key={key} label={locked ? (view.note || __('An earlier version, read only.')) : null} side="bottom">
                                            <button
                                                type="button"
                                                aria-pressed={mode === key}
                                                disabled={locked}
                                                onClick={() => (key === 'edit' ? setMode('edit') : leave())}
                                                data-testid={key === 'edit' ? 'canvas-edit' : 'canvas-read'}
                                                className={cn(
                                                    'inline-flex h-6 items-center gap-1.5 rounded-md px-2.5 transition-colors duration-150 disabled:cursor-not-allowed disabled:opacity-40 [&_svg]:size-3.5',
                                                    mode === key ? 'bg-surface-2 text-label-1 shadow-[var(--ds-shadow-tile)]' : 'text-label-2 enabled:hover:text-label-1',
                                                )}
                                            >
                                                <Icon />{label}
                                            </button>
                                        </Tooltip>
                                    );
                                })}
                            </div>}
                            {editing
                                ? <span className="ml-auto text-xs text-label-3">{draft === null ? __('No change yet.') : __('Changes not saved.')}</span>
                                : view.note && <span className="ml-auto text-xs text-label-3">{view.note}</span>}
                        </div>
                    )}

                    {writing ? (
                        <>
                            <p className="mx-4 mt-3 flex items-center gap-2 rounded-xl border border-hairline bg-surface-2/60 px-3.5 py-2 text-xs font-medium text-label-2" role="status" data-testid="canvas-writing">
                                <Loader2 className="size-3.5 animate-spin text-primary" />
                                {__('The assistant is writing…')}
                            </p>
                            <div className="min-h-0 flex-1 overflow-y-auto overflow-x-hidden">
                                <Page content={writing.content} />
                            </div>
                        </>
                    ) : !view ? (
                        <div className="flex flex-1 flex-col items-center justify-center gap-3 p-8 text-center" data-testid="canvas-empty">
                            {data === null && (scenario || target?.id) ? (
                                <Loader2 className="size-5 animate-spin text-label-3" />
                            ) : (
                                <>
                                    <span className="grid size-11 place-items-center rounded-2xl border border-hairline bg-surface-2/70 text-label-3">
                                        <FileText className="size-5" aria-hidden />
                                    </span>
                                    <p className="max-w-xs text-sm text-label-2">
                                        {__('The documents the assistant writes show here.')}
                                    </p>
                                </>
                            )}
                        </div>
                    ) : showVideo ? (
                        <div className="min-h-0 flex-1 overflow-y-auto overflow-x-hidden p-4" data-testid="canvas-video">
                            <Suspense fallback={<Loader2 className="mx-auto size-5 animate-spin text-label-3" />}>
                                <VideoSteps workspace={workspace} mediaId={video.id} />
                            </Suspense>
                        </div>
                    ) : editing ? (
                        <DocumentEditor
                            key={`${target.kind}-${target.id}-${view.number}`}
                            workspaceId={workspace.id}
                            docKey={`conv:${target.id}`}
                            content={refreshDeckMarkdown(view.content)}
                            onChange={setDraft}
                            assist={assist}
                            scenario={scenario}
                        />
                    ) : (
                        <>
                            {!view.latest && (
                                <div className="mx-4 mt-3 flex flex-wrap items-center gap-3 rounded-xl border border-hairline bg-surface-2/60 px-3.5 py-2.5 text-xs text-label-2">
                                    <History className="size-4 shrink-0 text-label-3" />
                                    <span className="flex-1">{__('You are reading version :n, an earlier one: it cannot be changed.', { n: view.number })}</span>
                                    <Button size="sm" variant="outline" disabled={saving || (scenario && !(request && CORRECTABLE.includes(request.status)))} onClick={() => save(view.content)}>
                                        {__('Start again from this version')}
                                    </Button>
                                </div>
                            )}
                            <div className="min-h-0 flex-1 overflow-y-auto overflow-x-hidden">
                                <Page content={refreshDeckMarkdown(view.content)} onZoom={setZoom} />
                            </div>
                        </>
                    )}
                </>
            )}

            {zoom && (
                <button type="button" className="fixed inset-0 z-50 grid place-items-center bg-[var(--ds-scrim)] p-6" onClick={() => setZoom(null)} aria-label={__('Close')}>
                    <img src={zoom} alt="" className="max-h-full max-w-full rounded-lg" />
                </button>
            )}

            <Dialog open={deleteDocOpen} onOpenChange={(v) => !v && setDeleteDocOpen(false)}>
                <DialogContent
                    title={__('Delete « :name »?', { name: view?.title || __('Document') })}
                    description={__('This document and all of its versions will be permanently deleted from this conversation.')}
                    className="max-w-md"
                >
                    <div className="flex flex-col-reverse gap-2 pt-1 sm:flex-row sm:justify-end">
                        <Button type="button" variant="outline" disabled={deletingDoc} onClick={() => setDeleteDocOpen(false)}>
                            {__('Cancel')}
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            busy={deletingDoc}
                            data-testid="canvas-delete-doc-confirm"
                            onClick={async () => {
                                if (!target?.id || deletingDoc) return;
                                setDeletingDoc(true);
                                try {
                                    await api('DELETE', `${base}/documents/${target.id}`);
                                    toast.success(__('Document deleted.'));
                                    setDeleteDocOpen(false);
                                    onClose?.();
                                } catch (err) {
                                    toast.error(humanError(err));
                                } finally {
                                    setDeletingDoc(false);
                                }
                            }}
                        >
                            {!deletingDoc && <Trash2 />}
                            {__('Delete')}
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>
        </aside>
    );
}
