'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';

/**
 * The models of the platform: those added (Claude, and what came from
 * OpenRouter), and the whole catalog of OpenRouter to search and add from.
 */
export function aiModelsView() {
    Alpine.data('aiModels', () => ({
        tab: 'added',
        models: [],
        plans: [],
        editing: null,
        catalog: [],
        total: 0,
        fetchedAt: null,
        query: '',
        type: '',
        offset: 0,
        loading: false,
        refreshing: false,
        efforts: ['none', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max'],

        init() {
            this.load();
            api.get('/plans', { limit: 250 }).then((r) => { this.plans = r.data.data; }).catch(() => {});
        },

        async load() {
            const response = await api.get('/ai-models');
            this.models = response.data.data;
        },

        async search(offset = 0) {
            this.loading = true;
            this.offset = offset;
            try {
                const response = await api.get('/ai-models/catalog', { q: this.query, type: this.type, offset, limit: 50 });
                this.catalog = response.data.data;
                this.total = response.data.total;
                this.fetchedAt = response.data.fetched_at;
            } catch (e) {
                toast.error(e?.response?.data?.message || __('The catalog of OpenRouter cannot be reached.'));
            } finally {
                this.loading = false;
            }
        },

        async refresh() {
            this.refreshing = true;
            try {
                const response = await api.post('/ai-models/catalog?' + new URLSearchParams({ q: this.query, type: this.type }));
                this.catalog = response.data.data;
                this.total = response.data.total;
                this.fetchedAt = response.data.fetched_at;
                await this.load();
                toast.success(__('Catalog read again from OpenRouter.'));
            } catch (e) {
                toast.error(e?.response?.data?.message || __('The catalog of OpenRouter cannot be reached.'));
            } finally {
                this.refreshing = false;
            }
        },

        async add(entry) {
            try {
                const response = await api.post('/ai-models', { id: entry.id });
                entry.added = response.data.id;
                await this.load();
                toast.success(__('Model added.'));
            } catch (e) {
                toast.error(e?.response?.data?.message || __('The model could not be added.'));
            }
        },

        edit(model) {
            this.editing = JSON.parse(JSON.stringify(model));
            // Every plan, or the few checked.
            this.editing.everyPlan = model.plans === null;
            this.editing.plans = model.plans || [];
        },

        async save() {
            const m = this.editing;
            try {
                await api.patch(`/ai-models/${m.id}`, {
                    label: m.label,
                    description: m.description || '',
                    enabled: m.enabled,
                    efforts: m.efforts,
                    default_effort: m.default_effort,
                    position: Number(m.position) || 0,
                    plans: m.everyPlan ? null : m.plans,
                });
                this.editing = null;
                await this.load();
                toast.success(__('Model saved.'));
            } catch (e) {
                toast.error(e?.response?.data?.message || __('The model could not be saved.'));
            }
        },

        async remove(model) {
            if (!window.confirm(__('Remove this model? The plans that offer it stop offering it.'))) {
                return;
            }
            await api.delete(`/ai-models/${model.id}`);
            this.editing = null;
            await this.load();
        },

        async toggle(model) {
            await api.patch(`/ai-models/${model.id}`, { enabled: !model.enabled });
            await this.load();
        },

        /** Every plan, or the titles of the few that offer it. */
        planNames(model) {
            if (model.plans === null) {
                return __('Every plan');
            }
            const titles = this.plans.filter((p) => model.plans.includes(p.id)).map((p) => p.title);
            return titles.length ? titles.join(', ') : __('None');
        },

        typeLabel(type) {
            return {
                llm: __('Text'),
                image: __('Image'),
                embedding: 'Embedding',
                speech: __('Voice'),
                transcription: __('Transcription'),
                video: __('Video'),
                rerank: 'Rerank',
            }[type] || __('Other');
        },

        /** From the lightest effort to the deepest, whatever order OpenRouter gives. */
        ordered(efforts) {
            return this.efforts.filter((e) => (efforts || []).includes(e));
        },

        /** A price of OpenRouter is per token: shown per million. */
        price(value) {
            const n = Number(value) * 1_000_000;
            if (!n) {
                return '—';
            }
            return n < 0.01 ? '< 0,01 $' : `${n.toLocaleString('fr-FR', { maximumFractionDigits: 2 })} $`;
        },
    }));
}
