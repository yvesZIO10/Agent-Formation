'use strict';

import { NodeSelection, TextSelection } from '@tiptap/pm/state';
import { __ } from '../base/translate';

/**
 * The controls around the text of a BlockEditor: the toolbar over a selection,
 * the "+" and handle beside a block, and the "/" menu. Plain DOM, drawn with
 * the classes of editor.css, so every page that mounts a BlockEditor gets them.
 *
 * The host page adds its own commands (Ask AI, Comment…) through `commands`:
 * `{ id, icon, label, shortcut, contexts: ['selection', 'block', 'slash'], run(context) }`.
 * A `prominent` command leads the selection toolbar, with its label. From the
 * "/" menu, a command that returns entries (`{ icon, label, run }`) opens them
 * in its place: a list to pick from where the person is writing.
 */

function el(tag, className = '', attributes = {}) {
    const node = document.createElement(tag);
    node.className = className;
    Object.entries(attributes).forEach(([name, value]) => node.setAttribute(name, value));
    return node;
}

function iconButton(className, icon, label, attributes = {}) {
    const button = el('button', className, { type: 'button', 'aria-label': label, 'x-tooltip.raw': label, ...attributes });
    button.appendChild(el('i', `ti ${icon}`, { 'aria-hidden': 'true' }));
    return button;
}

function fold(value) {
    return String(value).toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').trim();
}

// What a block can be turned into, among the nodes this editor has. `apply`
// runs on a chain whose selection is plain paragraphs, so the toggles always
// switch on.
function blockKinds(schema) {
    return [
        { node: 'paragraph', icon: 'ti-typography', label: __('Text'), apply: chain => chain.setParagraph() },
        { node: 'heading', icon: 'ti-h-1', label: `${__('Heading')} 1`, apply: chain => chain.setHeading({ level: 1 }) },
        { node: 'heading', icon: 'ti-h-2', label: `${__('Heading')} 2`, apply: chain => chain.setHeading({ level: 2 }) },
        { node: 'heading', icon: 'ti-h-3', label: `${__('Heading')} 3`, apply: chain => chain.setHeading({ level: 3 }) },
        { node: 'bulletList', icon: 'ti-list', label: __('Unordered List'), apply: chain => chain.toggleBulletList() },
        { node: 'orderedList', icon: 'ti-list-numbers', label: __('Ordered List'), apply: chain => chain.toggleOrderedList() },
        { node: 'taskList', icon: 'ti-list-check', label: __('Checklist'), apply: chain => chain.toggleTaskList() },
        { node: 'blockquote', icon: 'ti-quote', label: __('Quote'), apply: chain => chain.toggleBlockquote() },
        { node: 'codeBlock', icon: 'ti-code', label: __('Code'), apply: chain => chain.toggleCodeBlock() },
    ].filter(kind => schema.nodes[kind.node]);
}

function insertKinds(schema) {
    return [
        {
            node: 'table',
            icon: 'ti-table',
            label: __('Table'),
            apply: chain => chain.insertTable({ rows: 2, cols: 3, withHeaderRow: false }),
        },
        { node: 'horizontalRule', icon: 'ti-separator', label: __('Divider'), apply: chain => chain.setHorizontalRule() },
    ].filter(kind => schema.nodes[kind.node]);
}

const MARKS = [
    { mark: 'bold', icon: 'ti-bold', label: () => __('Bold'), toggle: chain => chain.toggleBold() },
    { mark: 'italic', icon: 'ti-italic', label: () => __('Italic'), toggle: chain => chain.toggleItalic() },
    { mark: 'underline', icon: 'ti-underline', label: () => __('Underline'), toggle: chain => chain.toggleUnderline() },
    { mark: 'link', icon: 'ti-link', label: () => __('Link') },
    { mark: 'highlight', icon: 'ti-highlight', label: () => __('Highlight'), toggle: chain => chain.toggleHighlight() },
    { mark: 'code', icon: 'ti-code', label: () => __('Inline code'), toggle: chain => chain.toggleCode() },
];

/** A floating list of actions: the block menu, the "/" menu and the "Convert to" list. */
class FloatingMenu {
    constructor(host) {
        this.root = el('div', 'avata-editor-menu', { role: 'menu' });
        this.root.hidden = true;
        this.items = [];
        this.active = -1;
        // Keep the caret and the selection where they are.
        this.root.addEventListener('mousedown', event => event.preventDefault());
        host.appendChild(this.root);
    }

