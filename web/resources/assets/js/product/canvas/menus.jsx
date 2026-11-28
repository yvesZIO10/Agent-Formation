import { forwardRef, useEffect, useImperativeHandle, useLayoutEffect, useRef, useState } from 'react';
import { Extension } from '@tiptap/core';
import { ReactRenderer } from '@tiptap/react';
import { BubbleMenu } from '@tiptap/react/menus';
import DragHandle from '@tiptap/extension-drag-handle-react';
import Suggestion from '@tiptap/suggestion';
import { TextSelection } from '@tiptap/pm/state';
import { ArrowDown, ArrowUp, Bold, Check, ChevronDown, ChevronRight, Code, Copy, CornerDownRight, Feather, GripVertical, Languages, Loader2, RotateCcw, Sparkles, TextQuote, X, Heading1, Heading2, Heading3, Highlighter, Italic, Link, List, ListChecks, ListOrdered, MousePointerClick, Minus, Quote, Strikethrough, Trash2, Type, Underline, SquareCode, Repeat, Table } from 'lucide-react';
import { __ } from '../../base/translate';
import { markdownToHtml } from '../../base/markdown';
import { cn } from '../lib';
import { Button } from '../ui/button';
import { computePopdownPlacement } from '../ui/popdown';
import { Tooltip } from '../ui/tooltip';
import { markdown } from './extensions.js';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuSub, DropdownMenuSubContent, DropdownMenuSubTrigger, DropdownMenuTrigger } from '../ui/dropdown-menu';

/** The blocks a text turns into: those of Avatawork's block editor (block-editor-chrome.js, blockKinds). */
export const BLOCKS = () => [
    { key: 'paragraph', icon: Type, label: __('Text'), apply: (chain) => chain.setParagraph() },
    { key: 'h1', icon: Heading1, label: __('Heading 1'), apply: (chain) => chain.setHeading({ level: 1 }) },
    { key: 'h2', icon: Heading2, label: __('Heading 2'), apply: (chain) => chain.setHeading({ level: 2 }) },
    { key: 'h3', icon: Heading3, label: __('Heading 3'), apply: (chain) => chain.setHeading({ level: 3 }) },
    { key: 'bullet', icon: List, label: __('Bulleted list'), apply: (chain) => chain.toggleBulletList() },
    { key: 'ordered', icon: ListOrdered, label: __('Numbered list'), apply: (chain) => chain.toggleOrderedList() },
    { key: 'task', icon: ListChecks, label: __('Checklist'), apply: (chain) => chain.toggleTaskList() },
    { key: 'quote', icon: Quote, label: __('Quote'), apply: (chain) => chain.toggleBlockquote() },
    { key: 'code', icon: SquareCode, label: __('Code'), apply: (chain) => chain.toggleCodeBlock() },
];

/** A step of the scenario, written the fixed way the platform reads back: the cursor lands on its target. */
export function insertEtape(editor, range = null) {
    const chain = editor.chain().focus();
    if (range) {
        chain.deleteRange(range);
    }
    chain.setHeading({ level: 2 }).insertContent('Étape · Clic sur « »').run();
    const { from } = editor.state.selection;
    editor.commands.setTextSelection(from - 2);
}

const INSERTS = () => [
    { key: 'etape', icon: MousePointerClick, label: __('Step of the scenario'), run: (editor, range) => insertEtape(editor, range) },
    { key: 'divider', icon: Minus, label: __('Divider'), run: (editor, range) => editor.chain().focus().deleteRange(range).setHorizontalRule().run() },
    { key: 'table', icon: Table, label: __('Table'), run: (editor, range) => editor.chain().focus().deleteRange(range).insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run() },
];

function slashItems(query, scenario) {
    const q = query.trim().toLowerCase();
    const items = [
        ...BLOCKS().map((b) => ({ ...b, run: (editor, range) => b.apply(editor.chain().focus().deleteRange(range)).run() })),
        ...INSERTS().filter((i) => scenario || i.key !== 'etape'),
    ];
    return q ? items.filter((i) => i.label.toLowerCase().includes(q)) : items;
}

