/**
 * A document several people write at once. Its text is a Yjs document: the project carries its changes between the browsers
 * and keeps it, this file gives it to `DocumentEditor` (its `shared` property) and turns it to and from HTML.
 */
import { Extension, Mark, createDocument, getSchema, mergeAttributes } from '@tiptap/core';
import { Collaboration } from '@tiptap/extension-collaboration';
import Image from '@tiptap/extension-image';
import { Plugin } from '@tiptap/pm/state';
import { Decoration, DecorationSet } from '@tiptap/pm/view';
import { NodeViewWrapper, ReactNodeViewRenderer } from '@tiptap/react';
import { prosemirrorToYDoc, ySyncPluginKey } from '@tiptap/y-tiptap';
import CodeBlock from '@tiptap/extension-code-block';
import { useEffect, useState } from 'react';
import { __ } from '../base/translate';
import { wordExtensions } from './extensions.js';
import { host } from './host.js';
import { VisualNode } from './visuals/visual-node.jsx';

const FIELD = 'default';
/** The address of a picture in a shared document: its name is the digest of its content, the project keeps it. */
const OWN = /^\/pictures\/[0-9a-f]{64}$/;

/** Links are made while someone types, never by the changes of another nor by opening the page: those would change it. */
const ReadWithoutEditing = Extension.create({
    name: 'readWithoutEditing',
    addProseMirrorPlugins: () => [new Plugin({
        filterTransaction: (tr) => {
            if (tr.getMeta(ySyncPluginKey)) tr.setMeta('preventAutolink', true);
            return true;
        },
    })],
});

/** « 1 240,90 € » stays on one line. Only shown: the document is the same. */
const AMOUNT = /\d[\d \u00a0\u202f.,]*[ \u00a0\u202f]?(?:€|%|\$|£|F[ \u00a0\u202f.]?CFA|EUR\b)/g;
const KeepAmounts = Extension.create({
    name: 'keepAmounts',
    addProseMirrorPlugins: () => {
        const amounts = (doc) => {
            const found = [];
            doc.descendants((node, pos) => {
                if (node.isText) for (const m of node.text.matchAll(AMOUNT)) found.push(Decoration.inline(pos + m.index, pos + m.index + m[0].length, { style: 'white-space: nowrap' }));
            });
            return DecorationSet.create(doc, found);
        };
        const plugin = new Plugin({
            state: { init: (_, state) => amounts(state.doc), apply: (tr, old) => (tr.docChanged ? amounts(tr.doc) : old) },
            props: { decorations: (state) => plugin.getState(state) },
        });
        return [plugin];
    },
});

/** The comments written inside the text by older documents. */
const CommentMark = Mark.create({
    name: 'comment',
    addAttributes: () => ({ id: { default: null, parseHTML: (el) => el.getAttribute('data-comment'), renderHTML: ({ id }) => ({ 'data-comment': id }) } }),
    parseHTML: () => [{ tag: 'span[data-comment]' }],
    renderHTML: ({ HTMLAttributes }) => ['span', mergeAttributes(HTMLAttributes), 0],
});

/** A picture whose address needs an account: the project says how to show it (`host.imageUrl`). */
function Picture({ node, selected }) {
    const { src, alt } = node.attrs;
    const [url, setUrl] = useState(null);
    useEffect(() => {
        let on = true;
        setUrl(null);
        Promise.resolve(host.imageUrl(src)).then((found) => on && setUrl(found || ''), () => on && setUrl(''));
        return () => { on = false; };
    }, [src]);
    return (
        <NodeViewWrapper as="div" className="my-3" data-drag-handle>
            {url ? <img src={url} alt={alt || ''} className={selected ? 'outline-2 outline-[var(--ds-border-focus,var(--ds-accent))]' : undefined} /> : (
                <div role="img" aria-label={alt || __('Image')} className="grid h-32 place-items-center rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-0)] text-sm text-[var(--ds-text-muted)]">
                    {url === '' ? __('This picture is not available.') : ''}
                </div>
            )}
        </NodeViewWrapper>
    );
}
const OwnImage = Image.extend({
    // Only those: a document cannot make the page call another site.
    parseHTML: () => [{ tag: 'img', getAttrs: (el) => (OWN.test(el.getAttribute('src')) ? null : false) }],
    addNodeView: () => ReactNodeViewRenderer(Picture),
});

const words = () => [...wordExtensions({ codeBlock: false, shared: true }), CodeBlock, OwnImage, CommentMark];
let schema = null;
const sharedSchema = () => (schema ??= getSchema([...words(), VisualNode]));

/** The document of the editor, read from its HTML: to compare two versions, for instance. */
export const documentFromHtml = (html) => createDocument(html || '<p></p>', sharedSchema());

/** The first state of a shared document, made from its HTML. */
export const sharedFromHtml = (html) => prosemirrorToYDoc(documentFromHtml(html), FIELD);

/** What to give to `shared`: keep the same array as long as the document is the same. */
export const sharedExtensions = (ydoc) => [...words(), ReadWithoutEditing, KeepAmounts, Collaboration.configure({ document: ydoc, field: FIELD })];
