import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';
import { Remarkable } from 'remarkable';
import { linkify } from 'remarkable/linkify';
import { FOOTNOTE_ID, scopedFootnoteId } from '../../resources/assets/js/app/markdown.js';

const root = path.resolve(__dirname, '../..');

function read(relative) {
    return fs.readFileSync(path.join(root, relative), 'utf8');
}

const ANSWER = [
    'Opus 5 double les performances[^1] a un cout inferieur[^1].',
    '',
    'Fenetre de 1M de tokens[^2]. Thinking par defaut[^2]. Fast mode[^2].',
    '',
    '[^1]: https://www.anthropic.com/news/claude-opus-5',
    '[^2]: https://platform.claude.com/docs/en/about-claude/models/whats-new-opus-5',
].join('\n');

function render(markdown) {
    // The same renderer configuration app/markdown.js builds.
    const md = new Remarkable({ html: false, breaks: true });
    md.use(linkify);

    return md.render(markdown);
}

/**
 * Remarkable numbers footnotes from 1 on every render and writes the result
 * straight into the page as `id="fn1"` / `id="fnref1"`. Those ids are
 * document-wide, so the second answer in a conversation that cites sources
 * reuses ids the first one already claimed — and `getElementById` returns the
 * first match. Clicking `[1]` in any later answer jumped to the earliest
 * answer's source list. The floating panel, which puts a second chat instance
 * on the same page, only widened the collision.
 */
describe('what the renderer emits', () => {
    const html = render(ANSWER);

    it('numbers every answer from one', () => {
        expect(html).toContain('id="fn1"');
        expect(html).toContain('id="fnref1"');
    });

    it('emits ids the scoping rule recognises', () => {
        const ids = [...html.matchAll(/id="([^"]+)"/g)].map((m) => m[1]);
        const targets = [...html.matchAll(/href="#([^"]+)"/g)].map((m) => m[1]);

        expect(ids.length).toBeGreaterThan(0);
        expect(targets.length).toBeGreaterThan(0);

        // If the renderer ever changes its id shape, the rule stops matching and
        // the scoping silently becomes a no-op. Fail here instead.
        for (const value of [...ids, ...targets]) {
            expect(FOOTNOTE_ID.test(value), `${value} is not recognised`).toBe(true);
        }
    });

    it('turns a linked definition into a real anchor', () => {
        // This is the shape the citation contract now asks the model for. A
        // definition written as bare text — which is what it used to produce —
        // renders as a sentence with nothing to click.
        const linked = render(
            'Un fait[^1].\n\n[^1]: [Technology.org](https://www.technology.org/2026/07/18/x/)'
        );

        expect(linked).toContain('href="https://www.technology.org/2026/07/18/x/"');
        expect(linked).toContain('>Technology.org</a>');

        const bare = render('Un fait[^1].\n\n[^1]: Technology.org, 18 juillet 2026');

        expect(bare).not.toContain('<a href="http');
    });

    it('back-references a source once per citation', () => {
        // Three `[^2]` citations, three identical arrows in a row.
        const backrefs = [...html.matchAll(/class="footnote-backref"/g)];
        expect(backrefs).toHaveLength(5);
    });
});

describe('the scoping rule', () => {
    it('separates two answers completely', () => {
        const html = render(ANSWER);
        const idsFor = (scope) =>
            [...html.matchAll(/id="([^"]+)"/g)]
                .map((m) => scopedFootnoteId(m[1], scope));

        const first = idsFor('m1');
        const second = idsFor('m2');

        expect(first).not.toHaveLength(0);
        expect(first.some((id) => second.includes(id))).toBe(false);
    });

    it('keeps anchors pointing at their own answer', () => {
        expect(scopedFootnoteId('fn1', 'm7')).toBe('fn1-m7');
        expect(scopedFootnoteId('fnref1', 'm7')).toBe('fnref1-m7');
    });

    it('drops the colon so the id is a usable selector', () => {
        const scoped = scopedFootnoteId('fnref1:1', 'm7');

        expect(scoped).toBe('fnref1-1-m7');

        // No DOM in this harness, so assert the property directly: a plain CSS
        // identifier, which `#id` selectors accept without escaping.
        expect(scoped).toMatch(/^[A-Za-z_-][A-Za-z0-9_-]*$/);
    });

    it('leaves anything that is not a footnote alone', () => {
        for (const id of ['content', 'fn', 'fnref', 'fnord1', 'my-fn1', 'fn1x']) {
            expect(scopedFootnoteId(id, 'm7')).toBe(id);
        }
    });

    it('is a no-op without a scope, for callers that render alone', () => {
        expect(scopedFootnoteId('fn1', '')).toBe('fn1');
    });
});

describe('the scope reaches the renderer', () => {
    const markdown = read('resources/assets/js/app/markdown.js');
    const element = read('resources/assets/js/base/markdown-element.js');

    it('is threaded through markdownToHtml', () => {
        expect(markdown).toContain("scope = ''");
        expect(markdown).toContain('scopeFootnotes(elem, scope)');
    });

    it('is fixed once per element, not per render', () => {
        // render() runs on every streamed chunk and morphdom diffs the result;
        // an id that changed between passes would be rewritten continuously.
        expect(element).toContain('this.footnoteScope =');
        expect(element).toContain('markdownScopeCounter');

        const render = element.slice(element.indexOf('render() {'));
        expect(render).toContain('this.footnoteScope');
        expect(render).not.toContain('markdownScopeCounter');
    });
});
