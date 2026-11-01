import { describe, expect, it } from 'vitest';
import { matchingPeople, memberNamed, talkShares } from '../../resources/assets/js/app/meeting-speakers.js';

const people = [
    { id: 'u1', name: 'Yves Sieni', me: true },
    { id: 'u2', name: 'Daniel Kouamé', me: false },
    { id: 'u3', name: 'Awa Diop', me: false },
];

describe('meeting speakers (29/10)', () => {
    it('shares the speaking time between the voices', () => {
        const shares = talkShares([
            { start: 0, end: 30, speaker: 'A' },
            { start: 30, end: 40, speaker: 'B' },
            { start: 40, end: 100, speaker: 'A' },
            { start: 100, end: 100, speaker: 'C' },
            { start: 100, end: 120 },
        ]);
        expect(shares).toEqual({ A: 0.9, B: 0.1 });
        expect(talkShares(undefined)).toEqual({});
    });

    it('finds members by any part of their name, accents aside', () => {
        expect(matchingPeople(people, 'koua').map((person) => person.id)).toEqual(['u2']);
        expect(matchingPeople(people, '')).toHaveLength(3);
        expect(matchingPeople(people, 'i', 2)).toHaveLength(2);
    });

    it('links a typed name only when it is exactly one member', () => {
        expect(memberNamed(people, ' daniel kouame ')?.id).toBe('u2');
        expect(memberNamed(people, 'Daniel')).toBeNull();
        expect(memberNamed([...people, { id: 'u4', name: 'Awa Diop' }], 'Awa Diop')).toBeNull();
        expect(memberNamed(people, '')).toBeNull();
    });
});
