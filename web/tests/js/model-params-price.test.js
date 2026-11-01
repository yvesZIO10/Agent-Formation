import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));

import { chosenPrice } from '../../resources/assets/js/app/model-params.js';

// 01/10: the Studio's price follows the length chosen (Seedance 2.0 fast, from its invoice).
describe('the price of a video follows its settings', () => {
    const model = {
        estimation: 38716,
        estimations: { by: ['resolution', 'duration'], prices: { '480p|4': 10324, '480p|15': 38716, '|4': 10324, '|': 38716 } },
    };

    it('reads the length and quality chosen', () => {
        expect(chosenPrice(model, { resolution: '480p', duration: '4' })).toBe(10324);
        expect(chosenPrice(model, { resolution: '480p', duration: '15' })).toBe(38716);
    });

    it('reads a setting left unchosen as the provider default the server priced (02/10)', () => {
        expect(chosenPrice(model, { duration: '4' })).toBe(10324);
        expect(chosenPrice(model, {})).toBe(38716);
    });

    it('leaves the estimation when the settings are not in the table or the model has none', () => {
        expect(chosenPrice(model, { resolution: '1080p', duration: '4' })).toBeNull();
        expect(chosenPrice({ estimation: 12 }, { duration: '4' })).toBeNull();
    });
});
