'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { listResources } from './helpers';

import { __ } from '../base/translate';

export function planView() {
    Alpine.data('plan', (currency, plan = null, isDuplicate = false) => ({
        tab: 'overview',
        isDuplicate: isDuplicate,
        plan: plan || {},
        currency: currency,
        model: {
            billing_cycle: 'monthly',
            config: {
                writer: {},
                video: {},
                visual_studio: {
                    is_enabled: true
                },
                imagine: {},
                styles: {
                    is_enabled: true,
                    custom_styles_limit: null,
                    workspace_styles_enabled: true
                },
                transcriber: {},
                voiceover: {
                    clone_cap: null
                },
                chat: {
                    custom_assistants_cap: null
                },
                coach: {
                    is_enabled: true,
                    monthly_cost_cap: null
                },
                routines: {
                    max_active: 10,
                    max_runs_per_day: 50
                },
                watch: {
                    is_enabled: false,
                    active_watch_cap: 10000,
                    monthly_provider_credit_cap: null,
                    max_sources_per_run: 100
                },
                memory: {
                    max_memories_per_user: 200,
                    auto_save_enabled: false
                },
                voice_isolator: {},
                classifier: {},
                composer: {},
                models: null,
                tools: {},
                connectors: {
                    catalogue: null,
                    custom_cap: null,
                },
                assistants: null,
                presets: null,
                extensions: {},
            },
            update_snapshots: false,
        },
        isProcessing: false,

        init() {
            if (this.isDuplicate) {
                this.applyDuplicate();
            } else {
                this.setModel({ ...this.plan });
            }
            this.watch();
        },

        applyDuplicate() {
            const data = JSON.parse(JSON.stringify(this.plan));

            delete data.id;
            delete data.created_at;
            delete data.updated_at;

            if (data.billing_cycle === 'monthly') {
                data.billing_cycle = 'yearly';
            } else if (data.billing_cycle === 'yearly') {
                data.billing_cycle = 'monthly';
            }

            data.status = 0;

            this.setModel(data);
        },

        setModel(model) {
            // Preserve current extensions before merging
            const currentExtensions = this.model.config?.extensions || {};

            this.model = { ...this.model, ...model };
            this.model.price = (model.price / Math.pow(10, currency.fraction_digits)).toFixed(currency.fraction_digits);
            this.model.status = parseInt(model.status) || 0;
            this.model.is_featured = model.is_featured == 1;

            if (this.model.config.models != null && Object.keys(this.model.config.models).length === 0) {
                this.model.config.models = {};
            }

            // Plans saved before connectors existed come without the block.
            this.model.config.connectors = {
                catalogue: null,
                custom_cap: null,
                ...(this.model.config.connectors || {}),
            };

            // Ensure extensions is an object and merge with current extensions
            const responseExtensions = Array.isArray(this.model.config.extensions) ? {} : (this.model.config.extensions || {});
            this.model.config.extensions = { ...currentExtensions, ...responseExtensions };

            const event = new Event("input", { bubbles: true });
            this.$refs.price.dispatchEvent(event);
        },

        watch() {
            this.$watch(
                `model.credit_count`,
                (value) => {
                    this.model.credit_count = value < 0 || value === null || value.toString().trim() === "" ? null : value;
                }
            );

            this.$watch(
                `model.member_cap`,
                (value) => {
                    this.model.member_cap = value < 0 || value === null || value.toString().trim() === "" ? null : value;
                }
            );

            this.$watch(
                `model.config.voiceover.clone_cap`,
                (value) => {
                    this.model.config.voiceover.clone_cap = value < 0 || value === null || value.toString().trim() === "" ? null : value;
                }
            );

            this.$watch(
                `model.config.connectors.custom_cap`,
                (value) => {
                    this.model.config.connectors.custom_cap = value < 0 || value === null || value.toString().trim() === "" ? null : value;
                }
            );

            this.$watch(
                `model.config.chat.custom_assistants_cap`,
                (value) => {
                    this.model.config.chat.custom_assistants_cap = value < 0 || value === null || value.toString().trim() === "" ? null : value;
                }
            );

            this.$watch(
                `model.config.coach.monthly_cost_cap`,
                (value) => {
                    this.model.config.coach.monthly_cost_cap = value < 0 || value === null || value.toString().trim() === "" ? null : value;
                }
            );

            // An empty Veille provider cap means unlimited, exactly like the
            // Coach budget cap above.
            this.$watch(
                `model.config.watch.monthly_provider_credit_cap`,
                (value) => {
                    this.model.config.watch.monthly_provider_credit_cap = value < 0 || value === null || value.toString().trim() === "" ? null : value;
                }
            );
        },

        submit() {
            if (this.isProcessing) {
                return;
            }

            let data = { ...this.model }

            data.is_featured = data.is_featured ? 1 : 0;
            data.price = (data.price.replaceAll(' ', '') * Math.pow(10, currency.fraction_digits)).toFixed(0);

            this.isProcessing = true;
            this.plan.id && !this.isDuplicate ? this.update(data) : this.create(data);
        },

        update(data) {
            api.patch(`/plans/${this.plan.id}`, data)
                .then(response => {
                    this.plan = response.data;
                    this.setModel({ ...this.plan });

                    this.isProcessing = false;

                    toast.success(__('Plan has been updated successfully!'));
                })
                .catch(error => this.isProcessing = false);
        },

        create(data) {
            api.post('/plans', data)
                .then(response => {
                    toast.defer(__('Plan has been created successfully!'));
                    window.location = `/admin/plans/`;
                })
                .catch(error => this.isProcessing = false);
        },

        assistants: null,
        async fetchAssistants() {
            if (this.assistants == null) {
                this.assistants = await listResources('/assistants', { scope: 'system' });
            }

            return this.assistants;
        },

        connectors: null,
        async fetchConnectors() {
            if (this.connectors == null) {
                this.connectors = await listResources('/connectors', { scope: 'catalogue' });
            }
        },

        presets: null,
        async fetchPresets() {
            if (this.presets == null) {
                this.presets = await listResources('/presets');
            }
        },

        // The whitelist is one flat list of ids -- a preset is a preset,
        // whatever tool it serves -- but with Writer prompts and image/video
        // templates sharing it, picking through them ungrouped is unworkable.
        presetType: 'all',

        get filteredPresets() {
            if (this.presets == null) {
                return [];
            }

            if (this.presetType === 'all') {
                return this.presets;
            }

            return this.presets.filter(p => p.type === this.presetType);
        },

        countPresetsOfType(type) {
            if (this.presets == null) {
                return 0;
            }

            return type === 'all'
                ? this.presets.length
                : this.presets.filter(p => p.type === type).length;
        }
    }))
}