/** The list under a "/": arrows to move, Enter to choose, Escape to leave the text as it is. */
const SlashList = forwardRef(function SlashList({ items, command, maxHeight = 320, origin = 'top left' }, ref) {
    const [active, setActive] = useState(0);
    const listRef = useRef(null);
    useEffect(() => setActive(0), [items]);

    useEffect(() => {
        const el = listRef.current?.querySelector(`[data-slash-idx="${active}"]`);
        el?.scrollIntoView?.({ block: 'nearest' });
    }, [active]);

    useImperativeHandle(ref, () => ({
        onKeyDown: ({ event }) => {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                event.stopPropagation();
                const step = event.key === 'ArrowDown' ? 1 : -1;
                setActive((i) => (i + step + items.length) % Math.max(items.length, 1));
                return true;
            }
            if (event.key === 'Enter' && items[active]) {
                event.preventDefault();
                event.stopPropagation();
                command(items[active]);
                return true;
            }
            return false;
        },
    }), [items, active, command]);

    if (!items.length) {
        return null;
    }
    return (
        <div
            ref={listRef}
            className="motion-menu chat-scroll scroll-rounded w-60 overflow-y-auto rounded-xl bg-surface p-1 shadow-float ring-1 ring-stroke"
            style={{ maxHeight, transformOrigin: origin }}
            data-state="open"
            role="listbox"
            data-testid="slash-menu"
        >
            {items.map((item, index) => (
                <button
                    key={item.key}
                    type="button"
                    role="option"
                    data-slash-idx={index}
                    aria-selected={index === active}
                    onMouseEnter={() => setActive(index)}
                    onMouseDown={(e) => {
                        e.preventDefault();
                        e.stopPropagation();
                        command(item);
                    }}
                    className={cn('flex h-9 w-full items-center gap-2 rounded-md px-2 text-left text-sm text-label-1 transition-colors', index === active && 'bg-fill-1')}
                >
                    <item.icon className="size-4 shrink-0 text-label-2" />
                    <span className="truncate">{item.label}</span>
                </button>
            ))}
        </div>
    );
});

/** "/" opens the blocks, as in Avatawork's editor and in the composer, flipping automatically above/below. */
export const SlashCommand = Extension.create({
    name: 'slashCommand',

    addOptions() {
        // In the scenario, « Step » writes a step heading the platform reads back.
        return { scenario: false };
    },

    addProseMirrorPlugins() {
        return [Suggestion({
            editor: this.editor,
            char: '/',
            items: ({ query }) => slashItems(query, this.options.scenario),
            command: ({ editor, range, props }) => props.run(editor, range),
            render: () => {
                let renderer = null;
                let lastProps = null;
                let raf = 0;

                const place = (props) => {
                    if (props) {
                        lastProps = props;
                    }
                    if (!renderer || !lastProps) {
                        return;
                    }
                    const box = lastProps.clientRect?.();
                    if (!box) {
                        return;
                    }
                    const menu = renderer.element.firstElementChild;
                    const width = menu?.offsetWidth || 240;
                    // Measure the natural desired height (each item is 36px + 8px padding) capped at 320px.
                    const estimated = Math.min(320, Math.max(44, (lastProps.items?.length || 1) * 36 + 8));
                    const height = menu ? Math.min(320, menu.scrollHeight || estimated) : estimated;
                    const pos = computePopdownPlacement(box, { width, height, maxHeight: 320, preferredSide: 'bottom' });
                    renderer.updateProps({ ...lastProps, maxHeight: pos.maxHeight, origin: pos.origin });
                    Object.assign(renderer.element.style, {
                        position: 'fixed',
                        left: `${pos.left}px`,
                        top: `${pos.top}px`,
                        zIndex: '70',
                        pointerEvents: 'auto',
                    });
                };

                const schedulePlace = (props) => {
                    if (props) {
                        lastProps = props;
                    }
                    place();
                    cancelAnimationFrame(raf);
                    raf = requestAnimationFrame(() => place());
                };

                const onViewportChange = () => place();

                const cleanup = () => {
                    cancelAnimationFrame(raf);
                    window.removeEventListener('scroll', onViewportChange, true);
                    window.removeEventListener('resize', onViewportChange);
                    renderer?.destroy();
                    renderer?.element.remove();
                    renderer = null;
                    lastProps = null;
                };

                return {
                    onStart: (props) => {
                        renderer = new ReactRenderer(SlashList, { props, editor: props.editor });
                        renderer.element.style.position = 'fixed';
                        renderer.element.style.zIndex = '70';
                        renderer.element.style.pointerEvents = 'auto';
                        document.body.appendChild(renderer.element);
                        window.addEventListener('scroll', onViewportChange, true);
                        window.addEventListener('resize', onViewportChange);
                        schedulePlace(props);
                    },
                    onUpdate: (props) => {
                        renderer?.updateProps(props);
                        schedulePlace(props);
                    },
                    onKeyDown: (props) => {
                        if (props.event.key === 'Escape') {
                            cleanup();
                            return true;
                        }
                        return renderer?.ref?.onKeyDown(props) ?? false;
                    },
                    onExit: cleanup,
                };
            },
        })];
    },
});

