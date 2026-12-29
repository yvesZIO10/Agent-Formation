import { forwardRef, useCallback, useEffect, useImperativeHandle, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Extension } from '@tiptap/core';
import { ReactRenderer } from '@tiptap/react';
import { BubbleMenu } from '@tiptap/react/menus';
import DragHandle from '@tiptap/extension-drag-handle-react';
import Suggestion from '@tiptap/suggestion';
import { PluginKey, TextSelection } from '@tiptap/pm/state';
import { IconArrowDown as ArrowDown, IconArrowUp as ArrowUp, IconArrowUpRight as ArrowUpRight, IconAt as AtSign, IconBold as Bold, IconCheck as Check, IconChevronDown as ChevronDown, IconChevronRight as ChevronRight, IconCode as Code, IconCopy as Copy, IconCornerDownRight as CornerDownRight, IconFeather as Feather, IconGripVertical as GripVertical, IconLanguage as Languages, IconLoader2 as Loader2, IconMessagePlus as MessageSquarePlus, IconPlus as Plus, IconRotate as RotateCcw, IconSparkles as Sparkles, IconQuote as TextQuote, IconUnlink as Unlink, IconUsersGroup as UsersRound, IconX as X, IconH1 as Heading1, IconH2 as Heading2, IconH3 as Heading3, IconHighlight as Highlighter, IconItalic as Italic, IconLink as Link, IconList as List, IconChecklist as ListChecks, IconListNumbers as ListOrdered, IconClick as MousePointerClick, IconMinus as Minus, IconQuote as Quote, IconStrikethrough as Strikethrough, IconTrash as Trash2, IconTypography as Type, IconUnderline as Underline, IconFileCode as SquareCode, IconRepeat as Repeat, IconTable as Table, IconBolt as Zap } from '@tabler/icons-react';
import { __ } from '../base/translate';
import { markdownToHtml } from '../base/markdown';
import { cn } from '../product/lib/ui.js';
import { Button } from '../product/ui/button';
import { layerElement } from '../product/ui/layer.js';
import { computePopdownPlacement } from '../product/ui/popdown';
import { Tooltip } from '../product/ui/tooltip';
import { markdown } from './extensions.js';
import { textForVisual } from './visuals/visual-spec.js';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuSub, DropdownMenuSubContent, DropdownMenuSubTrigger, DropdownMenuTrigger } from '../product/ui/dropdown-menu';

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

function slashItems(query, scenario, extraItems = []) {
    const q = query.trim().toLowerCase();
    const extras = (extraItems || []).filter(Boolean);
    const hasGroups = extras.some((it) => Boolean(it.group));
    const blockGroup = hasGroups ? __('Blocks') : null;
    const baseItems = [
        ...BLOCKS().map((b) => ({ ...b, group: blockGroup, run: (editor, range) => b.apply(editor.chain().focus().deleteRange(range)).run() })),
        ...INSERTS().filter((i) => scenario || i.key !== 'etape').map((i) => ({ ...i, group: blockGroup })),
    ];
    const items = [...extras, ...baseItems];
    if (!q) return items;
    return items.filter((i) => {
        const hay = `${i.label || ''} ${i.description || ''} ${i.keywords || ''} ${i.group || ''}`.toLowerCase();
        return hay.includes(q);
    });
}

