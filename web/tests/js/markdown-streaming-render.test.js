import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(__dirname, '../..');

function read(relative) {
    return fs.readFileSync(path.join(root, relative), 'utf8').replace(/\r\n/g, '\n');
}

/**
 * render() re-parses the whole message and diffs the whole subtree. Doing that
 * once per streamed token costs O(n) in the text so far, so an answer costs
 * O(n²) to draw — and real-user telemetry from production caught single tasks
 * blocking the main thread for 2 012 ms on /app/chat/:id, with 200 of 207
 * measured long tasks rated "poor" by the browser.
 *
 * There is no DOM in this suite, so these assert the shape of the guard rather
 * than exercise it. What they protect is narrow and worth protecting: someone
 * reinstating a synchronous render inside setContent would restore the freeze
 * without any visible test failure.
 */
describe('streaming markdown renders', () => {
    const source = read('resources/assets/js/base/markdown-element.js');

    const body = (name) => {
        const start = source.indexOf(`    ${name}(`);
        expect(start, `${name}() is no longer declared as expected`).toBeGreaterThan(-1);

        const rest = source.slice(start);
        const end = rest.indexOf('\n    }\n');
        expect(end, `${name}() has no recognisable end`).toBeGreaterThan(-1);

        return rest.slice(0, end);
    };

    it('does not paint synchronously when content arrives', () => {
        expect(body('setContent')).not.toMatch(/this\.render\(\)/);
        expect(body('setContent')).toMatch(/this\.scheduleRender\(\)/);
    });

    it('drops a token that arrives while a frame is already pending', () => {
        // Without this the queue grows with the token rate and coalescing buys
        // nothing: every chunk would still get its own full parse, just later.
        expect(body('scheduleRender')).toMatch(
            /if \(this\.pendingFrame !== undefined\) \{\s*return;/
        );
    });

    it('ignores a repeated chunk instead of re-parsing for it', () => {
        // Version 5 also repaints when `animate` changes (a stream ending), so
        // the guard carries that second condition.
        expect(body('setContent')).toMatch(
            /if \(\s*content === this\.content(\s*&&[\s\S]*?this\.renderedAnimate)?\s*\)\s*\{\s*return;/
        );
    });

    it('keeps the first paint synchronous', () => {
        // A message that is not streaming must not wait a frame to appear.
        expect(body('scheduleRender')).toMatch(/if \(!this\.hasRendered\)/);
        expect(body('connectedCallback')).toMatch(/this\.renderNow\(\)/);
    });

    it('releases a pending frame when the element goes away', () => {
        const cleanup = body('disconnectedCallback');

        expect(cleanup).toMatch(/cancelAnimationFrame|clearTimeout/);
        expect(cleanup).toMatch(/this\.pendingFrame = undefined/);
    });

    it('still has a single place that does the parsing', () => {
        // scheduleRender()/renderNow() are scheduling only; the work itself
        // must stay in render(), which morphdom and x-code both depend on.
        expect(body('render')).toMatch(/markdownToHtml\(/);
        expect(body('render')).toMatch(/morphdom\(/);
    });
});
