import { describe, expect, it } from 'vitest';

import { blockChanges, wordDiff } from '../../resources/assets/js/app/editor-word-diff.js';

describe('two versions of a page, block by block', () => {
    it('says what was added, changed and removed, each removed block where it stood', () => {
        const before = [
            { id: 'a', type: 'header', data: { text: 'Brief' } },
            { id: 'b', type: 'paragraph', data: { text: 'Old intro' } },
            { id: 'c', type: 'paragraph', data: { text: 'Gone' } },
            { id: 'd', type: 'paragraph', data: { text: 'Kept' } },
        ];
        const after = [
            { id: 'a', type: 'header', data: { text: 'Brief' } },
            { id: 'b', type: 'paragraph', data: { text: 'New intro' } },
            { id: 'd', type: 'paragraph', data: { text: 'Kept' } },
            { id: 'e', type: 'paragraph', data: { text: 'Added by the assistant' } },
        ];

        expect(blockChanges(before, after).map(row => `${row.type}:${row.block.id}`))
            .toEqual(['same:a', 'changed:b', 'removed:c', 'same:d', 'added:e']);
        expect(blockChanges(before, after)[1].before.data.text).toBe('Old intro');
    });
});

describe('an AI retouch shown word by word', () => {
    it('strikes the words removed, a change of case being the same word, the rest left as it reads', () => {
        const parts = wordDiff(
            'Réunion de suivi concernant l’avancement de la campagne vidéo.',
            'Suivi de la campagne vidéo.',
        );

        expect(parts.filter(p => p.type === 'removed').map(p => p.text).join('')).toContain('Réunion');
        expect(parts.filter(p => p.type === 'removed').map(p => p.text).join('')).toContain('concernant');
        expect(parts.filter(p => p.type === 'same').map(p => p.text.trim()).join(' ')).toContain('campagne vidéo.');
        // Read back, the kept and added words are the draft.
        expect(parts.filter(p => p.type !== 'removed').map(p => p.text).join('').trim()).toBe('Suivi de la campagne vidéo.');
    });

    it('leaves a passage too long to compare to the plain result', () => {
        expect(wordDiff('mot '.repeat(1600), 'autre')).toBeNull();
    });
});
