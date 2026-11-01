import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(__dirname, '../..');

function read(relative) {
    return fs.readFileSync(path.join(root, relative), 'utf8');
}

/**
 * The floating panel is the Chat, re-hosted — not a reduced copy of it.
 *
 * Every gap found so far was the same mistake: a piece of the Chat that only
 * existed in `chat.twig`, so the panel silently did without it. These pin the
 * pieces back in place.
 */
describe('panel/chat parity', () => {
    const widget = read('resources/views/snippets/chat/floating-widget.twig');
    const chat = read('resources/views/templates/app/chat.twig');

    it('renders the selection bar', () => {
        // Without $refs.quote every selection handler returns at its first
        // line, so text inside the panel simply could not be quoted.
        expect(widget).toContain('snippets/chat/selection-bar.twig');
    });

    it('does not offer to branch a side thread off a side thread', () => {
        const include = widget.slice(
            widget.indexOf('selection-bar.twig'),
            widget.indexOf('snippets/chat/composer.twig'),
        );

        expect(include).toContain('show_side_discussion: false');
    });

    it('keeps one definition of the selection bar', () => {
        // Two copies is how the panel came to have none.
        expect(chat).toContain('snippets/chat/selection-bar.twig');
        expect(chat).not.toContain('x-ref="quote"');
    });

    it('still offers the side discussion on the Chat page', () => {
        expect(chat).toContain('show_side_discussion: brainstorm_module');
    });
});

describe('tool labels', () => {
    const chatJs = read('resources/assets/js/app/chat.js');
    const labels = read('resources/assets/js/app/tool-labels.js');

    it('come from one source, in V5\'s config.tools shape, on every host', () => {
        // Four hosts run the chat component; each used to carry its own copy.
        expect(chatJs).toContain("import { TOOLS, prettifyToolName } from './tool-labels';");
        expect(chatJs).toContain('tools: TOOLS,');
        expect(read('resources/views/templates/app/chat.twig')).not.toContain('toolLabels');
        expect(read('resources/assets/js/app/editor.js')).not.toContain('toolLabels');
    });

    it('cover every tool the panel can invoke', () => {
        // side_discussion_context was in none of the three former copies, so
        // the thread printed the raw key while it ran.
        for (const key of ['side_discussion_context', 'editor_document_context', 'forget_memory']) {
            expect(labels).toContain(`${key}: tool(`);
        }
    });

    it('give every tool an icon, a label and a processing label', () => {
        const entries = [...labels.matchAll(/^\s{4}(\w+): tool\(([^\n]*)\),$/gm)];
        const complete = entries.filter(([, , args]) => /^'ti-[\w-]+', __\('[^']+'\), __\('[^']+'\)/.test(args));

        expect(entries.length).toBeGreaterThan(20);
        expect(complete.length).toBe(entries.length);
    });
});

describe('text selection is scoped to its own thread', () => {
    const chatJs = read('resources/assets/js/app/chat.js');
    const selectionBar = read('resources/views/snippets/chat/selection-bar.twig');

    it('ignores a selection made in the other chat instance', () => {
        // The mouseup listener is on `document`, so both instances see every
        // selection. Unscoped, the page claimed text selected in the panel.
        const start = chatJs.indexOf('handleTextSelection() {');
        const end = chatJs.indexOf('startSideDiscussion() {', start);

        expect(start).toBeGreaterThan(-1);
        expect(end).toBeGreaterThan(start);

        const handler = chatJs.slice(start, end);

        expect(handler).toContain('this.$refs.messages || this.contentElement');
        expect(handler).toContain('.contains(messageEl)');
    });

    it('is V5\'s quote button, placed in its parent and kept on one line', () => {
        const start = chatJs.indexOf('handleTextSelection() {');
        const end = chatJs.indexOf('startSideDiscussion() {', start);
        const handler = chatJs.slice(start, end);

        expect(selectionBar).toContain('x-ref="quote" class="hidden absolute top-0 left-1/2 z-40');
        expect(selectionBar).toContain('whitespace-nowrap');
        expect(selectionBar).toContain('class="hidden sm:inline"');
        expect(selectionBar).toContain('aria-label="{{ p__(\'button\', \'Start a side conversation\') }}"');
        expect(handler).toContain('let container = this.$refs.quote.parentElement;');
        expect(handler).toContain('container.scrollLeft');
        expect(handler).not.toContain('positionAtRect');
    });
});
