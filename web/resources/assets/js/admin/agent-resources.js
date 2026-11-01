'use strict';

import Alpine from 'alpinejs';
import api from './api.js';
import { toast } from '../base/toast.js';
import { __ } from '../base/translate.js';

const providers = {
    openai_agents: 'OpenAI',
    anthropic_managed_agents: 'Claude',
};

/** Each kind's mark, the same in the list and on the resource's page. */
const kindIcons = { skill: 'bulb', collaborator: 'users', environment: 'server-2' };

/**
 * The Agents that compose with a resource: on its current version, or still on an older one (an edit publishes a
 * successor; an Agent moves to it from its own page, « Use the new version »).
 */
const agentUsage = (resource, rows, agents) => {
    const older = new Set();
    for (let previous = resource.previous_version_id; previous && !older.has(previous);) {
        older.add(previous);
        previous = rows.find((row) => row.id === previous)?.previous_version_id;
    }
    const uses = (agent, ids) => (agent.resources || []).some((ref) => ids.has(String(ref).split('@')[0].replace(/^managed:/, '')));
    const current = new Set([resource.id]);
    return {
        current: agents.filter((agent) => uses(agent, current)),
        older: agents.filter((agent) => !uses(agent, current) && uses(agent, older)),
    };
};

const emptyDefinition = (kind, provider) => {
    if (kind === 'skill') return { type: provider === 'anthropic_managed_agents' ? 'anthropic' : 'custom', skill_id: '', version: '' };
    if (kind === 'collaborator') return { type: 'specialist', model: '', instructions: '' };
    return { type: provider === 'anthropic_managed_agents' ? 'anthropic_hosted' : 'openai_hosted' };
};