    get isOpen() {
        return !this.root.hidden;
    }

    open(entries, anchor, { active = -1, emptyLabel = '' } = {}) {
        this.items = entries.filter(entry => entry.run);
        this.active = Math.min(active, this.items.length - 1);
        this.root.replaceChildren();

        entries.forEach((entry) => {
            if (entry.separator) {
                this.root.appendChild(el('div', 'avata-editor-menu-separator'));
                return;
            }

            if (entry.caption) {
                const caption = el('div', 'avata-editor-menu-caption');
                caption.textContent = entry.caption;
                this.root.appendChild(caption);
                return;
            }

            const button = el('button', `avata-editor-menu-item${entry.danger ? ' is-danger' : ''}`, {
                type: 'button',
                role: 'menuitem',
            });
            button.appendChild(el('i', `ti ${entry.icon}`, { 'aria-hidden': 'true' }));
            const label = el('span', 'min-w-0 grow truncate');
            label.textContent = entry.label;
            button.appendChild(label);

            if (entry.shortcut) {
                const shortcut = el('span', 'avata-editor-menu-shortcut');
                shortcut.textContent = entry.shortcut;
                button.appendChild(shortcut);
            }

            button.addEventListener('click', () => this.choose(this.items.indexOf(entry)));
            entry.element = button;
            this.root.appendChild(button);
        });

        if (this.items.length === 0 && emptyLabel) {
            const empty = el('div', 'avata-editor-menu-empty');
            empty.textContent = emptyLabel;
            this.root.appendChild(empty);
        }

        this.root.hidden = false;
        this.highlight();
        this.place(anchor);
    }

    place(anchor) {
        const margin = 8;
        const { width, height } = this.root.getBoundingClientRect();
        const below = anchor.bottom + 6;
        const lowest = window.innerHeight - height - margin;
        // Below its anchor; above when there is no room; else as low as it fits.
        const top = below <= lowest
            ? below
            : (anchor.top - height - 6 >= margin ? anchor.top - height - 6 : lowest);
        const left = Math.max(margin, Math.min(anchor.left, window.innerWidth - width - margin));

        this.root.style.top = `${Math.round(Math.max(margin, top))}px`;
        this.root.style.left = `${Math.round(left)}px`;
    }

    highlight() {
        this.items.forEach((entry, index) => {
            entry.element?.classList.toggle('is-active', index === this.active);
        });
        this.items[this.active]?.element?.scrollIntoView({ block: 'nearest' });
    }

    move(delta) {
        if (this.items.length === 0) {
            return;
        }

        this.active = (this.active + delta + this.items.length) % this.items.length;
        this.highlight();
    }

    choose(index = this.active) {
        const entry = this.items[index];

        if (!entry) {
            return false;
        }

        this.close();
        entry.run();
        return true;
    }

    close() {
        this.root.hidden = true;
        this.items = [];
    }
}

export class BlockEditorChrome {
    constructor(editor, { commands = [], describeBlock = null, markBlock = null, mention = null } = {}) {
        this.editor = editor;
        this.tiptap = editor.tiptap;
        this.commands = commands;
        this.describeBlock = describeBlock;
        this.markBlock = markBlock;
        this.mention = mention;
        this.at = null;
        this.atDismissed = -1;
        this.pointerDown = false;
        this.linkMode = false;
        this.hoverIndex = -1;
        this.slash = null;
        this.slashDismissed = -1;
        this.frame = null;
        this.listeners = [];

        this.host = el('div', 'avata-editor-chrome');
        editor.holder.appendChild(this.host);
        this.menu = new FloatingMenu(this.host);
        this.buildBubble();
        this.buildGutter();

        this.tiptap.on('transaction', () => this.schedule());
        this.tiptap.on('focus', () => this.schedule());
        this.tiptap.on('blur', () => this.schedule());
        this.tiptap.view.setProps({ handleKeyDown: (_view, event) => this.handleKeyDown(event) });

        this.listen(editor.view.dom, 'mousedown', () => {
            this.pointerDown = true;
            this.bubble.hidden = true;
        });
        this.listen(document, 'mouseup', () => {
            if (this.pointerDown) {
                this.pointerDown = false;
                this.schedule();
            }
        });
        this.listen(document, 'mousedown', (event) => {
            if (this.menu.isOpen && !this.menu.root.contains(event.target) && !this.gutter.contains(event.target)) {
                this.menu.close();
            }
        }, true);
        this.listen(document, 'keydown', (event) => {
            if (event.key === 'Escape' && this.menu.isOpen && !this.slash) {
                this.menu.close();
            }
        });
        this.listen(editor.holder, 'mousemove', event => this.trackHover(event));
        this.listen(editor.holder, 'mouseleave', () => this.hideGutter());
        this.listen(window, 'scroll', () => this.handleScroll(), { passive: true, capture: true });
        this.listen(window, 'resize', () => this.handleScroll(), { passive: true });
    }

