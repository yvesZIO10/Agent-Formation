'use strict';

import { Node } from '@tiptap/core';
import { __ } from '../base/translate';

/**
 * The page's instructions for the AI (e13): a framed, foldable block the
 * document's agent, its inline AI and its Studios read on every request. It
 * is the person's own text, never the page's content: kept out of the
 * Markdown, the exports and what the client sees.
 */
export const InstructionsNode = Node.create({
    name: 'instructionsBlock',
    group: 'block',
    content: 'inline*',
    defining: true,

    addAttributes() {
        return {
            collapsed: {
                default: false,
                parseHTML: element => element.hasAttribute('data-collapsed'),
                renderHTML: attributes => (attributes.collapsed ? { 'data-collapsed': '' } : {}),
            },
        };
    },

    parseHTML() {
        return [{ tag: 'div[data-instructions]', contentElement: '[data-instructions-text]' }];
    },

    renderHTML({ HTMLAttributes }) {
        return ['div', { ...HTMLAttributes, 'data-instructions': '' }, ['div', { 'data-instructions-text': '' }, 0]];
    },

    addNodeView() {
        return ({ node, getPos, editor }) => {
            // A V5 box: its head names it and folds it; the text is edited under it.
            const dom = document.createElement('div');
            dom.className = 'avata-editor-instructions box my-4 flex flex-col gap-2 border-dashed bg-intermediate p-3';
            dom.dataset.instructions = '';

            const head = document.createElement('div');
            head.className = 'flex items-center gap-2 text-xs font-semibold text-content-dimmed';
            head.contentEditable = 'false';
            head.innerHTML = `<i class="ti ti-sparkles text-base" aria-hidden="true"></i><span class="grow"></span>`;
            head.querySelector('span').textContent = __('Instructions for the AI · not shown to readers');

            const toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'flex size-6 items-center justify-center rounded-md hover:bg-line-dimmed hover:text-content';
            head.appendChild(toggle);

            const contentDOM = document.createElement('div');
            contentDOM.className = 'text-sm';
            contentDOM.dataset.instructionsText = '';
            // Its own hint, where one writes, not the page's over its head (02/10).
            contentDOM.dataset.emptyHint = __('What the AI must always follow on this page: tone, signature, what to avoid…');

            const draw = (current) => {
                const collapsed = Boolean(current.attrs.collapsed);
                contentDOM.hidden = collapsed;
                toggle.innerHTML = `<i class="ti ${collapsed ? 'ti-chevron-down' : 'ti-chevron-up'}" aria-hidden="true"></i>`;
                toggle.setAttribute('aria-label', collapsed ? __('Show') : __('Hide'));
                toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            };

            toggle.addEventListener('click', () => {
                const pos = getPos();
                if (typeof pos === 'number') {
                    editor.view.dispatch(editor.state.tr.setNodeAttribute(pos, 'collapsed', !node.attrs.collapsed));
                }
            });

            dom.append(head, contentDOM);
            draw(node);

            return {
                dom,
                contentDOM,
                stopEvent: event => Boolean(event.target?.closest?.('button')),
                ignoreMutation: mutation => !contentDOM.contains(mutation.target),
                update: (updated) => {
                    if (updated.type !== node.type) return false;
                    node = updated;
                    draw(updated);
                    return true;
                },
            };
        };
    },
});

export const INSTRUCTIONS_BLOCK = {
    nodeName: InstructionsNode.name,
    toHtml: (block, id) => `<div${id} data-instructions${block.data?.collapsed ? ' data-collapsed' : ''}><div data-instructions-text>${block.data?.text ?? ''}</div></div>`,
    fromNode: (node, inline) => ({ text: inline(node), ...(node.attrs.collapsed ? { collapsed: true } : {}) }),
};
