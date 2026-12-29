/** The editor of a document, and the same page read only. What it needs from the project comes by its properties and by `host.js`. */
import { useCallback, useEffect, useRef, useState } from 'react';
import { EditorContent, useEditor, useEditorState } from '@tiptap/react';
import { Placeholder } from '@tiptap/extensions';
import { IconPhoto as ImageIcon, IconChecklist as ListChecks, IconMessage as MessageSquare, IconMinus as Minus, IconDots as MoreHorizontal, IconArrowForwardUp as Redo2, IconSparkles as Sparkles, IconTable as TableIcon, IconTypography as Type, IconArrowBackUp as Undo2, IconBolt as Zap } from '@tabler/icons-react';
import { toast } from 'sonner';
import { OUTSIDE_IMAGE } from '../base/safe-urls';
import { __ } from '../base/translate';
import { cn, keysOf } from '../product/lib/ui.js';
import { Keys } from '../product/ui/keys';
import { IconButton } from '../product/ui/icon-button';
import { Tooltip } from '../product/ui/tooltip';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '../product/ui/dropdown-menu';
import { CommentMarks, commentMarksKey } from './comment-marks.js';
import { markdown, wordExtensions } from './extensions.js';
import { host } from './host.js';
import { BLOCKS, BlockHandle, BubbleBar, RoleMention, SlashCommand } from './menus.jsx';
import { VisualCodeBlock } from './visuals/visual-code-block.jsx';
import { VisualNode } from './visuals/visual-node.jsx';
import { pictureInDrawing } from './shared-pictures.js';
import { VisualStudioView } from './visuals/VisualStudioView.jsx';
import { serializeVisualJson } from './visuals/visual-spec.js';

const md = markdown();
const IMAGES = 'image/png,image/jpeg,image/webp,image/gif';

/**
 * The page of a document: the block editor itself, read only, so that what
 * is read is laid out exactly as what is edited (the founder, 08/11).
 */
export function DocumentView({ content, onZoom, onQuoteToChat = null }) {
    const wrapRef = useRef(null);
    const [selPop, setSelPop] = useState(null);
    const editor = useEditor({
        extensions: [...wordExtensions({ codeBlock: false }), VisualCodeBlock],
        content: md.parse((content || '').replace(OUTSIDE_IMAGE, '')),
        editable: false,
        immediatelyRender: true,
        editorProps: { attributes: { class: 'prose-thread canvas-doc py-5 px-5 outline-none sm:py-6 sm:pl-[68px] sm:pr-8', 'data-testid': 'canvas-page' } },
    });
    useEffect(() => {
        if (editor && !editor.isDestroyed) {
            editor.commands.setContent(md.parse((content || '').replace(OUTSIDE_IMAGE, '')), { emitUpdate: false });
        }
    }, [editor, content]);

    useEffect(() => {
        if (!onQuoteToChat) return undefined;
        const readSel = () => {
            const sel = window.getSelection();
            if (!sel || sel.isCollapsed || sel.rangeCount === 0) {
                setSelPop(null);
                return;
            }
            const raw = sel.toString().replace(/\s+/g, ' ').trim();
            if (raw.length < 3) {
                setSelPop(null);
                return;
            }
            const range = sel.getRangeAt(0);
            const common = range.commonAncestorContainer;
            const node = common.nodeType === 1 ? common : common.parentElement;
            if (!node || !wrapRef.current?.contains(node)) {
                setSelPop(null);
                return;
            }
            const rect = range.getBoundingClientRect();
            if (!rect || (rect.width === 0 && rect.height === 0)) {
                setSelPop(null);
                return;
            }
            const x = Math.min(window.innerWidth - 96, Math.max(96, rect.left + rect.width / 2));
            const y = Math.max(56, rect.top - 8);
            setSelPop({ text: raw.slice(0, 320), x, y });
        };
        const onUp = () => window.requestAnimationFrame(readSel);
        const onClear = () => {
            const sel = window.getSelection();
            if (!sel || sel.isCollapsed) setSelPop(null);
        };
        document.addEventListener('mouseup', onUp);
        document.addEventListener('keyup', onUp);
        document.addEventListener('selectionchange', onClear);
        return () => {
            document.removeEventListener('mouseup', onUp);
            document.removeEventListener('keyup', onUp);
            document.removeEventListener('selectionchange', onClear);
        };
    }, [onQuoteToChat]);

    return (
        <div ref={wrapRef} onClick={(e) => e.target.tagName === 'IMG' && onZoom?.(e.target.getAttribute('src'))}>
            {editor && <EditorContent editor={editor} />}
            {selPop && onQuoteToChat && (
                <div
                    role="toolbar"
                    aria-label="Retoucher le passage sélectionné"
                    data-testid="canvas-highlight-prompt"
                    style={{ left: `${selPop.x}px`, top: `${selPop.y}px` }}
                    className="ds-pop fixed z-50 -translate-x-1/2 -translate-y-full rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] p-1.5 shadow-[var(--ds-shadow-popover)]"
                >
                    <button
                        type="button"
                        onMouseDown={(e) => e.preventDefault()}
                        onClick={() => {
                            const quoted = selPop.text;
                            setSelPop(null);
                            window.getSelection()?.removeAllRanges();
                            onQuoteToChat(quoted);
                        }}
                        data-testid="canvas-highlight-prompt-btn"
                        className="inline-flex hit h-7 items-center gap-1.5 whitespace-nowrap rounded-[var(--ds-radius-base)] px-2.5 text-[13px] font-medium text-[var(--ds-text-primary)] transition-colors hover:bg-[var(--ds-fill-ghost-selected)]"
                    >
                        <Sparkles stroke={1.5} className="size-3.5 text-[var(--ds-brand)]" aria-hidden="true" />
                        <span>Retoucher dans le fil</span>
                    </button>
                </div>
            )}
        </div>
    );
}

