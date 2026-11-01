import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(__dirname, '../..');

function read(relative) {
    return fs.readFileSync(path.join(root, relative), 'utf8');
}

/**
 * The compact chat panel styling used to live in editor.css, which only
 * editor.js imports. The floating brainstorm panel therefore rendered its
 * message footer with none of it and the metadata overflowed the panel.
 *
 * These pin the arrangement that fixed it: one stylesheet, imported by every
 * surface that renders a narrow chat.
 */
describe('compact chat panel styles', () => {
    const stylesheet = 'resources/assets/css/chat-narrow.css';

    it('lives in its own stylesheet rather than inside editor.css', () => {
        expect(fs.existsSync(path.join(root, stylesheet))).toBe(true);

        const editor = read('resources/assets/css/editor.css');
        expect(editor).not.toContain('.avata-chat-narrow');
        expect(editor).not.toContain('.avata-editor-chat-action');
    });

    it('is imported by every surface that renders a narrow chat', () => {
        // The editor sidebar and the floating brainstorm panel both mount the
        // same message card at roughly a third of the Chat page's width.
        for (const module of [
            'resources/assets/js/app/editor.js',
            'resources/assets/js/app/brainstorm.js',
        ]) {
            expect(read(module)).toContain("import '../../css/chat-narrow.css'");
        }
    });

    it('stays out of the universal stylesheet', () => {
        // Same contract as editor.css: heavy component CSS is loaded on demand.
        expect(read('resources/assets/css/index.css')).not.toContain('chat-narrow.css');
    });

    it('covers both the editor sidebar and the floating panel', () => {
        const css = read(stylesheet);

        // Every rule the footer overflow depended on.
        for (const rule of [
            '.avata-chat-narrow .avata-message-footer',
            '.avata-chat-narrow .avata-message-meta',
            '.avata-editor-chat .avata-message-footer',
        ]) {
            expect(css).toContain(rule);
        }

        // The message actions are V5's own markup now (text-xl icons); the
        // narrow layout only restacks the footer.
        expect(css).not.toContain('.avata-editor-chat-action');
        expect(css).toContain('.avata-editor-chat-scroll');

        // Le footer passe en colonne dans le panneau étroit : l'alignement
        // doit rester à gauche comme sur la page Chat. `items-center` du
        // markup (couche utilities) gagne sur la couche components, d'où
        // le !important qui évite le centrage des icônes.
        expect(css).toContain('align-items: flex-start !important');
    });

    it('is carried by the floating panel markup', () => {
        const panel = read('resources/views/snippets/chat/floating-widget.twig');

        expect(panel).toContain('avata-chat-narrow');
        expect(panel).toContain('avata-editor-chat-scroll');
        expect(panel).toContain('avata-editor-chat-thread');
    });
});
