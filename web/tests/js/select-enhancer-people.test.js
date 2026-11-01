// @vitest-environment jsdom

import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/base/translate.js', () => ({ __: text => text }));

const { initEnhancedSelects } = await import('../../resources/assets/js/base/select-enhancer.js');

// 23/10: the share panel's members read as people (picture, name, email), not « Name — email ».
describe('a list of people in the app dropdown', () => {
    it('shows each one with a picture or initials, the name, then the email, and finds them by email', async () => {
        document.body.innerHTML = `<select>
            <option value="" data-placeholder>Select a member</option>
            <option value="1" data-avatar="https://cdn.example/sora.png" data-description="sora@lagencex.com">Sora X</option>
            <option value="2" data-avatar="" data-description="marc.aurele@lagencex.com">Marc-Aurèle AGLEBE</option>
        </select>`;
        const select = document.querySelector('select');
        select.getClientRects = () => [{}];

        initEnhancedSelects();
        const menu = document.querySelector('.select-enhanced-menu');
        const rows = [...menu.querySelectorAll('.select-enhanced-option')];

        // The prompt stays on the trigger, out of the list.
        expect(rows.map(row => row.value)).toEqual(['1', '2']);
        expect(document.querySelector('.select-enhanced-trigger-title').textContent).toBe('Select a member');

        expect(rows[0].querySelector('x-avatar').getAttribute('src')).toBe('https://cdn.example/sora.png');
        expect(rows[1].querySelector('x-avatar').getAttribute('title')).toBe('Marc-Aurèle AGLEBE');
        expect(rows[1].querySelector('x-avatar').hasAttribute('src')).toBe(false);
        expect(rows[1].querySelector('.select-enhanced-option-label').textContent).toBe('Marc-Aurèle AGLEBE');
        expect(rows[1].querySelector('.select-enhanced-option-description').textContent).toBe('marc.aurele@lagencex.com');

        const search = menu.querySelector('.select-enhanced-search');
        search.value = 'sora@';
        search.dispatchEvent(new Event('input'));

        const found = [...menu.querySelectorAll('.select-enhanced-option')].map(row => row.value);
        expect(found).toEqual(['1']);

        // Taken down while the page is still there: the enhancer cleans up after itself.
        document.body.innerHTML = '';
        await new Promise(resolve => setTimeout(resolve, 0));
    });
});