export function agentResourcesView() {
    Alpine.data('agentResources', (lockedKind = '') => ({
        lockedKind, state: 'initial', items: [], rows: [], agents: [], query: '', kind: lockedKind, status: '', orderby: null, dir: null,
        async init() {
            try {
                const [rows, agents] = await Promise.all([
                    api.get('/agents/resources').then((response) => response.data.data || []),
                    // Who uses what is a help, not a must: the list shows without it.
                    api.get('/agents').then((response) => response.data.data || []).catch(() => []),
                ]);
                this.rows = rows;
                this.agents = agents;
                // An edit publishes a successor: only the newest version of each resource is listed.
                const superseded = new Set(rows.map((resource) => resource.previous_version_id).filter(Boolean));
                this.items = rows.filter((resource) => ['skill', 'collaborator', 'environment'].includes(resource.kind) && !superseded.has(resource.id));
                this.state = this.items.length ? 'ready' : 'empty';
            } catch {
                this.state = 'error';
                toast.error(__('The resource list is unavailable.'));
            }
        },
        get filtered() {
            const query = this.query.trim().toLocaleLowerCase();
            const items = this.items.filter((item) => (!query || item.name.toLocaleLowerCase().includes(query) || this.kindLabel(item.kind).toLocaleLowerCase().includes(query))
                && (!this.lockedKind || item.kind === this.lockedKind)
                && (!this.kind || item.kind === this.kind)
                && (this.status === '' || String(item.status) === this.status));
            if (!this.orderby) return items;
            const direction = this.dir === 'desc' ? -1 : 1;
            return [...items].sort((left, right) => this.orderby === 'name'
                ? direction * left.name.localeCompare(right.name)
                : direction * (new Date(left.created_at) - new Date(right.created_at)));
        },
        get isFiltered() { return Boolean(this.query || this.kind || this.status || this.orderby); },
        // The shared filters bar shows a spinner while the list loads (as in the Agents list).
        get isLoading() { return this.state === 'initial'; },
        applyFilters(params) {
            this.query = params.query || '';
            this.kind = params.kind || '';
            this.status = params.status || '';
            const [orderby, dir] = (params.sort || '').split(':');
            this.orderby = orderby || null;
            this.dir = dir || null;
        },
        kindLabel(kind) { return ({ skill: __('Skill'), collaborator: __('Collaborator'), environment: __('Environment') })[kind] || kind; },
        kindIcon(kind) { return kindIcons[kind] || 'box'; },
        /** The engines it is published at, as short names. */
        engines(resource) { return resource.provider === 'all' ? ['Claude', 'OpenAI'] : [providers[resource.provider] || resource.provider]; },
        usage(resource) { return agentUsage(resource, this.rows, this.agents); },
        /** « Studio vidéo », « Studio vidéo +2 », or nothing: the list says who it would touch. */
        usageLabel(resource) {
            const { current, older } = this.usage(resource);
            const all = [...current, ...older];
            return all.length ? all[0].name + (all.length > 1 ? ` +${all.length - 1}` : '') : '';
        },
        /** Deleting a resource is confirmed; the server refuses while an Agent still uses it (26/09). */
        deleting: null, isDeleting: false,
        askDelete(item) { this.deleting = item; window.modal.open('agent-resource-delete-modal'); },
        async confirmDelete() {
            const item = this.deleting;
            if (!item || this.isDeleting) return;
            this.isDeleting = true;
            try {
                await api.delete(`/agents/resources/${item.id}`, { headers: { 'Idempotency-Key': crypto.randomUUID() } });
                this.items = this.items.filter(row => row.id !== item.id);
                if (!this.items.length) this.state = 'empty';
                window.modal.close(); this.deleting = null;
                toast.success(__(':name deleted.').replace(':name', item.name));
            } catch (error) {
                toast.error(error?.response?.data?.code === 'agent_resource_in_use'
                    ? __('An Agent still uses this resource: remove it from that Agent first.')
                    : __('This resource could not be deleted.'));
            } finally { this.isDeleting = false; }
        },
        /** Word, Excel, PowerPoint and PDF, as Anthropic publishes them; OpenAI offers none through its API. */
        importing: false,
        async importAnthropicSkills() {
            this.importing = true;
            try {
                const added = (await api.post('/agents/skills/anthropic', {})).data.data || [];
                this.items = [...added, ...this.items];
                if (this.items.length) this.state = 'ready';
                toast.success(added.length ? __(':count skills added.').replace(':count', added.length) : __('Claude’s document skills are already listed.'));
            } catch { toast.error(__('Claude’s skills could not be read. Check the Anthropic key, then try again.')); }
            finally { this.importing = false; }
        },
        providerLabel(provider) { return provider === 'all' ? __('Claude and OpenAI') : providers[provider] || provider; },
        async toggle(item) {
            const previous = item.status;
            item.status = item.status ? 0 : 1;
            try {
                const result = (await api.patch(`/agents/resources/${item.id}`, { status: item.status, revision: item.revision }, { headers: { 'Idempotency-Key': crypto.randomUUID() } })).data;
                Object.assign(item, result);
            } catch {
                item.status = previous;
                toast.error(__('Unable to edit this resource.'));
            }
        },
    }));

    Alpine.data('agentResource', (id = '', fixedKind = '') => ({
        id, fixedKind, state: 'initial', saving: false, catalogue: { models: [] }, skillFile: null,
        form: { name: '', kind: fixedKind || 'skill', provider: fixedKind === 'collaborator' ? 'anthropic_managed_agents' : 'openai_agents', description: '', status: 1, revision: null,
            definition: emptyDefinition(fixedKind || 'skill', fixedKind === 'collaborator' ? 'anthropic_managed_agents' : 'openai_agents') },
        rows: [], agents: [], created_at: null, previous_version_id: null,
        async init() {
            const [catalogueLoaded, resourceLoaded] = await Promise.all([this.loadCatalogue(), this.id ? this.loadResource() : Promise.resolve(true), this.loadSkills(),
                api.get('/agents').then((response) => { this.agents = response.data.data || []; }).catch(() => {})]);
            if (!catalogueLoaded || !resourceLoaded || this.state === 'error') { this.state = 'error'; return; }
            this.state = 'ready';
        },
        async loadCatalogue() {
            try { this.catalogue = (await api.get('/agents/catalogue')).data; return true; }
            catch { toast.error(__('Models are unavailable.')); return false; }
        },
        async loadResource() {
            try {
                const row = (await api.get(`/agents/resources/${this.id}`)).data;
                this.form = {
                    ...this.form,
                    ...row.payload,
                    status: row.status === 'published' ? 1 : 0,
                    revision: row.revision,
                    definition: { ...row.payload.definition },
                };
                this.created_at = row.created_at || null;
                this.previous_version_id = row.previous_version_id || row.payload?.previous_version_id || null;
                return true;
            } catch {
                toast.error(__('This resource can’t be opened.'));
                return false;
            }
        },
        get detailsHeading() { return ({ skill: __('Skill'), collaborator: __('Collaborator'), environment: __('Environment') })[this.form.kind]; },
        get detailsDescription() {
            return ({
                skill: __('Enter the skill and its version so each agent uses the right variant.'),
                collaborator: __('Define the role the agent will be able to assign to this collaborator.'),
                environment: __('Choose the secure place where the agent will be able to work.'),
            })[this.form.kind];
        },
        get modelOptions() {
            // A conseiller may be any Claude model the key reaches, stronger than the qualified coordinators (t20).
            if (this.form.kind === 'collaborator' && this.form.definition.type === 'advisor' && (this.catalogue.advisor_models || []).length) return this.catalogue.advisor_models;
            return (this.catalogue.models || []).filter((model) => model.provider === this.form.provider);
        },
        /** The platform's skills a specialist can carry: their Claude reference, pinned (t20). */
        skillResources: [],
        async loadSkills() {
            try {
                const rows = (await api.get('/agents/resources')).data.data || [];
                this.rows = rows;
                const superseded = new Set(rows.map((resource) => resource.previous_version_id).filter(Boolean));
                this.skillResources = rows
                    .filter((resource) => resource.kind === 'skill' && resource.status && !superseded.has(resource.id))
                    .map((resource) => ({ id: resource.id, name: resource.name, description: resource.description,
                        ref: resource.provider === 'all' ? resource.definition?.targets?.anthropic_managed_agents : (resource.provider === 'anthropic_managed_agents' ? resource.definition : null) }))
                    .filter((skill) => skill.ref?.skill_id && skill.ref?.version);
            } catch { this.skillResources = []; }
        },
        hasSkill(skill) { return (this.form.definition.skills || []).some((ref) => ref.skill_id === skill.ref.skill_id && ref.version === skill.ref.version); },
        toggleSkill(skill) {
            const skills = (this.form.definition.skills || []).filter((ref) => ref.skill_id !== skill.ref.skill_id);
            this.form.definition.skills = this.hasSkill(skill) ? skills : [...skills, { type: skill.ref.type, skill_id: skill.ref.skill_id, version: skill.ref.version }];
        },
        /** A carried skill whose resource has a newer version, or was removed. */
        get staleSkills() {
            return (this.form.definition.skills || []).filter((ref) => !this.skillResources.some((skill) => skill.ref.skill_id === ref.skill_id && skill.ref.version === ref.version));
        },
        get environmentTypes() {
            return this.form.provider === 'anthropic_managed_agents'
                ? [{ value: 'anthropic_hosted', label: __('Hosted by Claude') }, { value: 'anthropic_self_hosted', label: __('Self-hosted worker') }]
                : [{ value: 'openai_hosted', label: __('Hosted by OpenAI') }];
        },
        /** Skills are uploaded as a ZIP and published at both engines; name and description come from SKILL.md. */
        get uploadsSkill() { return this.form.kind === 'skill' && (!this.id || this.form.provider === 'all'); },
        skillTargets() { return Object.entries(this.form.definition.targets || {}).map(([provider, target]) => ({ provider: providers[provider] || provider, ...target })); },
        kindIcon(kind) { return kindIcons[kind] || 'box'; },
        /** The Agents that use this resource, on this version or an older one. */
        get usage() { return this.id ? agentUsage({ id: this.id, previous_version_id: this.previous_version_id }, this.rows, this.agents) : { current: [], older: [] }; },
        chooseSkill(file) {
            this.skillFile = null;
            if (!file) return;
            if (!file.name.toLowerCase().endsWith('.zip') || file.size > 20 * 1024 * 1024) { toast.error(__('Choose a ZIP file of 20 MB or less.')); return; }
            this.skillFile = file;
        },
        clearSkill() {
            this.skillFile = null;
            if (this.$refs.skillArchive) this.$refs.skillArchive.value = '';
        },
        /** « 2,3 Mo » in the page's language. */
        fileSize(bytes) {
            const units = ['B', 'kB', 'MB'];
            let size = bytes, unit = 0;
            while (size >= 1024 && unit < units.length - 1) { size /= 1024; unit++; }
            return new Intl.NumberFormat(document.documentElement.lang || undefined, { maximumFractionDigits: unit ? 1 : 0 }).format(size) + ' ' + __(units[unit]);
        },
        /** On a published skill, on or off at once: there is nothing else to save on its page. */
        async toggleStatus() {
            const previous = this.form.status;
            this.form.status = previous ? 0 : 1;
            try {
                const result = (await api.patch(`/agents/resources/${this.id}`, { status: this.form.status, revision: this.form.revision }, { headers: { 'Idempotency-Key': crypto.randomUUID() } })).data;
                this.form.revision = result.revision ?? this.form.revision;
                toast.success(this.form.status ? __('Offered to Agents again.') : __('No longer offered to Agents.'));
            } catch {
                this.form.status = previous;
                toast.error(__('Unable to edit this resource.'));
            }
        },
        async uploadSkill() {
            this.saving = true;
            try {
                const data = await new Promise((resolve, reject) => { const reader = new FileReader(); reader.onload = () => resolve(String(reader.result).split(',')[1]); reader.onerror = reject; reader.readAsDataURL(this.skillFile); });
                this.skillKey ||= crypto.randomUUID();
                const skill = (await api.post('/agents/skills/upload', { data, resource_id: this.id || null, revision: this.form.revision }, { headers: { 'Idempotency-Key': this.skillKey } })).data;
                this.skillKey = null;
                const refused = Object.keys(skill.failures || {}).map((provider) => providers[provider] || provider);
                if (refused.length) toast.error(__('Published, except at: :engines. Upload the file again to retry.').replace(':engines', refused.join(', ')));
                else toast.success(this.id ? __('New version published at Claude and OpenAI.') : __('Skill published at Claude and OpenAI.'));
                window.location.href = `/admin/agents/resources/${skill.id}`;
            } catch (error) {
                const code = error?.response?.data?.code || '';
                toast.error(({
                    invalid_skill_archive: __('This file is not a ZIP archive of 20 MB or less.'),
                    skill_archive_needs_one_folder_with_skill_md: __('The ZIP must hold one folder with a SKILL.md file at its root.'),
                    skill_archive_file_limit: __('The ZIP holds too many files: 500 at most.'),
                    skill_archive_too_large: __('Once unzipped, the skill weighs more than 25 MB.'),
                    skill_front_matter_missing: __('SKILL.md must start with a front matter giving its name and description.'),
                    skill_name_invalid: __('The skill name in SKILL.md must be in lowercase letters, digits and dashes.'),
                    skill_description_invalid: __('SKILL.md must give a description of 1,000 characters or less.'),
                    skill_name_changed: __('A new version must keep the same name in SKILL.md.'),
                    skill_upload_failed: __('Neither Claude nor OpenAI accepted this skill. Check the engine keys, then try again.'),
                })[code] || __('The skill could not be published. Check the file, then try again.'));
            } finally { this.saving = false; }
        },
        get valid() {
            if (this.uploadsSkill) return Boolean(this.skillFile);
            if (!this.form.name.trim()) return false;
            if (this.form.kind === 'skill') return Boolean(this.form.definition.skill_id?.trim() && this.form.definition.version?.trim());
            if (this.form.kind === 'collaborator') return this.form.definition.type === 'self' || Boolean(this.form.definition.model);
            return Boolean(this.form.definition.type);
        },
        resetDefinition() {
            // OpenAI's sub-agents are copies of the Agent: a collaborator is always Claude's.
            if (this.form.kind === 'collaborator') this.form.provider = 'anthropic_managed_agents';
            this.form.definition = emptyDefinition(this.form.kind, this.form.provider);
        },
        normalizeCollaborator() {
            if (this.form.definition.type === 'self') delete this.form.definition.model;
            else this.form.definition.model ||= '';
            if (this.form.definition.type !== 'specialist') { delete this.form.definition.instructions; delete this.form.definition.skills; delete this.form.definition.tools; }
            else this.form.definition.instructions ||= '';
            // A model chosen for another role may not suit this one.
            if (this.form.definition.model && !this.modelOptions.some((model) => model.id === this.form.definition.model)) this.form.definition.model = '';
        },
        normalizeEnvironment() {
            if (this.form.definition.type !== 'anthropic_self_hosted') delete this.form.definition.worker_image;
            else this.form.definition.worker_image ||= '';
        },
        payload() {
            // Keep fields the simplified form does not expose.  In particular,
            // a collaborator can already carry reviewed tools and skills, and
            // a resource can be limited to selected workspaces.
            return { ...this.form, definition: { ...this.form.definition }, workspace_ids: [...(this.form.workspace_ids || [])] };
        },
        async save() {
            if (!this.valid) { toast.error(__('Fill in the required information.')); return; }
            if (this.uploadsSkill) { await this.uploadSkill(); return; }
            this.saving = true;
            try {
                const options = { headers: { 'Idempotency-Key': crypto.randomUUID() } };
                const response = this.id
                    ? await api.patch(`/agents/resources/${this.id}`, this.payload(), options)
                    : await api.post('/agents/resources', this.payload(), options);
                toast.success(this.id ? __('Resource updated.') : __('Resource created.'));
                window.location.href = `/admin/agents/resources/${response.data.id}`;
            } catch (error) {
                const code = error?.response?.data?.code;
                toast.error(code === 'agent_resource_changed' ? __('This resource was changed elsewhere. Reload the page.') : __('Unable to save this resource.'));
            } finally {
                this.saving = false;
            }
        },
    }));
}
