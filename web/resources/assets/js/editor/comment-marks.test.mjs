import assert from 'node:assert/strict';
import { test } from 'node:test';
import { Editor } from '@tiptap/core';
import { undo } from '@tiptap/pm/history';
import { EditorState } from '@tiptap/pm/state';
import { CommentMarks, showCommentMarks } from './comment-marks.js';
import { wordExtensions } from './extensions.js';

const words = { type: 'paragraph', content: [{ type: 'text', text: 'un' }] };

/** The state of a page and its real plugins, without a window: Tiptap only plugs them in once mounted. */
function openPage(last) {
    const { state, extensionManager } = new Editor({ element: null, extensions: [...wordExtensions(), CommentMarks], content: { type: 'doc', content: [words, last] } });
    const page = { state: EditorState.create({ doc: state.doc, plugins: extensionManager.plugins }) };
    page.view = { dispatch: (tr) => { page.state = page.state.apply(tr); } };
    return page;
}

test('opening a document that ends with a list or a table leaves nothing to undo', () => {
    for (const last of [
        { type: 'bulletList', content: [{ type: 'listItem', content: [words] }] },
        { type: 'table', content: [{ type: 'tableRow', content: [{ type: 'tableCell', content: [words] }] }] },
    ]) {
        const page = openPage(last);
        showCommentMarks(page, []);
        const opened = page.state.doc;
        assert.equal(opened.lastChild.type.name, 'paragraph', 'a line to write on follows the last block');
        assert.equal(undo(page.state), false, 'nothing to undo yet');

        page.view.dispatch(page.state.tr.insertText('Suite', opened.content.size - 1));
        assert.equal(undo(page.state, page.view.dispatch), true);
        assert.ok(page.state.doc.eq(opened), 'undo removes what was typed and nothing else');
        assert.equal(undo(page.state), false);
    }
});
