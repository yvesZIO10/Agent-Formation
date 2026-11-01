'use strict';

import { Editor, Extension } from '@tiptap/core';
import StarterKit from '@tiptap/starter-kit';
import { TaskItem, TaskList } from '@tiptap/extension-list';
import { TableKit } from '@tiptap/extension-table';
import Highlight from '@tiptap/extension-highlight';
import { Placeholder } from '@tiptap/extensions';
import { DOMParser as ProseMirrorParser, DOMSerializer, Slice } from '@tiptap/pm/model';
import { EditorState, Plugin, PluginKey, Selection, TextSelection } from '@tiptap/pm/state';
import { Decoration, DecorationSet } from '@tiptap/pm/view';
import { __ } from '../base/translate';
import { BlockEditorChrome } from './block-editor-chrome';

/**
 * The document editor's writing surface, on Tiptap (ProseMirror).
 *
 * What is stored and sent to the server stays the block JSON it already knows:
 * `{ blocks: [{ id, type, data }] }`, inline formatting as HTML in `data`.
 * This module converts that JSON to a ProseMirror document and back, and keeps
 * one stable id per top-level block (comments, presence and the server merge
 * all key on it).
 */

const BLOCK_NODES = [
    'paragraph',
    'heading',
    'bulletList',
    'orderedList',
    'taskList',
    'blockquote',
    'codeBlock',
    'table',
    'horizontalRule',
];

const overlayKey = new PluginKey('avataOverlay');

