import { Extension } from '@tiptap/core';
import StarterKit from '@tiptap/starter-kit';
import { TaskItem, TaskList } from '@tiptap/extension-list';
import Highlight from '@tiptap/extension-highlight';
import { TableKit } from '@tiptap/extension-table';
import Image from '@tiptap/extension-image';
import { MarkdownManager } from '@tiptap/markdown';

/**
 * Standard document editor keyboard shortcuts (Notion / Google Docs / Claude Docs parity):
 * Ctrl+Z / Ctrl+Y / Ctrl+Shift+Z (undo/redo), Ctrl+K (link), Ctrl+Shift+X (strike),
 * Ctrl+Shift+H (highlight), Ctrl+Shift+7/8/9 (ordered/bullet/task lists),
 * Ctrl+Shift+B (blockquote), Ctrl+Alt+C (code block), Ctrl+Alt+0 (paragraph), Ctrl+\ (clear formatting).
 */
const DocumentShortcuts = Extension.create({
    name: 'documentShortcuts',
    addKeyboardShortcuts() {
        return {
            'Mod-z': () => this.editor.commands.undo(),
            'Shift-Mod-z': () => this.editor.commands.redo(),
            'Mod-y': () => this.editor.commands.redo(),
            'Mod-Shift-x': () => this.editor.commands.toggleStrike(),
            'Mod-Shift-h': () => this.editor.commands.toggleHighlight(),
            'Mod-Shift-7': () => this.editor.commands.toggleOrderedList(),
            'Mod-Shift-8': () => this.editor.commands.toggleBulletList(),
            'Mod-Shift-9': () => this.editor.commands.toggleTaskList(),
            'Mod-Shift-b': () => this.editor.commands.toggleBlockquote(),
            'Mod-Alt-c': () => this.editor.commands.toggleCodeBlock(),
            'Mod-Alt-0': () => this.editor.commands.setParagraph(),
            'Mod-\\': () => this.editor.chain().focus().unsetAllMarks().clearNodes().run(),
            'Mod-k': () => {
                const prev = this.editor.getAttributes('link').href || '';
                const url = window.prompt('URL du lien (laisser vide pour retirer) :', prev);
                if (url === null) return true;
                const trimmed = url.trim();
                if (!trimmed) {
                    return this.editor.chain().focus().extendMarkRange('link').unsetLink().run();
                }
                const safe = /^https?:\/\/|^mailto:|^\/|^#/i.test(trimmed) ? trimmed : `https://${trimmed}`;
                return this.editor.chain().focus().extendMarkRange('link').setLink({ href: safe }).run();
            },
        };
    },
});

/**
 * The blocks of the canvas, the ones of Avatawork's block editor: headings
 * 1 to 3, lists, checklists, quote, code, divider, link, highlight and tables.
 */
export function wordExtensions() {
    return [
        StarterKit.configure({
            heading: { levels: [1, 2, 3] },
            link: { openOnClick: false, autolink: true },
            undoRedo: { depth: 200, newGroupDelay: 350 },
        }),
        TaskList,
        TaskItem.configure({ nested: true }),
        Highlight,
        // A table Claude writes stays a table once edited.
        TableKit.configure({ table: { resizable: false } }),
        // The screenshots of the scenario; the page keeps only those of this site.
        Image.configure({ allowBase64: false }),
        DocumentShortcuts,
    ];
}

/**
 * Decodes stray HTML entities (`&amp;`, `&gt;`, `&lt;`, `&quot;`, `&#39;`, `&nbsp;`) outside fenced code blocks
 * and inline code spans so `@tiptap/markdown` never writes HTML-escaped prose into Markdown drafts.
 */
export function decodeMarkdownEntities(raw) {
    const str = String(raw ?? '');
    if (!str || !str.includes('&')) {
        return str;
    }
    const decodeChunk = (s) => {
        let prev = s;
        for (let pass = 0; pass < 3; pass += 1) {
            const next = prev
                .replace(/&amp;/gi, '&')
                .replace(/&lt;/gi, '<')
                .replace(/&gt;/gi, '>')
                .replace(/&quot;/gi, '"')
                .replace(/&#0*39;|&#x0*27;|&apos;/gi, "'")
                .replace(/&nbsp;/gi, ' ');
            if (next === prev) break;
            prev = next;
        }
        return prev;
    };
    return str.split(/(```[\s\S]*?```)/g).map((part, idx) => {
        if (idx % 2 === 1) {
            return /^```mermaid\b/i.test(part) ? decodeChunk(part) : part;
        }
        return part.split(/(`[^`\n]+`)/g).map((seg, sIdx) => (sIdx % 2 === 1 ? seg : decodeChunk(seg))).join('');
    }).join('');
}

/** Markdown in and out of the editor: a document of the canvas is Markdown. */
export function markdown() {
    const manager = new MarkdownManager({ extensions: wordExtensions() });
    return {
        parse: (raw) => manager.parse(decodeMarkdownEntities(raw)),
        serialize: (doc) => decodeMarkdownEntities(manager.serialize(doc)),
    };
}
