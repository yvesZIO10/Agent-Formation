import { beforeAll, describe, expect, it, vi } from 'vitest';
vi.mock('../../resources/assets/js/base/translate', () => ({ __: value => value }));
let CreditElement;
beforeAll(async () => {
    vi.stubGlobal('HTMLElement', class {});
    vi.stubGlobal('document', { documentElement: { lang: 'en' } });
    ({ CreditElement } = await import('../../resources/assets/js/base/credit-element'));
});
describe('missing generation credit estimate', () => {
    it.each(['', 'null', 'undefined', 'NaN'])('shows a placeholder for %s', value => {
        const element = { dataset: { value, emptyLabel: '—' }, getAttribute: () => null, textContent: '' };
        CreditElement.prototype.render.call(element);
        expect(element.textContent).toBe('—');
    });
    it('preserves unlimited account balances', () => {
        const element = { dataset: { value: 'null' }, getAttribute: () => null, textContent: '' };
        CreditElement.prototype.render.call(element);
        expect(element.textContent).toBe('Unlimited');
    });
    it('renders an actual estimate as a number', () => {
        const element = { dataset: { value: '12', emptyLabel: '—' }, getAttribute: () => null, setAttribute: () => {}, textContent: '' };
        CreditElement.prototype.render.call(element);
        expect(element.textContent).toMatch(/^12(?:\.00)?$/);
    });
});
