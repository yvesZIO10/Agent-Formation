import { Extension } from '@tiptap/core';
import { Plugin, PluginKey } from '@tiptap/pm/state';
import { Decoration, DecorationSet } from '@tiptap/pm/view';

/**
 * The passages that open comments quote, underlined in the page as in Notion. A comment keeps only the text it quotes
 * (taken with textBetween(from, to, ' ')): the passage is found again by that text, and the saved document is untouched.
 */
export const commentMarksKey = new PluginKey('commentMarks');

/** The text of the page as a quote reads it, with the position of each character (-1 for the space between two blocks). */
function pageText(doc) {
    let text = '';
    const at = [];
    doc.descendants((node, pos) => {
        if (node.isText) {
            text += node.text;
            for (let i = 0; i < node.text.length; i++) {
                at.push(pos + i);
            }
        } else if (node.isBlock && text !== '' && !text.endsWith(' ')) {
            text += ' ';
            at.push(-1);
        }
    });

    return { text, at };
}

function decorations(doc, comments) {
    if (!comments?.length) {
        return DecorationSet.empty;
    }
    const { text, at } = pageText(doc);
    const found = [];
    for (const { id, quote } of comments) {
        const index = quote ? text.indexOf(quote.trim()) : -1;
        if (index < 0) {
            continue;
        }
        // The first and last real characters of the passage: a space between blocks has no position.
        let first = index;
        let last = index + quote.trim().length - 1;
        while (first <= last && at[first] < 0) first++;
        while (last >= first && at[last] < 0) last--;
        if (first <= last) {
            found.push(Decoration.inline(at[first], at[last] + 1, { class: 'comment-mark', 'data-comment-id': String(id) }));
        }
    }

    return DecorationSet.create(doc, found);
}

/**
 * Underlines the passages of these comments. It is also the first transaction of a page: the empty line Tiptap then adds
 * after a last list or table is not a change of the reader, so none of it goes into the undo history.
 */
export function showCommentMarks(editor, comments) {
    editor.view.dispatch(editor.state.tr.setMeta(commentMarksKey, comments).setMeta('addToHistory', false));
}

export const CommentMarks = Extension.create({
    name: 'commentMarks',
    addOptions() {
        return { onOpen: null };
    },
    addProseMirrorPlugins() {
        const { options } = this;
        return [new Plugin({
            key: commentMarksKey,
            state: {
                init: () => ({ comments: [], set: DecorationSet.empty }),
                apply(tr, value) {
                    const comments = tr.getMeta(commentMarksKey);
                    if (comments) {
                        return { comments, set: decorations(tr.doc, comments) };
                    }
                    return tr.docChanged ? { ...value, set: decorations(tr.doc, value.comments) } : value;
                },
            },
            props: {
                decorations: (state) => commentMarksKey.getState(state).set,
                handleClick(view, pos, event) {
                    const mark = event.target instanceof Element ? event.target.closest('[data-comment-id]') : null;
                    if (mark && options.onOpen) {
                        options.onOpen(mark.getAttribute('data-comment-id'));
                    }
                    return false;
                },
            },
        })];
    },
});
