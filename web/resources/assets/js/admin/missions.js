import Alpine from 'alpinejs';
import { claudeProfileControls } from './claude-profile.js';
import adminApi from './api.js';
import { statusLabel } from '../app/missions.js';
import { guidedProfile, guidedComponent, WRITE_TOOLS } from './mission-forms.js';
import { __ } from '../base/translate';

// Le toast rend du HTML : un message qui cite une saisie est échappé.
const escapeHtml = text => String(text).replace(/[&<>"']/g, c => `&#${c.charCodeAt(0)};`);

export function missionAdministrationView() {
    Alpine.data('missionAdministration', () => missionAdministrationData());
}

export function missionAdministrationData(api = adminApi) {
    return {
        ...claudeProfileControls(),
        claudePluginLoading: false, claudePluginError: '', claudeReport: null, claudeLoading: false, claudeError: '', claudePlugin: '{}', claudePluginReport: null,
        async inspectClaude() {
            this.claudeLoading = true; this.claudeError = '';
            try { this.claudeReport = (await api.post('/missions/claude', { action: 'inspect' }, { headers: { 'Idempotency-Key': crypto.randomUUID() } })).data; }
            catch { this.claudeError = __('The Claude diagnostic is unavailable.'); }
            finally { this.claudeLoading = false; }
        },
        claudeResourceIcon(kind) { return ({ agents: 'robot', models: 'cpu', skills: 'book', environments: 'box', deployments: 'calendar', dreams: 'sparkles', memory_stores: 'brain', native_scheduling: 'clock' })[kind] || 'settings'; },
        claudePluginIssue(issue) { return ({ empty_plugin_definition: 'Le manifeste ne contient aucun composant réutilisable.', invalid_skills: 'La liste des skills est invalide.', skill_requires_anthropic_upload_and_pinned_version: 'Importez le skill chez Anthropic et choisissez une version précise.', mcp_requires_workspace_connection: 'Les serveurs MCP s’ajoutent dans Paramètres › Connecteurs de chaque espace, pas dans une extension.' })[issue] || 'Le composant « ' + issue.replace(/_requires_adaptation$/, '') + ' doit être adapté.'; },
        async diagnoseClaudePlugin() {
            this.claudePluginError = ''; this.claudePluginReport = null;
            let definition;
            try { definition = JSON.parse(this.claudePlugin); if (!definition || Array.isArray(definition) || typeof definition !== 'object') throw new Error(); }
            catch { this.claudePluginError = __('The manifest must be a valid JSON object.'); return; }
            this.claudePluginLoading = true;
            try { this.claudePluginReport = (await api.post('/missions/claude', { action: 'plugin_diagnostic', definition }, { headers: { 'Idempotency-Key': crypto.randomUUID() } })).data; }
            catch { this.claudePluginError = __('The check is unavailable. Try again in a moment.'); }
            finally { this.claudePluginLoading = false; }
        },
        async pauseClaudeDeployment(id) { if (await this.submit('/missions/claude', { action: 'deployment_pause', id })) await this.inspectClaude(); },
        claudeResourceLabel(kind) { return ({ agents: 'Agents', models: __('AI models'), skills: 'Skills', environments: __('Environments'), deployments: __('Native deployments'), dreams: __('Dreams consolidation'), memory_stores: __('Memory stores'), native_scheduling: __('Autonomous scheduling') })[kind] || kind; },
        claudeReason(reason) { return ({ anthropic_api_key_missing: __('Anthropic key not configured on the server.'), anthropic_http_403: __('Anthropic denied access for this account.'), anthropic_http_401: __('Anthropic authentication refused.'), native_deployment_bypasses_credit_reservation: __('Autonomous start blocked: credits must be reserved by Avatawork. Use Temporal automations.') })[reason] || reason; },
        section: 'overview', profileAdvanced: false, componentAdvanced: false, environmentChoice: '',
        profileForm: { provider: 'openai_agents', claudeEnvironment: 'anthropic_hosted', claudeEnvironmentId: '', claudeWorkerImage: '', claudeSpeed: '', claudeRegion: '', claudeAgents: '[]', claudeSkills: '[]', claudeMemories: '[]', claudeLearning: false, claudeDreams: false, claudeDreamCache: '', claudeRubric: '', claudeIterations: '3', claudeCache5m: '', claudeCache1h: '', claudeRuntime: '', claudeConversion: '', title: '', instructions: '', input: '', cached: '', output: '', sandbox: '', readDocuments: false, readPrice: '', mediaTools: false, webSearch: false, webSearchPrice: '', webSearchDomains: '', contextWindow: '', components: [], writeTools: [], writePrices: {},
            reasoningEffort: '', verbosity: '', subagents: false, maxSubagents: '6', programmaticToolCalling: false },
        writeCatalogue: WRITE_TOOLS.map(tool => ({ ...tool, label: __(tool.label) })), profileIncomplete: '',
        componentForm: { environment: 'openai_hosted', network: 'disabled', domains: '', env: '', templateId: '', description: '', file: null, source: 'upload', skillId: '', skillVersion: 'latest', python: '', npm: '', system: '', commands: '' },
        resultText: '', resultCredits: '',
        /** Les briques publiées d'un ou plusieurs types. */
        publishedComponents(...kinds) {
            return (this.report.components || [])
                .filter(c => c.status === 'published' && kinds.includes(c.payload.kind));
        },
        /**
         * Un profil ne porte qu'un seul environnement — le serveur refuse le
         * second. Le choix est donc une liste, pas une case à cocher, et il
         * remplace celui qui était retenu au lieu de s'y ajouter.
         */
        syncEnvironment() {
            const environments = this.publishedComponents('environment').map(c => c.id);
            this.profileForm.components = this.profileForm.components.filter(id => !environments.includes(id));
            if (this.environmentChoice) this.profileForm.components.push(this.environmentChoice);
        },
        /**
         * Le nom de l'espace, pas son identifiant. La liste des espaces arrive
         * déjà dans la même réponse : rien à demander de plus au serveur.
         */
        workspaceName(id) {
            return (this.report.workspace_choices || []).find(w => w.id === id)?.label
                || __('Unknown workspace');
        },
        missionNeedsAttention(mission) {
            return (Boolean(mission.error) && !['done', 'cancelled'].includes(mission.status))
                || ['failed', 'reconciliation', 'blocked'].includes(mission.status)
                || ['reconciliation', 'blocked'].includes(mission.financial_status)
                || ['reconciliation', 'blocked'].includes(mission.cleanup_status);
        },
        missionActionLabel(mission) {
            return this.missionNeedsAttention(mission) ? __('Resolve') : __('Review');
        },
        selectSection(section) { this.section = section; if (section === 'retention') this.loadRetention(); if (section === 'privacy') this.loadPrivacy(); if (section === 'claude') this.inspectClaude(); },
        selectProviderModel() {
            this.profileForm.provider = (this.report.model_choices || []).find(m => m.id === this.model)?.provider || 'openai_agents';
        },
        rawProfile() {
            return this.profileAdvanced
                ? JSON.parse(this.profileJson)
                : guidedProfile({ ...this.profileForm, sensitiveTools: this.sensitiveTools }, this.report.components || []);
        },
        /**
         * Le profil publié, avec les actions marquées sensibles.
         *
         * La case ne fait qu'ajouter le drapeau : un profil qui le déclare déjà
         * dans son JSON le garde, et c'est là qu'on l'enlève. Sans cette règle,
         * décocher une case effacerait silencieusement ce qu'un expert a écrit.
         */
        profileInput() {
            const profile = this.rawProfile();
            for (const name of this.sensitiveTools) {
                const tool = (profile.tools || {})[name];
                if (tool && tool.read_only !== true) tool.sensitive = true;
            }
            return profile;
        },
        /**
         * Les actions qui écrivent. Une lecture ne demande jamais d'accord :
         * la marquer sensible ne changerait rien, on ne la propose donc pas.
         */
        writableTools() {
            let tools;
            try { tools = this.rawProfile().tools || {}; } catch { return []; }
            return Object.entries(tools)
                .filter(([, tool]) => tool && tool.read_only !== true)
                .map(([name, tool]) => ({ name, label: tool.label || name, declared: tool.sensitive === true }));
        },
        toggleSensitive(name) {
            this.sensitiveTools = this.sensitiveTools.includes(name)
                ? this.sensitiveTools.filter(entry => entry !== name)
                : [...this.sensitiveTools, name];
            this.scheduleFingerprint();
        },
        isSensitive(tool) { return tool.declared || this.sensitiveTools.includes(tool.name); },
        report: { missions: [], profiles: [], qualification: {} }, loading: true, loadError: false, busy: false,
        selected: null, amount: '', evidence: '', model: '', profileJson: '', reviewed: false, keys: {}, sensitiveTools: [],
        combinationFingerprint: '', fingerprintTimer: null, fingerprintAttempt: 0, inspection: null, operationId: '', outcome: 'done', resultJson: '{"output":"","credits":0}', origin: 'mission', sourceReviewId: '',
        correctionConfirmed: false, correctionAttempt: '', correctionOperation: '', privacyReviews: [], privacyReason: '', cleanupJobs: [], vaultReviewed: false, vaultEvidence: '',
        retention: null, retentionPrevious: null, retentionVersion: '', retentionScope: 'platform', retentionTarget: '', retentionRows: [], retentionReviewed: false,
        retentionResource: '', retentionOffer: '', retentionEvidence: '',
        componentKind: 'environment', componentName: '', componentVersion: '', componentJson: '{"type":"openai_hosted"}', componentEvidence: '', componentReviewed: false,
        async loadRetention() {
            try { this.retention = structuredClone((await api.get('/missions/retention')).data || {}); this.retentionPrevious = this.retention.version ?? null; this.retentionVersion = ''; this.retentionReviewed = false; this.editRetentionLevel(); }
            catch { window.toast?.error(__('Retention rules are unavailable.')); }
        },
        editRetentionLevel() {
            if (!this.retention) return;
            const rules = this.retentionScope === 'platform' ? this.retention.platform || {} : this.retention[this.retentionScope]?.[this.retentionTarget] || {};
            this.retentionRows = Object.entries({ traces: __('Traces and exchanges'), provider: __('Provider resources'), accounting: __('Accounting records'), deliverables: __('Deliverables') }).map(([category, label]) => {
                const r = rules[category] || {};
                return { category, label, mode: r.days != null ? 'set' : Object.hasOwn(r, 'days') || this.retentionScope === 'platform' ? 'unknown' : 'inherit', days: r.days ?? '', min: r.minimum_days ?? '', max: r.maximum_days ?? '', allowWorkspace: r.workspace_override_allowed === true };
            }); this.retentionReviewed = false;
        },
        saveRetentionLevel() {
            if (this.retentionScope !== 'platform' && !this.retentionTarget.trim()) { window.toast?.error(__('Enter the plan or workspace concerned.')); return false; }
            const rules = {};
            for (const row of this.retentionRows) {
                const rule = {};
                if (row.mode === 'unknown') rule.days = null;
                for (const [field, value] of [['days', row.mode === 'set' ? row.days : ''], ['minimum_days', row.min], ['maximum_days', row.max]]) {
                    if (value === '' && field === 'days' && row.mode === 'set') { window.toast?.error(__('Enter a whole number of days or choose “Not defined”.')); return false; }
                    if (value === '') continue;
                    const number = Number(value); if (!Number.isSafeInteger(number) || number < 0) { window.toast?.error(__('Durations must be whole numbers, zero or more.')); return false; } rule[field] = number;
                }
                if (this.retentionScope === 'platform') rule.workspace_override_allowed = row.allowWorkspace;
                rules[row.category] = rule;
            }
            if (this.retentionScope === 'platform') this.retention.platform = rules;
            else { this.retention[this.retentionScope] ||= {}; this.retention[this.retentionScope][this.retentionTarget.trim()] = rules; }
            this.retentionReviewed = false; window.toast?.success(__('Rules added to the draft. They still need to be published.')); return true;
        },
        async publishRetention() {
            if (!this.retentionReviewed || !this.retentionVersion.trim()) return;
            if (!this.saveRetentionLevel()) return;
            if (await this.submit('/missions/retention', { policy: { ...this.retention, version: this.retentionVersion.trim() }, previous_version: this.retentionPrevious, reviewed: true })) await this.loadRetention();
        },
        async adoptRetention() {
            if (!this.retentionReviewed || !this.retentionResource || !this.retentionPrevious) return;
            if (await this.submit('/missions/retention', { resource_id: this.retentionResource, version: this.retentionPrevious, reviewed: true, offer_id: this.retentionOffer, offer_evidence: this.retentionEvidence })) { this.retentionResource = ''; this.retentionReviewed = false; await this.loadPrivacy(); }
        },
        async loadPrivacy() { try { const result = (await api.get('/missions/privacy')).data; this.privacyReviews = result.data; this.cleanupJobs = result.cleanup_jobs; } catch { window.toast?.error(__('Privacy reviews are unavailable.')); } },
        async retryCleanup(job) { if (await this.submit('/missions/privacy', { retry_job_id: job.id })) await this.loadPrivacy(); },
        async decidePrivacy(review, approve) {
            if (!this.privacyReason.trim()) { window.toast?.error(__('Enter the reason for your decision.')); return; }
            if (await this.submit('/missions/privacy', { review_id: review.id, approve, reason: this.privacyReason })) { this.privacyReason = ''; await this.loadPrivacy(); }
        },
        label: statusLabel,
        async init() { await this.refresh(); },
        async refresh() {
            try { this.report = (await api.get('/missions')).data; this.loadError = false; }
            catch { this.loadError = true; }
            finally { this.loading = false; }
        },
        async submit(path, input) {
            this.busy = true;
            const fingerprint = JSON.stringify([path, input]); const key = this.keys[fingerprint] ||= crypto.randomUUID();
            try {
                const result = await api.post(path, input, { headers: { 'Idempotency-Key': key } });
                delete this.keys[fingerprint]; window.toast?.success(__('Request saved.')); await this.refresh();
                return result.data;
            // Le toast rend du HTML : seul un code technique du serveur y passe.
            } catch (e) { window.toast?.error(__('Request refused or unavailable: :reason').replace(':reason', String(e.response?.data?.code || '').replace(/[^\w.-]/g, '') || __('try again without changing your input'))); }
            finally { this.busy = false; }
        },
        async operate(action) {
            if (!this.selected) return;
            await this.submit('/missions/operations', { mission_id: this.selected.id, action, ...(action === 'cost' ? { native_credits: Number(this.amount), evidence: this.evidence } : {}), ...(action === 'cost_after_cleanup' ? { provider_credits: Number(this.amount), evidence: this.evidence } : {}) });
        },
        async inspect(mission) {
            this.vaultReviewed = false;
            this.selected = mission; this.inspection = null; this.operationId = ''; this.sourceReviewId = ''; this.correctionConfirmed = false;
            this.correctionAttempt = ''; this.correctionOperation = '';
            const id = mission.id;
            try {
                const details = (await api.get('/missions/' + id)).data;
                if (this.selected?.id === id) this.inspection = details;
            } catch {
                if (this.selected?.id === id) this.inspection = { error: true };
                window.toast?.error(__('Tracking details are temporarily unavailable.'));
            }
            // Le détail s'ouvre sous toute la liste : sans y amener l'opérateur,
            // le clic semblait ne rien faire (vu le 17/09 avec 28 missions).
            this.$nextTick(() => this.$refs.intervention?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
        },
        closeInspection() {
            this.selected = null;
            this.inspection = null;
        },
        async changeVault(vault, operation) {
            if (!this.vaultReviewed || !this.selected) return;
            if (await this.submit('/missions/vaults', { vault_id: vault.id, operation, reviewed: true })) {
                await this.inspect(this.selected);
                window.toast?.success(__('Access suspended immediately. The worker will process the request; you can check its status here.'));
            }
        },
        async reconcileVault(vault, operation, candidate) {
            if (!this.vaultReviewed || !this.vaultEvidence.trim() || !this.selected) return;
            if (await this.submit('/missions/vaults', { vault_id: vault.id, operation, candidate_id: candidate.id, evidence: this.vaultEvidence, reviewed: true })) {
                this.vaultEvidence = ''; await this.inspect(this.selected);
            }
        },
        async reconcileProviderFile(file, candidate) {
            if (!this.selected || !this.evidence.trim()) return;
            if (await this.submit('/missions/operations', { mission_id: this.selected.id, action: 'provider_file', provider_file_id: file.id,
                candidate_id: candidate.id, evidence: this.evidence })) await this.inspect(this.selected);
        },
        async reconcileNotification(notification, outcome) {
            if (!this.selected || !this.evidence.trim()) return;
            if (await this.submit('/missions/operations', { mission_id: this.selected.id, action: 'notification', notification_id: notification.id,
                outcome, evidence: this.evidence })) await this.inspect(this.selected);
        },
        async reconcileOperation() {
            let result;
            if (this.inspection.kind !== 'accounting' && (this.resultCredits === '' || !Number.isFinite(Number(this.resultCredits)) || Number(this.resultCredits) < 0)) { window.toast?.error(__('Enter the verified cost of the action.')); return; }
            result = { output: this.resultText, credits: Number(this.resultCredits) };
            const action = this.inspection.kind === 'accounting' ? 'accounting_operation' : 'operation';
            const response = await this.submit('/missions/operations', { mission_id: this.selected.id, action, operation_id: this.operationId, evidence: this.evidence,
                ...(action === 'operation' ? { outcome: this.outcome, result } : { credits: Number(this.amount) }) });
            if (response) await this.inspect(this.selected);
        },
        async reconcileOrigin() {
            if (await this.submit('/missions/operations', { mission_id: this.selected.id, action: 'source_origin', review_id: this.sourceReviewId, origin: this.origin, evidence: this.evidence })) await this.inspect(this.selected);
        },
        async correctCredits() {
            const response = await this.submit('/missions/operations', {
                mission_id: this.selected.id, action: 'credit_correction', corrected_provider_credits: Number(this.amount),
                evidence: this.evidence, confirm_overcharge: this.correctionConfirmed,
                previous_correction_id: this.inspection.last_correction_id,
                ...(this.correctionAttempt ? { attempt_id: this.correctionAttempt } : {}),
                ...(this.correctionOperation ? { operation_id: this.correctionOperation } : {}),
            });
            if (response) { this.correctionConfirmed = false; await this.inspect(this.selected); }
        },
        async publish() {
            let profile;
            try { profile = this.profileInput(); } catch (e) { window.toast?.error(escapeHtml(e.message)); return; }
            const published = await this.submit('/missions/profiles', { model: this.model, profile, evidence: this.evidence, reviewed: this.reviewed, combination_fingerprint: this.combinationFingerprint });
            // Le formulaire restait prêt à republier, avec « Confirmez votre
            // vérification pour publier » affiché : on recliquait.
            if (published) { this.reviewed = false; window.toast?.success(__('Capability published. It can now be chosen on an assistant’s page.')); }
        },
        /**
         * L'identification de la combinaison était un bouton de plus, dont
         * l'intitulé ne disait rien à personne et sans lequel « Publier »
         * restait grisé sans explication. Toute saisie l'invalide sur-le-champ
         * et la recalcule une fois la frappe terminée.
         */
        scheduleFingerprint() {
            this.combinationFingerprint = ''; this.reviewed = false;
            clearTimeout(this.fingerprintTimer);
            this.fingerprintTimer = setTimeout(() => this.refreshFingerprint(), 600);
        },
        async refreshFingerprint() {
            let profile;
            // Un formulaire incomplet n'est pas une erreur à afficher : le
            // bouton reste grisé, le message de complétion suffit.
            // Ce qui manque est dit : « complétez les informations » ne disait pas quoi.
            try { profile = this.profileInput(); this.profileIncomplete = ''; } catch (error) { this.profileIncomplete = error?.message || ''; return; }
            if (!this.model) return;
            const attempt = ++this.fingerprintAttempt;
            try {
                const result = await api.post('/missions/profile-preview', { model: this.model, profile },
                    { headers: { 'Idempotency-Key': crypto.randomUUID() } });
                if (attempt === this.fingerprintAttempt) this.combinationFingerprint = result.data?.combination_fingerprint || '';
            } catch { /* sans empreinte, la publication reste bloquée */ }
        },
        async createComponentDraft() {
            let definition;
            try { definition = this.componentAdvanced ? JSON.parse(this.componentJson) : await guidedComponent({ ...this.componentForm, kind: this.componentKind, name: this.componentName }); } catch (e) { window.toast?.error(escapeHtml(e.message)); return; }
            const result = await this.submit('/missions/components', { action: 'draft', kind: this.componentKind, name: this.componentName, version: this.componentVersion, definition });
            if (result) { this.componentName = ''; this.componentVersion = ''; this.componentReviewed = false; }
        },
        async changeComponent(component, action) {
            const input = { action, component_id: component.id, revision: component.revision };
            if (action === 'publish') Object.assign(input, { reviewed: this.componentReviewed, evidence: this.componentEvidence });
            if (await this.submit('/missions/components', input)) { this.componentReviewed = false; this.componentEvidence = ''; }
        },
    };
}
