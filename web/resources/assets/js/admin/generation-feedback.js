'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';

export function generationFeedbackView() {
    Alpine.data('generationFeedback', () => ({
        rows: [],
        admins: [],
        summary: { new: 0, in_review: 0, resolved: 0, dismissed: 0 },
        total: 0,
        loading: false,
        filters: { status: '', sentiment: '', query: '' },

        init() {
            this.loadAdmins();
            this.load();
            this.$watch('filters.status', () => this.load());
            this.$watch('filters.sentiment', () => this.load());
        },

        load() {
            this.loading = true;
            api.get('/generation-feedback/', {
                status: this.filters.status,
                sentiment: this.filters.sentiment,
                query: this.filters.query,
                limit: 100,
            }).then((response) => {
                this.rows = response.data.data || [];
                this.total = Number(response.data.total || 0);
                this.summary = { ...this.summary, ...(response.data.summary || {}) };
            }).finally(() => {
                this.loading = false;
            });
        },

        loadAdmins() {
            api.get('/users/', { role: 1, limit: 100 })
                .then((response) => {
                    this.admins = response.data.data || [];
                });
        },

        save(row) {
            row.saving = true;
            api.patch(`/generation-feedback/${row.id}`, {
                status: row.status,
                assignee_id: row.assignee?.id || null,
            }).then((response) => {
                Object.assign(row, response.data);
                toast.success(__('Feedback updated.'));
                this.load();
            }).finally(() => {
                row.saving = false;
            });
        },

        setAssignee(row, id) {
            row.assignee = this.admins.find((admin) => admin.id === id) || null;
            this.save(row);
        },

        categoryLabel(category) {
            return ({
                result_quality: __('Result quality'),
                prompt_adherence: __("Prompt adherence"),
                visual_artifact: __('Visual artifact'),
                audio_quality: __('Audio quality'),
                safety: __('Safety'),
                performance: __('Performance'),
                other: __('Other'),
            })[category] || category;
        },

        statusLabel(status) {
            return ({
                new: __('New'),
                in_review: __('In progress'),
                resolved: __('Resolved'),
                dismissed: __('Dismissed'),
            })[status] || status;
        },
    }));
}
