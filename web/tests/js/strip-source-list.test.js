import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';
import { stripTrailingSourceList } from '../../resources/assets/js/app/citations.js';

const root = path.resolve(__dirname, '../..');

function read(relative) {
    return fs.readFileSync(path.join(root, relative), 'utf8');
}

/**
 * The answer showed its sources twice: the product's list, built from the pages
 * the tools opened, and underneath the model's own — a bibliography it appends
 * unasked, in a different shape every time. The second one is dropped at
 * render; nothing is altered in what was stored.
 *
 * The rule is deliberately timid. Anything that is not unmistakably a
 * bibliography is left alone, because removing part of an answer is worse than
 * showing one redundant list.
 */
describe('dropping the model\'s own bibliography', () => {
    it('removes the block it actually writes', () => {
        const answer = [
            'Les robots progressent [S1].',
            '',
            'Sources :',
            '[S1] https://www.instagram.com/reel/DRC-LtqiEQJ/',
            '[S2] https://fr.euronews.com/video/2026/04/19/x',
        ].join('\n');

        expect(stripTrailingSourceList(answer)).toBe('Les robots progressent [S1].');
    });

    it.each([
        ['Sources :', 'Sources :'],
        ['no space', 'Sources:'],
        ['bold', '**Sources**'],
        ['heading', '## Sources'],
        ['singular', 'Source :'],
        ['french accent', 'Références :'],
    ])('recognises the heading (%s)', (_name, heading) => {
        const answer = `Un fait [S1].\n\n${heading}\n[S1] https://x.test/a`;

        expect(stripTrailingSourceList(answer)).toBe('Un fait [S1].');
    });

    it.each([
        ['markdown list', '- [S1] https://x.test/a'],
        ['numbered', '1. [S1] https://x.test/a'],
        ['url only', 'https://x.test/a'],
        ['marker then url', '[S1] https://x.test/a'],
    ])('accepts the entry shapes it uses (%s)', (_name, entry) => {
        const answer = `Un fait.\n\nSources :\n${entry}`;

        expect(stripTrailingSourceList(answer)).toBe('Un fait.');
    });

    it('keeps a section that is prose, not a bibliography', () => {
        // « Sources » is a legitimate heading for an answer *about* sources.
        const answer = [
            'Voici comment choisir.',
            '',
            '## Sources',
            '',
            'Privilégiez les sites officiels et recoupez toujours deux articles.',
        ].join('\n');

        expect(stripTrailingSourceList(answer)).toBe(answer);
    });

    it('keeps everything when one entry is ordinary text', () => {
        const answer = [
            'Un fait.',
            '',
            'Sources :',
            '[S1] https://x.test/a',
            'Et une remarque de conclusion.',
        ].join('\n');

        expect(stripTrailingSourceList(answer)).toBe(answer);
    });

    it('leaves a heading inside a code sample alone', () => {
        const answer = [
            'Exemple de sortie :',
            '',
            '```',
            'Sources :',
            '[S1] https://x.test/a',
            '```',
        ].join('\n');

        expect(stripTrailingSourceList(answer)).toBe(answer);
    });

    it('removes only the last block when the word appears earlier', () => {
        const answer = [
            'On parle des sources dans ce paragraphe.',
            '',
            'Sources :',
            '[S1] https://x.test/a',
        ].join('\n');

        expect(stripTrailingSourceList(answer)).toBe(
            'On parle des sources dans ce paragraphe.'
        );
    });

    it('keeps a heading with nothing under it', () => {
        // Mid-stream the entries have not arrived yet; removing the heading and
        // putting it back a chunk later would flicker.
        expect(stripTrailingSourceList('Un fait.\n\nSources :')).toBe(
            'Un fait.\n\nSources :'
        );
    });

    it.each([null, undefined, ''])('survives %s', (value) => {
        expect(stripTrailingSourceList(value)).toBe('');
    });
});

describe('when it may run', () => {
    const element = read('resources/assets/js/base/markdown-element.js');

    it('never runs without a real source list to replace it', () => {
        // With no sources of our own, the model's list is the reader's only
        // attribution.
        expect(element).toContain('this.sources.length > 0');
        expect(element).toContain('stripTrailingSourceList(this.content)');
    });
});

describe('the single-line bibliography', () => {
    it('removes the form the model folds onto one line', () => {
        const answer = [
            'Un fait [S1].',
            'Un autre [S3, S4].',
            '',
            'Sources : [S1], [S2], [S3], [S4], [S5]',
        ].join('\n');

        expect(stripTrailingSourceList(answer)).toBe(
            'Un fait [S1].\nUn autre [S3, S4].'
        );
    });

    it('accepts the punctuation variants it uses', () => {
        for (const line of [
            'Sources : [S1], [S2]',
            'Sources: [S1],[S2].',
            '**Sources :** [S1] ; [S2]',
            'Références : https://x.test/a, https://x.test/b',
        ]) {
            expect(stripTrailingSourceList(`Un fait.\n\n${line}`), line).toBe('Un fait.');
        }
    });

    it('keeps a sentence that merely starts with the word', () => {
        const answer = 'Un fait.\n\nSources : les rapports officiels restent les plus fiables.';

        expect(stripTrailingSourceList(answer)).toBe(answer);
    });

    it('keeps it when the answer continues below', () => {
        const answer = [
            'Un fait.',
            '',
            'Sources : [S1], [S2]',
            '',
            'En conclusion, la tendance se confirme.',
        ].join('\n');

        expect(stripTrailingSourceList(answer)).toBe(answer);
    });
});
