// @vitest-environment jsdom

import { afterEach, beforeAll, describe, expect, it } from 'vitest';

import { BlockEditor } from '../../resources/assets/js/app/block-editor.js';
import { AssetNode, ASSET_BLOCK, assetStoredData } from '../../resources/assets/js/app/editor-asset-block.js';
import { InstructionsNode, INSTRUCTIONS_BLOCK } from '../../resources/assets/js/app/editor-instructions-block.js';
import { ActionNode, ACTION_BLOCK } from '../../resources/assets/js/app/editor-action-block.js';

const stored = {
    time: 1,
    version: '2.0.0',
    blocks: [
        { id: 'h1', type: 'header', data: { text: 'Launch plan', level: 1 } },
        { id: 'p1', type: 'paragraph', data: { text: 'A <strong>bold</strong> start with a <a href="https://example.com">link</a>.' } },
        {
            id: 'l1',
            type: 'list',
            data: {
                style: 'unordered',
                meta: {},
                items: [
                    { content: 'One', meta: {}, items: [{ content: 'Nested', meta: {}, items: [] }] },
                    { content: 'Two', meta: {}, items: [] },
                ],
            },
        },
        {
            id: 'l2',
            type: 'list',
            data: {
                style: 'ordered',
                meta: { start: 3, counterType: 'numeric' },
                items: [{ content: 'Third', meta: {}, items: [] }],
            },
        },
        { id: 'c1', type: 'checklist', data: { items: [{ text: 'Done', checked: true }, { text: 'Todo', checked: false }] } },
        { id: 'q1', type: 'quote', data: { text: 'Said once', caption: '', alignment: 'left' } },
        { id: 'k1', type: 'code', data: { code: 'if (a < b) {\n  run();\n}' } },
        { id: 't1', type: 'table', data: { withHeadings: true, content: [['A', 'B'], ['1', '2']] } },
        { id: 'd1', type: 'delimiter', data: {} },
    ],
};