/** The list under a "/": arrows to move, Enter to choose, Escape to leave the text as it is. */
const SlashList = forwardRef(function SlashList({ items, command, maxHeight = 360, origin = 'top left' }, ref) {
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
    const rich = items.some((it) => Boolean(it.description || it.group || it.badge));
    return (
        <div
            ref={listRef}
            className={cn(
                'motion-menu chat-scroll scroll-rounded overflow-y-auto rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] p-1.5 shadow-[var(--ds-shadow-popover)]',
                rich ? 'w-72' : 'w-60',
            )}
            style={{ maxHeight, transformOrigin: origin }}
            data-state="open"
            role="listbox"
            data-testid="slash-menu"
        >
            {items.map((item, index) => {
                const prev = index > 0 ? items[index - 1] : null;
                const showGroup = item.group && item.group !== prev?.group;
                const Icon = item.icon;
                return (
                    <div key={item.key}>
                        {showGroup && (
                            <div
                                className={cn(
                                    'px-2 pb-1 text-[12px] font-medium text-[var(--ds-text-muted)]',
                                    index > 0 ? 'mt-1.5 border-t border-[var(--ds-border-divider)] pt-2' : 'pt-0.5',
                                )}
                            >
                                {item.group}
                            </div>
                        )}
                        <div className="group/item relative flex items-center">
                            <button
                                type="button"
                                role="option"
                                data-slash-idx={index}
                                data-testid={item.testId}
                                aria-selected={index === active}
                                onMouseEnter={() => setActive(index)}
                                onMouseDown={(e) => {
                                    e.preventDefault();
                                    e.stopPropagation();
                                    command(item);
                                }}
                                className={cn(
                                    'flex w-full items-center gap-2.5 rounded-lg px-2 text-left transition-colors',
                                    item.description ? 'py-1.5' : 'hit h-9',
                                    item.onDelete && 'pr-8',
                                    index === active && 'bg-[var(--ds-fill-ghost-hover)]',
                                )}
                            >
                                <span
                                    className={cn(
                                        'grid shrink-0 place-items-center rounded-md',
                                        item.description ? 'size-7' : 'size-5',
                                        item.accent
                                            ? 'bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]'
                                            : item.description
                                                ? 'bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-secondary)]'
                                                : 'text-[var(--ds-text-secondary)]',
                                    )}
                                >
                                    <Icon className="size-4" aria-hidden />
                                </span>
                                <span className="grid min-w-0 flex-1">
                                    <span className="flex min-w-0 items-center gap-1.5">
                                        <span className="truncate text-sm font-medium text-[var(--ds-text-primary)]">{item.label}</span>
                                        {item.badge && (
                                            <span className="shrink-0 rounded-full bg-[var(--ds-brand)]/10 px-1.5 py-0.5 text-[12px] font-semibold text-[var(--ds-brand)]">
                                                {item.badge}
                                            </span>
                                        )}
                                    </span>
                                    {item.description && (
                                        <span className="truncate text-[12px] text-[var(--ds-text-muted)]">{item.description}</span>
                                    )}
                                </span>
                            </button>
                            {item.onDelete && (
                                <button
                                    type="button"
                                    aria-label={__('Delete template')}
                                    onMouseDown={(e) => {
                                        e.preventDefault();
                                        e.stopPropagation();
                                        item.onDelete(e);
                                    }}
                                    className="absolute right-1.5 grid hit size-6 place-items-center rounded-md text-[var(--ds-text-muted)] opacity-0 transition-opacity hover:bg-[var(--ds-fill-nav-active)] hover:text-[var(--ds-danger)] group-hover/item:opacity-100"
                                >
                                    <Trash2 className="size-3.5" />
                                </button>
                            )}
                        </div>
                    </div>
                );
            })}
        </div>
    );
});

