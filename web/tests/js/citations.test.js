import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';
import { byDomain, citationLabel, indexSources } from '../../resources/assets/js/app/citations.js';

const root = path.resolve(__dirname, '../..');

function read(relative) {
    return fs.readFileSync(path.join(root, relative), 'utf8');
}

/**
 * The answer's [S1] markers are resolved against the pages the tools actually
 * returned, and shown as the chip a watch article uses.
 *
 * The model writes the marker and nothing more. Every earlier attempt to have
 * it write the link itself produced something unusable — bare titles, then a
 * grouped `[^1, ^3, ^4]` that is not valid syntax and came out as literal text.
 */
describe('reading the marker', () => {
    const source = read('resources/assets/js/app/citations.js');

    const marker = () => {
        const line = source.match(/^const MARKER = (.+);$/m);
        expect(line, 'MARKER is no longer declared as expected').toBeTruthy();

        // eslint-disable-next-line no-eval
        return eval(line[1]);
    };

    it('matches a single marker', () => {
        expect('Un fait [S1].'.match(marker())).toEqual(['[S1]']);
    });

    it('matches the grouped form models write unprompted', () => {
        expect('Un fait [S1, S4].'.match(marker())).toEqual(['[S1, S4]']);
        expect('Un fait [S2,S3,S5].'.match(marker())).toEqual(['[S2,S3,S5]']);
    });

    it('leaves anything that is not a marker alone', () => {
        for (const text of ['[1]', '[^1]', '[Sx]', '[S]', 'S1', '[ S1 ]']) {
            expect(text.match(marker()), text).toBeNull();
        }
    });
});

describe('resolving a marker to a page', () => {
    const sources = [
        { citation_id: 'S1', url: 'https://www.lemonde.fr/a', title: 'Un titre' },
        { citation_id: 'S2', url: 'https://theaiinsider.tech/b', title: 'Another' },
    ];

    it('indexes by the id the model was shown', () => {
        const index = indexSources(sources);

        expect(index.get('S1').url).toBe('https://www.lemonde.fr/a');
        expect(index.get('S2').title).toBe('Another');
    });

    it('ignores sources with nothing to point at', () => {
        const index = indexSources([
            { citation_id: 'S1' },
            { url: 'https://x.test' },
            null,
        ]);

        expect(index.size).toBe(0);
    });

    it('keeps the first page claiming an id', () => {
        const index = indexSources([
            { citation_id: 'S1', url: 'https://first.test' },
            { citation_id: 'S1', url: 'https://second.test' },
        ]);

        expect(index.get('S1').url).toBe('https://first.test');
    });
});

describe('the chip label', () => {
    it('names the outlet, not its address', () => {
        expect(citationLabel('https://www.lemonde.fr/article')).toBe('lemonde');
        expect(citationLabel('https://theaiinsider.tech/2026/07/x')).toBe('theaiinsider');
        expect(citationLabel('https://www.instagram.com/reel/DRC')).toBe('instagram');
    });

    it('survives a url it cannot parse', () => {
        expect(citationLabel('not a url')).toBe('');
        expect(citationLabel('')).toBe('');
    });
});

describe('wiring', () => {
    const citations = read('resources/assets/js/app/citations.js');
    const element = read('resources/assets/js/base/markdown-element.js');
    const card = read('resources/views/snippets/cards/message.twig');
    const chatCss = read('resources/assets/js/app/chat.js');
    const citationCss = read('resources/assets/css/citation.css');

    it('never rewrites a marker inside quoted text', () => {
        // A marker in a code sample is part of the sample.
        expect(citations).toContain("'CODE', 'PRE', 'KBD', 'SCRIPT', 'STYLE', 'MATH', 'A'");
    });

    it('leaves an unresolved marker as plain text', () => {
        // A chip that goes nowhere is worse than no chip.
        expect(citations).toContain('if (resolved.length !== ids.length)');
    });

    it('wears the same chip as a watch article', () => {
        for (const cls of ['watch-cite', 'watch-cite-chip', 'watch-cite-card']) {
            expect(citations).toContain(cls);
        }

        // Shared stylesheet rather than a second copy of the look.
        expect(chatCss).toContain("import '../../css/citation.css'");
        expect(read('resources/assets/js/app/veille.js')).toContain("import '../../css/citation.css'");
        expect(read('resources/assets/css/veille.css')).not.toContain('.watch-cite-chip {');
    });

    it('positions the source card with the shared viewport primitive', () => {
        expect(citations).toContain("import { position } from '../base/anchored'");
        expect(citations).toContain("position(card, chip, { placement: 'bottom', align: 'start' })");
        expect(citations).toContain("root.addEventListener('pointerover', onOpen)");
        expect(citations).toContain("root.addEventListener('focusin', onOpen)");
        expect(chatCss).toContain('bindCitationCardPositioning()');
        expect(read('resources/assets/js/app/veille.js')).toContain('bindCitationCardPositioning()');
        expect(citationCss).toContain('.watch-cite-card--floating');
        expect(citationCss).toContain('position: fixed');
    });

    it('hands the sources to the renderer before it renders', () => {
        expect(element).toContain('renderCitations(temp, this.sources)');
        expect(card).toContain('$el.setSources(citationSources)');
    });

    it('re-renders only when the source list actually changed', () => {
        // render() runs on every streamed chunk; rebuilding the chips each time
        // would fight the diff.
        expect(element).toContain('sourcesSignature');
    });
});

describe('one chip per outlet', () => {
    const of = (...urls) => urls.map((url, i) => ({ citation_id: `S${i + 1}`, url }));

    it('collapses two pages of the same site', () => {
        // `[S3, S4]` on two Instagram reels rendered "instagram instagram",
        // which reads as a rendering fault rather than an attribution.
        const groups = byDomain(of(
            'https://www.instagram.com/reel/a',
            'https://www.instagram.com/reel/b',
        ));

        expect(groups).toHaveLength(1);
        expect(groups[0].count).toBe(2);
        expect(groups[0].first.url).toBe('https://www.instagram.com/reel/a');
    });

    it('keeps two different sites apart', () => {
        const groups = byDomain(of(
            'https://www.facebook.com/x',
            'https://www.youtube.com/watch?v=y',
        ));

        expect(groups).toHaveLength(2);
        expect(groups.every((g) => g.count === 1)).toBe(true);
    });

    it('counts a third page of the same site', () => {
        const groups = byDomain(of(
            'https://x.test/1',
            'https://x.test/2',
            'https://x.test/3',
        ));

        expect(groups[0].count).toBe(3);
    });
});

describe('spacing around a chip', () => {
    const source = read('resources/assets/js/app/citations.js');

    it('eats the space the writer put before the marker', () => {
        // The chip carries its own leading margin; keeping the original space
        // doubled the gap and left the sentence's full stop stranded.
        expect(source).toMatch(/const before = text\.slice\(cursor, match\.index\)\s*\.replace\(/);
        expect(source).toContain('+$/');
    });
});
