// @vitest-environment jsdom
import { readFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { describe, expect, it } from 'vitest';

import { avatarInitials } from '../../resources/assets/js/base/avatar-element.js';

// 27/10: one rule for every name shown as initials, decided by the avatar, not by each screen.
describe('avatar initials', () => {
    it.each([
        ['Yann N\'DOUFFOU', 'YN'],
        ['Yves Sieni', 'YS'],
        ['Marc-Aurèle AGLEBE', 'MA'],
        ['Jean Pierre Dupont', 'JD'],
        ['Yves (client d\'essai)', 'YD'],
        ['Analyste marché', 'AM'],
        ['Florencia', 'F'],
        ['daniel.pahi@lagencex.com', 'DP'],
        ['  ', null],
        ['Élodie ébène', 'ÉÉ'],
    ])('%s → %s', (title, expected) => {
        expect(avatarInitials(title)).toBe(expected);
    });

    it('gives one letter when only one fits', () => {
        expect(avatarInitials('Yann N\'DOUFFOU', 1)).toBe('Y');
    });

    it('is no longer forced to one letter screen by screen', () => {
        const files = execFileSync('git', ['ls-files', 'resources/views'], { encoding: 'utf8' }).split('\n').filter((file) => file.endsWith('.twig'));
        const forced = files.filter((file) => /<x-avatar[^>]*\slength=/.test(readFileSync(file, 'utf8')));
        expect(forced).toEqual([]);
    });
});
