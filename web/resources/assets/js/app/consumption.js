'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { __ } from '../base/translate';

/** What each kind of entry is called and drawn with (t29). */
const KINDS = {
    conversation: ['ti-messages', () => __('Conversations')],
    agent: ['ti-robot', () => __('Agent works')],
    routine: ['ti-repeat', () => __('Routines')],
    image: ['ti-photo', () => __('Images')],
    video: ['ti-movie', () => __('Videos')],
    composition: ['ti-music', () => __('Music')],
    speech: ['ti-microphone', () => __('Voice-overs')],
    transcription: ['ti-file-text', () => __('Transcriptions')],
};

/**
 * Where the credits went, for a folder or the workspace (t29): the period's total, the trash, the kinds, the members
 * and the costliest entries. The same report on both pages; the workspace adds what no element accounts for.
 */
export function consumptionView() {
    Alpine.data('consumptionReport', (url) => ({
        period: 'month',
        url,
        report: null,
        loading: true,
        failed: false,

        init() {
            this.load();
        },

        async load() {
            this.loading = true;
            this.failed = false;
            try {
                const response = await api.get(url, { period: this.period });
                this.report = response.data;
            } catch {
                this.failed = true;
            } finally {
                this.loading = false;
            }
        },

        choose(period) {
            if (period === this.period || this.loading) return;
            this.period = period;
            this.load();
        },

        /** The period's entries as a file (t29 lot 4); the API falls back on the current workspace without its header. */
        csvHref() {
            return `/api${this.url}?period=${this.period}&format=csv`;
        },

        icon(kind) {
            return KINDS[kind]?.[0] || 'ti-coins';
        },

        label(kind) {
            return KINDS[kind]?.[1]() || kind;
        },

        /** Credits as the page writes numbers: no decimals past a hundred, one below. */
        credits(value) {
            const amount = Number(value) || 0;
            return amount.toLocaleString(document.documentElement.lang || undefined, { maximumFractionDigits: amount >= 100 ? 0 : 1 });
        },

        /** A row's share of the largest row, for its bar. */
        share(value, rows) {
            const max = Math.max(...(rows || []).map((row) => Number(row.credits) || 0), 0);
            return max > 0 ? Math.max(2, Math.round((Number(value) || 0) * 100 / max)) : 0;
        },

        date(timestamp) {
            return timestamp ? new Date(timestamp * 1000).toLocaleDateString(document.documentElement.lang || undefined, { day: 'numeric', month: 'short' }) : '';
        },
    }));
}
