import { describe, it, expect, vi } from 'vitest';

vi.mock('../../resources/assets/js/base/translate', () => ({ __: text => text }));

import { agentModes, agentModeLabel, nextAgentMode, PLAN_MODE } from '../../resources/assets/js/app/agent-modes.js';

describe('who decides what the agent does', () => {
    it('offers the three modes of Codex, from the most cautious to the most permissive', () => {
        expect(agentModes().map(mode => mode.id)).toEqual(['manual', 'auto', 'bypass']);
        expect(agentModes().every(mode => mode.label && mode.help)).toBe(true);

        // Préparer un plan n'est pas une question d'autorisation : ce mode se
        // bascule à part et n'entre pas dans le cycle.
        expect(agentModes().map(mode => mode.id)).not.toContain(PLAN_MODE);
    });

    it('cycles through them and comes back to the first', () => {
        const ids = agentModes().map(mode => mode.id);
        const seen = [];
        let current = ids[0];

        for (let step = 0; step < ids.length; step += 1) {
            seen.push(current);
            current = nextAgentMode(current);
        }

        expect(seen).toEqual(ids);
        expect(current).toBe(ids[0]);
    });

    it('still names a request that carries a mode the list no longer offers', () => {
        expect(agentModeLabel('manual')).toBe('Ask for my approval');
        // « Plan » se lit « Forfait » en français : le mode plan dit ce qu'il fait.
        expect(agentModeLabel(PLAN_MODE)).toBe('Schedule');
        // Des demandes et des assistants portent encore ce mode retiré.
        expect(agentModeLabel('accept_edits')).toBe('Accept changes');
        expect(agentModeLabel(undefined)).toBe('Ask for my approval');
        expect(agentModeLabel('yolo')).toBe('Ask for my approval');
    });
});
