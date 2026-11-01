import { describe, it, expect } from 'vitest';

import { variablesOf, placeholderFor, namesIn } from '../../resources/assets/js/app/promptkit-variables.js';

describe('the variables an output template offers to the prompt', () => {
    const variables = variablesOf([{
        inventory: {
            fields: ['client_name', 'document_title'],
            collections: { line_items: ['description', 'amount'] },
            blocks: [{ directive: 'if', name: 'discount' }],
        },
    }], ['document_title']);

    it('leaves out what every export fills on its own', () => {
        expect(variables.map((v) => v.name)).toEqual(['client_name', 'line_items', 'discount']);
    });

    it('writes a plain field, and a table with the columns the file repeats', () => {
        expect(placeholderFor(variables[0])).toBe('{ client_name | label:Client name }');
        expect(placeholderFor(variables[1])).toBe(
            '{ line_items | type:table | label:Line items | columns:description=Description;amount=Amount }'
        );
    });

    it('knows a variable is already asked for, whatever accolade style', () => {
        const used = namesIn('Write to {{client_name}} about { line_items | type:table }');

        expect(used.has('client_name')).toBe(true);
        expect(used.has('line_items')).toBe(true);
        expect(used.has('discount')).toBe(false);
    });
});