/** "/" opens the blocks, as in Avatawork's editor and in the composer, flipping automatically above/below. */
export const SlashCommand = Extension.create({
    name: 'slashCommand',

    addOptions() {
        // In the scenario, « Step » writes a step heading the platform reads back.
        return { scenario: false, getExtraItems: null };
    },

    addProseMirrorPlugins() {
        return [Suggestion({
            editor: this.editor,
            char: '/',
            items: ({ query }) => slashItems(query, this.options.scenario, this.options.getExtraItems?.() || []),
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
                    const width = menu?.offsetWidth || 288;
                    const estimated = Math.min(360, Math.max(48, (lastProps.items?.length || 1) * 42 + 12));
                    const height = menu ? Math.min(360, menu.scrollHeight || estimated) : estimated;
                    const pos = computePopdownPlacement(box, { width, height, maxHeight: 360, preferredSide: 'bottom' });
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
                        layerElement().appendChild(renderer.element);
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
                className={cn('grid hit size-8 place-items-center rounded-md text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]', editor.isActive(mark) && 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)]')}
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

    const item = 'flex h-9 w-full items-center gap-2 rounded-md px-2 text-left text-sm text-[var(--ds-text-primary)] hover:bg-[var(--ds-fill-ghost-hover)] [&_svg]:size-4 [&_svg]:text-[var(--ds-text-secondary)]';
    return (
        <div className="chat-scroll max-h-[min(420px,calc(100vh-24px))] w-[min(420px,calc(100vw-24px))] overflow-y-auto rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] p-1.5 shadow-[var(--ds-shadow-popover)]" data-testid="ai-panel">
            {ai.phase === 'menu' ? (
                <>
                    <form
                        className="flex items-center gap-2 border-b border-[var(--ds-border-divider)] px-2 pb-1"
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (instruction.trim()) {
                                run('custom', { instruction: instruction.trim() });
                            }
                        }}
                    >
                        <Sparkles className="size-4 shrink-0 text-[var(--ds-brand)]" />
                        <input
                            autoFocus
                            value={instruction}
                            onChange={(e) => setInstruction(e.target.value)}
                            onKeyDown={(e) => e.key === 'Escape' && close()}
                            placeholder={__('Ask the AI anything…')}
                            maxLength={1000}
                            className="h-9 min-w-0 flex-1 bg-transparent text-sm outline-none placeholder:text-[var(--ds-text-muted)]"
                        />
                        <button type="submit" disabled={!instruction.trim()} aria-label={__('Send')} className="grid hit size-7 place-items-center rounded-full bg-[var(--ds-text-primary)] text-[var(--ds-surface-1)] disabled:opacity-40">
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
                    <div className="scroll-rounded max-h-64 overflow-y-auto rounded-md bg-[var(--ds-fill-ghost-hover)] px-3 text-sm [--scroll-corner:0.5rem]" aria-live="polite">
                        {ai.phase === 'error'
                            ? <p className="text-[var(--ds-danger)]">{ai.error || __('The AI could not answer.')}</p>
                            : ai.result
                                ? <div className="prose-thread" dangerouslySetInnerHTML={{ __html: markdownToHtml(ai.result, false, '', { localImages: true }) }} />
                                : <Loader2 className="size-4 animate-spin text-[var(--ds-text-muted)]" aria-label={__('The AI is writing…')} />}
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

const UNSAFE_LINK_SCHEME = /^(javascript|data|vbscript):/i;

function normalizeLinkHref(raw) {
    const trimmed = String(raw || '').trim();
    if (!trimmed) {
        return { href: '', error: false };
    }
    if (UNSAFE_LINK_SCHEME.test(trimmed)) {
        return { href: '', error: true };
    }
    const href = /^(https?:\/\/|mailto:|tel:|\/|#)/i.test(trimmed) ? trimmed : `https://${trimmed}`;
    return { href, error: false };
}

/** Inline Claude/Notion-style link popover inside BubbleBar (replaces native window.prompt). */
function LinkPanel({ editor, draft, onClose }) {
    const [value, setValue] = useState(draft.initial || '');
    const [invalid, setInvalid] = useState(false);
    const inputRef = useRef(null);

    useEffect(() => {
        const el = inputRef.current;
        if (!el) return;
        el.focus();
        if (draft.initial) {
            el.select();
        }
    }, [draft.initial]);

    const apply = (e) => {
        e.preventDefault();
        const { href, error } = normalizeLinkHref(value);
        if (error) {
            setInvalid(true);
            return;
        }
        const { from, to } = draft.range;
        if (!href) {
            editor.chain().focus().setTextSelection({ from, to }).extendMarkRange('link').unsetLink().run();
            onClose(false);
            return;
        }
        if (from === to && !draft.hadLink) {
            editor.chain().focus().setTextSelection(from).insertContent({
                type: 'text',
                text: value.trim(),
                marks: [{ type: 'link', attrs: { href } }],
            }).run();
        } else {
            editor.chain().focus().setTextSelection({ from, to }).extendMarkRange('link').setLink({ href }).run();
        }
        onClose(false);
    };

    const remove = () => {
        editor.chain().focus().setTextSelection(draft.range).extendMarkRange('link').unsetLink().run();
        onClose(false);
    };

    const preview = normalizeLinkHref(value);

    return (
        <div
            className="grid w-[min(380px,calc(100vw-24px))] gap-1 rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] p-1.5 shadow-[var(--ds-shadow-popover)]"
            data-testid="link-panel"
        >
            <form className="flex items-center gap-1" onSubmit={apply}>
                <Link className="ml-1.5 hit size-4 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                <input
                    ref={inputRef}
                    type="text"
                    value={value}
                    onChange={(e) => {
                        setValue(e.target.value);
                        if (invalid) setInvalid(false);
                    }}
                    onKeyDown={(e) => {
                        if (e.key === 'Escape') {
                            e.preventDefault();
                            onClose(true);
                        }
                    }}
                    placeholder={__('Address of the link')}
                    aria-label={__('Address of the link')}
                    aria-invalid={invalid || undefined}
                    data-testid="link-panel-input"
                    className="h-8 min-w-0 flex-1 bg-transparent px-1.5 text-sm text-[var(--ds-text-primary)] outline-none placeholder:text-[var(--ds-text-muted)]"
                />
                <Tooltip label={__('Apply')} side="top">
                    <button
                        type="submit"
                        aria-label={__('Apply')}
                        data-testid="link-panel-apply"
                        className="grid hit size-7 shrink-0 place-items-center rounded-lg bg-[var(--ds-text-primary)] text-[var(--ds-surface-1)] transition-opacity hover:opacity-90"
                    >
                        <Check className="size-3.5" />
                    </button>
                </Tooltip>
                {draft.hadLink && preview.href && !preview.error && (
                    <Tooltip label={__('Open')} side="top">
                        <a
                            href={preview.href}
                            target="_blank"
                            rel="noreferrer"
                            aria-label={__('Open')}
                            className="grid hit size-7 shrink-0 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                        >
                            <ArrowUpRight className="size-4" />
                        </a>
                    </Tooltip>
                )}
                {draft.hadLink && (
                    <Tooltip label={__('Remove')} side="top">
                        <button
                            type="button"
                            onClick={remove}
                            aria-label={__('Remove')}
                            data-testid="link-panel-remove"
                            className="grid hit size-7 shrink-0 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-danger)]"
                        >
                            <Unlink className="size-3.5" />
                        </button>
                    </Tooltip>
                )}
                <Tooltip label={__('Cancel')} side="top">
                    <button
                        type="button"
                        onClick={() => onClose(true)}
                        aria-label={__('Cancel')}
                        data-testid="link-panel-cancel"
                        className="grid hit size-7 shrink-0 place-items-center rounded-lg text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                    >
                        <X className="size-3.5" />
                    </button>
                </Tooltip>
            </form>
            {invalid && (
                <p className="px-2 pb-0.5 text-xs text-[var(--ds-danger)]">
                    Utilisez une adresse commençant par https://, mailto: ou /.
                </p>
            )}
        </div>
    );
}

const TURN_MENU_WIDTH = 224;
const TURN_MENU_MAX_H = 380;

/** On a selection: « Ask the AI », the marks and « Turn into », as Avatawork's bubble toolbar. */
export function BubbleBar({ editor, assist, onComment = null, onGenerateVisual = null, scrollTarget = null, hideTurnInto = false }) {
    const [ai, setAi] = useState(null);
    const [linkDraft, setLinkDraft] = useState(null);
    const [turning, setTurning] = useState(false);
    const [turnPlace, setTurnPlace] = useState(null);
    const [portalHost, setPortalHost] = useState(null);
    const portalHostRef = useRef(null);
    const open = useRef(false);
    const box = useRef(null);
    const linkBox = useRef(null);
    const barRef = useRef(null);
    const turnTriggerRef = useRef(null);
    const turnMenuRef = useRef(null);
    // While the AI or link panel is open the editor has lost focus: keep the bubble pinned in place.
    open.current = ai !== null || linkDraft !== null;

    // Dedicated body-level portal host so neither BubbleBar nor its popdowns are clipped by
    // the document scroll container or sticky top bar, while preserving TipTap blur isolation.
    useLayoutEffect(() => {
        const el = document.createElement('div');
        el.dataset.bubbleBarHost = '';
        layerElement().appendChild(el);
        portalHostRef.current = el;
        setPortalHost(el);
        return () => {
            portalHostRef.current = null;
            el.remove();
            setPortalHost(null);
        };
    }, []);

    const bubbleOptions = useMemo(() => ({
        strategy: 'fixed',
        placement: 'top',
        offset: 10,
        flip: { padding: 12 },
        shift: { padding: 12 },
        ...(scrollTarget ? { scrollTarget } : {}),
    }), [scrollTarget]);

    useLayoutEffect(() => {
        if (!turning) {
            setTurnPlace(null);
            return undefined;
        }
        const measure = () => {
            const triggerRect = turnTriggerRef.current?.getBoundingClientRect();
            const barRect = barRef.current?.getBoundingClientRect() || triggerRect;
            if (!triggerRect || (triggerRect.width === 0 && triggerRect.height === 0)) {
                return;
            }
            const naturalH = BLOCKS().length * 36 + 10;
            const pos = computePopdownPlacement(barRect, {
                width: TURN_MENU_WIDTH,
                height: naturalH,
                maxHeight: TURN_MENU_MAX_H,
                preferredSide: 'bottom',
                gap: 6,
                margin: 10,
            });
            const vw = window.innerWidth;
            const vh = window.innerHeight;
            const left = Math.round(Math.max(10, Math.min(triggerRect.right - TURN_MENU_WIDTH, vw - TURN_MENU_WIDTH - 10)));
            const above = pos.side === 'top';
            setTurnPlace({
                top: above ? undefined : Math.round(barRect.bottom + 6),
                bottom: above ? Math.round(vh - (barRect.top - 6)) : undefined,
                left,
                maxHeight: pos.maxHeight,
                origin: above ? 'bottom right' : 'top right',
            });
        };
        measure();
        const raf = requestAnimationFrame(measure);
        window.addEventListener('scroll', measure, true);
        window.addEventListener('resize', measure);
        return () => {
            cancelAnimationFrame(raf);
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

    // A click outside the inline Link panel closes it and restores editor focus.
    useEffect(() => {
        if (!linkDraft) {
            return undefined;
        }
        const away = (e) => {
            if (linkBox.current && !linkBox.current.contains(e.target)) {
                open.current = false;
                setLinkDraft(null);
            }
        };
        const escape = (e) => {
            if (e.key === 'Escape') {
                open.current = false;
                setLinkDraft(null);
                editor.commands.focus();
            }
        };
        document.addEventListener('mousedown', away);
        document.addEventListener('keydown', escape);
        return () => {
            document.removeEventListener('mousedown', away);
            document.removeEventListener('keydown', escape);
        };
    }, [linkDraft !== null, editor]); // eslint-disable-line react-hooks/exhaustive-deps

    // Selection change, editor blur, Escape, or outside click closes the Turn-into menu.
    useEffect(() => {
        if (!turning) {
            return undefined;
        }
        const close = () => setTurning(false);
        const onKeyDown = (e) => {
            if (e.key === 'Escape') {
                e.preventDefault();
                setTurning(false);
            }
        };
        const onMouseDown = (e) => {
            if (turnMenuRef.current?.contains(e.target) || turnTriggerRef.current?.contains(e.target)) {
                return;
            }
            setTurning(false);
        };
        editor.on('selectionUpdate', close);
        editor.on('blur', close);
        document.addEventListener('keydown', onKeyDown);
        document.addEventListener('mousedown', onMouseDown);
        return () => {
            editor.off('selectionUpdate', close);
            editor.off('blur', close);
            document.removeEventListener('keydown', onKeyDown);
            document.removeEventListener('mousedown', onMouseDown);
        };
    }, [turning, editor]);

    const openLinkEditor = useCallback(() => {
        setTurning(false);
        setAi(null);
        const wasLink = editor.isActive('link');
        if (wasLink && editor.state.selection.empty) {
            editor.chain().extendMarkRange('link').run();
        }
        const { from, to } = editor.state.selection;
        const previous = editor.getAttributes('link').href || '';
        open.current = true;
        setLinkDraft({ range: { from, to }, initial: previous, hadLink: Boolean(previous) });
        // Ensure BubbleMenu opens even when triggered via Ctrl+K on a collapsed caret.
        editor.view.dispatch(editor.state.tr);
    }, [editor]);

    useEffect(() => {
        if (!editor) return undefined;
        // The view may not be mounted yet (a slide's editor just opened): listen once it is.
        let dom = null;
        const onOpen = () => openLinkEditor();
        const attach = () => {
            if (dom || editor.isDestroyed) return;
            try {
                dom = editor.view.dom;
            } catch {
                return;
            }
            dom.addEventListener('demobox:open-link-editor', onOpen);
        };
        attach();
        editor.on('mount', attach);
        editor.on('create', attach);
        return () => {
            editor.off('mount', attach);
            editor.off('create', attach);
            dom?.removeEventListener('demobox:open-link-editor', onOpen);
        };
    }, [editor, openLinkEditor]);

    const marks = [
        { mark: 'bold', icon: Bold, label: __('Bold'), run: () => editor.chain().focus().toggleBold().run() },
        { mark: 'italic', icon: Italic, label: __('Italic'), run: () => editor.chain().focus().toggleItalic().run() },
        { mark: 'underline', icon: Underline, label: __('Underline'), run: () => editor.chain().focus().toggleUnderline().run() },
        { mark: 'strike', icon: Strikethrough, label: __('Strikethrough'), run: () => editor.chain().focus().toggleStrike().run() },
        { mark: 'highlight', icon: Highlighter, label: __('Highlight'), run: () => editor.chain().focus().toggleHighlight().run() },
        { mark: 'code', icon: Code, label: __('Inline code'), run: () => editor.chain().focus().toggleCode().run() },
        { mark: 'link', icon: Link, label: __('Link'), run: openLinkEditor },
    ];
    const askAi = () => {
        setTurning(false);
        setLinkDraft(null);
        const { from, to } = editor.state.selection;
        setAi({ phase: 'menu', range: { from, to }, text: editor.state.doc.textBetween(from, to, '\n\n'), result: '' });
    };

    const appendTo = useCallback(() => portalHostRef.current || layerElement(), []);
    const shouldShow = useCallback(({ editor: e, state, view }) => open.current
        || (e.isEditable && view.hasFocus() && state.selection instanceof TextSelection && !state.selection.empty && !e.isActive('codeBlock')), []);

    return (
        <>
            <BubbleMenu
                editor={editor}
                className="z-50"
                appendTo={appendTo}
                options={bubbleOptions}
                shouldShow={shouldShow}
                data-testid="bubble-bar"
            >
                {!ai && !linkDraft && (
                    <div ref={barRef} className="flex max-w-[calc(100vw-24px)] flex-wrap items-center gap-0.5 rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] p-1 shadow-[var(--ds-shadow-popover)]">
                        {assist && (
                            <>
                                <button type="button" onMouseDown={(e) => e.preventDefault()} onClick={askAi} className="flex hit h-8 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-md px-2 text-sm text-[var(--ds-text-primary)] hover:bg-[var(--ds-fill-ghost-hover)]" data-testid="ask-ai">
                                    <Sparkles className="size-4 text-[var(--ds-brand)]" />{__('Ask the AI')}
                                </button>
                                <span className="mx-0.5 h-5 w-px bg-[var(--ds-border-divider)]" />
                            </>
                        )}
                        {onGenerateVisual && (
                            <>
                                <Tooltip label={__('Generate visual')} side="top">
                                    <button
                                        type="button"
                                        aria-label={__('Generate visual')}
                                        data-testid="bubble-generate-visual"
                                        onMouseDown={(e) => e.preventDefault()}
                                        onClick={() => {
                                            setTurning(false);
                                            const { from, to } = editor.state.selection;
                                            const text = editor.state.doc.textBetween(from, to, '\n').trim();
                                            if (text) {
                                                onGenerateVisual({ text, range: { from, to } });
                                            }
                                        }}
                                        className="flex h-8 shrink-0 items-center gap-1 whitespace-nowrap rounded-md px-2 text-sm font-medium text-[var(--ds-brand)] hover:bg-[var(--ds-tint-orange-bg)]"
                                    >
                                        <Zap className="size-3.5 fill-current" />
                                        <span>{__('Visual')}</span>
                                    </button>
                                </Tooltip>
                                <span className="mx-0.5 h-5 w-px bg-[var(--ds-border-divider)]" />
                            </>
                        )}
                        {marks.map((m) => <MarkButton key={m.mark} editor={editor} mark={m.mark} icon={m.icon} label={m.label} onClick={m.run} />)}
                        {!hideTurnInto && (
                            <>
                                <span className="mx-0.5 h-5 w-px bg-[var(--ds-border-divider)]" />
                                <button
                                    ref={turnTriggerRef}
                                    type="button"
                                    aria-expanded={turning}
                                    data-testid="bubble-turn-into"
                                    onMouseDown={(e) => e.preventDefault()}
                                    onClick={() => setTurning((t) => !t)}
                                    className={cn('flex hit h-8 shrink-0 items-center gap-1 whitespace-nowrap rounded-md px-2 text-sm text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]', turning && 'bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-primary)]')}
                                >
                                    {__('Turn into')}<ChevronDown className="size-3.5" />
                                </button>
                            </>
                        )}
                        {onComment && (
                            <>
                                <span className="mx-0.5 h-5 w-px bg-[var(--ds-border-divider)]" />
                                <Tooltip label={__('Comment')} side="top">
                                    <button
                                        type="button"
                                        aria-label={__('Comment')}
                                        data-testid="bubble-comment"
                                        onMouseDown={(e) => e.preventDefault()}
                                        onClick={() => {
                                            setTurning(false);
                                            const { from, to } = editor.state.selection;
                                            const quote = editor.state.doc.textBetween(from, to, ' ').trim();
                                            let top = null;
                                            try {
                                                const coords = editor.view.coordsAtPos(from);
                                                top = coords?.top ?? null;
                                            } catch {
                                                top = null;
                                            }
                                            editor.commands.setTextSelection(to);
                                            editor.commands.blur();
                                            onComment({ quote, top });
                                        }}
                                        className="grid hit size-8 place-items-center rounded-md text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                    >
                                        <MessageSquarePlus className="size-4" />
                                    </button>
                                </Tooltip>
                            </>
                        )}
                    </div>
                )}
                {ai && <div ref={box}><AiPanel editor={editor} ai={ai} setAi={setAi} assist={assist} /></div>}
                {linkDraft && (
                    <div ref={linkBox}>
                        <LinkPanel
                            editor={editor}
                            draft={linkDraft}
                            onClose={(refocus) => {
                                open.current = false;
                                setLinkDraft(null);
                                if (refocus) {
                                    editor.commands.focus();
                                }
                            }}
                        />
                    </div>
                )}
            </BubbleMenu>
            {turning && turnPlace && portalHost && createPortal(
                <div
                    ref={turnMenuRef}
                    className="motion-menu chat-scroll fixed z-[60] w-56 overflow-y-auto overscroll-contain rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] p-1.5 shadow-[var(--ds-shadow-popover)]"
                    style={{
                        ...(turnPlace.top !== undefined ? { top: `${turnPlace.top}px` } : {}),
                        ...(turnPlace.bottom !== undefined ? { bottom: `${turnPlace.bottom}px` } : {}),
                        left: `${turnPlace.left}px`,
                        maxHeight: `${turnPlace.maxHeight}px`,
                        transformOrigin: turnPlace.origin,
                    }}
                    data-state="open"
                    data-testid="turn-into-menu"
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
                            className="flex hit h-9 w-full items-center gap-2 rounded-md px-2 text-left text-sm text-[var(--ds-text-primary)] hover:bg-[var(--ds-fill-ghost-hover)]"
                        >
                            <b.icon className="size-4 shrink-0 text-[var(--ds-text-secondary)]" />
                            <span className="truncate">{b.label}</span>
                        </button>
                    ))}
                </div>,
                portalHost,
            )}
        </>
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

/**
 * Module-level Floating UI config for TipTap's DragHandle (constant reference so the plugin never re-registers).
 * Compensates CSS `zoom` on zoomed document containers (75%–125%) where Floating UI's virtual reference rect
 * returns scaled viewport pixels while `element.style.left/top` is scaled a second time by the zoomed ancestor.
 */
const DRAG_HANDLE_POSITION_CONFIG = {
    placement: 'left-start',
    strategy: 'absolute',
    middleware: [
        {
            name: 'compensateCssZoom',
            fn({ elements }) {
                const floating = elements?.floating;
                const refRect = elements?.reference?.getBoundingClientRect?.();
                const offsetParent = floating?.offsetParent;
                if (!floating || !refRect || !offsetParent || !floating.offsetWidth) {
                    return {};
                }
                const z = floating.getBoundingClientRect().width / floating.offsetWidth;
                if (!Number.isFinite(z) || Math.abs(z - 1) <= 0.01) {
                    return {};
                }
                const parentRect = offsetParent.getBoundingClientRect();
                return {
                    x: ((refRect.left - parentRect.left) / z) - floating.offsetWidth,
                    y: (refRect.top - parentRect.top) / z,
                };
            },
        },
    ],
};

/** Left of each block: drag it, or open what can be done with it. */
export function BlockHandle({ editor, onGenerateVisual = null }) {
    const [target, setTarget] = useState(null);
    const openRef = useRef(false);
    const lockedRef = useRef(null);

    const run = (fn) => () => {
        const active = lockedRef.current || target;
        if (active) {
            fn(active);
        }
    };
    const turnInto = (block) => run(({ pos }) => block.apply(editor.chain().focus().setTextSelection(pos + 1)).run());
    const activeTarget = lockedRef.current || target;
    const isVisualBlock = activeTarget?.node?.type?.name === 'visual' || (activeTarget?.node?.type?.name === 'codeBlock' && activeTarget?.node?.attrs?.language === 'visual');
    const isText = Boolean(activeTarget?.node?.isTextblock) && !isVisualBlock;
    const canSpark = Boolean(onGenerateVisual && isText && activeTarget?.node?.textContent?.trim());
    const headingLevel = activeTarget?.node?.type?.name === 'heading' ? Number(activeTarget.node.attrs?.level || 0) : 0;
    const topOffsetClass = headingLevel === 1 ? 'mt-[5px]' : headingLevel === 2 ? 'mt-[2px]' : '';

    return (
        <DragHandle
            editor={editor}
            computePositionConfig={DRAG_HANDLE_POSITION_CONFIG}
            onNodeChange={({ node, pos }) => {
                if (openRef.current) {
                    return;
                }
                setTarget(node ? { node, pos } : null);
            }}
        >
            {/* Fixed-width gutter container prevents Floating UI width-jump overlap when ⚡ mounts/unmounts */}
            <div
                className={cn(
                    'flex shrink-0 flex-nowrap items-center justify-end gap-1 select-none',
                    onGenerateVisual ? 'w-[64px] pr-3.5' : 'w-[34px] pr-3',
                    topOffsetClass,
                )}
            >
                {canSpark && (
                    <Tooltip label={__('Generate visual from this block')} side="left">
                        <button
                            type="button"
                            aria-label={__('Generate visual from this block')}
                            data-testid="block-generate-visual"
                            onMouseDown={(e) => e.preventDefault()}
                            onClick={() => {
                                const active = lockedRef.current || target;
                                const text = active && textForVisual(editor.state.doc, active.node, active.pos);
                                const insertPos = active ? active.pos + active.node.nodeSize : null;
                                if (text && insertPos !== null) {
                                    onGenerateVisual({ text, insertPos });
                                }
                            }}
                            className="grid size-6 shrink-0 place-items-center rounded-full bg-[var(--ds-brand)] text-[var(--ds-on-brand)] shadow-[var(--ds-shadow-card-flat)] transition-transform hover:scale-105 hover:bg-[var(--ds-brand-emphasized)]"
                        >
                            <Zap className="size-3 fill-current" />
                        </button>
                    </Tooltip>
                )}
            <DropdownMenu
                modal={false}
                onOpenChange={(opened) => {
                    openRef.current = opened;
                    if (opened) {
                        lockedRef.current = target;
                    } else {
                        lockedRef.current = null;
                    }
                    editor.view.dispatch(editor.state.tr.setMeta('lockDragHandle', opened));
                }}
            >
                <DropdownMenuTrigger
                    className="grid h-7 w-[22px] shrink-0 cursor-grab place-items-center rounded text-[var(--ds-text-muted)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                    aria-label={__('Block actions')}
                    data-testid="block-handle"
                >
                    <GripVertical className="size-4" />
                </DropdownMenuTrigger>
                <DropdownMenuContent align="start" side="bottom" sideOffset={4} onCloseAutoFocus={(e) => e.preventDefault()}>
                    {canSpark && (
                        <>
                            <DropdownMenuItem onSelect={run(({ node, pos }) => onGenerateVisual({ text: textForVisual(editor.state.doc, node, pos), insertPos: pos + node.nodeSize }))}>
                                <Zap className="!text-[var(--ds-brand)]" /><span>{__('Generate visual')}</span>
                            </DropdownMenuItem>
                            <DropdownMenuSeparator />
                        </>
                    )}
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
            </div>
        </DragHandle>
    );
}

const MENTION_DOT = {
    orange: 'bg-[var(--ds-brand)]',
    blue: 'bg-[var(--ds-tint-blue-fg)]',
    emerald: 'bg-[var(--ds-green)]',
    violet: 'bg-[var(--ds-tint-violet-fg)]',
    amber: 'bg-[var(--ds-yellow)]',
    rose: 'bg-[var(--ds-danger)]',
    slate: 'bg-[var(--ds-text-muted)]',
};

const MentionList = forwardRef(function MentionList({ items, command, maxHeight = 280, origin = 'top left' }, ref) {
    const [active, setActive] = useState(0);
    const boxRef = useRef(null);

    useEffect(() => {
        setActive(0);
    }, [items]);

    useEffect(() => {
        boxRef.current?.querySelector(`[data-mention-idx="${active}"]`)?.scrollIntoView({ block: 'nearest' });
    }, [active]);

    useImperativeHandle(ref, () => ({
        onKeyDown: ({ event }) => {
            if (!items.length) {
                return false;
            }
            if (event.key === 'ArrowDown') {
                event.preventDefault();
                setActive((i) => (i + 1) % items.length);
                return true;
            }
            if (event.key === 'ArrowUp') {
                event.preventDefault();
                setActive((i) => (i - 1 + items.length) % items.length);
                return true;
            }
            if (event.key === 'Enter' || event.key === 'Tab') {
                event.preventDefault();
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
            ref={boxRef}
            className="motion-menu chat-scroll w-64 overflow-y-auto overscroll-contain rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] p-1.5 shadow-[var(--ds-shadow-popover)]"
            style={{ maxHeight, transformOrigin: origin }}
            data-state="open"
            role="listbox"
            data-testid="role-mention-menu"
        >
            {items.map((item, index) => (
                <button
                    key={item.key}
                    type="button"
                    role="option"
                    data-mention-idx={index}
                    aria-selected={index === active}
                    onMouseEnter={() => setActive(index)}
                    onMouseDown={(e) => {
                        e.preventDefault();
                        e.stopPropagation();
                        command(item);
                    }}
                    className={cn(
                        'flex hit h-9 w-full items-center gap-2 rounded-md px-2 text-left text-sm text-[var(--ds-text-primary)] transition-colors',
                        index === active && 'bg-[var(--ds-fill-ghost-hover)]',
                    )}
                >
                    {item.kind === 'create' ? (
                        <Plus className="size-4 shrink-0 text-[var(--ds-brand)]" />
                    ) : item.kind === 'team' ? (
                        <UsersRound className="size-4 shrink-0 text-[var(--ds-text-secondary)]" />
                    ) : (
                        <span className={cn('size-2.5 shrink-0 rounded-full', MENTION_DOT[item.color] || 'bg-[var(--ds-brand)]')} />
                    )}
                    <span className="min-w-0 flex-1 truncate font-medium">
                        {item.kind === 'create' ? __('Create role @:name', { name: item.name }) : `@${item.name}`}
                    </span>
                    {item.subtitle && (
                        <span className="shrink-0 text-[12px] text-[var(--ds-text-muted)]">{item.subtitle}</span>
                    )}
                </button>
            ))}
        </div>
    );
});

const ROLE_MENTION_KEY = new PluginKey('roleMention');

/** "@" opens business roles & teams autocomplete in the SOP editor, with 1-click inline role creation. */
export const RoleMention = Extension.create({
    name: 'roleMention',

    addOptions() {
        return {
            getItems: () => [],
            onCreateRole: null,
        };
    },

    addProseMirrorPlugins() {
        const opts = this.options;
        return [Suggestion({
            pluginKey: ROLE_MENTION_KEY,
            editor: this.editor,
            char: '@',
            allowSpaces: false,
            items: ({ query }) => {
                const raw = (query || '').trim();
                const q = raw.toLowerCase();
                const all = (typeof opts.getItems === 'function' ? opts.getItems() : []) || [];
                const matched = q
                    ? all.filter((it) => it.name.toLowerCase().includes(q) || (it.slug || '').includes(q))
                    : all;
                const list = matched.slice(0, 12);
                const exact = raw !== '' && all.some((it) => it.name.toLowerCase() === q);
                if (raw !== '' && !exact && typeof opts.onCreateRole === 'function') {
                    list.push({ key: `create-${raw}`, kind: 'create', name: raw });
                }
                return list;
            },
            command: ({ editor, range, props: item }) => {
                if (!item) return;
                if (item.kind === 'create' && typeof opts.onCreateRole === 'function') {
                    editor.chain().focus().deleteRange(range).insertContent([
                        { type: 'text', marks: [{ type: 'bold' }], text: `@${item.name}` },
                        { type: 'text', text: ' ' },
                    ]).run();
                    opts.onCreateRole(item.name);
                    return;
                }
                editor.chain().focus().deleteRange(range).insertContent([
                    { type: 'text', marks: [{ type: 'bold' }], text: `@${item.name}` },
                    { type: 'text', text: ' ' },
                ]).run();
            },
            render: () => {
                let renderer = null;
                let lastProps = null;
                let raf = 0;

                const place = (props) => {
                    if (props) lastProps = props;
                    if (!renderer || !lastProps) return;
                    const box = lastProps.clientRect?.();
                    if (!box) return;
                    const menu = renderer.element.firstElementChild;
                    const width = menu?.offsetWidth || 256;
                    const estimated = Math.min(280, Math.max(44, (lastProps.items?.length || 1) * 36 + 8));
                    const height = menu ? Math.min(280, menu.scrollHeight || estimated) : estimated;
                    const pos = computePopdownPlacement(box, { width, height, maxHeight: 280, preferredSide: 'bottom' });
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
                    if (props) lastProps = props;
                    cancelAnimationFrame(raf);
                    raf = requestAnimationFrame(() => place());
                };

                const onViewport = () => schedulePlace();

                return {
                    onStart: (props) => {
                        renderer = new ReactRenderer(MentionList, { props, editor: props.editor });
                        layerElement().appendChild(renderer.element);
                        place(props);
                        window.addEventListener('resize', onViewport);
                        window.addEventListener('scroll', onViewport, true);
                    },
                    onUpdate: (props) => {
                        renderer?.updateProps(props);
                        schedulePlace(props);
                    },
                    onKeyDown: (props) => {
                        if (props.event.key === 'Escape') {
                            renderer?.destroy();
                            renderer = null;
                            return true;
                        }
                        return renderer?.ref?.onKeyDown(props) ?? false;
                    },
                    onExit: () => {
                        cancelAnimationFrame(raf);
                        window.removeEventListener('resize', onViewport);
                        window.removeEventListener('scroll', onViewport, true);
                        renderer?.element.remove();
                        renderer?.destroy();
                        renderer = null;
                        lastProps = null;
                    },
                };
            },
        })];
    },
});
