'use strict';

import { Node } from '@tiptap/core';
import { __ } from '../base/translate';

/**
 * An action of the page (e14): a request written once — « Summarise the
 * client's feedback » — sent to the document's chat with one click, its
 * answer written in the page under it. The text is edited in place; the
 * button runs it. Like the instructions, it is the page's tooling, not its
 * content: out of the Markdown, the exports and what the client sees.
 */
export const ActionNode = Node.create({
    name: 'actionBlock',
    group: 'block',
    content: 'inline*',
    defining: true,

    parseHTML() {
        return [{ tag: 'div[data-action]', contentElement: '[data-action-text]' }];
    },

    renderHTML({ HTMLAttributes }) {
        return ['div', { ...HTMLAttributes, 'data-action': '' }, ['div', { 'data-action-text': '' }, 0]];
    },

    addNodeView() {
        return ({ node, getPos, editor }) => {
            const dom = document.createElement('div');
            dom.className = 'avata-editor-action box my-3 flex items-center gap-3 p-2 ps-3';
            dom.dataset.action = '';

            const icon = document.createElement('span');
            icon.className = 'flex size-8 shrink-0 items-center justify-center rounded-lg bg-intermediate text-content-dimmed';
            icon.contentEditable = 'false';
            icon.innerHTML = '<i class="ti ti-bolt" aria-hidden="true"></i>';

            const contentDOM = document.createElement('div');
            contentDOM.className = 'min-w-0 grow text-sm font-medium';
            contentDOM.dataset.actionText = '';
            // Its own hint, beside its icon, not the page's before it (02/10).
            contentDOM.dataset.emptyHint = __('What this button asks the chat, e.g. Summarise this page in three points');

            const run = document.createElement('button');
            run.type = 'button';
            run.contentEditable = 'false';
            run.className = 'button button-sm shrink-0';
            run.innerHTML = `<i class="ti ti-player-play-filled" aria-hidden="true"></i><span></span>`;
            run.querySelector('span').textContent = __('Run');
            // A reader can't have the answer written in the page: no paid request for nothing.
            if (!editor.isEditable) {
                run.disabled = true;
                run.title = __('Only people who can edit this page can run its actions.');
            }
            run.addEventListener('click', () => {
                const text = contentDOM.textContent.trim();
                if (!text || !editor.isEditable) return;
                dom.dispatchEvent(new CustomEvent('avata-action-run', {
                    bubbles: true,
                    detail: { text, blockId: node.attrs.blockId || null, pos: getPos() },
                }));
            });

            dom.append(icon, contentDOM, run);

            return {
                dom,
                contentDOM,
                stopEvent: event => Boolean(event.target?.closest?.('button')),
                ignoreMutation: mutation => !contentDOM.contains(mutation.target),
                update: (updated) => {
                    if (updated.type !== node.type) return false;
                    node = updated;
                    return true;
                },
            };
        };
    },
});

export const ACTION_BLOCK = {
    nodeName: ActionNode.name,
    toHtml: (block, id) => `<div${id} data-action><div data-action-text>${block.data?.text ?? ''}</div></div>`,
    fromNode: (node, inline) => ({ text: inline(node) }),
};