describe('block editor', () => {
    let editor;

    beforeAll(() => {
        // jsdom has no layout: the editor only needs these to exist.
        const rect = () => ({ top: 0, bottom: 0, left: 0, right: 0, width: 0, height: 0 });
        Range.prototype.getClientRects = () => [];
        Range.prototype.getBoundingClientRect = rect;
        Element.prototype.scrollIntoView = () => {};
        document.elementFromPoint = () => null;
    });

    afterEach(() => {
        editor?.destroy();
        editor = null;
        document.body.replaceChildren();
    });

    const mount = (data, options = {}) => {
        const holder = document.body.appendChild(document.createElement('div'));
        editor = new BlockEditor({ holder, data, ...options });
        return editor;
    };

    it('puts a page in the text as a link to it after "@", and leaves an e-mail address alone', async () => {
        const asked = [];
        const page = mount({ blocks: [{ id: 'p', type: 'paragraph', data: { text: 'Voir' } }] }, {
            mention: (query) => {
                asked.push(query);
                return Promise.resolve([{ title: 'Note de cadrage', href: '/app/editor/01a0f763-2114-73f4-ad23-eab938d5011d' }]);
            },
        });
        const type = (text) => {
            page.tiptap.chain().focus('end').insertContent(text).run();
            page.chrome.refresh();
        };

        type(' yves@ads');
        expect(asked).toEqual([]);

        type(' @note');
        await Promise.resolve();
        expect(asked).toEqual(['note']);
        expect(page.chrome.menu.choose()).toBe(true);

        const text = page.saveSync().blocks[0].data.text;
        expect(text).toContain('href="/app/editor/01a0f763-2114-73f4-ad23-eab938d5011d"');
        expect(text).toContain('>Note de cadrage</a>');
        expect(text).not.toContain('@note');
    });

    it('shows where the link under the caret goes, to open, change or remove it', () => {
        const page = mount({ blocks: [{ id: 'p', type: 'paragraph', data: { text: 'Voir <a href="/app/missions/m/timelines/t">le film</a> ou <a href="https://example.com">ailleurs</a>' } }] });
        // jsdom never gives a contenteditable the focus.
        page.tiptap.view.hasFocus = () => true;
        const caretIn = (word) => {
            let at = 0;
            page.tiptap.state.doc.descendants((node, pos) => { if (node.isText && node.text.includes(word)) at = pos + node.text.indexOf(word) + 1; });
            page.tiptap.chain().focus().setTextSelection(at).run();
            page.chrome.refresh();
        };
        const card = page.chrome.linkCard;

        caretIn('film');
        expect(card.hidden).toBe(false);
        expect([page.chrome.linkOpen.getAttribute('href'), page.chrome.linkOpen.target]).toEqual(['/app/missions/m/timelines/t', '']);

        caretIn('ailleurs');
        expect([page.chrome.linkOpen.textContent, page.chrome.linkOpen.target]).toEqual(['example.com', '_blank']);

        caretIn('Voir');
        expect(card.hidden).toBe(true);

        caretIn('film');
        card.querySelector('.ti-pencil').closest('button').click();
        expect([page.chrome.linkMode, page.chrome.linkInput.value]).toEqual([true, '/app/missions/m/timelines/t']);

        caretIn('ailleurs');
        card.querySelector('.ti-unlink').closest('button').click();
        expect(page.saveSync().blocks[0].data.text).not.toContain('example.com');
        expect(page.saveSync().blocks[0].data.text).toContain('href="/app/missions/m/timelines/t"');
    });

    it('opens a page that ends on a list or a table without a change to save', () => {
        let changes = 0;
        const page = mount({ blocks: [
            { id: 'p', type: 'paragraph', data: { text: 'Point du jour' } },
            { id: 'l', type: 'list', data: { style: 'unordered', items: [{ content: 'Budget', items: [] }] } },
        ] }, { onChange: () => { changes += 1; } });

        // The first thing a page does: paint who wrote what over the text.
        page.setOverlay('authors', []);

        expect(changes).toBe(0);
        expect(page.saveSync().blocks.map(block => block.id)).toEqual(['p', 'l']);
        expect(page.canUndo?.() ?? false).toBe(false);
    });

    it('takes back a block turned into a list from the "/" menu, under another list', () => {
        const page = mount({ blocks: [
            { id: 'l', type: 'list', data: { style: 'unordered', items: [{ content: 'Budget', items: [] }] } },
            { id: 'p', type: 'paragraph', data: { text: '/ord' } },
        ] });
        page.tiptap.view.hasFocus = () => true;
        page.tiptap.chain().focus().setTextSelection(page.tiptap.state.doc.child(0).nodeSize + 5).run();
        page.chrome.refresh();
        expect(page.chrome.menu.choose(page.chrome.menu.items.findIndex(item => item.label === 'Ordered List'))).toBe(true);
        expect(page.tiptap.state.doc.child(1).type.name).toBe('orderedList');

        // 02/10: undo threw in Tiptap's Placeholder and Ctrl+Z did nothing more.
        expect(() => page.undo()).not.toThrow();
        expect(page.tiptap.state.doc.child(1).textContent).toBe('/ord');
    });

    it('gives back the stored blocks it was given, ids included', () => {
        const saved = mount(stored).saveSync();

        expect(saved.blocks).toEqual(stored.blocks);
    });

    it('keeps a checklist stored as a list style, with its ticks', () => {
        const saved = mount({
            blocks: [{
                id: 'old',
                type: 'list',
                data: { style: 'checklist', items: [{ content: 'Ship', meta: { checked: true }, items: [] }] },
            }],
        }).saveSync();

        expect(saved.blocks).toEqual([
            { id: 'old', type: 'checklist', data: { items: [{ text: 'Ship', checked: true }] } },
        ]);
    });

    it('names every new block once, and leaves blank lines out of what is saved', () => {
        mount({ blocks: [{ id: 'a', type: 'paragraph', data: { text: 'First' } }] });
        editor.insertBlocks(1, [
            { type: 'paragraph', data: { text: 'Second' } },
            { type: 'paragraph', data: { text: '' } },
            { id: 'a', type: 'paragraph', data: { text: 'Same id pasted again' } },
        ]);

        const ids = editor.saveSync().blocks.map(block => block.id);

        expect(editor.blocks.getBlocksCount()).toBe(4);
        expect(ids).toHaveLength(3);
        expect(new Set(ids).size).toBe(3);
        expect(ids[0]).toBe('a');
    });

    it('keeps a template line with its grey hint until something is written in it', () => {
        const template = [
            { id: 't', type: 'header', data: { text: '', level: 1, hint: 'Project name' } },
            { id: 'h', type: 'paragraph', data: { text: '', hint: 'Why now' } },
        ];
        mount({ blocks: template });

        expect(editor.saveSync().blocks).toEqual(template);
        expect(editor.blockElement(1).getAttribute('data-placeholder')).toBe('Why now');

        const { pos } = editor.blockAt(1);
        editor.view.dispatch(editor.state.tr.insertText('Because', pos + 1));

        expect(editor.saveSync().blocks[1]).toEqual({ id: 'h', type: 'paragraph', data: { text: 'Because' } });
    });

    it('says beside a block who wrote it, read-only too, and nothing for the reader\'s own', () => {
        const markBlock = index => (index === 1 ? { text: 'MD', label: 'Written by Marie Dupont' } : null);
        mount(stored, { markBlock });
        const gutter = editor.chrome.gutter;
        const mark = gutter.querySelector('.avata-editor-gutter-mark');

        editor.chrome.showGutter(editor.blockElement(1));
        expect(gutter.hidden).toBe(false);
        expect(mark.hidden).toBe(false);
        expect(mark.textContent).toBe('MD');
        expect(mark.getAttribute('aria-label')).toBe('Written by Marie Dupont');

        editor.chrome.showGutter(editor.blockElement(0));
        expect(mark.hidden).toBe(true);
        editor.destroy();

        // Read-only: only the mark, and no gutter where there is none.
        mount(stored, { markBlock, readOnly: true });
        editor.chrome.showGutter(editor.blockElement(1));
        expect(editor.chrome.gutter.hidden).toBe(false);
        expect(editor.chrome.handle.hidden).toBe(true);
        editor.chrome.showGutter(editor.blockElement(0));
        expect(editor.chrome.gutter.hidden).toBe(true);
    });

    it("keeps a media block of the Library as it was stored, shown with the Presenter's card", () => {
        const media = {
            id: 'm1',
            type: 'avataworkAsset',
            data: { asset_id: 'library:abc', asset_type: 'image', presentation_mode: 'media', title: 'Visuel', preview_url: 'https://cdn.example/a.png' },
        };
        mount(
            { blocks: [{ id: 'p', type: 'paragraph', data: { text: 'Avant' } }, media] },
            { customBlocks: { avataworkAsset: ASSET_BLOCK }, extensions: [AssetNode] },
        );

        const saved = editor.saveSync().blocks;
        expect(saved.map(block => block.type)).toEqual(['paragraph', 'avataworkAsset']);
        expect(assetStoredData(saved[1].data)).toEqual({ ...media.data, block_id: 'm1' });
        expect(editor.blockElement(1).querySelector('img').getAttribute('src')).toBe('https://cdn.example/a.png');
    });

    it('keeps the page\'s instructions for the AI, folded or not, in their own block', () => {
        const instructions = { id: 'i1', type: 'instructions', data: { text: 'Signe <strong>toujours</strong>', collapsed: true } };
        mount(
            { blocks: [instructions, { id: 'p', type: 'paragraph', data: { text: 'Le script.' } }] },
            { customBlocks: { instructions: INSTRUCTIONS_BLOCK }, extensions: [InstructionsNode] },
        );

        expect(editor.saveSync().blocks[0]).toEqual(instructions);
        expect(editor.blockElement(0).querySelector('[data-instructions-text]').hidden).toBe(true);
    });

    it('keeps an action of the page, and its button sends what it asks', () => {
        const action = { id: 'a1', type: 'action', data: { text: 'Résume les <em>retours</em> du client' } };
        mount({ blocks: [action] }, { customBlocks: { action: ACTION_BLOCK }, extensions: [ActionNode] });
        let sent = null;
        editor.holder.addEventListener('avata-action-run', (event) => { sent = event.detail; });

        expect(editor.saveSync().blocks[0]).toEqual(action);
        editor.blockElement(0).querySelector('button').click();
        expect(sent).toMatchObject({ text: 'Résume les retours du client', blockId: 'a1' });
    });

    it("keeps only the card's fields and safe links in a stored media block", () => {
        expect(assetStoredData({
            asset_id: 'x', preview_url: 'javascript:alert(1)', thumbnail_url: '/uploads/a.png', width: '1080', snapshot: { text: 'no' },
        })).toEqual({ asset_id: 'x', thumbnail_url: '/uploads/a.png', width: 1080 });
        expect(assetStoredData({ title: 'Nothing to show' })).toBeNull();
    });

    it('replaces blocks in one step that undo takes back', () => {
        mount(stored);
        editor.replaceBlocks(1, 3, [{ type: 'paragraph', data: { text: 'Rewritten' } }]);

        expect(editor.saveSync().blocks.map(block => block.type)).toEqual([
            'header', 'paragraph', 'checklist', 'quote', 'code', 'table', 'delimiter',
        ]);
        expect(editor.canUndo()).toBe(true);

        editor.undo();

        expect(editor.saveSync().blocks).toEqual(stored.blocks);
    });

    it('replaces a stretch of text in place, keeping the block and its id', () => {
        mount({ blocks: [{ id: 'h', type: 'header', data: { text: 'Old title here', level: 2 } }] });
        const block = editor.blockAt(0);

        editor.replaceRange(
            { from: block.pos + 1, to: block.pos + 1 + 'Old title'.length },
            [{ type: 'paragraph', data: { text: 'New <em>name</em>' } }]
        );

        expect(editor.saveSync().blocks).toEqual([
            { id: 'h', type: 'header', data: { text: 'New <em>name</em> here', level: 2 } },
        ]);
    });

    it('paints overlays without touching the document or its history', () => {
        mount({ blocks: [{ id: 'a', type: 'paragraph', data: { text: 'Hello world' } }] });
        editor.setOverlay('comments', [{ from: 1, to: 6, class: 'avata-editor-comment-marker' }]);

        expect(editor.holder.querySelector('.avata-editor-comment-marker')?.textContent).toBe('Hello');
        expect(editor.saveSync().blocks[0].data.text).toBe('Hello world');
        expect(editor.canUndo()).toBe(false);

        // Text typed before the marker moves it along.
        editor.replaceRange({ from: 1, to: 1 }, [{ type: 'paragraph', data: { text: 'Oh, ' } }]);
        expect(editor.overlayRange('comments')).toEqual({ from: 5, to: 10 });

        editor.setOverlay('comments', null);
        expect(editor.holder.querySelector('.avata-editor-comment-marker')).toBeNull();
    });

    it('takes a new version of the document by rewriting only what differs, as one undo step', () => {
        mount(stored);
        const heading = editor.blockElement(0);
        const next = structuredClone(stored.blocks);
        next[1] = { id: 'p1', type: 'paragraph', data: { text: 'Rewritten by the assistant.' } };
        next.splice(2, 0, { id: 'new', type: 'paragraph', data: { text: 'Added.' } });

        expect(editor.syncBlocks(next)).toBe(true);
        expect(editor.saveSync().blocks).toEqual(next);
        // Untouched blocks keep their node: the heading was not redrawn.
        expect(editor.blockElement(0)).toBe(heading);
        expect(editor.syncBlocks(next)).toBe(false);

        editor.undo();
        expect(editor.saveSync().blocks).toEqual(stored.blocks);
    });

    it('leaves out the blocks a page asks to do without', () => {
        const saved = mount(stored, { without: ['codeBlock', 'horizontalRule', 'taskList', 'table', 'link', 'strike'] })
            .saveSync();
        const types = new Set(saved.blocks.map(block => block.type));

        expect(types.has('code')).toBe(false);
        expect(types.has('table')).toBe(false);
        expect(types.has('checklist')).toBe(false);
        expect(saved.blocks[1].data.text).toBe('A <strong>bold</strong> start with a link.');
    });
});