    listen(target, type, handler, options) {
        target.addEventListener(type, handler, options);
        this.listeners.push(() => target.removeEventListener(type, handler, options));
    }

    destroy() {
        this.listeners.forEach(remove => remove());
        window.cancelAnimationFrame(this.frame);
        this.host.remove();
    }

    commandsFor(context) {
        return this.commands.filter(command => command.contexts?.includes(context));
    }

    schedule() {
        if (this.frame) {
            return;
        }

        this.frame = window.requestAnimationFrame(() => {
            this.frame = null;
            this.refresh();
        });
    }

    refresh() {
        if (this.tiptap.isDestroyed) {
            return;
        }

        this.updateSlash();
        this.updateMention();
        this.updateBubble();
    }

    handleScroll() {
        this.hideGutter();

        if (this.menu.isOpen && !this.slash) {
            this.menu.close();
        }

        this.schedule();
    }

    // Selection toolbar ------------------------------------------------------

    buildBubble() {
        this.bubble = el('div', 'avata-editor-bubble', { role: 'toolbar' });
        this.bubble.hidden = true;
        this.bubble.addEventListener('mousedown', (event) => {
            if (event.target !== this.linkInput) {
                event.preventDefault();
            }
        });

        this.bubbleTools = el('div', 'avata-editor-bubble-row');
        const divider = () => this.bubbleTools.appendChild(el('span', 'avata-editor-bubble-divider'));
        const commandButton = (command) => {
            const button = command.prominent
                ? el('button', 'avata-editor-bubble-button avata-editor-bubble-lead', { type: 'button' })
                : iconButton('avata-editor-bubble-button', command.icon, command.label);

            if (command.prominent) {
                button.appendChild(el('i', `ti ${command.icon}`, { 'aria-hidden': 'true' }));
                button.append(command.label);
            }

            button.addEventListener('click', () => {
                const { from, to } = this.tiptap.state.selection;
                // Panels opened from here sit by the text, not over it.
                command.run({ source: 'selection', range: { from, to }, rect: this.editor.rangeRect({ from, to }) });
            });
            this.bubbleTools.appendChild(button);
        };
        const commands = this.commandsFor('selection');
        const lead = commands.filter(command => command.prominent);
        const rest = commands.filter(command => !command.prominent);

        lead.forEach(commandButton);
        if (lead.length > 0) {
            divider();
        }

        this.markButtons = MARKS.filter(entry => this.tiptap.schema.marks[entry.mark]).map((entry) => {
            const button = iconButton('avata-editor-bubble-button', entry.icon, entry.label());
            button.addEventListener('click', () => {
                if (entry.mark === 'link') {
                    this.toggleLink();
                } else {
                    entry.toggle(this.tiptap.chain().focus()).run();
                }
            });
            this.bubbleTools.appendChild(button);
            return { ...entry, button };
        });

        const convert = el('button', 'avata-editor-bubble-button avata-editor-bubble-convert', { type: 'button' });
        convert.append(__('Convert to'));
        convert.appendChild(el('i', 'ti ti-chevron-down', { 'aria-hidden': 'true' }));
        convert.addEventListener('click', () => {
            this.menu.open(this.convertEntries(), convert.getBoundingClientRect());
        });
        divider();
        this.bubbleTools.appendChild(convert);

        if (rest.length > 0) {
            divider();
        }
        rest.forEach(commandButton);

        this.linkRow = el('form', 'avata-editor-bubble-row');
        this.linkRow.hidden = true;
        this.linkInput = el('input', 'avata-editor-bubble-input', {
            type: 'text',
            inputmode: 'url',
            placeholder: 'https://',
            'aria-label': __('Link'),
        });
        this.linkRow.appendChild(this.linkInput);
        this.linkRow.appendChild(iconButton('avata-editor-bubble-button', 'ti-check', __('Apply'), { type: 'submit' }));
        this.linkRow.addEventListener('submit', (event) => {
            event.preventDefault();
            this.applyLink();
        });
        this.linkInput.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                this.setLinkMode(false);
                this.tiptap.commands.focus();
            }
        });

        // The caret in a link: where it goes, as in Google Docs — a link is never
        // followed by a click while writing, so this is how it opens (01/10).
        this.linkCard = el('div', 'avata-editor-bubble-row');
        this.linkCard.hidden = true;
        this.linkOpen = el('a', 'avata-editor-bubble-link', { 'aria-label': __('Open link'), 'x-tooltip.raw': __('Open link') });
        const unlink = iconButton('avata-editor-bubble-button', 'ti-unlink', __('Remove link'));
        unlink.addEventListener('click', () => this.tiptap.chain().focus().extendMarkRange('link').unsetLink().run());
        const edit = iconButton('avata-editor-bubble-button', 'ti-pencil', __('Edit link'));
        edit.addEventListener('click', () => {
            const href = this.tiptap.getAttributes('link').href || '';
            this.tiptap.chain().focus().extendMarkRange('link').run();
            this.setLinkMode(true);
            this.linkInput.value = href;
            this.linkInput.focus();
        });
        this.linkCard.append(this.linkOpen, edit, unlink);

        this.bubble.append(this.bubbleTools, this.linkCard, this.linkRow);
        this.host.appendChild(this.bubble);
    }

    setLinkMode(on) {
        this.linkMode = on;
        this.bubbleTools.hidden = on;
        this.linkRow.hidden = !on;
        if (on) {
            this.linkCard.hidden = true;
        }
    }

    toggleLink() {
        if (this.tiptap.isActive('link')) {
            this.tiptap.chain().focus().extendMarkRange('link').unsetLink().run();
            return;
        }

        this.setLinkMode(true);
        this.linkInput.value = '';
        this.linkInput.focus();
    }

    applyLink() {
        let href = this.linkInput.value.trim();

        if (href && !/^([a-z][a-z0-9+.-]*:|[/#])/i.test(href)) {
            href = `https://${href}`;
        }

        this.setLinkMode(false);

        if (href) {
            this.tiptap.chain().focus().setLink({ href }).run();
        } else {
            this.tiptap.commands.focus();
        }
    }

    updateBubble() {
        const { state, view } = this.tiptap;
        const { selection } = state;
        const focused = view.hasFocus() || this.bubble.contains(document.activeElement);
        const ready = this.tiptap.isEditable
            && focused
            && !this.pointerDown
            && !this.slash
            && selection instanceof TextSelection;
        const onLink = ready && selection.empty && !this.linkMode && this.tiptap.isActive('link');
        const show = onLink || (ready
            && !selection.empty
            && state.doc.textBetween(selection.from, selection.to, ' ').trim() !== '');

        if (!show) {
            this.bubble.hidden = true;
            this.setLinkMode(false);
            this.linkCard.hidden = true;
            return;
        }

        this.markButtons.forEach(({ mark, button }) => {
            button.classList.toggle('is-active', this.tiptap.isActive(mark));
        });
        if (onLink) {
            const href = this.tiptap.getAttributes('link').href || '';
            // Within the app it opens here, as any app link, named not spelt out; elsewhere in a new tab.
            const external = /^[a-z][a-z0-9+.-]*:/i.test(href) && !href.startsWith(window.location.origin);
            this.linkOpen.href = href;
            this.linkOpen.textContent = external ? href.replace(/^https?:\/\//i, '') : __('Open link');
            this.linkOpen.target = external ? '_blank' : '';
            this.linkOpen.rel = external ? 'noopener' : '';
        }
        this.linkCard.hidden = !onLink;
        this.bubbleTools.hidden = onLink || this.linkMode;
        this.bubble.hidden = false;

        const margin = 8;
        const rect = this.editor.rangeRect(selection);
        const column = this.editor.holder.getBoundingClientRect();
        const { width, height } = this.bubble.getBoundingClientRect();
        const above = rect.top - height - 8;
        const top = above >= margin ? above : rect.bottom + 8;
        // Centred on where the selection starts, without leaving the writing column.
        const centred = view.coordsAtPos(selection.from).left - width / 2;
        const left = Math.max(
            Math.max(margin, column.left),
            Math.min(centred, Math.min(window.innerWidth - margin, column.right) - width)
        );

        this.bubble.style.top = `${Math.round(top)}px`;
        this.bubble.style.left = `${Math.round(left)}px`;
    }

    convertEntries(range = null) {
        return blockKinds(this.tiptap.schema).map(kind => ({
            icon: kind.icon,
            label: kind.label,
            run: () => {
                let chain = this.tiptap.chain().focus();

                if (range) {
                    chain = chain.setTextSelection(range);
                }

                kind.apply(chain.clearNodes()).run();
            },
        }));
    }

    // Block gutter -----------------------------------------------------------

    buildGutter() {
        this.gutter = el('div', 'avata-editor-gutter');
        this.gutter.hidden = true;

        const add = iconButton('avata-editor-gutter-button', 'ti-plus', __('Add'));
        add.addEventListener('mousedown', event => event.preventDefault());
        add.addEventListener('click', () => this.addBelow(this.hoverIndex));

        this.handle = iconButton('avata-editor-gutter-button', 'ti-grip-vertical', __('Open block menu'), {
            draggable: 'true',
        });
        this.handle.addEventListener('mousedown', (event) => {
            // Left alone, a drag can start; the caret stays where it is.
            event.stopPropagation();
        });
        this.handle.addEventListener('click', () => this.openBlockMenu(this.hoverIndex));
        this.handle.addEventListener('dragstart', event => this.startDrag(event));
        this.handle.addEventListener('dragend', () => {
            this.editor.view.dragging = null;
        });

        // Who wrote the block, when it is not the reader: initials, or the
        // assistant's mark. Its tooltip says who and when.
        this.mark = el('span', 'avata-editor-gutter-mark', { role: 'img', 'x-tooltip.raw': '' });
        this.mark.hidden = true;

        this.addButton = add;
        this.gutter.append(this.mark, add, this.handle);
        this.host.appendChild(this.gutter);
    }

    trackHover(event) {
        // A pressed button is a selection or a drag under way: the handle must
        // stay where it was grabbed, or the browser finds nothing to drag.
        // Read-only, the gutter only says who wrote the block.
        if ((!this.tiptap.isEditable && !this.markBlock) || event.buttons || this.host.contains(event.target)) {
            return;
        }

        const root = this.editor.view.dom;
        let element = event.target instanceof Element ? event.target : null;

        while (element && element.parentElement !== root) {
            element = element.parentElement;
        }

        // In the rails beside the text, the block on the same line.
        element = element || Array.from(root.children).find((child) => {
            const rect = child.getBoundingClientRect();
            return event.clientY >= rect.top && event.clientY <= rect.bottom;
        });

        if (element) {
            this.showGutter(element);
        }
    }

    showGutter(element) {
        let index;

        try {
            index = this.tiptap.state.doc.resolve(this.editor.view.posAtDOM(element, 0)).index(0);
        } catch {
            return;
        }

        const mark = this.markBlock?.(index) || null;
        const editable = this.tiptap.isEditable;

        if (!editable && !mark) {
            this.gutter.hidden = true;
            return;
        }

        this.hoverIndex = index;
        this.addButton.hidden = !editable;
        this.handle.hidden = !editable;
        this.mark.hidden = !mark;

        if (mark) {
            this.mark.replaceChildren(mark.icon
                ? el('i', `ti ${mark.icon}`, { 'aria-hidden': 'true' })
                : document.createTextNode(mark.text));
            this.mark.setAttribute('aria-label', mark.label);
            // The tooltip starts empty, hence disabled.
            this.mark._tippy?.setContent(mark.label);
            this.mark._tippy?.enable();
        }

        this.gutter.hidden = false;

        const rect = element.getBoundingClientRect();
        const style = window.getComputedStyle(element);
        const line = parseFloat(style.lineHeight) || 28;
        const box = this.gutter.getBoundingClientRect();
        const top = rect.top + (parseFloat(style.paddingTop) || 0) + Math.max(0, (line - box.height) / 2);
        const left = style.direction === 'rtl' ? rect.right + 8 : rect.left - box.width - 8;

        this.gutter.style.top = `${Math.round(top)}px`;
        this.gutter.style.left = `${Math.round(left)}px`;
    }

    hideGutter() {
        if (!this.menu.isOpen) {
            this.gutter.hidden = true;
        }
    }

    addBelow(index) {
        const block = this.editor.blockAt(index);

        if (!block) {
            return;
        }

        const empty = block.node.type.name === 'paragraph' && block.node.content.size === 0;
        const at = empty ? block.pos + 1 : block.pos + block.node.nodeSize;
        let chain = this.tiptap.chain();

        if (!empty) {
            chain = chain.insertContentAt(at, { type: 'paragraph' });
        }

        // Typing "/" is what opens the list of blocks.
        chain.focus(empty ? at : at + 1).insertContent('/').run();
    }

    startDrag(event) {
        const block = this.editor.blockAt(this.hoverIndex);
        const element = this.editor.blockElement(this.hoverIndex);

        if (!block || !element || !event.dataTransfer) {
            return;
        }

        const { state, view } = this.editor;
        const selection = NodeSelection.create(state.doc, block.pos);

        view.dispatch(state.tr.setSelection(selection));
        view.dragging = { slice: selection.content(), move: true };
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/html', element.outerHTML);
        event.dataTransfer.setDragImage(element, 0, 0);
        this.menu.close();
    }

    openBlockMenu(index) {
        const block = this.editor.blockAt(index);

        if (!block) {
            return;
        }

        const rect = this.gutter.getBoundingClientRect();
        const inside = this.editor.blockTextRange(index);
        const written = this.describeBlock?.(index);
        const entries = [
            ...(written ? [{ caption: written }] : []),
            ...this.commandsFor('block').map(command => ({
                icon: command.icon,
                label: command.label,
                shortcut: command.shortcut,
                run: () => command.run({ source: 'block', blockIndex: index, rect }),
            })),
        ];

        if (entries.length > 0) {
            entries.push({ separator: true });
        }

        if (block.node.type.name === 'table') {
            entries.push(...this.tableEntries(block), { separator: true });
        } else if (inside) {
            entries.push({
                icon: 'ti-replace',
                label: __('Convert to'),
                shortcut: '›',
                run: () => this.menu.open(this.convertEntries(inside), rect),
            });
        }

        entries.push(
            { icon: 'ti-arrow-up', label: __('Move up'), run: () => this.editor.moveBlock(index, -1) },
            { icon: 'ti-arrow-down', label: __('Move down'), run: () => this.editor.moveBlock(index, 1) },
            { icon: 'ti-trash', label: __('Delete'), danger: true, run: () => this.editor.blocks.delete(index) }
        );

        this.menu.open(entries, rect);
    }

    tableEntries(block) {
        const { selection } = this.tiptap.state;
        const inTable = selection.from > block.pos && selection.to < block.pos + block.node.nodeSize;
        const run = command => () => {
            let chain = this.tiptap.chain().focus();

            if (!inTable) {
                // Row and column actions apply to the cell that holds the caret.
                chain = chain.setTextSelection(block.pos + 4);
            }

            command(chain).run();
        };

        return [
            { icon: 'ti-row-insert-top', label: __('Add row above'), run: run(chain => chain.addRowBefore()) },
            { icon: 'ti-row-insert-bottom', label: __('Add row below'), run: run(chain => chain.addRowAfter()) },
            { icon: 'ti-row-remove', label: __('Delete row'), run: run(chain => chain.deleteRow()) },
            { icon: 'ti-column-insert-left', label: __('Add column to the left'), run: run(chain => chain.addColumnBefore()) },
            { icon: 'ti-column-insert-right', label: __('Add column to the right'), run: run(chain => chain.addColumnAfter()) },
            { icon: 'ti-column-remove', label: __('Delete column'), run: run(chain => chain.deleteColumn()) },
            {
                icon: 'ti-table-row',
                label: block.node.firstChild?.firstChild?.type.name === 'tableHeader'
                    ? __('Without headers')
                    : __('With headers'),
                run: run(chain => chain.toggleHeaderRow()),
            },
        ];
    }

    // "/" menu ---------------------------------------------------------------

    updateSlash() {
        const { selection } = this.tiptap.state;
        const { $from } = selection;
        const match = this.tiptap.isEditable
            && selection.empty
            && $from.parent.isTextblock
            && $from.parent.type.name !== 'codeBlock'
            ? /(?:^|\s)\/([^\s/]{0,24})$/.exec($from.parent.textBetween(0, $from.parentOffset, '\n', '￼'))
            : null;

        if (!match) {
            if (this.slash) {
                this.menu.close();
            }

            this.slash = null;
            this.slashDismissed = -1;
            return;
        }

        const from = $from.pos - match[1].length - 1;

        if (from === this.slashDismissed) {
            return;
        }

        const query = fold(match[1]);
        const previous = this.slash;
        this.slash = { from, to: $from.pos, query };

        if (previous && previous.query === query && this.menu.isOpen) {
            return;
        }

        const pick = apply => () => {
            const { from: start, to: end } = this.slash || { from, to: $from.pos };
            this.slash = null;
            apply(this.tiptap.chain().focus().deleteRange({ from: start, to: end }));
        };
        const entries = [
            ...this.commandsFor('slash').map(command => ({
                icon: command.icon,
                label: command.label,
                shortcut: command.shortcut,
                run: pick((chain) => {
                    chain.run();
                    const rect = this.editor.rangeRect(this.tiptap.state.selection);
                    const more = command.run({
                        source: 'slash',
                        blockIndex: this.editor.currentBlockIndex(),
                        rect,
                    });

                    // The list may still be on its way (a folder's items).
                    Promise.resolve(more).then((entries) => {
                        if (Array.isArray(entries)) {
                            this.menu.open(entries, rect, { active: 0, emptyLabel: command.emptyLabel || __('Nothing found') });
                        }
                    });
                }),
            })),
            ...[...blockKinds(this.tiptap.schema), ...insertKinds(this.tiptap.schema)].map(kind => ({
                icon: kind.icon,
                label: kind.label,
                run: pick(chain => kind.apply(chain).run()),
            })),
        ].filter(entry => fold(entry.label).includes(query));

        this.menu.open(entries, this.editor.view.coordsAtPos(from), {
            active: 0,
            emptyLabel: __('Nothing found'),
        });
    }

    // "@" in the text: a page of the app, put in as a link to it (e19).
    updateMention() {
        if (!this.mention) {
            return;
        }

        const { selection } = this.tiptap.state;
        const { $from } = selection;
        const match = this.tiptap.isEditable
            && selection.empty
            && $from.parent.isTextblock
            && $from.parent.type.name !== 'codeBlock'
            ? /(?:^|\s)@([^\s@]{0,24})$/.exec($from.parent.textBetween(0, $from.parentOffset, '\n', '￼'))
            : null;

        if (!match) {
            if (this.at) {
                this.menu.close();
            }

            this.at = null;
            this.atDismissed = -1;
            return;
        }

        const from = $from.pos - match[1].length - 1;

        if (from === this.atDismissed || (this.at && this.at.query === match[1])) {
            return;
        }

        const asked = { from, to: $from.pos, query: match[1] };
        this.at = asked;

        Promise.resolve(this.mention(match[1])).then((pages) => {
            // Typed on in the meantime: that answer is the one shown.
            if (this.at !== asked) {
                return;
            }

            this.menu.open((pages || []).map(page => ({
                icon: 'ti-file-text',
                label: page.title,
                run: () => {
                    this.at = null;
                    this.tiptap.chain().focus().insertContentAt({ from: asked.from, to: asked.to }, [
                        { type: 'text', text: page.title, marks: [{ type: 'link', attrs: { href: page.href } }] },
                        { type: 'text', text: ' ' },
                    ]).run();
                },
            })), this.editor.view.coordsAtPos(from), { active: 0, emptyLabel: __('No page found') });
        });
    }

    // An open menu takes the arrows, Enter and Escape: the "/" menu, and the
    // lists a command opens in its place.
    handleKeyDown(event) {
        if (!this.menu.isOpen) {
            return false;
        }

        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            this.menu.move(event.key === 'ArrowDown' ? 1 : -1);
            return true;
        }

        if (event.key === 'Enter' || event.key === 'Tab') {
            return this.menu.choose();
        }

        if (event.key === 'Escape') {
            if (this.slash) {
                this.slashDismissed = this.slash.from;
                this.slash = null;
            }

            if (this.at) {
                this.atDismissed = this.at.from;
                this.at = null;
            }

            this.menu.close();
            return true;
        }

        return false;
    }
}
