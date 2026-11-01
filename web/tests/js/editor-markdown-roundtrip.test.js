// @vitest-environment jsdom
import { describe, expect, it } from 'vitest';
import { editorDataToMarkdown, markdownToEditorData } from '../../resources/assets/js/app/editor.js';

describe('editor Markdown import and export (r09)', () => {
    it('reads a table, with or without headings', () => {
        const blocks = markdownToEditorData('| Poste | Prix |\n| --- | --- |\n| Tournage | 2 000 € |\n\n|  |  |\n| --- | --- |\n| a | b |').blocks;
        expect(blocks).toEqual([
            { type: 'table', data: { withHeadings: true, content: [['Poste', 'Prix'], ['Tournage', '2 000 €']] } },
            { type: 'table', data: { withHeadings: false, content: [['a', 'b']] } },
        ]);
    });

    it('exports what it imports: tables, underline, highlight, strike', () => {
        const markdown = [
            '# Brief',
            'Le <u>client</u> veut ==vite== et ~~pas cher~~.',
            '|  |  |\n| --- | --- |\n| a | b |',
            '| A | B |\n| --- | --- |\n| 1 | 2 |',
        ].join('\n\n');
        expect(editorDataToMarkdown(markdownToEditorData(markdown))).toBe(markdown);
    });
});
