import { describe, it, expect, vi, beforeEach } from 'vitest';

const mocks = vi.hoisted(() => ({ data: vi.fn(), post: vi.fn(), get: vi.fn() }));
vi.mock('alpinejs', () => ({ default: { data: mocks.data } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({ default: { post: mocks.post, get: mocks.get } }));
import { agentDelegations } from '../../resources/assets/js/app/agent-delegations.js';

/**
 * La règle vivait sur une copie de ce formulaire restée dans l'écran des
 * missions, que plus aucun écran ne montait. Elle est vérifiée ici, sur le
 * formulaire que la personne utilise réellement.
 */
describe('autoriser un membre à utiliser un compte connecté', () => {
    const view = () => { agentDelegations(); return mocks.data.mock.calls.at(-1)[1](); };
    // Les retours passent par le toast V5.
    beforeEach(() => vi.stubGlobal('window', { toast: { success: vi.fn(), error: vi.fn() } }));

    it('exige un compte, une échéance, des personnes et des actions', async () => {
        const panel = view();
        panel.post = vi.fn().mockResolvedValue({ id: 'grant' });
        panel.connections = [{ id: 'binding', binding_id: 'binding', provider: 'microsoft' }];

        await panel.save();
        expect(panel.post).not.toHaveBeenCalled();

        panel.account = '0';
        await panel.save();
        expect(panel.post).not.toHaveBeenCalled();
    });

    it('envoie une délégation Microsoft par son rattachement, jamais par un identifiant de connexion', async () => {
        const panel = view();
        panel.post = vi.fn().mockResolvedValue({ id: 'grant' });
        panel.reload = vi.fn();
        panel.connections = [{ id: 'binding', binding_id: 'binding', provider: 'microsoft' }];
        panel.account = '0';
        panel.endsAt = '1900000000';
        panel.users = ['member'];
        panel.actions = ['read'];

        await panel.save();

        expect(panel.post.mock.calls[0][1]).toMatchObject({
            provider: 'microsoft', binding_id: 'binding', user_ids: ['member'], actions: ['read'],
        });
        expect(panel.post.mock.calls[0][1]).not.toHaveProperty('connection_id');
    });

    it('envoie une délégation Composio avec sa capacité', async () => {
        const panel = view();
        panel.post = vi.fn().mockResolvedValue({ id: 'grant' });
        panel.reload = vi.fn();
        panel.connections = [{ id: 'account', provider: 'composio' }];
        panel.capability = 'qualified';
        panel.account = '0';
        panel.endsAt = '1900000000';
        panel.users = ['member'];
        panel.actions = ['read'];

        await panel.save();

        expect(panel.post.mock.calls[0][1]).toMatchObject({
            provider: 'composio', connection_id: 'account', model: 'qualified',
        });
        expect(panel.post.mock.calls[0][1]).not.toHaveProperty('binding_id');
    });
});
