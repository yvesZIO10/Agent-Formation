import { Node, mergeAttributes } from '@tiptap/core';
import StarterKit from '@tiptap/starter-kit';
import { TaskItem, TaskList } from '@tiptap/extension-list';
import Highlight from '@tiptap/extension-highlight';
import { MarkdownManager } from '@tiptap/markdown';
import { gesture, GESTURE } from './scenario-doc.js';

/**
 * The blocks of the canvas, the ones of Avatawork's block editor: headings
 * 1 to 3, lists, checklists, quote, code, divider, link and highlight.
 */
export function wordExtensions() {
    return [
        StarterKit.configure({ heading: { levels: [1, 2, 3] }, link: { openOnClick: false, autolink: true } }),
        TaskList,
        TaskItem.configure({ nested: true }),
        Highlight,
    ];
}

/**
 * One step of the scenario: the gesture the agent plays, in attributes, and
 * what the tutorial says about it, as content. The view (EtapeView) is given
 * by the page; without it, the node still parses and serialises.
 */
export function etapeNode(view = null) {
    return Node.create({
        name: 'etape',
        group: 'block',
        // Words only: a step never holds another step.
        content: '(paragraph | heading | bulletList | orderedList | taskList | blockquote | codeBlock | horizontalRule)+',
        defining: true,
        isolating: true,
        draggable: true,

        addAttributes() {
            const defaults = gesture({ action: 'left_click' });
            return Object.fromEntries(GESTURE.map((field) => [field, { default: defaults[field] }]));
        },

        parseHTML() {
            return [{ tag: 'section[data-etape]' }];
        },

        renderHTML({ HTMLAttributes }) {
            return ['section', mergeAttributes(HTMLAttributes, { 'data-etape': '' }), 0];
        },

        ...(view ? { addNodeView: () => view } : {}),
    });
}

/** Markdown in and out for the words only: a step is never written as Markdown. */
export function markdown() {
    return new MarkdownManager({ extensions: wordExtensions() });
}
