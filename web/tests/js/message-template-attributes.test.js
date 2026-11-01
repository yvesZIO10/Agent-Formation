import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

/**
 * A double quote inside a double-quoted Alpine attribute ends it: the rest of the
 * expression is printed as the message (seen 29/09 on recette.avatawork.com, from a
 * regular expression /^\{"(approved|declined)"/ in the chat's message card).
 */
describe('chat message card (29/09)', () => {
    it('keeps every multi-line x-data expression free of double quotes', () => {
        const template = readFileSync(new URL('../../resources/views/snippets/cards/message.twig', import.meta.url), 'utf8');
        const blocks = [...template.matchAll(/x-data="\{\n([\s\S]*?)\n\s*\}"/g)].map((match) => match[1]);
        expect(blocks.length).toBeGreaterThan(0);
        for (const block of blocks) {
            const quoted = block.split('\n').filter((line) => line.includes('"'));
            expect(quoted).toEqual([]);
        }
    });
});