function MarkButton({ editor, mark, icon: Icon, label, onClick }) {
    return (
        <Tooltip label={label} side="top">
            <button
                type="button"
                aria-label={label}
                aria-pressed={editor.isActive(mark)}
                onMouseDown={(e) => e.preventDefault()}
                onClick={onClick}
                className={cn('grid size-8 place-items-center rounded-md text-label-2 hover:bg-fill-1 hover:text-label-1', editor.isActive(mark) && 'bg-fill-2 text-label-1')}
            >
                <Icon className="size-4" />
            </button>
        </Tooltip>
    );
}

/** « Ask the AI », as in the editor of Avatawork (EDITOR_AI_ACTIONS). */
const AI_ACTIONS = () => [
    { id: 'improve', icon: Sparkles, label: __('Improve writing') },
    { id: 'longer', icon: TextQuote, label: __('Make longer') },
    { id: 'shorter', icon: Type, label: __('Make shorter') },
    { id: 'fix', icon: Check, label: __('Fix spelling & grammar') },
    { id: 'simplify', icon: Feather, label: __('Simplify language') },
    { id: 'translate', icon: Languages, label: __('Translate') },
    { id: 'continue', icon: CornerDownRight, label: __('Continue writing') },
];
const LANGUAGES = () => [__('English'), __('French'), __('Spanish'), __('Portuguese'), __('Arabic'), __('German')];

const words = markdown();

/** The rewritten Markdown as nodes: inline in its paragraph when it is one paragraph. */
function nodesOf(text) {
    const blocks = words.parse(text.trim()).content || [];
    return blocks.length === 1 && blocks[0].type === 'paragraph' ? blocks[0].content || [] : blocks;
}

