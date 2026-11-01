import { describe, it, expect } from 'vitest';
import { guidedProfile, guidedComponent } from '../../resources/assets/js/admin/mission-forms.js';
const form = () => ({ title: 'Synthèse', instructions: 'Vérifier les sources.', input: '10', cached: '2', output: '30', sandbox: '0', readDocuments: false, components: [] });
describe('guided mission administration', () => {
    it('converts explicit per-million credit rates without inventing missing prices', () => {
        expect(guidedProfile(form()).credits).toEqual({ input: 0.00001, cached_input: 0.000002, output: 0.00003, sandbox: 0, web_search: 0 });
        expect(() => guidedProfile({ ...form(), input: '' })).toThrow('unknown value');
        expect(() => guidedProfile({ ...form(), input: '-1' })).toThrow();
        expect(() => guidedProfile({ ...form(), readDocuments: true, readPrice: '' })).toThrow();
    });
    it('pins published components and rejects stale selections', () => {
        const f = { ...form(), components: ['env'] };
        const components = [{ id: 'env', status: 'published', payload: { kind: 'environment', fingerprint: 'proof' } }];
        expect(guidedProfile(f, components).component_refs).toEqual([{ id: 'env', kind: 'environment', fingerprint: 'proof' }]);
        expect(() => guidedProfile(f, [{ ...components[0], status: 'withdrawn' }])).toThrow('no longer published');
    });
    it('publishes a write action from the guided form, priced and optionally sensitive', () => {
        const f = { ...form(), writeTools: ['render_deliverable'], writePrices: { render_deliverable: '4' } };

        const tool = guidedProfile(f).tools.render_deliverable;
        expect(tool.handler).toBe('render_template');
        expect(tool.credits).toBe(4);
        // Une écriture ne peut jamais être read_only : le serveur refuserait la
        // publication, et le mode d'autorisation n'aurait plus rien à décider.
        expect(tool.read_only).toBeUndefined();
        expect(tool.sensitive).toBeUndefined();
        expect(tool.parameters.required).toContain('source_index');

        const marked = guidedProfile({ ...f, sensitiveTools: ['render_deliverable'] });
        expect(marked.tools.render_deliverable.sensitive).toBe(true);
    });

    it('refuses to publish a write action without its price', () => {
        const f = { ...form(), writeTools: ['fill_work_folder'], writePrices: {} };

        expect(() => guidedProfile(f)).toThrow('work folder');
    });

    it('publishes web search with its price, and never a hidden zero', () => {
        // Le tarif etait exige a la publication alors que ce formulaire ne
        // pouvait pas activer la recherche : il ecrivait zero.
        const off = guidedProfile(form());
        expect(off.native_tools).toEqual([]);
        expect(off.credits.web_search).toBe(0);

        const on = guidedProfile({ ...form(), webSearch: true, webSearchPrice: '0.25' });
        expect(on.native_tools).toEqual([{ type: 'web_search' }]);
        expect(on.credits.web_search).toBe(0.25);

        expect(() => guidedProfile({ ...form(), webSearch: true })).toThrow('web search');
    });

    it('lets the publisher decide the container network, and refuses to guess it', async () => {
        expect(await guidedComponent({ kind: 'environment', environment: 'openai_hosted', network: 'disabled' }))
            .toEqual({ type: 'openai_hosted', network: { access: 'disabled' } });
        expect(await guidedComponent({ kind: 'environment', environment: 'openai_hosted', network: 'enabled' }))
            .toEqual({ type: 'openai_hosted', network: { access: 'enabled' } });
        // Sans environnement de fichiers, la question du réseau ne se pose pas.
        expect(await guidedComponent({ kind: 'environment', environment: 'none' })).toEqual({ type: 'none' });
        await expect(guidedComponent({ kind: 'environment', environment: 'openai_hosted' })).rejects.toThrow('network access');
    });
    it('accepts a restricted network only with real host names', async () => {
        const restricted = await guidedComponent({
            kind: 'environment', environment: 'openai_hosted', network: 'restricted',
            domains: 'pypi.org\nfiles.pythonhosted.org\npypi.org',
        });

        // Les doublons disparaissent, la casse est normalisee.
        expect(restricted).toEqual({
            type: 'openai_hosted',
            network: { access: 'restricted', allowed_domains: ['pypi.org', 'files.pythonhosted.org'] },
        });

        const refuses = domains => guidedComponent({ kind: 'environment', environment: 'openai_hosted', network: 'restricted', domains });
        await expect(refuses('')).rejects.toThrow('1 to 100');
        await expect(refuses('*.pypi.org')).rejects.toThrow('wildcard');
        await expect(refuses('https://pypi.org')).rejects.toThrow('wildcard');
        await expect(refuses('pypi.org/simple')).rejects.toThrow('wildcard');
        await expect(refuses('pypi.org:443')).rejects.toThrow('wildcard');
        await expect(refuses('localhost')).rejects.toThrow('wildcard');

        // Un reseau ouvert ou coupe ne porte aucune liste.
        expect(await guidedComponent({ kind: 'environment', environment: 'openai_hosted', network: 'enabled' }))
            .toEqual({ type: 'openai_hosted', network: { access: 'enabled' } });
    });

    it('publishes the agent settings the provider accepts, and leaves the rest to it', () => {
        // Rien de réglé : rien d'inventé, le fournisseur garde ses défauts.
        const bare = guidedProfile(form());
        expect(bare.reasoning).toBeUndefined();
        expect(bare.text).toBeUndefined();
        expect(bare.multi_agent).toBeUndefined();

        const set = guidedProfile({ ...form(), reasoningEffort: 'high', verbosity: 'low', subagents: true, maxSubagents: '4',
            programmaticToolCalling: true, webSearch: true, webSearchPrice: '0.1', webSearchDomains: 'legifrance.gouv.fr\nLegifrance.gouv.fr' });
        expect(set.reasoning).toEqual({ effort: 'high', summary: 'auto' });
        expect(set.text).toEqual({ verbosity: 'low' });
        expect(set.multi_agent).toEqual({ enabled: true, max_concurrent_subagents: 4 });
        expect(set.native_tools).toEqual([{ type: 'web_search', allowed_domains: ['legifrance.gouv.fr'] }, { type: 'programmatic_tool_calling' }]);

        expect(() => guidedProfile({ ...form(), reasoningEffort: 'extreme' })).toThrow('Reasoning effort');
        expect(() => guidedProfile({ ...form(), subagents: true, maxSubagents: '0' })).toThrow('subagents');
        expect(() => guidedProfile({ ...form(), webSearch: true, webSearchPrice: '0.1', webSearchDomains: '*.gouv.fr' })).toThrow('wildcard');
    });

    it('references a skill registered at the provider, and bounds the container variables', async () => {
        const referenced = await guidedComponent({ kind: 'skill', name: 'Juridique', source: 'reference', skillId: 'skill_juridique', skillVersion: '2' });
        expect(referenced.reference).toEqual({ skill_id: 'skill_juridique', version: 2 });
        expect(referenced.integrity).toMatch(/^sha256:[0-9a-f]{64}$/);
        expect((await guidedComponent({ kind: 'skill', name: 'J', source: 'reference', skillId: 'skill_j', skillVersion: '' })).reference.version).toBe('latest');
        await expect(guidedComponent({ kind: 'skill', name: 'J', source: 'reference', skillId: 'skill_j', skillVersion: '0' })).rejects.toThrow('version');

        const hosted = await guidedComponent({ kind: 'environment', environment: 'openai_hosted', network: 'disabled', env: 'REPORT_LANG=fr\nMODE=strict', templateId: 'envt_123' });
        expect(hosted).toEqual({ type: 'openai_hosted', network: { access: 'disabled' }, env: { REPORT_LANG: 'fr', MODE: 'strict' }, environment_template_id: 'envt_123' });
        const refuses = env => guidedComponent({ kind: 'environment', environment: 'openai_hosted', network: 'disabled', env });
        await expect(refuses('PATH=/x')).rejects.toThrow('reserved');
        await expect(refuses('CODEX_HOME=/x')).rejects.toThrow('reserved');
        await expect(refuses('API_TOKEN=abc')).rejects.toThrow('secret');
        await expect(refuses('lower=1')).rejects.toThrow('uppercase');
    });

    it('carries the declared context window, and refuses a value that is not one', () => {
        expect(guidedProfile(form()).context_window).toBeUndefined();
        expect(guidedProfile({ ...form(), contextWindow: '400000' }).context_window).toBe(400000);
        expect(() => guidedProfile({ ...form(), contextWindow: '500' })).toThrow('one thousand');
        expect(() => guidedProfile({ ...form(), contextWindow: 'beaucoup' })).toThrow('one thousand');
    });

    it('validates dependency inputs and carries the preparation commands', async () => {
        await expect(guidedComponent({ kind: 'dependency' })).rejects.toThrow();
        const result = await guidedComponent({ kind: 'dependency', python: 'pandas==2.2.3\n\n' });
        expect(result.packages).toEqual({ python: ['pandas==2.2.3'] }); expect(result.integrity).toMatch(/^sha256:[a-f0-9]{64}$/);
        expect(result.setup_commands).toBeUndefined();

        const prepared = await guidedComponent({ kind: 'dependency', commands: 'pip install -e .\n\nmake build\n' });
        expect(prepared.setup_commands).toEqual([{ command: 'pip install -e .' }, { command: 'make build' }]);
        // L'empreinte couvre les commandes : deux briques différentes ne peuvent
        // pas se ressembler parce qu'elles installent les mêmes paquets.
        expect(prepared.integrity).not.toBe(result.integrity);
    });
});

