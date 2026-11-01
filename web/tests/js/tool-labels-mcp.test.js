import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/base/translate', () => ({ __: (s) => s }));
const { prettifyToolName } = await import('../../resources/assets/js/app/tool-labels.js');

describe('MCP tool labels (04/10)', () => {
    it('names the connection, not its technical key', () => {
        expect(prettifyToolName('mcp__l_agence_x_productio_ae63__lire', false, { ae63: 'L’Agence X (production)' })).toBe('L’Agence X (production) : Lire');
        expect(prettifyToolName('mcp__l_agence_x_productio_ae63__chercher_capacites', true)).toBe('L agence x productio : Chercher capacites...');
        expect(prettifyToolName('composio__gmail_send_email')).toBe('Gmail : Send email');
    });
});