function AiPanel({ editor, ai, setAi, assist }) {
    const [instruction, setInstruction] = useState('');
    const [translating, setTranslating] = useState(false);
    const stop = useRef(null);

    useEffect(() => () => stop.current?.abort(), []);

    const run = async (action, extra = {}) => {
        stop.current?.abort();
        const controller = new AbortController();
        stop.current = controller;
        setAi((a) => ({ ...a, phase: 'writing', result: '', action, extra }));
        try {
            await assist({ action, text: ai.text, ...extra }, (piece) => setAi((a) => (a ? { ...a, result: a.result + piece } : a)), controller.signal);
            setAi((a) => (a ? { ...a, phase: 'done' } : a));
        } catch (e) {
            if (!controller.signal.aborted) {
                setAi((a) => (a ? { ...a, phase: 'error', error: e.message } : a));
            }
        }
    };
    const close = () => {
        stop.current?.abort();
        setAi(null);
        editor.commands.focus();
    };
    const put = (below) => {
        const chain = editor.chain().focus();
        if (below) {
            const $to = editor.state.doc.resolve(ai.range.to);
            chain.insertContentAt($to.after(1), words.parse(ai.result.trim()).content || []);
        } else {
            chain.insertContentAt(ai.range, nodesOf(ai.result));
        }
        chain.run();
        setAi(null);
    };

    const item = 'flex h-9 w-full items-center gap-2 rounded-md px-2 text-left text-sm text-label-1 hover:bg-fill-1 [&_svg]:size-4 [&_svg]:text-label-2';
    return (
        <div className="w-[min(420px,80vw)] rounded-xl border border-stroke bg-surface p-1 shadow-float" data-testid="ai-panel">
            {ai.phase === 'menu' ? (
                <>
                    <form
                        className="flex items-center gap-2 border-b border-hairline px-2 pb-1"
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (instruction.trim()) {
                                run('custom', { instruction: instruction.trim() });
                            }
                        }}
                    >
                        <Sparkles className="size-4 shrink-0 text-primary" />
                        <input
                            autoFocus
                            value={instruction}
                            onChange={(e) => setInstruction(e.target.value)}
                            onKeyDown={(e) => e.key === 'Escape' && close()}
                            placeholder={__('Ask the AI anything…')}
                            maxLength={1000}
                            className="h-9 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-label-3"
                        />
                        <button type="submit" disabled={!instruction.trim()} aria-label={__('Send')} className="grid size-7 place-items-center rounded-full bg-label-1 text-surface disabled:opacity-40">
                            <ArrowUp className="size-4" />
                        </button>
                    </form>
                    {translating
                        ? LANGUAGES().map((language) => (
                            <button key={language} type="button" className={item} onClick={() => run('translate', { language })}><Languages />{language}</button>
                        ))
                        : AI_ACTIONS().map((a) => (
                            <button key={a.id} type="button" className={item} onClick={() => (a.id === 'translate' ? setTranslating(true) : run(a.id))}>
                                <a.icon />{a.label}{a.id === 'translate' && <ChevronRight className="ml-auto" />}
                            </button>
                        ))}
                </>
            ) : (
                <div className="grid gap-2 p-2">
                    <div className="scroll-rounded max-h-64 overflow-y-auto rounded-md bg-fill-1 px-3 text-sm [--scroll-corner:0.5rem]" aria-live="polite">
                        {ai.phase === 'error'
                            ? <p className="text-destructive">{ai.error || __('The AI could not answer.')}</p>
                            : ai.result
                                ? <div className="prose-thread" dangerouslySetInnerHTML={{ __html: markdownToHtml(ai.result) }} />
                                : <Loader2 className="size-4 animate-spin text-label-3" aria-label={__('The AI is writing…')} />}
                    </div>
                    <div className="flex flex-wrap justify-end gap-1.5">
                        <Button size="sm" variant="ghost" onClick={close}><X />{__('Discard')}</Button>
                        {ai.phase !== 'writing' && <Button size="sm" variant="ghost" onClick={() => run(ai.action, ai.extra)}><RotateCcw />{__('Try again')}</Button>}
                        <Button size="sm" variant="secondary" disabled={ai.phase !== 'done'} onClick={() => put(true)}><CornerDownRight />{__('Insert below')}</Button>
                        <Button size="sm" disabled={ai.phase !== 'done' || ai.action === 'continue'} onClick={() => put(false)}><Check />{__('Replace')}</Button>
                    </div>
                </div>
            )}
        </div>
    );
}