function escapeHtml(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function newBlockId() {
    const bytes = crypto.getRandomValues(new Uint8Array(8));
    return Array.from(bytes, byte => byte.toString(36).padStart(2, '0')).join('').slice(0, 10);
}

// A template's grey line, kept while its paragraph or heading is empty.
function hintAttribute(data) {
    return data.hint && String(data.text ?? '').trim() === '' ? ` data-hint="${escapeHtml(data.hint)}"` : '';
}

function headingLevel(value) {
    return Math.max(1, Math.min(3, Number(value) || 2));
}

function listItemParts(item) {
    if (item === null || typeof item !== 'object') {
        return { content: String(item ?? ''), checked: false, children: [] };
    }

    return {
        content: String(item.content ?? item.text ?? ''),
        checked: Boolean(item.meta?.checked ?? item.checked),
        children: Array.isArray(item.items) ? item.items : [],
    };
}

function listHtml(items, style, meta = {}, attributes = '') {
    const rows = (Array.isArray(items) ? items : []).map((item) => {
        const { content, checked, children } = listItemParts(item);
        const nested = children.length > 0 ? listHtml(children, style) : '';
        const task = style === 'checklist' ? ` data-type="taskItem" data-checked="${checked}"` : '';

        return `<li${task}><p>${content}</p>${nested}</li>`;
    }).join('');

    if (rows === '') {
        return '';
    }

    if (style === 'checklist') {
        return `<ul data-type="taskList"${attributes}>${rows}</ul>`;
    }

    if (style === 'ordered') {
        const start = Number(meta?.start) > 1 ? ` start="${Math.floor(Number(meta.start))}"` : '';
        return `<ol${start}${attributes}>${rows}</ol>`;
    }

    return `<ul${attributes}>${rows}</ul>`;
}

function tableHtml(data, attributes) {
    const rows = (Array.isArray(data.content) ? data.content : []).filter(Array.isArray);

    if (rows.length === 0) {
        return '';
    }

    const body = rows.map((row, rowIndex) => {
        const tag = data.withHeadings && rowIndex === 0 ? 'th' : 'td';
        return `<tr>${row.map(cell => `<${tag}><p>${cell ?? ''}</p></${tag}>`).join('')}</tr>`;
    }).join('');

    return `<table${attributes}><tbody>${body}</tbody></table>`;
}

export function blockToHtml(block, customBlocks = {}) {
    const type = String(block?.type || '');
    const data = block?.data && typeof block.data === 'object' ? block.data : {};
    const id = block?.id ? ` data-block-id="${escapeHtml(block.id)}"` : '';

    if (customBlocks[type]) {
        return customBlocks[type].toHtml(block, id);
    }

    switch (type) {
        case 'paragraph':
            return `<p${id}${hintAttribute(data)}>${data.text ?? ''}</p>`;
        case 'header': {
            const level = headingLevel(data.level);
            return `<h${level}${id}${hintAttribute(data)}>${data.text ?? ''}</h${level}>`;
        }
        case 'list':
            return listHtml(
                data.items,
                ['ordered', 'checklist'].includes(data.style) ? data.style : 'unordered',
                data.meta,
                id
            );
        case 'checklist':
            return listHtml(data.items, 'checklist', {}, id);
        case 'quote': {
            // The quote is one prose block here: an old caption becomes its last line.
            const caption = String(data.caption || '').trim() ? `<p>— ${data.caption}</p>` : '';
            return `<blockquote${id}><p>${data.text ?? ''}</p>${caption}</blockquote>`;
        }
        case 'code':
            return `<pre${id}><code>${escapeHtml(data.code ?? '')}</code></pre>`;
        case 'table':
            return tableHtml(data, id);
        case 'delimiter':
            return `<hr${id}>`;
        default:
            return '';
    }
}

export function blocksToHtml(value, customBlocks = {}) {
    const blocks = Array.isArray(value) ? value : (Array.isArray(value?.blocks) ? value.blocks : []);
    return blocks.map(block => blockToHtml(block, customBlocks)).join('');
}

function textblocksHtml(node, inline) {
    const parts = [];

    node.descendants((child) => {
        if (child.isTextblock) {
            parts.push(inline(child));
            return false;
        }

        return true;
    });

    return parts.join('<br>');
}

function isListNode(node) {
    return ['bulletList', 'orderedList', 'taskList'].includes(node.type.name);
}

function listItems(list, inline) {
    const items = [];

    list.forEach((item) => {
        const parts = [];
        const children = [];

        item.forEach((child) => {
            if (isListNode(child)) {
                children.push(...listItems(child, inline));
            } else {
                parts.push(child.isTextblock ? inline(child) : textblocksHtml(child, inline));
            }
        });

        items.push({ content: parts.join('<br>'), meta: {}, items: children });
    });

    return items;
}

// The server's checklist is flat: `{ text, checked }` per item.
function taskItems(list, inline) {
    const items = [];

    list.forEach((item) => {
        const parts = [];
        const nested = [];

        item.forEach((child) => {
            if (isListNode(child)) {
                nested.push(...taskItems(child, inline));
            } else {
                parts.push(child.isTextblock ? inline(child) : textblocksHtml(child, inline));
            }
        });

        items.push({ text: parts.join('<br>'), checked: Boolean(item.attrs.checked) }, ...nested);
    });

    return items;
}

function nodeToBlock(node, inline, customBlocks) {
    const custom = Object.entries(customBlocks).find(([, spec]) => spec.nodeName === node.type.name);

    if (custom) {
        return { type: custom[0], data: custom[1].fromNode(node, inline) };
    }

    const hint = node.attrs.hint && node.content.size === 0 ? { hint: node.attrs.hint } : {};

    switch (node.type.name) {
        case 'paragraph':
            return { type: 'paragraph', data: { text: inline(node), ...hint } };
        case 'heading':
            return { type: 'header', data: { text: inline(node), level: headingLevel(node.attrs.level), ...hint } };
        case 'bulletList':
            return { type: 'list', data: { style: 'unordered', meta: {}, items: listItems(node, inline) } };
        case 'orderedList':
            return {
                type: 'list',
                data: {
                    style: 'ordered',
                    meta: { start: Number(node.attrs.start) || 1, counterType: 'numeric' },
                    items: listItems(node, inline),
                },
            };
        case 'taskList':
            return { type: 'checklist', data: { items: taskItems(node, inline) } };
        case 'blockquote':
            return { type: 'quote', data: { text: textblocksHtml(node, inline), caption: '', alignment: 'left' } };
        case 'codeBlock':
            return { type: 'code', data: { code: node.textContent } };
        case 'table': {
            const content = [];
            let withHeadings = false;

            node.forEach((row, _offset, rowIndex) => {
                const cells = [];
                row.forEach((cell) => {
                    withHeadings = withHeadings || (rowIndex === 0 && cell.type.name === 'tableHeader');
                    cells.push(textblocksHtml(cell, inline));
                });
                content.push(cells);
            });

            return { type: 'table', data: { withHeadings, content } };
        }
        case 'horizontalRule':
            return { type: 'delimiter', data: {} };
        default:
            return null;
    }
}

function blockIdTransaction(state) {
    const seen = new Set();
    let tr = null;

    state.doc.forEach((node, offset) => {
        if (!('blockId' in node.attrs)) {
            return;
        }

        const id = node.attrs.blockId;

        if (id && !seen.has(id)) {
            seen.add(id);
            return;
        }

        // A new block, or the second half of a split or a paste that kept the id.
        const next = newBlockId();
        seen.add(next);
        tr = (tr || state.tr).setNodeMarkup(offset, undefined, { ...node.attrs, blockId: next });
    });

    return tr ? tr.setMeta('addToHistory', false) : null;
}

function overlayDecorations(doc, specs = []) {
    return specs.map((spec) => {
        if (spec.widget !== undefined) {
            return Decoration.widget(spec.widget, spec.dom, { side: spec.side ?? 1, key: spec.key });
        }

        if (spec.node !== undefined) {
            const node = doc.nodeAt(spec.node);
            return node
                ? Decoration.node(spec.node, spec.node + node.nodeSize, { class: spec.class, ...(spec.attrs || {}) })
                : null;
        }

        return spec.to > spec.from
            ? Decoration.inline(spec.from, spec.to, { class: spec.class, ...(spec.attrs || {}) })
            : null;
    }).filter(Boolean);
}

// A task's box is the application's checkbox.
const CheckItem = TaskItem.extend({
    addNodeView() {
        const create = this.parent?.();

        return (props) => {
            const view = create(props);
            view.dom.querySelector('input[type="checkbox"]')?.classList.add('checkbox');
            return view;
        };
    },
});

function blockSupport(types) {
    return Extension.create({
        name: 'avataBlocks',

        addGlobalAttributes() {
            return [{
                types,
                attributes: {
                    blockId: {
                        default: null,
                        keepOnSplit: false,
                        parseHTML: element => element.getAttribute('data-block-id'),
                        renderHTML: attributes => (attributes.blockId ? { 'data-block-id': attributes.blockId } : {}),
                    },
                },
            }, {
                types: ['paragraph', 'heading'],
                attributes: {
                    hint: {
                        default: null,
                        keepOnSplit: false,
                        parseHTML: element => element.getAttribute('data-hint'),
                        renderHTML: attributes => (attributes.hint ? { 'data-hint': attributes.hint } : {}),
                    },
                },
            }];
        },

        addProseMirrorPlugins() {
            return [
                new Plugin({
                    key: new PluginKey('avataBlockId'),
                    appendTransaction: (transactions, _oldState, newState) => (
                        transactions.some(transaction => transaction.docChanged)
                            ? blockIdTransaction(newState)
                            : null
                    ),
                }),
                // Named sets of decorations the host page paints over the text
                // (comment markers, the AI selection and draft). They never
                // touch the document.
                new Plugin({
                    key: overlayKey,
                    state: {
                        init: () => ({}),
                        apply(tr, value) {
                            let next = value;

                            if (tr.docChanged) {
                                next = {};
                                Object.entries(value).forEach(([name, set]) => {
                                    next[name] = set.map(tr.mapping, tr.doc);
                                });
                            }

                            const meta = tr.getMeta(overlayKey);
                            if (meta) {
                                next = { ...next };
                                if (meta.specs === null) {
                                    delete next[meta.name];
                                } else {
                                    next[meta.name] = DecorationSet.create(tr.doc, overlayDecorations(tr.doc, meta.specs));
                                }
                            }

                            return next;
                        },
                    },
                    props: {
                        decorations(state) {
                            const sets = Object.values(overlayKey.getState(state));
                            return sets.length > 0
                                ? DecorationSet.create(state.doc, sets.flatMap(set => set.find()))
                                : null;
                        },
                    },
                }),
            ];
        },
    });
}

export class BlockEditor {
    constructor({
        holder,
        data = null,
        readOnly = false,
        autofocus = false,
        placeholder = '',
        onChange = null,
        onTransaction = null,
        customBlocks = {},
        extensions = [],
        commands = [],
        // A line saying who wrote the block at `index`, for its menu; or null.
        describeBlock = null,
        // `{ text | icon, label }` shown beside the block on hover (who wrote
        // it, when it is not the reader); or null.
        markBlock = null,
        // "@" in the text: `query => [{ title, href }]`, the pages offered as a link; or null.
        mention = null,
        // Tiptap extensions this page does without (its readers cannot show them).
        without = [],
    } = {}) {
        // Alpine keeps this instance in reactive data; a proxied ProseMirror
        // state throws on the first transaction. Vue's reactivity skips
        // objects carrying this flag.
        Object.defineProperty(this, '__v_skip', { value: true });

        this.holder = holder;
        this.customBlocks = customBlocks;
        this.onChange = onChange;
        this.silent = 0;

        const custom = Object.values(customBlocks).map(spec => spec.nodeName);

        this.tiptap = new Editor({
            element: holder,
            editable: !readOnly,
            autofocus: autofocus ? 'start' : false,
            content: blocksToHtml(data, customBlocks),
            // Stored text comes back as it was written, spaces included.
            parseOptions: { preserveWhitespace: true },
            extensions: [
                StarterKit.configure({
                    heading: { levels: [1, 2, 3] },
                    dropcursor: { color: 'var(--color-content-dimmed)', width: 2 },
                    link: {
                        openOnClick: false,
                        HTMLAttributes: { target: null, rel: null, class: null },
                    },
                    ...Object.fromEntries(without.map(name => [name, false])),
                }),
                ...(without.includes('taskList') ? [] : [TaskList, CheckItem.configure({
                    nested: true,
                    // The box is named by its line, in the document's own language.
                    a11y: { checkboxLabel: node => node.textContent || __('Checklist') },
                })]),
                ...(without.includes('table') ? [] : [TableKit.configure({ table: { resizable: false } })]),
                Highlight,
                Placeholder.configure({
                    showOnlyCurrent: false,
                    // Hints sit on top-level lines only. Nested ones, never shown, broke undo: taking
                    // back a line turned into a list under another list threw in Tiptap 3.31 (02/10).
                    includeChildren: false,
                    placeholder: props => props.node.attrs.hint || (
                        props.hasAnchor && props.editor.state.doc.resolve(props.pos).depth === 0
                            ? (typeof placeholder === 'function' ? placeholder(props) : placeholder)
                            : ''
                    ),
                }),
                blockSupport([...BLOCK_NODES, ...custom]),
                ...extensions,
            ],
            onUpdate: () => {
                if (this.silent === 0) {
                    this.onChange?.();
                }
            },
            onTransaction: ({ transaction }) => {
                onTransaction?.({
                    docChanged: transaction.docChanged,
                    selectionChanged: transaction.selectionSet,
                });
            },
        });
        Object.defineProperty(this.tiptap, '__v_skip', { value: true });

        this.quietly(() => this.assignBlockIds());
        // The empty line Tiptap keeps after a last block that is not a paragraph is
        // added now, quietly: at the first transaction it was a change, saves leave
        // blank lines out, so every opening saved the page in the opener's name (01/10).
        this.quietly(() => this.view.dispatch(this.state.tr.setMeta('addToHistory', false)));
        this.isReady = Promise.resolve();

        // The calls the pages already made on their previous editor.
        this.blocks = {
            insert: (type, blockData = {}, _config = {}, index = undefined, focus = false) => {
                this.insertBlocks(
                    Number.isInteger(index) ? index : this.currentBlockIndex() + 1,
                    [{ type, data: blockData }],
                    { focus }
                );
            },
            delete: (index = this.currentBlockIndex()) => this.replaceBlocks(index, index, []),
            getBlocksCount: () => this.state.doc.childCount,
            getCurrentBlockIndex: () => this.currentBlockIndex(),
        };

        this.chrome = new BlockEditorChrome(this, { commands, describeBlock, markBlock, mention });
    }

    get state() {
        return this.tiptap.state;
    }

    get view() {
        return this.tiptap.view;
    }

    get editable() {
        return this.tiptap.isEditable;
    }

    quietly(callback) {
        this.silent += 1;

        try {
            return callback();
        } finally {
            this.silent -= 1;
        }
    }

    assignBlockIds() {
        const tr = blockIdTransaction(this.state);

        if (tr) {
            this.view.dispatch(tr);
        }
    }

    parse(html) {
        // An inert document: nothing in the stored HTML runs or loads.
        const body = new window.DOMParser().parseFromString(`<body>${html}</body>`, 'text/html').body;
        return ProseMirrorParser.fromSchema(this.tiptap.schema).parse(body, { preserveWhitespace: true });
    }

    fragmentFor(blocks) {
        const html = blocksToHtml(blocks, this.customBlocks);
        return html === '' ? null : this.parse(html).content;
    }

    toBlock(node) {
        const serializer = DOMSerializer.fromSchema(this.tiptap.schema);
        const inline = (textblock) => {
            const container = document.createElement('div');
            container.appendChild(serializer.serializeFragment(textblock.content));
            return container.innerHTML;
        };
        const block = nodeToBlock(node, inline, this.customBlocks);

        return block && node.attrs.blockId ? { id: node.attrs.blockId, ...block } : block;
    }

    /** The stored form of the block at `index`. */
    blockData(index) {
        const block = this.blockAt(index);
        return block ? this.toBlock(block.node) : null;
    }

    saveSync() {
        const blocks = [];

        this.state.doc.forEach((node) => {
            // Blank lines are spacing while writing (the last one is always
            // there to type into); they are not content.
            if (node.type.name === 'paragraph' && node.content.size === 0 && !node.attrs.hint) {
                return;
            }

            const block = this.toBlock(node);

            if (block) {
                blocks.push(block);
            }
        });

        return { time: Date.now(), blocks, version: '2.0.0' };
    }

    save() {
        return Promise.resolve(this.saveSync());
    }

    /**
     * Replace the whole document and forget the undo history (a remote or
     * restored version). The caret stays in its block when that block survives.
     */
    render(data) {
        const { $from } = this.state.selection;
        const caret = this.hasFocus()
            ? { id: this.blockId($from.index(0)), offset: $from.pos - this.blockPos($from.index(0)) }
            : null;

        this.quietly(() => {
            this.view.updateState(EditorState.create({
                doc: this.parse(blocksToHtml(data, this.customBlocks)),
                plugins: this.state.plugins,
            }));
            this.assignBlockIds();

            const block = caret ? this.blockAt(this.blockIndexById(caret.id)) : null;

            if (block) {
                const pos = Math.min(block.pos + caret.offset, block.pos + block.node.nodeSize - 1);
                this.view.dispatch(this.state.tr
                    .setSelection(TextSelection.near(this.state.doc.resolve(pos)))
                    .setMeta('addToHistory', false));
            }
        });
        this.chrome.refresh();

        return Promise.resolve();
    }

    /** What `blocks` will look like once in the document, for a preview. */
    renderBlocks(blocks, { inline = false } = {}) {
        const fragment = this.fragmentFor(blocks);

        if (!fragment) {
            return document.createDocumentFragment();
        }

        return DOMSerializer.fromSchema(this.tiptap.schema)
            .serializeFragment(inline ? fragment.firstChild.content : fragment);
    }

    text() {
        return this.tiptap.getText({ blockSeparator: '\n\n' });
    }

    textBetween(from, to) {
        return this.state.doc.textBetween(from, to, '\n');
    }

    hasFocus() {
        return this.view.hasFocus();
    }

    canUndo() {
        return this.tiptap.can().undo();
    }

    canRedo() {
        return this.tiptap.can().redo();
    }

    undo() {
        return this.tiptap.chain().focus().undo().run();
    }

    redo() {
        return this.tiptap.chain().focus().redo().run();
    }

    blockAt(index) {
        const { doc } = this.state;

        if (!Number.isInteger(index) || index < 0 || index >= doc.childCount) {
            return null;
        }

        let pos = 0;
        for (let i = 0; i < index; i += 1) {
            pos += doc.child(i).nodeSize;
        }

        return { index, pos, node: doc.child(index) };
    }

    allBlocks() {
        const blocks = [];
        this.state.doc.forEach((node, pos, index) => blocks.push({ index, pos, node }));
        return blocks;
    }

    /** Position in front of the block at `index`, or the end of the document. */
    blockPos(index) {
        return this.blockAt(index)?.pos ?? this.state.doc.content.size;
    }

    blockId(index) {
        return this.blockAt(index)?.node.attrs.blockId || null;
    }

    blockIndexById(id) {
        let found = -1;

        if (id) {
            this.state.doc.forEach((node, _offset, index) => {
                if (found < 0 && node.attrs.blockId === id) {
                    found = index;
                }
            });
        }

        return found;
    }

    blockElement(index) {
        const block = this.blockAt(index);
        const dom = block ? this.view.nodeDOM(block.pos) : null;

        return dom instanceof HTMLElement ? dom : null;
    }

    /** From the first to the last place text can go inside the block; null for a block without text. */
    blockTextRange(index) {
        const block = this.blockAt(index);

        if (!block || block.node.isLeaf) {
            return null;
        }

        const { doc } = this.state;
        const start = Selection.findFrom(doc.resolve(block.pos + 1), 1, true);
        const end = Selection.findFrom(doc.resolve(block.pos + block.node.nodeSize - 1), -1, true);

        return start && end && end.to >= start.from ? { from: start.from, to: end.to } : null;
    }

    currentBlockIndex() {
        return this.state.selection.$from.index(0);
    }

    blockRange(from, to) {
        const { doc } = this.state;
        const start = doc.resolve(from).index(0);
        const $to = doc.resolve(to);
        // A selection dragged to the very start of the next block does not include it.
        const end = to > from && $to.depth > 0 && $to.parentOffset === 0 && $to.index(0) > start
            ? $to.index(0) - 1
            : $to.index(0);

        return { start, end: Math.min(Math.max(start, end), doc.childCount - 1) };
    }

    /** The selected range; in read-only mode ProseMirror does not track it, so read the page's. */
    selectionRange() {
        if (this.editable) {
            const { from, to } = this.state.selection;
            return { from, to };
        }

        const selection = window.getSelection();

        if (!selection || selection.rangeCount === 0 || !this.view.dom.contains(selection.anchorNode)) {
            return null;
        }

        try {
            const anchor = this.view.posAtDOM(selection.anchorNode, selection.anchorOffset);
            const focus = this.view.posAtDOM(selection.focusNode, selection.focusOffset);
            return { from: Math.min(anchor, focus), to: Math.max(anchor, focus) };
        } catch {
            return null;
        }
    }

    rangeRect({ from, to }) {
        const start = this.view.coordsAtPos(from);
        const end = this.view.coordsAtPos(to);
        const left = Math.min(start.left, end.left);
        const right = Math.max(start.right, end.right);
        const top = Math.min(start.top, end.top);
        const bottom = Math.max(start.bottom, end.bottom);

        return { left, right, top, bottom, width: right - left, height: bottom - top };
    }

    insertBlocks(index, blocks, { focus = false } = {}) {
        const fragment = this.fragmentFor(blocks);

        if (!fragment) {
            return;
        }

        const pos = this.blockPos(Math.max(0, index));
        let tr = this.state.tr.insert(pos, fragment);

        if (focus) {
            tr = tr.setSelection(TextSelection.near(tr.doc.resolve(pos + fragment.size), -1)).scrollIntoView();
        }

        this.view.dispatch(tr);
    }

    /** Replace blocks `start`..`end` (inclusive) in one undo step; an empty list deletes them. */
    replaceBlocks(start, end, blocks, { focus = false } = {}) {
        const first = this.blockAt(start);
        const last = this.blockAt(end);

        if (!first || !last) {
            return;
        }

        const to = last.pos + last.node.nodeSize;
        const fragment = this.fragmentFor(blocks)
            // A document always keeps one block.
            || (this.state.doc.childCount === end - start + 1
                ? this.tiptap.schema.nodes.paragraph.create()
                : null);
        let tr = fragment
            ? this.state.tr.replaceWith(first.pos, to, fragment)
            : this.state.tr.delete(first.pos, to);

        if (focus) {
            const at = Math.min(first.pos + (fragment?.size ?? 0), tr.doc.content.size);
            tr = tr.setSelection(TextSelection.near(tr.doc.resolve(at), -1)).scrollIntoView();
        }

        this.view.dispatch(tr);
    }

    /**
     * Replace a stretch of text. A lone paragraph flows into the sentence
     * around it; anything else splits the block, as a paste would.
     */
    replaceRange({ from, to }, blocks) {
        const fragment = this.fragmentFor(blocks);

        if (!fragment) {
            return;
        }

        const open = fragment.childCount === 1 && fragment.firstChild.type.name === 'paragraph' ? 1 : 0;
        this.view.dispatch(
            this.state.tr.replaceRange(from, to, new Slice(fragment, open, open)).scrollIntoView()
        );
    }

    /**
     * Bring the document to `blocks`, rewriting only the stretch that differs,
     * in one step undo takes back. Returns whether anything changed.
     */
    syncBlocks(blocks) {
        const next = [];
        this.fragmentFor(blocks)?.forEach(node => next.push(node));
        // Blank lines are not content: they are neither compared nor kept apart.
        const current = this.allBlocks().filter(({ node }) => !(
            node.type.name === 'paragraph' && node.content.size === 0 && !node.attrs.hint
        ));
        let start = 0;

        while (start < current.length && start < next.length && current[start].node.eq(next[start])) {
            start += 1;
        }

        let last = current.length - 1;
        let lastNext = next.length - 1;

        while (last >= start && lastNext >= start && current[last].node.eq(next[lastNext])) {
            last -= 1;
            lastNext -= 1;
        }

        if (last < start && lastNext < start) {
            return false;
        }

        const before = current[start - 1];
        const from = last >= start
            ? current[start].pos
            : (before ? before.pos + before.node.nodeSize : 0);
        const to = last >= start ? current[last].pos + current[last].node.nodeSize : from;
        const nodes = next.slice(start, lastNext + 1);

        this.view.dispatch(nodes.length > 0
            ? this.state.tr.replaceWith(from, to, nodes)
            : this.state.tr.delete(from, to));

        return true;
    }

    moveBlock(index, delta) {
        const block = this.blockAt(index);
        const target = this.blockAt(index + delta);

        if (!block || !target) {
            return;
        }

        const tr = this.state.tr.delete(block.pos, block.pos + block.node.nodeSize);
        const insertAt = delta < 0 ? target.pos : target.pos + target.node.nodeSize - block.node.nodeSize;

        this.view.dispatch(tr.insert(insertAt, block.node).scrollIntoView());
    }

    /** Paint a named set of decorations; `null` removes it. See `overlayDecorations` for the specs. */
    setOverlay(name, specs) {
        this.view.dispatch(
            this.state.tr.setMeta(overlayKey, { name, specs }).setMeta('addToHistory', false)
        );
    }

    /** Where a named overlay sits now, after the edits made since it was set. */
    overlayRange(name) {
        const found = overlayKey.getState(this.state)[name]?.find() || [];

        return found.length > 0
            ? { from: Math.min(...found.map(item => item.from)), to: Math.max(...found.map(item => item.to)) }
            : null;
    }

    destroy() {
        this.chrome.destroy();
        this.tiptap.destroy();
    }
}
