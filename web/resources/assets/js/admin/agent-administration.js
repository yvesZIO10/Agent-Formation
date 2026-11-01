import Alpine from 'alpinejs';
import api from './api.js';
import { missionAdministrationData } from './missions.js';
import { __ } from '../base/translate.js';

const escapeHtml = text => String(text).replace(/[&<>"']/g, c => `&#${c.charCodeAt(0)};`);

export function agentAdministrationView() { Alpine.data('agentAdministration', () => agentAdministrationData()); }

export function agentAdministrationData(client = api) {
    const base = missionAdministrationData(client);
    const initialProfileForm = structuredClone(base.profileForm);
    return {
        ...base, tab: 'engines', drawer: '', resourceFilter: 'all', resourceQuery: '', resources: [], runtimeModels: [],
        settingsError: '', settingsNotice: '', connectionRefreshTimer: null, verificationResult: null,
        async init() {
            const parameters = new URL(window.location.href).searchParams;
            const tab = parameters.get('tab');
            if (['engines', 'resources', 'monitor'].includes(tab)) this.tab = tab;
            await Promise.all([this.refresh(), this.loadSettings()]);
            if (window.location.pathname.endsWith('/settings/agents')) {
                this.connectionRefreshTimer = window.setInterval(() => this.refreshConnection(), 60000);
            }
            if (window.location.pathname.endsWith('/agents/model')) await this.openEngineEditor(parameters);
        },
        destroy() { if (this.connectionRefreshTimer) window.clearInterval(this.connectionRefreshTimer); },
        providerConnection(provider) {
            if (this.loading) return { label: __('Verification in progress'), detail: __('Refreshing engine status.'), tone: 'text-content-dimmed', connectionAction: __('Connection'), modelAction: __('Add model'), canConfigureModel: false, retry: false };
            if (this.loadError) return { label: __('Access to check'), detail: __('The last check couldn’t be completed. Try again in a moment.'), tone: 'text-content-dimmed', connectionAction: __('View connection'), modelAction: __('Add model'), canConfigureModel: false, retry: true };
            const error = this.report.provider_errors?.[provider.id] || '';
            const isClaude = provider.id === 'anthropic_managed_agents';
            const keyMissing = ['agents_api_key_missing', 'anthropic_api_key_missing'].includes(error);
            if (keyMissing) return { label: __('Missing key'), detail: isClaude ? __('Add the Claude key in the integrations.') : __('Add the OpenAI key in the integrations.'), tone: 'text-failure', connectionAction: __('Set up key'), modelAction: __('Add model'), canConfigureModel: false, retry: false };
            if (error) return { label: __('Access to check'), detail: this.providerErrorDetail(error, isClaude), tone: 'text-failure', connectionAction: __('View connection'), modelAction: __('Add model'), canConfigureModel: false, retry: true };
            const models = (this.report.model_choices || []).filter(model => model.provider === provider.id);
            if (!models.length) return { label: __('Model unavailable'), detail: __('The connection responds, but no usable model was found.'), tone: 'text-content-dimmed', connectionAction: __('View connection'), modelAction: __('Prepare a model'), canConfigureModel: false, retry: true };
            return { label: __('Linked'), detail: __('%s model(s) available for agents.', models.length), tone: 'text-success', connectionAction: __('Connection'), modelAction: __('Add model'), canConfigureModel: true, retry: false };
        },
        providerErrorDetail(error, isClaude) {
            if (/(?:_http_401|_http_403)$/.test(error)) return __('The key was rejected or doesn’t give access to agents.');
            if (/(?:_timeout|_unavailable)$/.test(error)) return __('The service isn’t responding right now. Try again in a moment.');
            return isClaude ? __('Claude must be verified before it’s offered to agents.') : __('OpenAI must be verified before it’s offered to agents.');
        },
        async refreshConnection() {
            this.loading = true;
            try { this.report = (await client.get('/missions', { refresh: '1' })).data; this.loadError = false; }
            catch { this.loadError = true; }
            finally { this.loading = false; }
        },
        modelStatus(profile) {
            const verification = profile.payload?.verification;
            if (!verification) return { label: __('To review'), detail: __('This model must be verified before it’s published again.'), tone: 'text-content-dimmed' };
            if (verification.status === 'blocked') return { label: __('Blocked'), detail: verification.message || __('The last verification failed.'), tone: 'text-failure' };
            const provider = profile.payload?.provider || 'openai_agents';
            if (this.report.provider_errors?.[provider]) return { label: __('To review'), detail: __('The engine connection needs to be verified again.'), tone: 'text-content-dimmed' };
            if (!(this.report.model_choices || []).some(model => model.id === profile.payload?.model && model.provider === provider)) return { label: __('Blocked'), detail: __('This model is no longer offered by the provider.'), tone: 'text-failure' };
            return { label: __('Available'), detail: verification.scope === 'provider_configuration' ? __('The provider accepted the session configuration.') : __('Model access verified with the provider.'), tone: 'text-success' };
        },
        async verifyProfile() {
            let profile;
            try { profile = this.profileInput(); }
            catch (error) { window.toast?.error(error.message || __('Fill in the model information.')); return; }
            if (!this.model || !this.combinationFingerprint) return;
            this.verificationResult = null;
            const result = await this.submit('/missions/profile-verification', { model: this.model, profile });
            if (result) this.verificationResult = result;
        },
        canPublishProfile() {
            return !this.busy
                && this.verificationResult?.status === 'available'
                && this.verificationResult.fingerprint === this.combinationFingerprint;
        },
        async publish() {
            let profile;
            try { profile = this.profileInput(); }
            catch (error) { window.toast?.error(error.message || __('Fill in the model information.')); return; }
            if (!this.canPublishProfile()) {
                window.toast?.error(__('Verify this configuration before making it available.')); return;
            }
            const published = await this.submit('/missions/profiles', { model: this.model, profile, combination_fingerprint: this.combinationFingerprint,
                verification_id: this.verificationResult.verification_id });
            if (published) { this.verificationResult = null; window.toast?.success(__('Model made available to agents.')); }
            // Ses Agents sont republiés d'eux-mêmes ; celui que le moteur refuse reste à reprendre à la main (30/09).
            const refused = Object.keys(published?.agents?.failed || {});
            if (refused.length) { window.toast?.error(escapeHtml(__('These Agents must be saved again by hand: :names').replace(':names', refused.join(', ')))); }
        },
        async openEngineEditor(parameters) {
            const profileId = parameters.get('profile');
            const profile = this.availableProfiles().find(item => item.id === profileId || item.runtime_model === profileId);
            if (profile) { await this.editProfile(profile, false); return; }
            this.newEngine(parameters.get('provider') === 'anthropic_managed_agents' ? 'anthropic_managed_agents' : 'openai_agents', false);
        },
        async loadSettings() {
            try { const result = (await client.get('/agents/settings')).data; this.resources = result.resources; this.runtimeModels = result.runtime_models || []; this.limits = { platform: result.limits?.max_concurrent_missions ?? '', workspace: result.limits?.max_concurrent_workspace_missions ?? '', minutes: result.limits?.max_mission_seconds ? Math.round(result.limits.max_mission_seconds / 60) : '' }; this.limitsLoaded = Boolean(result.limits); this.applyActivation(result.activation); }
            catch (error) { this.settingsError = error?.response?.data?.message || __('Settings are unavailable.'); }
        },
        // Activation, étape et espaces des Agents, réglés ici plutôt que dans le fichier du serveur (27/09).
        activation: { enabled: false, stage: '', workspace_ids: [], stopped_workspace_ids: [] }, activationLoaded: false, savingActivation: false,
        activationNames: {}, activationQuery: '', activationResults: [],
        applyActivation(activation) {
            if (!activation) return;
            this.activation = { enabled: activation.enabled === true, stage: activation.stage || '', workspace_ids: [...(activation.workspace_ids || [])], stopped_workspace_ids: [...(activation.stopped_workspace_ids || [])] };
            Object.assign(this.activationNames, activation.workspace_labels || {});
            this.activationLoaded = true;
        },
        activationWorkspaceName(id) { return this.activationNames[id] || __('Selected workspace'); },
        activationWorkspaceOwner(workspace) {
            const owner = workspace.owner || {};
            const name = [owner.first_name, owner.last_name].map(value => String(value || '').trim()).filter(Boolean).join(' ');
            return [name, owner.email].filter(Boolean).join(' · ');
        },
        async searchActivationWorkspaces() {
            const query = this.activationQuery.trim();
            if (!query) { this.activationResults = []; return; }
            try {
                const items = (await client.get('/workspaces', { query, limit: 10 })).data.data || [];
                items.forEach(item => { this.activationNames[item.id] = [item.name, this.activationWorkspaceOwner(item)].filter(Boolean).join(' — '); });
                this.activationResults = items.filter(item => !this.activation.workspace_ids.includes(item.id));
            } catch { window.toast?.error(__('Workspace search is unavailable.')); }
        },
        addActivationWorkspace(workspace) {
            if (!this.activation.workspace_ids.includes(workspace.id)) this.activation.workspace_ids = [...this.activation.workspace_ids, workspace.id];
            this.activationResults = this.activationResults.filter(item => item.id !== workspace.id);
            this.activationQuery = '';
        },
        removeActivationWorkspace(id) {
            this.activation.workspace_ids = this.activation.workspace_ids.filter(value => value !== id);
            this.activation.stopped_workspace_ids = this.activation.stopped_workspace_ids.filter(value => value !== id);
        },
        toggleStoppedWorkspace(id) {
            const stopped = this.activation.stopped_workspace_ids;
            this.activation.stopped_workspace_ids = stopped.includes(id) ? stopped.filter(value => value !== id) : [...stopped, id];
        },
        async saveActivation() {
            this.savingActivation = true;
            const { enabled, stage, workspace_ids, stopped_workspace_ids } = this.activation;
            try {
                const result = (await client.patch('/agents/settings', { enabled, workspace_ids, stopped_workspace_ids, ...(stage ? { stage } : {}) })).data;
                this.applyActivation(result.activation);
                window.toast?.success(__('Saved. The change applies to the next Agent job.'));
            } catch (error) {
                const code = error?.response?.data?.code || '';
                window.toast?.error(code.startsWith('production_') ? __('Production is not qualified on this server yet. Keep Acceptance testing.') : (error?.response?.data?.message || __('This value could not be saved.')));
            } finally { this.savingActivation = false; }
        },
        // Combien de travaux d'Agent tournent en même temps : par espace, et sur la plateforme (26/09). Vide : sans limite.
        limits: { platform: '', workspace: '' }, limitsLoaded: false, savingLimits: false,
        async saveLimits() {
            this.savingLimits = true;
            const value = field => (String(field ?? '').trim() === '' ? 0 : Math.max(1, Math.floor(Number(field))));
            try {
                await client.patch('/agents/settings', { max_concurrent_missions: value(this.limits.platform), max_concurrent_workspace_missions: value(this.limits.workspace),
                    ...(Number(this.limits.minutes) >= 1 ? { max_mission_seconds: Math.floor(Number(this.limits.minutes)) * 60 } : {}) });
                window.toast?.success(__('Saved. Jobs over the limit wait for their turn.'));
            } catch (error) { window.toast?.error(error?.response?.data?.message || __('This value could not be saved.')); }
            finally { this.savingLimits = false; }
        },
        chooseTab(tab) {
            this.tab = tab; this.drawer = ''; this.section = tab === 'monitor' ? 'overview' : this.section;
            const url = new URL(window.location.href); url.searchParams.set('tab', tab); window.history.replaceState({}, '', url);
        },
        openDrawer(drawer) {
            this.drawer = drawer;
            this.settingsError = '';
            if (this.$nextTick) this.$nextTick(() => window.modal.open('agent-admin-panel'));
            else window.modal.open('agent-admin-panel');
            if (drawer === 'claude') { this.section = 'claude'; this.inspectClaude(); }
            if (drawer === 'privacy' || drawer === 'retention') this.selectSection(drawer);
        },
        resourceForm: null, resourceTechnical: false, resourceJson: '{}', resourceFieldValues: {},
        newResource(kind = 'skill') {
            this.resourceForm = { name: '', description: '', kind, provider: 'anthropic_managed_agents', workspace_ids: [] };
            this.resourceTechnical = false; this.resourceFieldValues = {}; this.resourceJson = '{}'; this.openDrawer('managed-resource');
        },
        resourceFields() {
            const fields = {
                skill: [{key:'type',label:__('Origin'),options:['anthropic','custom']},{key:'skill_id',label:__('Provider skill')},{key:'version',label:__('Pinned version')}],
                collaborator: [{key:'type',label:__('Role'),options:['specialist','self','advisor']},{key:'model',label:__('Model'),options:(this.report.model_choices || []).filter(m=>m.provider === this.resourceForm.provider).map(m=>m.id)},{key:'instructions',label:__('Assigned work'),multiline:true}],
                environment: [{key:'type',label:__('Hosting'),options:this.resourceForm?.provider === 'anthropic_managed_agents' ? ['anthropic_hosted','anthropic_self_hosted'] : ['openai_hosted','none']},{key:'environment_id',label:__('Environment prepared at the provider')},{key:'worker_image',label:__('Self-hosted worker image')}],
                native_tool: [{key:'type',label:__('Built-in tool'),options:this.resourceForm?.provider === 'anthropic_managed_agents' ? ['agent_toolset_20260401'] : ['web_search']}],
                plugin: [],
            };
            return (fields[this.resourceForm?.kind] || []).filter(field => {
                if (field.key === 'environment_id') return this.resourceForm.provider === 'anthropic_managed_agents' && this.resourceFieldValues.type !== 'anthropic_self_hosted';
                if (field.key === 'worker_image') return this.resourceFieldValues.type === 'anthropic_self_hosted';
                if (this.resourceForm.kind === 'collaborator' && ['model','instructions'].includes(field.key)) return this.resourceFieldValues.type !== 'self' && (field.key !== 'instructions' || this.resourceFieldValues.type !== 'advisor');
                return true;
            });
        },
        resourceOptionLabel(value) { return ({anthropic:__('Provided by Anthropic'),custom:__('Custom skill'),specialist:__('Specialist'),self:__('Copy of the coordinator'),advisor:__('Advisor'),anthropic_hosted:__('Hosted by Anthropic'),anthropic_self_hosted:__('Self-hosted'),openai_hosted:__('Hosted by OpenAI'),none:__('No file environment'),agent_toolset_20260401:__('Claude built-in tools'),web_search:__('Web search')})[value] || value; },
        async editResource(resource) {
            try {
                const row = (await client.get(resource.managed_id ? '/agents/resources/' + resource.managed_id : '/agents/resource-definition', resource.managed_id ? {} : {reference:resource.id})).data;
                this.resourceForm = { ...row.payload, ...(row.id ? {previous_version_id: row.id} : {}) };
                this.resourceFieldValues = {...row.payload.definition};
                this.resourceJson = JSON.stringify(row.payload.definition, null, 2); this.resourceTechnical = false;
                this.openDrawer('managed-resource');
            } catch { this.settingsError = __('The resource can’t be loaded.'); }
        },
        resourceDefinition() {
            let definition = {...JSON.parse(this.resourceJson || '{}'), ...Object.fromEntries(Object.entries(this.resourceFieldValues).filter(([,v]) => v !== ''))};
            return definition;
        },
        toggleResourceTechnical(open) {
            if (open === this.resourceTechnical) return;
            try {
                if (open) this.resourceJson = JSON.stringify(this.resourceDefinition(), null, 2);
                else this.resourceFieldValues = JSON.parse(this.resourceJson);
                this.resourceTechnical = open;
            } catch { this.settingsError = __('Fix the technical definition before switching views.'); }
        },
        async saveResource() {
            try {
                let definition = this.resourceTechnical ? JSON.parse(this.resourceJson) : this.resourceDefinition();
                if (this.resourceForm.kind === 'collaborator' && definition.type === 'self') definition = {type:'self'};
                if (this.resourceForm.kind === 'collaborator' && definition.type === 'advisor') definition = {type:'advisor',model:definition.model};
                const signature = JSON.stringify({...this.resourceForm, definition});
                if (this.resourceSignature !== signature) { this.resourceSignature = signature; this.resourceKey = crypto.randomUUID(); }
                await client.post('/agents/resources', {...this.resourceForm, definition}, {headers:{'Idempotency-Key':this.resourceKey},errorHandler:false});
                await this.loadSettings(); window.modal.close(); this.settingsNotice = __('Resource saved. Compositions that use it will be checked before activation.');
            } catch(error) { this.settingsError = error?.response?.data?.code === 'resource_secrets_use_connection' ? __('Secrets must stay in a managed connection.') : __('Check the resource fields. Its definition must be valid and its version pinned.'); }
        },
        editingBaseProfile: null,
        newEngine(provider, showModal = true) {
            this.profileForm = structuredClone(initialProfileForm); this.profileForm.provider = provider;
            this.editingBaseProfile = null; this.profileAdvanced = false; this.model = ''; this.environmentChoice = '';
            this.reviewed = false; this.evidence = ''; this.verificationResult = null; if (showModal) this.openDrawer('engine');
        },
        rawProfile() {
            const draft = base.rawProfile.call(this);
            if (this.profileAdvanced || !this.editingBaseProfile) return draft;
            const previous = this.editingBaseProfile;
            const tools = {...previous.tools};
            for (const id of ['read_selected_document', ...this.writeCatalogue.map(t=>t.id)]) delete tools[id];
            const native = (previous.native_tools || []).filter(t => !['web_search','agent_toolset_20260401','programmatic_tool_calling'].includes(t.type));
            const result = {...previous, ...draft, tools: {...tools, ...draft.tools}, native_tools: [...native, ...(draft.native_tools || []).map(tool => {
                    const old = (previous.native_tools || []).find(t=>t.type === tool.type);
                    if (!old) return tool;
                    return {...old, ...tool, ...(old.default_config ? {default_config:old.default_config} : {}),
                        ...(old.configs ? {configs:[...old.configs.filter(c=>!(tool.configs || []).some(t=>t.name === c.name)), ...(tool.configs || [])]} : {})};
                })],
                environment: this.environmentChoice ? draft.environment || previous.environment : {...previous.environment, ...(draft.provider === 'anthropic_managed_agents' ? draft.environment : {})},
                credits: {...previous.credits, ...draft.credits}};
            if (this.profileForm.provider === 'anthropic_managed_agents') {
                result.anthropic = {...previous.anthropic, ...draft.anthropic};
                result.anthropic.model_options = {...previous.anthropic?.model_options, ...draft.anthropic.model_options};
                for (const key of ['effort', 'speed', 'inference_geo']) {
                    if (!(key in draft.anthropic.model_options)) delete result.anthropic.model_options[key];
                }
                if (!draft.anthropic.outcome) delete result.anthropic.outcome;
                delete result.reasoning; delete result.text; delete result.multi_agent;
            } else {
                result.reasoning = {...previous.reasoning, ...draft.reasoning};
                if (previous.reasoning?.summary) result.reasoning.summary = previous.reasoning.summary;
                if (!draft.reasoning?.effort) delete result.reasoning.effort;
                if (!Object.keys(result.reasoning).length) delete result.reasoning;
                result.text = {...previous.text, ...draft.text};
                if (!draft.text?.verbosity) delete result.text.verbosity;
                if (!Object.keys(result.text).length) delete result.text;
                if (!draft.multi_agent) delete result.multi_agent;
                if (!draft.context_window) delete result.context_window;
            }
            return result;
        },
        availableProfiles() {
            const rows = [...(this.report.profiles || []), ...this.runtimeModels];
            return rows.filter((p,i) => rows.findIndex(r => r.payload.model === p.payload.model) === i);
        },
        toggleProfileTechnical(open) {
            if (open === this.profileAdvanced) return;
            try {
                if (open) this.profileJson = JSON.stringify(this.rawProfile(), null, 2);
                else this.hydrateProfile(JSON.parse(this.profileJson));
                this.profileAdvanced = open; this.scheduleFingerprint();
            } catch { this.settingsError = __('Fix the technical configuration before switching views.'); }
        },
        async editProfile(profile, showModal = true) {
            this.model = profile.payload.model; this.selectProviderModel();
            try {
                const result = (await client.get(profile.runtime_model ? '/agents/model-definition' : '/agents/profiles/' + profile.id, profile.runtime_model ? {model:profile.runtime_model} : {})).data;
                this.hydrateProfile(result.profile);
                this.evidence = ''; this.reviewed = false; this.combinationFingerprint = ''; this.verificationResult = profile.payload?.verification || null;
                if (showModal) this.openDrawer('engine'); this.scheduleFingerprint();
            } catch (error) { this.settingsError = error?.response?.data?.message || __('This version is unavailable.'); }
        },
        hydrateProfile(p) {
                if (!p || Array.isArray(p) || typeof p !== 'object' || !p.credits || typeof p.credits !== 'object') throw new Error('invalid_profile');
                const c = p.credits || {}, a = p.anthropic || {};
                this.editingBaseProfile = structuredClone(p); this.profileAdvanced = false;
                this.profileJson = JSON.stringify(p, null, 2);
                this.profileForm = {...structuredClone(initialProfileForm), provider:p.provider || 'openai_agents', title:p.label || this.model, instructions:p.instructions || '',
                    input:c.input * 1000000, cached:c.cached_input * 1000000, output:c.output * 1000000, sandbox:c.sandbox ?? '',
                    readDocuments:!!p.tools?.read_selected_document, mediaTools:!!p.tools?.generate_video, readPrice:p.tools?.read_selected_document?.credits ?? '',
                    webSearch:(p.native_tools || []).some(t=>t.type === 'web_search' || (t.type === 'agent_toolset_20260401' && (t.configs?.find(c=>c.name === 'web_search')?.enabled ?? t.default_config?.enabled ?? false))), webSearchPrice:c.web_search ?? '',
                    reasoningEffort:p.reasoning?.effort || a.model_options?.effort?.type || '', verbosity:p.text?.verbosity || '',
                    subagents:p.multi_agent?.enabled || false, maxSubagents:p.multi_agent?.max_concurrent_subagents || 6, programmaticToolCalling:(p.native_tools || []).some(t=>t.type === 'programmatic_tool_calling'), contextWindow:p.context_window || '', webSearchDomains:((p.native_tools || []).find(t=>t.type === 'web_search')?.allowed_domains || (p.native_tools || []).find(t=>t.type === 'agent_toolset_20260401')?.configs?.find(t=>t.name === 'web_search')?.allowed_domains || []).join(', '),
                    components:(p.component_refs || []).map(r=>r.id), writeTools:this.writeCatalogue.filter(t=>p.tools?.[t.id]).map(t=>t.id), writePrices:Object.fromEntries(Object.entries(p.tools || {}).map(([id,t])=>[id,t.credits])),
                    claudeEnvironment:p.environment?.type || 'anthropic_hosted', claudeEnvironmentId:p.environment?.environment_id || '', claudeWorkerImage:p.environment?.worker_image || '',
                    claudeSpeed:a.model_options?.speed || '', claudeRegion:a.model_options?.inference_geo || '', claudeLearning:a.persistent_learning || false, claudeDreams:a.dreams || false,
                    claudeAgents:JSON.stringify(a.agents || []), claudeSkills:JSON.stringify(a.skills || []), claudeMemories:JSON.stringify(a.memory_refs || []),
                    claudeRubric:a.outcome?.rubric || '', claudeIterations:a.outcome?.max_iterations || 3,
                    claudeCache5m:c.cache_write_5m == null ? '' : c.cache_write_5m * 1000000, claudeCache1h:c.cache_write_1h == null ? '' : c.cache_write_1h * 1000000, claudeRuntime:c.runtime_second ?? '', claudeConversion:c.credits_per_usd ?? '', claudeDreamCache:c.dream_cache_write == null ? '' : c.dream_cache_write * 1000000};
                this.sensitiveTools = Object.keys(p.tools || {}).filter(id=>p.tools[id].sensitive);
                this.environmentChoice = this.publishedComponents('environment').find(r=>this.profileForm.components.includes(r.id))?.id || '';
        },
        availableResources() {
            return this.resources.filter(r => (this.resourceFilter === 'all' || r.kind === this.resourceFilter)
                && (!this.resourceQuery || `${r.label} ${r.description}`.toLowerCase().includes(this.resourceQuery.toLowerCase())));
        },
        kindName(kind) { return ({ native_tool: __('Built-in tools'), skill: __('Skills'), collaborator: __('Collaborators'), memory: __('Memory entries'), environment: __('Environments'), plugin: __('Plugins') })[kind] || kind; },
        scheduleFingerprint() {
            this.combinationFingerprint = ''; this.reviewed = false; this.verificationResult = null;
            clearTimeout(this.fingerprintTimer);
            this.fingerprintTimer = setTimeout(() => this.refreshFingerprint(), 600);
        },
    };
}