/** On a selection: « Ask the AI », the marks and « Turn into », as Avatawork's bubble toolbar. */
export function BubbleBar({ editor, assist }) {
    const [ai, setAi] = useState(null);
    const [turning, setTurning] = useState(false);
    const [turnPlace, setTurnPlace] = useState({ above: false, maxHeight: 320 });
    const open = useRef(false);
    const box = useRef(null);
    const barRef = useRef(null);
    // While the panel of the AI is open the editor has lost the focus: the bar stays where it is.
    open.current = ai !== null;

    useLayoutEffect(() => {
        if (!turning) {
            return undefined;
        }
        const measure = () => {
            const rect = barRef.current?.getBoundingClientRect();
            if (!rect) return;
            const pos = computePopdownPlacement(rect, { width: 224, height: BLOCKS().length * 36 + 8, maxHeight: 320, preferredSide: 'bottom' });
            setTurnPlace({ above: pos.side === 'top', maxHeight: pos.maxHeight });
        };
        measure();
        window.addEventListener('scroll', measure, true);
        window.addEventListener('resize', measure);
        return () => {
            window.removeEventListener('scroll', measure, true);
            window.removeEventListener('resize', measure);
        };
    }, [turning]);

    // A click outside the panel of the AI closes it, as any menu.
    useEffect(() => {
        if (!ai) {
            return undefined;
        }
        const away = (e) => {
            if (box.current && !box.current.contains(e.target)) {
                setAi(null);
            }
        };
        const escape = (e) => e.key === 'Escape' && setAi(null);
        document.addEventListener('mousedown', away);
        document.addEventListener('keydown', escape);
        return () => {
            document.removeEventListener('mousedown', away);
            document.removeEventListener('keydown', escape);
        };
    }, [ai !== null]); // eslint-disable-line react-hooks/exhaustive-deps

    // A click elsewhere moves the selection: the list of blocks closes with it.
    useEffect(() => {
        if (!turning) {
            return undefined;
        }
        const close = () => setTurning(false);
        editor.on('selectionUpdate', close);
        editor.on('blur', close);
        return () => {
            editor.off('selectionUpdate', close);
            editor.off('blur', close);
        };
    }, [turning, editor]);

    const link = () => {
        const previous = editor.getAttributes('link').href || '';
        const href = window.prompt(__('Address of the link'), previous);
        if (href === null) {
            return;
        }
        const chain = editor.chain().focus().extendMarkRange('link');
        (href.trim() ? chain.setLink({ href: href.trim() }) : chain.unsetLink()).run();
    };
    const marks = [
        { mark: 'bold', icon: Bold, label: __('Bold'), run: () => editor.chain().focus().toggleBold().run() },
        { mark: 'italic', icon: Italic, label: __('Italic'), run: () => editor.chain().focus().toggleItalic().run() },
        { mark: 'underline', icon: Underline, label: __('Underline'), run: () => editor.chain().focus().toggleUnderline().run() },
        { mark: 'strike', icon: Strikethrough, label: __('Strikethrough'), run: () => editor.chain().focus().toggleStrike().run() },
        { mark: 'highlight', icon: Highlighter, label: __('Highlight'), run: () => editor.chain().focus().toggleHighlight().run() },
        { mark: 'code', icon: Code, label: __('Inline code'), run: () => editor.chain().focus().toggleCode().run() },
        { mark: 'link', icon: Link, label: __('Link'), run: link },
    ];
    const askAi = () => {
        const { from, to } = editor.state.selection;
        setAi({ phase: 'menu', range: { from, to }, text: editor.state.doc.textBetween(from, to, '\n\n'), result: '' });
    };

    return (
        <BubbleMenu
            editor={editor}
            shouldShow={({ editor: e, state, view }) => open.current
                || (e.isEditable && view.hasFocus() && state.selection instanceof TextSelection && !state.selection.empty && !e.isActive('codeBlock'))}
            data-testid="bubble-bar"
        >
            {!ai && (
                <div ref={barRef} className="relative">
                    <div className="flex items-center gap-0.5 rounded-lg border border-stroke bg-surface p-1 shadow-float">
                        {assist && (
                            <>
                                <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={askAi} className="flex h-8 items-center gap-1.5 rounded-md px-2 text-sm text-label-1 hover:bg-fill-1" data-testid="ask-ai">
                                    <Sparkles className="size-4 text-primary" />{__('Ask the AI')}
                                </button>
                                <span className="mx-0.5 h-5 w-px bg-hairline" />
                            </>
                        )}
                        {marks.map((m) => <MarkButton key={m.mark} editor={editor} mark={m.mark} icon={m.icon} label={m.label} onClick={m.run} />)}
                        <span className="mx-0.5 h-5 w-px bg-hairline" />
                        <button
                            type="button"
                            aria-expanded={turning}
                            onMouseDown={(e) => e.preventDefault()}
                            onClick={() => setTurning((t) => !t)}
                            className={cn('flex h-8 items-center gap-1 rounded-md px-2 text-sm text-label-2 hover:bg-fill-1 hover:text-label-1', turning && 'bg-fill-1 text-label-1')}
                        >
                            {__('Turn into')}<ChevronDown className="size-3.5" />
                        </button>
                    </div>
                    {/* Adaptive above/below popdown inside the bar so the editor keeps focus. */}
                    {turning && (
                        <div
                            className={cn(
                                'motion-menu chat-scroll absolute right-0 z-20 w-56 overflow-y-auto overscroll-contain rounded-xl border border-stroke bg-surface p-1 shadow-float',
                                turnPlace.above ? 'bottom-full mb-1.5 origin-bottom-right' : 'top-full mt-1.5 origin-top-right',
                            )}
                            style={{ maxHeight: turnPlace.maxHeight }}
                            data-state="open"
                            role="menu"
                        >
                            {BLOCKS().map((b) => (
                                <button
                                    key={b.key}
                                    type="button"
                                    role="menuitem"
                                    onMouseDown={(e) => e.preventDefault()}
                                    onClick={() => {
                                        b.apply(editor.chain().focus()).run();
                                        setTurning(false);
                                    }}
                                    className="flex h-9 w-full items-center gap-2 rounded-md px-2 text-left text-sm text-label-1 hover:bg-fill-1"
                                >
                                    <b.icon className="size-4 text-label-2" />{b.label}
                                </button>
                            ))}
                        </div>
                    )}
                </div>
            )}
            {ai && <div ref={box}><AiPanel editor={editor} ai={ai} setAi={setAi} assist={assist} /></div>}
        </BubbleMenu>
    );
}

