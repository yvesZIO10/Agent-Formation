'use strict';

import Alpine from 'alpinejs';
import api from './api.js';
import { toast } from '../base/toast.js';
import { __ } from '../base/translate.js';
import { agentModes, agentModeLabel, PLAN_MODE } from '../app/agent-modes.js';
import { runOutcomeClass, runOutcomeLabel } from '../app/run-outcome.js';

/**
 * What an Agent may open and change inside Portia (trou n°10): every domain open, as before the setting.
 */
export function portiaAccessDefaults() {
    return { folders: 'write', pages: 'write', library: 'write', documents: 'write', media: 'write', documents_scope: 'workspace' };
}

export function agentsView() {
    Alpine.data('agentDefinitions', () => ({
        state: 'initial', items: [], query: '', provider: '', status: '', orderby: null, dir: null, isLoading: false,
        async init() {
            try { this.items = (await api.get('/agents')).data.data || []; this.state = this.items.length ? 'ready' : 'empty'; }
            catch { this.state = 'error'; toast.error(__('The agent list is unavailable.')); }
        },
        get filtered() {
            const query = this.query.trim().toLocaleLowerCase();
            const items = this.items.filter(item => (!query || item.name.toLocaleLowerCase().includes(query) || item.model.toLocaleLowerCase().includes(query))
                && (!this.provider || item.provider === this.provider)
                && (this.status === '' || String(item.status) === this.status));
            if (!this.orderby) return items;
            const direction = this.dir === 'desc' ? -1 : 1;
            return [...items].sort((left, right) => this.orderby === 'name'
                ? direction * left.name.localeCompare(right.name)
                : direction * (new Date(left.created_at) - new Date(right.created_at)));
        },
        get isFiltered() { return Boolean(this.query || this.provider || this.status || this.orderby); },
        applyFilters(params) {
            this.query = params.query || '';
            this.provider = params.provider || '';
            this.status = params.status || '';
            const [orderby, dir] = (params.sort || '').split(':');
            this.orderby = orderby || null;
            this.dir = dir || null;
        },
        providerLabel(provider) { return provider === 'anthropic_managed_agents' ? 'Claude' : 'OpenAI'; },
        /** Deleting an Agent is confirmed in a V5 modal, its history only when asked (26/09). */
        deleting: null, deleteHistory: false, isDeleting: false,
        askDelete(item) { this.deleting = item; this.deleteHistory = false; window.modal.open('agent-delete-modal'); },
        async confirmDelete() {
            const item = this.deleting;
            if (!item || this.isDeleting) return;
            this.isDeleting = true;
            try {
                const result = (await api.delete(`/agents/${item.id}`, { body: JSON.stringify({ history: this.deleteHistory }),
                    headers: { 'Content-Type': 'application/json', 'Idempotency-Key': crypto.randomUUID() } })).data;
                this.items = this.items.filter(row => row.id !== item.id);
                if (!this.items.length) this.state = 'empty';
                window.modal.close(); this.deleting = null;
                toast.success(__(':name deleted: :routines routines and :missions jobs removed.').replace(':name', item.name)
                    .replace(':routines', result.routines ?? 0).replace(':missions', result.missions ?? 0));
            } catch { toast.error(__('Impossible de supprimer cet agent.')); }
            finally { this.isDeleting = false; }
        },
        async toggle(item) {
            const previous = item.status; item.status = item.status ? 0 : 1;
            try {
                const payload = { ...item, status: item.status };
                const result = (await api.patch(`/agents/${item.id}`, payload, { headers: { 'Idempotency-Key': crypto.randomUUID() } })).data;
                Object.assign(item, result);
            } catch { item.status = previous; toast.error(__('Unable to edit this agent.')); }
        },
    }));

    Alpine.data('agentDefinition', (id = '') => ({
        id, state: 'initial', saving: false, catalogue: { providers: {}, models: [], resources: [] }, timer: null,
        form: { name: '', usage: '', avoid: '', description: '', provider: 'openai_agents', model: '', instructions: '', resources: [], environment: null,
            tools: null, modes: agentModes().map(mode => mode.id).concat(PLAN_MODE), default_mode: 'manual', asks_budget: false, role: '', avatar: null, workspace_ids: [], connectors: [], mcp: { accepts: false }, automation: { enabled: false, max_credits: null, hourly: false }, outcome: { rubric: '', max_iterations: 3 }, allowed_hosts: [], portia_access: portiaAccessDefaults(), status: 1, revision: null },
        unavailableSelections: [],
        workspaceScope: 'all', workspaceQuery: '', workspaceResults: [], workspaceNames: {},
        importId: '', importing: false,
        // Le banc d'essai : essayer l'Agent sur le vrai moteur, avant de le rendre automatisable.
        test: { prompt: '', mode: 'ponctuel', estimate: null, busy: false }, tests: [],
        async init() {
            const [catalogueLoaded, agentLoaded] = await Promise.all([this.loadCatalogue(), this.id ? this.loadAgent() : Promise.resolve(true)]);
            if (!catalogueLoaded || !agentLoaded || this.state === 'error') { this.state = 'error'; return; }
            if (!this.id) { this.chooseInitialProvider(); this.form.resources = this.defaultResources(); }
            this.workspaceScope = this.form.workspace_ids.length ? 'some' : 'all';
            this.loadWorkspaceNames();
            this.refreshSelectionState();
            this.state = 'ready';
            if (this.id) this.loadTests();
            // <x-form> ne revérifie le formulaire qu'à la saisie : les listes
            // remplies après chargement laisseraient « Enregistrer » grisé.
            this.$nextTick(() => document.querySelector('x-form form')?.dispatchEvent(new Event('input', { bubbles: true })));
            this.timer = window.setInterval(() => {
                if (Object.values(this.catalogue.providers).some(provider => !provider.available)) this.loadCatalogue(true);
            }, 10000);
        },
        destroy() { if (this.timer) window.clearInterval(this.timer); },
        /** Préremplit ce nouvel Agent depuis la console du moteur choisi. */
        async importAgent() {
            if (!this.importId || this.importing) return;
            this.importing = true;
            try {
                const remote = (await api.get('/agents/import', { provider: this.form.provider, id: this.importId })).data;
                this.form.name = remote.name || this.form.name;
                this.form.instructions = remote.instructions || this.form.instructions;
                if (this.modelOptions(this.form.provider).some(model => model.id === remote.model)) { this.form.model = remote.model; this.selectModel(); }
                else if (remote.model) toast.error(__('The model :model isn’t ready here: choose another one.').replace(':model', remote.model));
                this.importId = '';
                this.$nextTick(() => document.querySelector('x-form form')?.dispatchEvent(new Event('input', { bubbles: true })));
                toast.success(__('Agent imported. Check its actions and workspaces before saving.'));
            } catch { toast.error(__('This agent can’t be found in the console.')); }
            finally { this.importing = false; }
        },
        async loadAgent() {
            try {
                const stored = (await api.get(`/agents/${this.id}`)).data;
                this.form = { ...this.form, ...stored };
                this.agentAvatarPreview = null;
                // Un Agent d'avant ce réglage restait automatisable s'il permettait l'accès complet.
                // Le lire sur la fiche reçue : la valeur par défaut du formulaire l'aurait éteint.
                if (!stored.mcp) this.form.mcp = { accepts: false };
                if (!stored.outcome) this.form.outcome = { rubric: '', max_iterations: 3 };
                if (!stored.allowed_hosts) this.form.allowed_hosts = [];
                // An Agent from before this setting keeps everything open (trou n°10).
                this.form.portia_access = { ...portiaAccessDefaults(), ...(stored.portia_access || {}) };
                if (!stored.automation) this.form.automation = { enabled: this.form.modes.includes('bypass'), max_credits: null, hourly: false };
                return true;
            }
            catch { toast.error(__('This agent can’t be opened.')); return false; }
        },
        async loadCatalogue(silent = false) {
            try {
                const previous = JSON.stringify(this.catalogue.providers);
                this.catalogue = (await api.get('/agents/catalogue', silent ? { refresh: '1' } : {})).data;
                if (!silent && !this.form.model) this.chooseInitialProvider();
                this.refreshSelectionState();
                if (silent && previous !== JSON.stringify(this.catalogue.providers)) toast.success(__('Engine status updated.'));
                return true;
            } catch { if (!silent) toast.error(__('Models and resources are unavailable.')); return false; }
        },
        chooseInitialProvider() {
            if (this.modelOptions(this.form.provider).length) { this.form.model ||= this.modelOptions(this.form.provider)[0].id; return; }
            const ready = Object.values(this.catalogue.providers).find(provider => this.modelOptions(provider.id).length);
            if (ready) { this.form.provider = ready.id; this.form.model = this.modelOptions(ready.id)[0].id; }
        },
        selectProvider(provider) {
            this.form.provider = provider;
            const models = this.modelOptions(provider);
            if (!models.some(model => model.id === this.form.model)) this.form.model = models[0]?.id || '';
            // L'environnement suit le moteur : celui d'OpenAI n'existe pas chez Claude (22/09).
            const environments = (this.catalogue.resources || [])
                .filter(resource => resource.kind === 'environment' && [resource.providers, resource.provider].flat().includes(provider));
            if (environments.length && !environments.some(resource => resource.id === this.form.environment)) this.form.environment = environments[0].id;
            this.selectModel();
        },
        selectModel() {
            if (!this.id) this.form.resources = this.defaultResources();
            this.refreshSelectionState();
        },
        // Un nouvel agent part du profil qualifié du modèle ; l'administrateur
        // peut ensuite retirer des outils du moteur, pas en ajouter sans qualification.
        defaultResources() {
            return (this.catalogue.resources || []).filter(resource => resource.kind !== 'environment' && resource.provider === this.form.provider
                && resource.models?.includes(this.form.model)).map(resource => resource.id);
        },
        modelUnavailable() {
            return Boolean(this.form.model) && !this.modelOptions(this.form.provider).some(model => model.id === this.form.model);
        },
        resourceCompatible(resource) {
            return resource?.provider === this.form.provider
                && (!resource.models?.length || resource.models.includes(this.form.model));
        },
        refreshSelectionState() {
            // Un seul environnement possible : inutile de le faire choisir.
            const environments = this.resources('environment');
            if (!this.form.environment && environments.length === 1) this.form.environment = environments[0].id;
            const selected = [...this.form.resources, ...(this.form.environment ? [this.form.environment] : [])];
            this.unavailableSelections = selected.filter(id => !this.resourceCompatible(this.resourceById(id)));
        },
        modelOptions(provider = this.form.provider) { return (this.catalogue.models || []).filter(model => model.provider === provider); },
        providerInfo(provider = this.form.provider) { return this.catalogue.providers?.[provider] || {}; },
        providerOptionLabel(provider) {
            const name = provider === 'anthropic_managed_agents' ? 'Claude' : 'OpenAI';
            return `${name} · ${this.providerState(provider).label}`;
        },
        providerState(provider = this.form.provider) {
            const info = this.providerInfo(provider);
            if (!info.configured) return { label: __('Missing key') };
            if (!info.available) return { label: __('Access to check') };
            if (!this.modelOptions(provider).length) return { label: __('Model unavailable') };
            return { label: __('Linked') };
        },
        providerReason(provider) {
            const info = this.providerInfo(provider);
            if (!info.configured) return provider === 'anthropic_managed_agents' ? __('Add the Anthropic key in Integrations.') : __('Add the OpenAI key in Integrations.');
            if (!info.available) return __('The connection needs to be verified.');
            if (!this.modelOptions(provider).length) return __('Prepare and verify at least one model in Agent infrastructure.');
            return __('Linked');
        },
        resourceById(id) { return (this.catalogue.resources || []).find(resource => resource.id === id); },
        resources(kind) {
            // OpenAI's sub-agents are copies of the Agent: no collaborator is offered there.
            if (kind === 'collaborator' && this.form.provider !== 'anthropic_managed_agents') return [];
            // An earlier version of a skill is only shown to the Agent still using it.
            return (this.catalogue.resources || []).filter(resource => resource.kind === kind && resource.provider === this.form.provider
                && (!resource.models?.length || !this.form.model || resource.models.includes(this.form.model))
                && (!resource.replaced_by || this.selected(resource.id)));
        },
        selectedUnavailable(kind) {
            return this.unavailableSelections.map(id => this.resourceById(id) || { id, kind: 'unknown', label: __('Item unavailable') })
                .filter(resource => resource.kind === kind || (kind === 'tools' && ['native_tool', 'unknown'].includes(resource.kind)));
        },
        tools() { return (this.catalogue.resources || []).filter(resource => resource.kind === 'native_tool' && resource.provider === this.form.provider
            && (!resource.models?.length || !this.form.model || resource.models.includes(this.form.model))); },
        resourceDescription(resource) {
            if (!resource) return '';
            if (resource.description?.trim()) return resource.description;
            return ({ native_tool: __('Action offered by the engine.'), skill: __('Skill prepared by the administration.'), collaborator: __('Specialist available for this mission.'), environment: __('Secure environment ready to use.') })[resource.kind] || '';
        },
        resourceEmptyMessage(kind, fallback) {
            if (!this.providerInfo().available) return __('Connect this engine to see the available options.');
            if (!this.form.model) return __('Choose a model to see the available options.');
            if (kind === 'collaborator' && this.form.provider !== 'anthropic_managed_agents') return __('Collaborators are for Claude Agents only. On OpenAI, the Agent works with copies of itself.');
            if (kind === 'skill') return __('No skill yet: add one in Agents › Skills, from its ZIP.');
            return fallback;
        },
        // Les actions métier publiées par le modèle. Sans choix enregistré,
        // l'Agent les a toutes : c'est ce que montre l'écran.
        actions() { return this.modelOptions().find(model => model.id === this.form.model)?.actions || []; },
        actionSelected(name) { return this.form.tools === null || this.form.tools.includes(name); },
        toggleAction(name) {
            const current = this.form.tools === null ? this.actions().map(action => action.name) : this.form.tools;
            this.form.tools = current.includes(name) ? current.filter(value => value !== name) : [...current, name];
        },
        actionDescription(action) {
            const kind = action.read_only ? __('Read-only.') : (action.sensitive ? __('Changes data, always subject to approval.') : __('Changes data.'));
            return [action.description, kind].filter(Boolean).join(' ');
        },
        modeChoices() {
            return [...agentModes(), { id: PLAN_MODE, label: agentModeLabel(PLAN_MODE), help: __('It prepares a plan by asking its questions, without changing anything.') }];
        },
        testModes() {
            return [
                { id: 'ponctuel', label: __('One-off'), help: __('A request like in the chat, with its questions and approvals.') },
                { id: 'long', label: __('Long'), help: __('Multi-step work; the budget grows as long as your balance allows.') },
                { id: 'automatise', label: __('Automated'), help: __('Exactly one routine run: no questions, no approvals, capped.') },
            ];
        },
        async loadTests() {
            try { this.tests = (await api.get(`/agents/${this.id}/tests`)).data.data || []; } catch { this.tests = []; }
        },
        async estimateTest() {
            if (!this.test.prompt.trim()) { this.test.estimate = null; return; }
            try { this.test.estimate = (await api.post(`/agents/${this.id}/tests/estimate`, { prompt: this.test.prompt, mode: this.test.mode })).data; }
            catch { this.test.estimate = null; }
        },
        async launchTest() {
            if (!this.test.prompt.trim() || this.test.busy) return;
            this.test.busy = true;
            try {
                await api.post(`/agents/${this.id}/tests`, { prompt: this.test.prompt, mode: this.test.mode }, { headers: { 'Idempotency-Key': crypto.randomUUID() } });
                toast.success(__('Test started. Follow it in its conversation.'));
                await this.loadTests();
            } catch { toast.error(__('The test couldn’t be started.')); }
            finally { this.test.busy = false; }
        },
        runOutcomeLabel,
        runOutcomeClass,

        testStatusLabel(status) {
            return { queued: __('Ready to start'), running: __('In progress'), succeeded: __('Finished'), failed: __('Unsuccessful'), cancelled: __('Stopped'),
                waiting_user: __('Question asked'), waiting_approval: __('Awaiting approval'), waiting_budget: __('Budget reached') }[status] || status;
        },

        /** Les outils Composio ouverts dans Réglages ; l'admin choisit ceux que cet Agent pourra utiliser dans une routine. */
        connectorChoices() { return this.catalogue?.connectors || []; },
        modeAllowed(id) { return this.form.modes.includes(id); },
        toggleMode(id) {
            const modes = this.modeAllowed(id) ? this.form.modes.filter(value => value !== id) : [...this.form.modes, id];
            if (!modes.length) { toast.error(__('Keep at least one mode.')); return; }
            this.form.modes = this.modeChoices().map(mode => mode.id).filter(value => modes.includes(value));
            if (!this.form.modes.includes(this.form.default_mode)) this.form.default_mode = this.form.modes[0];
        },
        setWorkspaceScope(scope) {
            this.workspaceScope = scope;
            if (scope === 'all') this.form.workspace_ids = [];
        },
        async searchWorkspaces() {
            const query = this.workspaceQuery.trim();
            if (!query) { this.workspaceResults = []; return; }
            try {
                const items = (await api.get('/workspaces', { query, limit: 10 })).data.data || [];
                items.forEach(item => { this.workspaceNames[item.id] = this.workspaceLabel(item); });
                this.workspaceResults = items.filter(item => !this.form.workspace_ids.includes(item.id));
            } catch { toast.error(__('Workspace search is unavailable.')); }
        },
        // Le serveur renvoie le libellé des espaces déjà choisis avec l'agent.
        loadWorkspaceNames() { Object.assign(this.workspaceNames, this.form.workspace_labels || {}); },
        workspaceName(id) { return this.workspaceNames[id] || __('Selected workspace'); },
        // Des milliers d'espaces s'appellent « Personal » : le propriétaire les distingue.
        workspaceOwner(workspace) {
            const owner = workspace.owner || {};
            const name = [owner.first_name, owner.last_name].map(value => String(value || '').trim()).filter(Boolean).join(' ');
            return [name, owner.email].filter(Boolean).join(' · ');
        },
        workspaceLabel(workspace) { return [workspace.name, this.workspaceOwner(workspace)].filter(Boolean).join(' — '); },
        addWorkspace(workspace) {
            if (!this.form.workspace_ids.includes(workspace.id)) this.form.workspace_ids = [...this.form.workspace_ids, workspace.id];
            this.workspaceResults = this.workspaceResults.filter(item => item.id !== workspace.id);
            this.workspaceQuery = '';
        },
        removeWorkspace(id) { this.form.workspace_ids = this.form.workspace_ids.filter(value => value !== id); },
        selectedEnvironment() { return this.resourceById(this.form.environment); },
        selected(id) { return this.form.resources.includes(id); },
        /** The newest version of a skill this Agent still uses in an earlier one. */
        newerVersion(resource) {
            let id = resource.replaced_by;
            while (id && this.resourceById(id)?.replaced_by) id = this.resourceById(id).replaced_by;
            return id && this.resourceById(id) ? id : null;
        },
        useNewerVersion(resource) {
            const newer = this.newerVersion(resource);
            if (newer) this.form.resources = [...this.form.resources.filter(value => value !== resource.id), newer];
        },
        toggleResource(id) {
            this.form.resources = this.selected(id) ? this.form.resources.filter(value => value !== id) : [...this.form.resources, id];
            this.refreshSelectionState();
        },
        removeUnavailable(id) {
            if (this.form.environment === id) this.form.environment = null;
            this.form.resources = this.form.resources.filter(value => value !== id);
            this.refreshSelectionState();
        },
        /** Une image choisie part en base64 ; l'API la stocke et garde son adresse. */
        agentAvatarPreview: null,
        agentAvatar() { return this.agentAvatarPreview || this.form.avatar || null; },
        /**
         * The server takes JPEG, PNG or WebP up to 2 MB: a phone photo was refused
         * (invalid_agent_avatar, 28/09). The picture is shrunk to 512 px as WebP first.
         */
        async setAgentAvatar(file) {
            if (!file) return;
            try {
                const bitmap = await createImageBitmap(file);
                const scale = Math.min(1, 512 / Math.max(bitmap.width, bitmap.height));
                const canvas = document.createElement('canvas');
                canvas.width = Math.round(bitmap.width * scale);
                canvas.height = Math.round(bitmap.height * scale);
                canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
                const url = canvas.toDataURL('image/webp', 0.9);
                this.form.avatar = url.split(',')[1] || null;
                this.agentAvatarPreview = url;
            } catch {
                toast.error(__('This image cannot be read. Choose a JPEG, PNG or WebP picture.'));
            }
        },
        async save() {
            if (!this.form.name.trim() || !this.form.model) { toast.error(__('Enter a name and choose an available model.')); return; }
            if (this.form.status && (!this.providerInfo().available || this.modelUnavailable())) { toast.error(__('Enable this agent after restoring the engine and model.')); return; }
            if (this.form.status && this.unavailableSelections.length) { toast.error(__('Fix the items that are no longer available before saving.')); return; }
            if (this.workspaceScope === 'some' && !this.form.workspace_ids.length) { toast.error(__('Choose at least one workspace, or make the agent available everywhere.')); return; }
            this.saving = true;
            try {
                // A lost response must be replayable, but a changed form must
                // never reuse the key of an earlier request.
                const requestFingerprint = JSON.stringify(this.form);
                if (this.saveFingerprint !== requestFingerprint) {
                    this.saveFingerprint = requestFingerprint;
                    this.saveKey = crypto.randomUUID();
                }
                const options = { headers: { 'Idempotency-Key': this.saveKey } };
                const result = this.id ? await api.patch(`/agents/${this.id}`, this.form, options) : await api.post('/agents', this.form, options);
                this.saveKey = null; this.saveFingerprint = null;
                toast.success(this.id ? __('Agent updated.') : __('Agent created.'));
                // Une fiche existante se relit sur place (nouvelle révision) : recharger la page
                // l'affichait vide un instant (24/09). Une création change d'adresse.
                if (this.id) { await this.loadAgent(); return; }
                window.location.href = `/admin/agents/${result.data.id}`;
            } catch (error) {
                const { code, detail } = error?.response?.data || {};
                toast.error(({
                    agent_definition_changed: __('This agent was changed elsewhere. Reload the page.'),
                    agent_composition_refused: __('The engine refused these skills or collaborators: :detail').replace(':detail', detail || ''),
                    skills_need_engine_tools: __('A Claude Agent reads its skills with the engine’s tools: keep them selected in Tools.'),
                    collaborators_need_claude: __('Collaborators are for Claude Agents only. On OpenAI, the Agent works with copies of itself.'),
                    agent_composition_test_required: __('This tool or environment is not in the model’s tested profile: test the model again first.'),
                    invalid_allowed_hosts: __('This site can’t be allowed: :detail. Write one host per line, such as example.com or *.example.com.').replace(':detail', detail || ''),
                    invalid_agent_avatar: __('This image cannot be read. Choose a JPEG, PNG or WebP picture.'),
                })[code] || __('Unable to save this agent.'));
            } finally { this.saving = false; }
        },
    }));
}
