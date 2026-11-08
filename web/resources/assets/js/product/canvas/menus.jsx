import { forwardRef, useEffect, useImperativeHandle, useState } from 'react';
import { Extension } from '@tiptap/core';
import { ReactRenderer } from '@tiptap/react';
import { BubbleMenu } from '@tiptap/react/menus';
import DragHandle from '@tiptap/extension-drag-handle-react';
import Suggestion from '@tiptap/suggestion';
import { TextSelection } from '@tiptap/pm/state';
import { ArrowDown, ArrowUp, Bold, Code, Copy, GripVertical, Heading1, Heading2, Heading3, Highlighter, Italic, Link, List, ListChecks, ListOrdered, MousePointerClick, Minus, Quote, Strikethrough, Trash2, Type, Underline, SquareCode, Repeat } from 'lucide-react';
import { __ } from '../../base/translate';
import { cn } from '../lib';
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

/** A new step goes after the step the cursor is in, never inside it. */
export function insertEtape(editor, range = null) {
    const chain = editor.chain().focus();
    if (range) {
        chain.deleteRange(range);
    }
    return chain.command(({ tr, state }) => {
        const $from = tr.selection.$from;
        let at = null;
        for (let depth = $from.depth; depth > 0; depth--) {
            if ($from.node(depth).type.name === 'etape') {
                at = $from.after(depth);
            }
        }
        const node = state.schema.nodes.etape.createAndFill({ action: 'left_click' });
        if (at === null) {
            const parent = $from.parent;
            // An empty line becomes the step; otherwise the step follows the block.
            at = parent.content.size === 0 && $from.depth === 1 ? $from.before(1) : $from.after(1);
            if (parent.content.size === 0 && $from.depth === 1) {
                tr.replaceWith(at, $from.after(1), node);
                return true;
            }
        }
        tr.insert(at, node);
        return true;
    }).run();
}

const INSERTS = () => [
    { key: 'etape', icon: MousePointerClick, label: __('Step of the scenario'), run: (editor, range) => insertEtape(editor, range) },
    { key: 'divider', icon: Minus, label: __('Divider'), run: (editor, range) => editor.chain().focus().deleteRange(range).setHorizontalRule().run() },
];

function slashItems(query) {
    const q = query.trim().toLowerCase();
    const items = [
        ...BLOCKS().map((b) => ({ ...b, run: (editor, range) => b.apply(editor.chain().focus().deleteRange(range)).run() })),
        ...INSERTS(),
    ];
    return q ? items.filter((i) => i.label.toLowerCase().includes(q)) : items;
}

/** The list under a "/": arrows to move, Enter to choose, Escape to leave the text as it is. */
const SlashList = forwardRef(function SlashList({ items, command }, ref) {
    const [active, setActive] = useState(0);
    useEffect(() => setActive(0), [items]);

    useImperativeHandle(ref, () => ({
        onKeyDown: ({ event }) => {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                const step = event.key === 'ArrowDown' ? 1 : -1;
                setActive((i) => (i + step + items.length) % Math.max(items.length, 1));
                return true;
            }
            if (event.key === 'Enter' && items[active]) {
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
        <div className="motion-menu max-h-80 w-60 overflow-y-auto rounded-xl border border-stroke bg-surface p-1 shadow-float" data-state="open" role="listbox" data-testid="slash-menu">
            {items.map((item, index) => (
                <button
                    key={item.key}
                    type="button"
                    role="option"
                    aria-selected={index === active}
                    onMouseEnter={() => setActive(index)}
                    onMouseDown={(e) => {
                        e.preventDefault();
                        command(item);
                    }}
                    className={cn('flex h-9 w-full items-center gap-2 rounded-md px-2 text-left text-sm text-label-1', index === active && 'bg-fill-1')}
                >
                    <item.icon className="size-4 text-label-2" />
                    {item.label}
                </button>
            ))}
        </div>
    );
});

/** "/" opens the blocks, as in Avatawork's editor and in the composer. */
export const SlashCommand = Extension.create({
    name: 'slashCommand',

    addProseMirrorPlugins() {
        return [Suggestion({
            editor: this.editor,
            char: '/',
            items: ({ query }) => slashItems(query),
            command: ({ editor, range, props }) => props.run(editor, range),
            render: () => {
                let renderer = null;
                const place = (rect) => {
                    const box = rect?.();
                    if (box && renderer) {
                        Object.assign(renderer.element.style, { position: 'fixed', left: `${box.left}px`, top: `${box.bottom + 6}px`, zIndex: 60 });
                    }
                };
                return {
                    onStart: (props) => {
                        renderer = new ReactRenderer(SlashList, { props, editor: props.editor });
                        document.body.appendChild(renderer.element);
                        place(props.clientRect);
                    },
                    onUpdate: (props) => {
                        renderer?.updateProps(props);
                        place(props.clientRect);
                    },
                    onKeyDown: (props) => {
                        if (props.event.key === 'Escape') {
                            renderer?.destroy();
                            renderer?.element.remove();
                            renderer = null;
                            return true;
                        }
                        return renderer?.ref?.onKeyDown(props) ?? false;
                    },
                    onExit: () => {
                        renderer?.destroy();
                        renderer?.element.remove();
                        renderer = null;
                    },
                };
            },
        })];
    },
});

function MarkButton({ editor, mark, icon: Icon, label, onClick }) {
    return (
        <button
            type="button"
            title={label}
            aria-label={label}
            aria-pressed={editor.isActive(mark)}
            onMouseDown={(e) => e.preventDefault()}
            onClick={onClick}
            className={cn('grid size-8 place-items-center rounded-md text-label-2 hover:bg-fill-1 hover:text-label-1', editor.isActive(mark) && 'bg-fill-2 text-label-1')}
        >
            <Icon className="size-4" />
        </button>
    );
}

/** On a selection: the marks of Avatawork's bubble toolbar. */
export function BubbleBar({ editor }) {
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
    return (
        <BubbleMenu
            editor={editor}
            shouldShow={({ editor: e, state, view }) => e.isEditable && view.hasFocus() && state.selection instanceof TextSelection && !state.selection.empty && !e.isActive('codeBlock')}
            className="flex items-center gap-0.5 rounded-lg border border-stroke bg-surface p-1 shadow-float"
            data-testid="bubble-bar"
        >
            {marks.map((m) => <MarkButton key={m.mark} editor={editor} mark={m.mark} icon={m.icon} label={m.label} onClick={m.run} />)}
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
    const isText = target?.node && target.node.type.name !== 'etape';

    return (
        <DragHandle editor={editor} onNodeChange={({ node, pos }) => setTarget(node ? { node, pos } : null)}>
            <DropdownMenu modal={false}>
                <DropdownMenuTrigger
                    className="mr-1 grid h-7 w-5 cursor-grab place-items-center rounded text-label-3 hover:bg-fill-1 hover:text-label-1"
                    aria-label={__('Block actions')}
                    data-testid="block-handle"
                >
                    <GripVertical className="size-4" />
                </DropdownMenuTrigger>
                <DropdownMenuContent align="start" side="left">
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