/** Swaps the top-level block at `pos` with its neighbour above (-1) or below (+1). */
function move(editor, pos, direction) {
    const { doc } = editor.state;
    const $pos = doc.resolve(pos);
    const index = $pos.index(0);
    const other = index + direction;
    if (other < 0 || other >= doc.childCount) {
        return;
    }
    const node = doc.child(index);
    const neighbour = doc.child(other);
    let start = 0;
    for (let i = 0; i < Math.min(index, other); i++) {
        start += doc.child(i).nodeSize;
    }
    const [first, second] = direction < 0 ? [node, neighbour] : [neighbour, node];
    editor.chain().focus().command(({ tr }) => {
        tr.replaceWith(start, start + node.nodeSize + neighbour.nodeSize, [first, second]);
        return true;
    }).run();
}

/** Left of each block: drag it, or open what can be done with it. */
export function BlockHandle({ editor }) {
    const [target, setTarget] = useState(null);

    const run = (fn) => () => target && fn(target);
    const turnInto = (block) => run(({ pos }) => block.apply(editor.chain().focus().setTextSelection(pos + 1)).run());
    const isText = Boolean(target?.node?.isTextblock);

    return (
        <DragHandle editor={editor} onNodeChange={({ node, pos }) => setTarget(node ? { node, pos } : null)}>
            <DropdownMenu
                modal={false}
                onOpenChange={(opened) => editor.view.dispatch(editor.state.tr.setMeta('lockDragHandle', opened))}
            >
                <DropdownMenuTrigger
                    className="mr-1 grid h-7 w-5 cursor-grab place-items-center rounded text-label-3 hover:bg-fill-1 hover:text-label-1"
                    aria-label={__('Block actions')}
                    data-testid="block-handle"
                >
                    <GripVertical className="size-4" />
                </DropdownMenuTrigger>
                <DropdownMenuContent align="start" side="bottom" sideOffset={4}>
                    {isText && (
                        <DropdownMenuSub>
                            <DropdownMenuSubTrigger><Repeat />{__('Turn into')}</DropdownMenuSubTrigger>
                            <DropdownMenuSubContent>
                                {BLOCKS().map((b) => (
                                    <DropdownMenuItem key={b.key} onSelect={turnInto(b)}><b.icon />{b.label}</DropdownMenuItem>
                                ))}
                            </DropdownMenuSubContent>
                        </DropdownMenuSub>
                    )}
                    <DropdownMenuItem onSelect={run(({ node, pos }) => editor.chain().focus().insertContentAt(pos + node.nodeSize, node.toJSON()).run())}>
                        <Copy />{__('Duplicate')}
                    </DropdownMenuItem>
                    <DropdownMenuItem onSelect={run(({ pos }) => move(editor, pos, -1))}><ArrowUp />{__('Move up')}</DropdownMenuItem>
                    <DropdownMenuItem onSelect={run(({ pos }) => move(editor, pos, 1))}><ArrowDown />{__('Move down')}</DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem destructive onSelect={run(({ node, pos }) => editor.chain().focus().deleteRange({ from: pos, to: pos + node.nodeSize }).run())}>
                        <Trash2 />{__('Delete')}
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
        </DragHandle>
    );
}
