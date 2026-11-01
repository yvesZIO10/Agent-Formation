import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(__dirname, '../..');

function read(relative) {
    return fs.readFileSync(path.join(root, relative), 'utf8');
}

const MANIFEST = 'public/.vite/manifest.json';

/**
 * `public/` is not committed, so a fresh checkout has no build to compare
 * against. Asserting there would only prove the checkout is fresh; the staleness
 * this file guards against can exist only where a build already sits.
 */
const hasBuild = fs.existsSync(path.join(root, MANIFEST));

function manifest() {
    return JSON.parse(read(MANIFEST));
}

function builtChunkFor(entry) {
    const record = manifest()[entry];
    expect(record, `${entry} is missing from the Vite manifest`).toBeTruthy();

    return read(path.join('public', record.file));
}

/**
 * A rename in a source file is invisible until `npm run build` runs: the
 * browser is served the previous chunk, and the fix looks like it never
 * happened. That is exactly how the chat's "Changer de modèle" button kept
 * opening the host studio's generation-parameters modal after the modal name
 * had already been namespaced in source.
 *
 * These compare source intent against what is actually shipped, for the
 * identifiers that cross the JS/Twig boundary by literal string — the ones a
 * type checker or a PHP test can never catch.
 */
describe.skipIf(!hasBuild)('built assets match their source', () => {
    it('ships the per-instance modal namespacing', () => {
        const source = read('resources/assets/js/app/chat.js');
        const built = builtChunkFor('resources/assets/js/app/chat.js');

        // Source is the intent: every modal resolves through the helper, so the
        // Chat page and the floating side panel never share one element.
        expect(source).toContain('modalPrefix');
        expect(source).toContain("this.modalName('chat-options')");
        expect(source).not.toContain("modal.open('options')");

        // ...and the bundle has to agree, or the browser sees the old build.
        expect(built).toContain('modalPrefix');
        expect(built).toContain('chat-options');
        expect(built).not.toContain('modal.open("options")');
        expect(built).not.toContain("modal.open('options')");
    });

    it('ships the side-discussion hand-off in both directions', () => {
        const chat = builtChunkFor('resources/assets/js/app/chat.js');

        // The Chat asks for a side thread, and the panel's chat instance
        // receives the selected passage back. Both literals cross the
        // JS boundary by name.
        expect(chat).toContain('brainstorm-open');
        expect(chat).toContain('brainstorm-seed');
    });

    it('ships the shared tool labels', () => {
        const built = builtChunkFor('resources/assets/js/app/chat.js');

        // The panel passes no labels of its own and relies entirely on these
        // defaults; unbuilt, it prints the raw tool key while a tool runs.
        expect(built).toContain('side_discussion_context');
        expect(built).toContain('editor_document_context');
    });

    it('ships the brainstorm panel and its stylesheet together', () => {
        const record = manifest()['resources/assets/js/app/brainstorm.js'];
        expect(record, 'brainstorm.js is missing from the Vite manifest').toBeTruthy();

        // The compact panel styling is a lazy side-effect import; if Vite ever
        // stops emitting it the footer silently overflows again.
        expect(record.css ?? []).toEqual(
            expect.arrayContaining([expect.stringContaining('chat-narrow')]),
        );
    });

    it('ships the brainstorm event contract the host modules listen for', () => {
        const built = builtChunkFor('resources/assets/js/app/brainstorm.js');

        // Host studios subscribe to these exact strings; a rename on one side
        // only would break the hand-off with no error anywhere.
        for (const event of ['brainstorm-open', 'brainstorm-apply']) {
            expect(built).toContain(event);
        }
    });
});
