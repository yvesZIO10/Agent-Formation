// @vitest-environment jsdom
import { describe, expect, it, vi } from 'vitest';

const components = {};
vi.mock('alpinejs', () => ({ default: { data: (name, factory) => { components[name] = factory; } } }));
vi.mock('../../resources/assets/js/app/api', () => ({ default: {} }));
vi.mock('../../resources/assets/js/base/toast', () => ({ toast: {} }));
vi.mock('../../resources/assets/js/base/translate', () => ({ __: (s) => s }));

const { connectorsView } = await import('../../resources/assets/js/app/connectors.js');
connectorsView();

/** k11: "all Agents" (null) made payload() throw, so Save spun forever. */
describe('the connector form payload', () => {
    const form = (agentIds) => {
        const f = components.connectorForm({ id: 'c1', name: 'L\'Agence X', server_url: 'https://x.test/mcp', auth_mode: 'oauth', oauth_client_mode: 'manual', oauth_client_id: 'abc', header_specs: [], agent_ids: agentIds }, []);
        f.$watch = () => {};
        f.init?.();
        return f;
    };

    it('sends null when the connector is open to every Agent', () => {
        expect(form(null).payload().agent_ids).toBeNull();
    });

    it('sends the chosen Agent ids', () => {
        expect(form(['a1', 'a2']).payload().agent_ids).toEqual(['a1', 'a2']);
    });
});