describe('Claude published capabilities', () => {
    const claude = () => ({ ...form(), provider: 'anthropic_managed_agents', sandbox: '', claudeCache5m: '20', claudeCache1h: '40', claudeRuntime: '0.001', claudeConversion: '10', claudeAgents: '[]', claudeSkills: '[]' });
    it('publishes Claude tariffs and tools without OpenAI-only fields', () => {
        const profile = guidedProfile({ ...claude(), reasoningEffort: 'max', claudeSpeed: 'fast', claudeRegion: 'us', claudeRubric: 'Cite sources', claudeIterations: '4' });
        expect(profile.provider).toBe('anthropic_managed_agents');
        expect(profile.environment.type).toBe('anthropic_hosted');
        expect(profile.anthropic.model_options).toEqual({ effort: { type: 'max' }, speed: 'fast', inference_geo: 'us' });
        expect(profile.anthropic.outcome.max_iterations).toBe(4);
        expect(profile.credits.cache_write_5m).toBe(0.00002);
        expect(profile.credits).not.toHaveProperty('sandbox');
        expect(profile).not.toHaveProperty('reasoning');
        expect(profile.native_tools[0].type).toBe('agent_toolset_20260401');
    });
    it('refuses unknown runtime costs and malformed team lists', () => {
        expect(() => guidedProfile({ ...claude(), claudeRuntime: '' })).toThrow();
        expect(() => guidedProfile({ ...claude(), claudeConversion: '0' })).toThrow();
        expect(() => guidedProfile({ ...claude(), claudeAgents: '{}' })).toThrow();
    });
});
