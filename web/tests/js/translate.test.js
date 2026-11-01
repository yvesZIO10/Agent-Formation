import { afterEach, describe, expect, it } from 'vitest';
import { __, n__, p__ } from '../../resources/assets/js/base/translate.js';

afterEach(() => {
    delete globalThis.locale;
});

describe('translate runtime', () => {
    it('reads Avatawork flat messages and V5 domains, and formats placeholders', () => {
        globalThis.locale = { messages: { 'Hello :name': 'Bonjour :name', Item: 'Élément' } };
        expect(__('Hello :name', { ':name': 'Yves' })).toBe('Bonjour Yves');
        expect(__('Missing %s', 'x')).toBe('Missing x');
        // A flat entry has no plural forms or context: never used for them.
        expect(n__('Item', 'Items', 2)).toBe('Items');
        expect(p__('button', 'Item')).toBe('Item');

        // build-locales.php writes plural and context entries as form arrays.
        globalThis.locale = { messages: { ':n item': [':n élément', ':n éléments'], 'buttonItem': ['Élém.'] } };
        expect(n__(':n item', ':n items', 2, { ':n': 2 })).toBe('2 éléments');
        expect(__(':n item')).toBe(':n élément');
        expect(p__('button', 'Item')).toBe('Élém.');

        globalThis.locale = {
            plural: { n: 2, expr: 'n > 1' },
            domains: { messages: { Item: ['Élément', 'Éléments'], 'buttonItem': ['Élém.'] } },
            messages: { Item: 'ignored' },
        };
        expect(n__('Item', 'Items', 2)).toBe('Éléments');
        expect(__('Item')).toBe('Élément');
        expect(p__('button', 'Item')).toBe('Élém.');
    });
});
