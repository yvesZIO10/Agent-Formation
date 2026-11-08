import StarterKit from '@tiptap/starter-kit';
import { TaskItem, TaskList } from '@tiptap/extension-list';
import Highlight from '@tiptap/extension-highlight';
import { TableKit } from '@tiptap/extension-table';
import Image from '@tiptap/extension-image';
import { MarkdownManager } from '@tiptap/markdown';

/**
 * The blocks of the canvas, the ones of Avatawork's block editor: headings
 * 1 to 3, lists, checklists, quote, code, divider, link, highlight and tables.
 */
export function wordExtensions() {
    return [
        StarterKit.configure({ heading: { levels: [1, 2, 3] }, link: { openOnClick: false, autolink: true } }),
        TaskList,
        TaskItem.configure({ nested: true }),
        Highlight,
        // A table Claude writes stays a table once edited.
        TableKit.configure({ table: { resizable: false } }),
        // The screenshots of the scenario; the page keeps only those of this site.
        Image.configure({ allowBase64: false }),
    ];
}

/** Markdown in and out of the editor: a document of the canvas is Markdown. */
export function markdown() {
    return new MarkdownManager({ extensions: wordExtensions() });
}
