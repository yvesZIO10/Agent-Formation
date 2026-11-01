import { describe, it, expect } from 'vitest';
import cases from '../Fixtures/studio-prompt-cases.json';
import expected from '../Fixtures/studio-prompt-expected.json';
import { composeCinemaPrompt } from '../../resources/assets/js/app/studio-cinema.js';
import { composeStyledPrompt } from '../../resources/assets/js/app/studio-prompt.js';

// Le serveur compose la même invite pour les Agents (Ai\Infrastructure\Services\StudioPrompt) :
// ces cas communs tiennent les deux côtés d'accord.
describe('studio prompt parity', () => {
    it('composes the style then the cinema choices exactly as the server does', () => {
        const got = cases.map(c => composeCinemaPrompt(composeStyledPrompt(c.prompt, { template: c.style }), c.cinema, true));
        expect(got).toEqual(expected);
    });
});
