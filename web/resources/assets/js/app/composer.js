'use strict';

import { toolTemplates } from './templates.js';
import { takeStudioPrompt } from './studio-handoff.js';
import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { pins } from '../base/pin';
import { __ } from '../base/translate';
import { onBrainstormApply } from './brainstorm';
import { lastUsed } from './last-used';
import { modelParamBindings } from './model-params';
import { studioBatchBindings } from './studio-batch';
import {
    activeModelConfig as workflowActiveModelConfig,
    adapterDisplayName as workflowAdapterDisplayName,
    adapterMatchesWorkflow as workflowAdapterMatches,
    workflowAdapters as visibleWorkflowAdapters,
    workflowCount as visibleWorkflowCount,
} from './model-workflows';

/**
 * Music, on V5's Imagine pattern: head bar, Details, Recents, the
 * composer at the foot with the model chip and the parameter chips, the
 * "models" and "options" modals, the delete modal.
 *
 * No template shelf and no prompt tools here: the snippets shared with Imagine
 * read the few template members below, which always say "no template".
 */
export function composerView() {
    // `embedded` (t24): the box inside another page (the edit editor), which takes no hand-over.
    Alpine.data('composer', (model, services = [], composition = null, { embedded = false } = {}) => ({
        ...modelParamBindings(),
        ...studioBatchBindings(),

        // Avatawork: the tab strip and the Créations feed. Music has no
        // templates, so the members below keep saying "no template".
        ...toolTemplates,

        isTemplateLocked() {
            return false;
        },
        allowsExtraPrompt() {
            return true;
        },

        adapters: [],
        adapter: null,
        query: '',
        workflow: 'audio.music',
        workflowTabs: [
            // Getters: the label is translated when shown, once the catalogue has loaded.
            { key: 'audio.music', get label() { return __('Music'); }, icon: 'ti-music' },
            { key: 'audio.sound-effect', get label() { return __('Sound effects'); }, icon: 'ti-wave-sine' },
            { key: 'all', get label() { return __('All'); }, icon: 'ti-layout-grid' },
        ],

        isProcessing: false,
        isDeleting: false,
        preview: null,
        form: true,

        prompt: null,
        negativePrompt: null,
        params: {},
        original: {},
        attachmentsExpanded: false,

        init() {
            // Avatawork: a prompt handed over by the head bar's studio menu,
            // applied once the rest of init() has set the composer up.
            const handedPrompt = embedded ? null : takeStudioPrompt();

            if (handedPrompt) {
                this.$nextTick(() => this.prompt = handedPrompt);
            }

            // The floating brainstorm panel hands its answer back by event.
            onBrainstormApply('prompt', (content) => {
                this.prompt = content;
                this.$nextTick(() => this.$refs.prompt?.focus());
            });

            services.forEach(service => {
                if (!service.is_available) {
                    return;
                }

                service.models.forEach(model => {
                    if (model.is_available) {
                        this.adapters.push(this.buildAdapter(service, model));
                    }
                });
            });

            this.workflow = this.defaultWorkflow();
            this.applyModel(this.findModel());

            this.initTemplates({ itemType: 'compositions', embedded });

            this.$watch('preview', (value) => {
                if (value) {
                    this.$store.recents?.upsert(value);
                }
            });

            if (composition) {
                this.select(composition);
            }
        },

        buildAdapter(service, model) {
            return {
                model: {
                    key: model.key,
                    name: model.name,
                    description: model.description || '',
                    icon: model.icon || null,
                    provider: model.provider || null,
                    config: model.config || {},
                    granted: Boolean(model.is_enabled),
                    estimation: model.estimation || 0,
                },
                pinned: pins.isPinned(model.key, 'model'),
            };
        },

        findAdapter(key) {
            return this.adapters.find(adapter => adapter.model.key === key) || null;
        },

        /** `?model=`, then the last one generated with, then the default. */
        findModel() {
            const candidates = [
                new URL(window.location.href).searchParams.get('model'),
                lastUsed.getLastUsed('composer.model'),
                model,
            ];

            for (const key of candidates) {
                const adapter = key ? this.findAdapter(key) : null;
                if (adapter && this.adapterMatchesWorkflow(adapter)) {
                    return adapter.model.key;
                }
            }

            return this.workflowAdapters()[0]?.model?.key || null;
        },

        /** Point the composer at a model, without remembering it (V5). */
        applyModel(key) {
            const adapter = this.findAdapter(key) || this.workflowAdapters()[0] || null;

            this.adapter = adapter;
            this.params = {};
            this.original = {};

            const config = this.activeModelConfig();
            for (const field of [...(config.params || []), ...(config.json_params || [])]) {
                if (field.default !== undefined) {
                    this.params[field.key] = field.default;
                    this.original[field.key] = field.default;
                }
            }

            this.refreshQuickParams();
        },

        reset() {
            this.params = JSON.parse(JSON.stringify(this.original));
            this.refreshQuickParams();
        },

        rememberModel() {
            if (this.adapter) {
                lastUsed.setLastUsed(this.adapter.model.key, 'composer.model');
            }
        },

        chooseAdapter(adapter) {
            this.applyModel(adapter.model.key);
            window.modal.close();
        },

        togglePin(adapter) {
            pins.toggle(adapter.model.key, 'model');
            adapter.pinned = !adapter.pinned;
        },

        search(query, adapter) {
            query = (query || '').trim().toLowerCase();

            return !query || [adapter.model.name, adapter.model.provider?.name, adapter.model.description]
                .some(value => typeof value === 'string' && value.toLowerCase().includes(query));
        },

        // ---- Tools: music or sound effects, which narrows the models.

        adapterMatchesWorkflow(adapter = this.adapter, workflow = this.workflow) {
            if (!adapter) {
                return false;
            }

            if (!workflow || workflow === 'all') {
                return true;
            }

            const declared = adapter.model.config?.product?.workflows;

            return workflowAdapterMatches(adapter, workflow, 'audio')
                || (Array.isArray(declared) && declared.length ? declared : ['audio.music']).includes(workflow);
        },

        workflowAdapters(workflow = this.workflow) {
            const visible = visibleWorkflowAdapters(this.adapters, workflow, 'audio')
                .filter(adapter => this.adapterMatchesWorkflow(adapter, workflow));

            return visible.length ? visible : this.adapters;
        },

        workflowCount(workflow) {
            if (workflow === 'all') {
                return this.adapters.length;
            }

            return Math.max(
                visibleWorkflowCount(this.adapters, workflow, 'audio'),
                this.adapters.filter(adapter => this.adapterMatchesWorkflow(adapter, workflow)).length
            );
        },

        visibleWorkflowTabs() {
            return this.workflowTabs.filter(tab => tab.key === 'all' || this.workflowCount(tab.key) > 0);
        },

        defaultWorkflow() {
            return this.workflowTabs.find(tab => tab.key !== 'all' && this.workflowCount(tab.key) > 0)?.key || 'all';
        },

        selectWorkflow(workflow) {
            this.workflow = workflow || 'all';

            if (!this.adapterMatchesWorkflow(this.adapter)) {
                this.applyModel(this.workflowAdapters()[0]?.model?.key);
            } else {
                this.refreshQuickParams();
            }

            this.$nextTick(() => this.$refs.prompt?.focus());
        },

        activeModelConfig(adapter = this.adapter, workflow = this.workflow) {
            return workflowActiveModelConfig(adapter, workflow, 'audio');
        },

        adapterDisplayName(adapter = this.adapter) {
            return workflowAdapterDisplayName(adapter, this.workflow, this.workflowTabs, 'audio');
        },

        // ---- Composer

        promptPlaceholder() {
            if (this.workflow === 'audio.sound-effect') {
                return __('Describe the sound, action or atmosphere to create...');
            }

            return this.isInstrumental()
                ? __('Describe the instrumental music to compose...')
                : __('Describe the music and include the lyrics...');
        },

        normalizeBoolean(value) {
            return value === true || value === 1 || value === '1' || value === 'true' || value === 'instrumental';
        },

        configuredParamKeys() {
            const config = this.activeModelConfig();

            return new Set([...(config.params || []), ...(config.json_params || [])].map(field => field.key));
        },

        /** Instrumental unless the model says otherwise or the user chose vocals. */
        isInstrumental() {
            if (this.params.instrumental !== undefined) {
                return this.normalizeBoolean(this.params.instrumental);
            }

            const fallback = this.activeModelConfig().default_instrumental;

            return fallback === undefined ? true : this.normalizeBoolean(fallback);
        },

        canSubmit() {
            return !this.isProcessing && !!(this.prompt || '').trim() && !!this.adapter?.model?.granted;
        },

        submitHint() {
            if (this.canSubmit() || this.isProcessing) return '';
            // The tool's own words (r18): it said « the music » on Sound effects too.
            return this.workflow === 'audio.sound-effect' ? __('Describe the sound effect to create') : __('Describe the music to compose');
        },

        enter(e) {
            if (e.key === 'Enter' && !e.shiftKey && this.canSubmit()) {
                e.preventDefault();
                this.submit();
            }
        },

        submit() {
            if (!this.canSubmit()) {
                return;
            }

            this.isProcessing = true;
            this.preview = null;

            const data = { ...this.params, prompt: this.prompt, model: this.adapter.model.key };
            const configured = this.configuredParamKeys();

            if (configured.has('instrumental')) {
                data.instrumental = this.isInstrumental();
            } else {
                delete data.instrumental;
            }

            if (!configured.has('style') || typeof data.style !== 'string' || data.style.trim() === '') {
                delete data.style;
            }

            // The Options' negative prompt, for a model without its own « Avoid » field (r18): it was never sent.
            if (!configured.has('negative_prompt') && typeof this.negativePrompt === 'string' && this.negativePrompt.trim() !== '') {
                data.negative_prompt = this.negativePrompt.trim();
            }

            this.rememberModel();

            this.postBatch('/ai/compositions', data, { errorHandler: false })
                .then(batches => {
                    const compositions = batches.flat();

                    // Every take joins Créations and the box keeps its prompt, as
                    // in Image and Video (27/10); a page hosting the box takes them.
                    this.showBatch(compositions);
                })
                .catch(error => {
                    toast.error(this.compositionErrorMessage(error));

                    // Hosted in another page, the address stays that page's.
                    if (embedded) {
                        return;
                    }

                    const url = new URL(window.location.href);
                    url.pathname = '/app/composer/';
                    window.history.pushState({}, '', url);
                })
                .finally(() => {
                    this.isProcessing = false;
                });
        },

        compositionErrorMessage(error) {
            const message = this.extractErrorMessage(error?.response?.data?.message || error?.message || '').trim();
            const lower = message.toLowerCase();

            if (
                lower.includes('content_policy_violation')
                || lower.includes('content checker')
                || lower.includes('safety check')
                || lower.includes('flagged by a content')
                || lower.includes('refusée par le contrôle')
            ) {
                return __('This prompt was rejected by the model’s safety check. Avoid real artist names, copyrighted lyrics or requests for direct imitation; describe the genre, era, instruments and mood instead.');
            }

            if (lower.includes('did not return a usable audio file')) {
                return __('The model didn’t return a usable audio file. Try a simpler prompt or pick another audio model.');
            }

            return message || __('Couldn’t generate this composition right now. Try rephrasing the prompt or choosing another audio model.');
        },

        /** The provider's message, from a string, JSON text or a nested object. */
        extractErrorMessage(value) {
            if (!value) {
                return '';
            }

            if (typeof value === 'string') {
                const trimmed = value.trim();

                if (!trimmed.startsWith('{') && !trimmed.startsWith('[')) {
                    return trimmed;
                }

                try {
                    return this.extractErrorMessage(JSON.parse(trimmed));
                } catch {
                    return trimmed;
                }
            }

            if (Array.isArray(value)) {
                return value.map(item => this.extractErrorMessage(item)).filter(Boolean).join('\n');
            }

            if (typeof value === 'object') {
                const text = this.extractErrorMessage(value.msg || value.message || value.error || value.detail || value.status);
                const suggestion = value.extra_info?.prompt_suggestion;

                return suggestion ? `${text} Suggestion: ${suggestion}` : text;
            }

            return String(value);
        },

        // ---- The open composition

        select(item) {
            // An open tab covers the content column.
            this.closeTab();

            this.preview = item;
            this.form = false;

            const url = new URL(window.location.href);
            url.pathname = '/app/composer/' + item.id;
            window.history.pushState({}, '', url);
        },

        save(item) {
            api.post(`/library/compositions/${item.id}`, { title: item.title })
                .then(response => this.$store.recents?.upsert(response.data));
        },

        remove(item) {
            this.isDeleting = true;

            api.delete(`/library/compositions/${item.id}`)
                .then(() => {
                    this.preview = null;
                    this.form = true;
                    window.modal.close();

                    toast.show(__('Track deleted.'), 'ti ti-trash');
                    this.$store.recents?.remove(item.id);

                    const url = new URL(window.location.href);
                    url.pathname = '/app/composer/';
                    window.history.pushState({}, '', url);
                })
                .finally(() => {
                    this.isDeleting = false;
                });
        },

        actionNew() {
            this.prompt = null;
            this.preview = null;
            this.form = true;
            this.reset();

            const url = new URL(window.location.href);
            url.pathname = '/app/composer/';
            window.history.pushState({}, '', url);

            this.$nextTick(() => this.$refs.prompt?.focus());
        },

        /** The same prompt, model and settings, ready to run again (V5 Remix). */
        actionRemix() {
            const params = { ...(this.preview?.params || {}) };
            const prompt = params.prompt || null;
            delete params.prompt;

            this.applyModel(this.preview?.model);
            this.prompt = prompt;
            this.form = true;
            this.$nextTick(() => {
                this.params = { ...this.params, ...params };
            });

            const url = new URL(window.location.href);
            url.pathname = '/app/composer/';
            window.history.pushState({}, '', url);

            this.$nextTick(() => this.$refs.prompt?.focus());
        },
    }));
}
