/**
 * The drawing of a document several people write: one node with one value, so that the last change wins and the JSON is
 * never mixed. In HTML it is `<div data-visual="{…}">`, without `<` nor `>`: a server that removes tags leaves nothing of it.
 */
import { Node, mergeAttributes } from '@tiptap/core';
import { ReactNodeViewRenderer } from '@tiptap/react';
import { VisualCodeBlockCanvas } from './visual-code-block.jsx';
import { stripHtmlTags } from '../slide-deck.js';
import { parseVisualJson } from './visual-spec.js';

const inAttribute = (json) => json.replace(/[<>&]/g, (c) => `\\u00${c.charCodeAt(0).toString(16)}`);

/** What a drawing says, for those who read it as text. */
export function visualText(json) {
    const { title, items, elements } = parseVisualJson(json);
    // Once drawn, its words are those of its shapes: the items it was made from may be old.
    const words = elements?.length
        ? elements.map((el) => stripHtmlTags(el.html || el.text || '').trim())
        : items.map((item) => [item.label, item.description].filter(Boolean).join(' : '));
    return [title, ...words.filter((word) => word !== title)].filter(Boolean).join('\n');
}

/** The drawings of a document, as its HTML carries them. */
export function drawingsOf(doc) {
    const found = new Set();
    doc.descendants((node) => { if (node.type.name === 'visual') found.add(inAttribute(node.attrs.spec)); });
    return [...found];
}

export const VisualNode = Node.create({
    name: 'visual',
    group: 'block',
    atom: true,
    draggable: true,
    addOptions: () => ({ onEditVisual: null, onResyncVisual: null }),
    addAttributes: () => ({
        spec: {
            default: '{}',
            parseHTML: (el) => el.getAttribute('data-visual'),
            renderHTML: ({ spec }) => ({ 'data-visual': inAttribute(spec) }),
        },
    }),
    parseHTML: () => [{ tag: 'div[data-visual]' }],
    renderHTML: ({ HTMLAttributes }) => ['div', mergeAttributes(HTMLAttributes)],
    renderText: ({ node }) => visualText(node.attrs.spec),
    addNodeView: () => ReactNodeViewRenderer(VisualCodeBlockCanvas),
});