/** The block editor on a Markdown document, as « Modify » opens it in Avatawork's canvas. */
export function DocumentEditor({
    content,
    onChange, // (markdown, changed): false when the text is still the one that was opened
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
    // A document written by several people (shared-document.jsx): its extensions, which hold the text. `content`, `onChange`
    // and Markdown are then left aside, and `onReady(editor)` gives the project the editor.
    shared = null,
    editable = true,
    onReady = null,
}) {
    const opened = useRef(null);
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
    const uploadRef = useRef(onUploadImage);
    uploadRef.current = onUploadImage;
    const picker = useRef(null);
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

    /** Pictures chosen, pasted or dropped: sent to the project, then written where the cursor was, wherever that has moved. */
    const insertImages = async (ed, files, at = ed.state.selection.to) => {
        let pos = at;
        const follow = ({ transaction }) => { pos = transaction.mapping.map(pos); };
        ed.on('transaction', follow);
        try {
            for (const file of files) {
                const src = await uploadRef.current(file);
                if (src && !ed.isDestroyed && ed.isEditable) ed.chain().insertContentAt(pos, { type: 'image', attrs: { src, alt: file.name.replace(/\.\w+$/, '') } }).run();
            }
        } catch (error) {
            toast.error(host.errorMessage(error));
        } finally {
            ed.off('transaction', follow);
        }
    };
    const pictures = (data) => (shared && uploadRef.current ? [...(data?.files || [])].filter((file) => IMAGES.includes(file.type) && file.type) : []);

    const openVisualRef = useRef(openVisualGenerator);
    openVisualRef.current = openVisualGenerator;

    const editorRef = useRef(null);
    const editor = useEditor({
        editable,
        extensions: [
            ...(shared || wordExtensions({ codeBlock: false })),
            (shared ? VisualNode : VisualCodeBlock).configure({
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
                    // A shared document whose project takes no picture is only made of words.
                    ...(shared && !uploadRef.current ? [] : [{
                        key: 'visual-diagram',
                        group: __('Visuals'),
                        label: host.generateVisual || !shared ? __('AI Visual diagram') : __('Visual diagram'),
                        description: __('Turn text into a hand-drawn or vector diagram'),
                        keywords: 'visual visuel schema diagramme napkin croquis mindmap workflow',
                        icon: Zap,
                        accent: true,
                        testId: 'slash-visual-diagram',
                        run: (ed, range) => {
                            if (range) ed.chain().focus().deleteRange(range).run();
                            openVisualRef.current({ insertPos: ed.state.selection.to });
                        },
                    }]),
                    ...(shared && uploadRef.current ? [{
                        key: 'image', group: __('Visuals'), label: __('Image'), keywords: 'image photo picture', icon: ImageIcon,
                        run: (ed, range) => {
                            if (range) ed.chain().focus().deleteRange(range).run();
                            picker.current?.click();
                        },
                    }] : []),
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
        ...(shared ? {} : { content: md.parse((content || '').replace(OUTSIDE_IMAGE, '')) }),
        immediatelyRender: true,
        autofocus,
        editorProps: {
            attributes: { class: cn('prose-thread canvas-doc py-5 pl-16 pr-5 outline-none sm:py-6 sm:pl-[68px] sm:pr-8', pageFooter ? 'min-h-[84px]' : 'min-h-full', dock && !pageFooter && 'pb-24'), 'data-testid': 'canvas-editor' },
            handlePaste: (view, event) => {
                const files = pictures(event.clipboardData);
                if (files.length) insertImages(editorRef.current, files);
                return files.length > 0;
            },
            handleDrop: (view, event) => {
                const files = pictures(event.dataTransfer);
                if (files.length) {
                    event.preventDefault();
                    insertImages(editorRef.current, files, view.posAtCoords({ left: event.clientX, top: event.clientY })?.pos);
                }
                return files.length > 0;
            },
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
            editorRef.current = e;
            e.storage.parseMarkdown = (raw) => md.parse((raw || '').replace(OUTSIDE_IMAGE, ''));
            onReady?.(e);
            if (shared) return;
            opened.current ??= md.serialize(e.getJSON());
        },
        onUpdate: ({ editor: e }) => {
            if (shared) return;
            const next = md.serialize(e.getJSON());
            // Opening the page already updates it once, before anyone typed.
            opened.current ??= next;
            change.current(next, next !== opened.current);
        },
    }, shared ? [shared] : []);
    useEffect(() => {
        if (editor && !editor.isDestroyed && editor.isEditable !== editable) editor.setEditable(editable);
    }, [editor, editable]);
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
            {!hideTopBar && editable && !visualStudio && (
                <div className="shrink-0 border-b border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]/35">
                    <div className={cn('flex h-10 items-center gap-1 px-4', pageClassName && cn(pageClassName, 'pl-16 pr-5 sm:pl-[68px] sm:pr-8'))}>
                        <IconButton size="sm" label={__('Undo')} disabled={!history.undo} onClick={() => editor.chain().focus().undo().run()}><Undo2 /></IconButton>
                        <IconButton size="sm" label={__('Redo')} disabled={!history.redo} onClick={() => editor.chain().focus().redo().run()}><Redo2 /></IconButton>
                        <span className="ml-2 min-w-0 truncate text-xs text-[var(--ds-text-muted)]">{assist ? __('Type / for a block, select text to ask the AI.') : __('Type / for a block, select text to format it.')}</span>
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
                    if (!own && editor.isEditable) {
                        e.preventDefault();
                        editor.commands.focus('end');
                    }
                }}
            >
                <div className={cn('relative min-h-full', !editable && 'max-sm:[&_.canvas-doc]:pl-5 max-sm:[&>[data-page-footer]]:pl-5', pageClassName)} style={pageStyle}>
                    {pageHeader}
                    {!visualStudio && editable && (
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
                    {pageFooter && <div data-page-footer className="pl-16 pr-5 sm:pl-[68px] sm:pr-8">{pageFooter}</div>}
                </div>

                {/* Claude-Docs-style centered floating bottom dock (exact 7-item cadence: TT · Table · Image · Checklist · More · Comment · Ask AI) */}
                {dock && editable && (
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
                                        className="grid hit size-8 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)] data-[state=open]:text-[var(--ds-text-primary)]"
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
                                    className="grid hit size-8 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                >
                                    <TableIcon className="size-4" />
                                </button>
                            </Tooltip>

                            {/* 3. Insert Image / Screenshot */}
                            {(dock.onInsertImage || (shared && onUploadImage)) && (
                                <Tooltip label={shared ? __('Image') : __('Insert screenshot')} side="top">
                                    <button
                                        type="button"
                                        aria-label={shared ? __('Image') : __('Insert screenshot')}
                                        data-testid="dock-insert-image"
                                        onMouseDown={(e) => e.preventDefault()}
                                        onClick={dock.onInsertImage || (() => picker.current?.click())}
                                        className="grid hit size-8 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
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
                                    className="grid hit size-8 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                >
                                    <ListChecks className="size-4" />
                                </button>
                            </Tooltip>

                            {/* 4b. Generate Napkin-style AI Visual */}
                            {(!shared || onUploadImage) && (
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
                                        className="grid hit size-8 place-items-center rounded-lg text-[var(--ds-brand)] transition-colors hover:bg-[var(--ds-tint-orange-bg)]"
                                    >
                                        <Zap className="size-4 fill-current" />
                                    </button>
                                </Tooltip>
                            )}

                            {/* 5. More actions (...) — Undo, Redo, Divider + optional extra menu items */}
                            <DropdownMenu modal={false}>
                                <Tooltip label={__('More actions')} side="top">
                                    <DropdownMenuTrigger
                                        aria-label={__('More actions')}
                                        data-testid="dock-more"
                                        onMouseDown={(e) => e.preventDefault()}
                                        className="grid hit size-8 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)] data-[state=open]:text-[var(--ds-text-primary)]"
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
                                        <Keys keys={keysOf('Ctrl', 'Z')} className="ml-auto pl-4 text-[var(--ds-text-muted)]" />
                                    </DropdownMenuItem>
                                    <DropdownMenuItem
                                        className="whitespace-nowrap"
                                        disabled={!history.redo}
                                        onSelect={() => editor.chain().focus().redo().run()}
                                    >
                                        <Redo2 /><span>{__('Redo')}</span>
                                        <Keys keys={keysOf('Ctrl', 'Y')} className="ml-auto pl-4 text-[var(--ds-text-muted)]" />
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
                                            'inline-flex hit h-8 min-w-8 items-center justify-center gap-1 rounded-lg px-2 text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                            dock.commentsOpen && 'bg-[var(--ds-brand)]/12 text-[var(--ds-brand)]',
                                        )}
                                    >
                                        <MessageSquare className="size-4" />
                                        {dock.commentsCount > 0 && (
                                            <span className="text-[12px] font-semibold tabular-nums">{dock.commentsCount}</span>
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
                                        'ml-0.5 inline-flex hit h-8 items-center gap-1.5 whitespace-nowrap rounded-lg px-3 text-xs font-medium transition-colors',
                                        dock.aiOpen
                                            ? 'bg-[var(--ds-brand)] text-[var(--ds-on-brand)] hover:bg-[var(--ds-brand-emphasized)]'
                                            : 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)] hover:bg-[var(--ds-fill-ghost-selected)]',
                                    )}
                                >
                                    <span>{__('Ask the AI')}</span>
                                </button>
                            )}
                        </div>
                    </div>
                )}
            </div>

            {shared && onUploadImage && (
                <input
                    ref={picker}
                    type="file"
                    accept={IMAGES}
                    multiple
                    className="hidden"
                    data-testid="document-image-input"
                    onChange={(e) => {
                        insertImages(editor, [...e.target.files]);
                        e.target.value = '';
                    }}
                />
            )}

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
                    onUploadImage={shared ? pictureInDrawing : onUploadImage}
                    onClose={() => setVisualStudio(null)}
                    onInsert={({ spec: nextSpec }) => {
                        if (visualStudio.onSaveVisual) {
                            visualStudio.onSaveVisual(nextSpec);
                        } else {
                            const nodeJson = shared ? { type: 'visual', attrs: { spec: serializeVisualJson(nextSpec) } } : {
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
