'use strict';

import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';
import { IMAGE_COUNT_KEYS } from './image-outputs';
import { describeModelParam, paramOptions, paramValueLabel } from './model-params';

/** The most creations one click may start: 8 runs × 2 formats. */
export const BATCH_MAX = 16;

/** How many times the prompt can be run in one go. */
export const BATCH_TIMES = [1, 2, 4, 8];

/**
 * A batch: the same prompt run several times, in one or several formats, each
 * run an ordinary creation (one request each, so the server bills and checks
 * every one as it always did). Spread into the Image, Video and Music studios
 * next to modelParamBindings().
 *
 * The format chosen first stays in `params`, so a single run sends exactly
 * what it sent before; the other formats only live here.
 */
export function studioBatchBindings() {
    return {
        batchTimes: 1,
        batchFormats: [],

        // A host that launches on its own (the chat's Studio mode, a film's
        // shot) turns it off: one prompt, one creation, the model's own count.
        batchOffered: true,

        /** The model's format field (aspect ratio or size), if it has one. */
        formatField() {
            return (this.paramsList || []).find(field => (
                ['ratio', 'size'].includes(describeModelParam(field).control)
                && paramOptions(field).length > 0
            )) || null;
        },

        isFormatField(field) {
            return this.batchOffered && !!field && this.formatField()?.key === field.key;
        },

        /** The formats chosen, the one in `params` first; none = the model decides. */
        chosenFormats() {
            const field = this.formatField();
            const current = field ? this.params?.[field.key] : undefined;

            if (current === undefined || current === null || current === '') {
                return [];
            }

            // Another model may not offer every format kept from the last one.
            const offered = paramOptions(field).map(option => option.value);
            const kept = this.batchFormats.filter(value => offered.some(item => item == value));

            return kept.length > 1 && kept.some(value => value == current) ? kept : [current];
        },

        /** Add or take away one format; « auto » never mixes with the others. */
        toggleFormat(field, value) {
            const chosen = this.chosenFormats();
            let next = chosen.some(item => item == value)
                ? chosen.filter(item => item != value)
                : [...chosen, value];

            if (value === 'auto' || chosen.includes('auto')) {
                next = chosen.some(item => item == value) ? [] : [value];
            }

            if (next.length * this.batchTimes > BATCH_MAX) {
                toast.show(__('At most :count creations at a time.', { ':count': BATCH_MAX }), 'ti ti-stack-2');
                return;
            }

            this.batchFormats = next;

            if (next.length) {
                this.params[field.key] = next[0];
            } else {
                delete this.params[field.key];
            }
        },

        /** What the format chip reads: « 1:1, 9:16 », then « +2 » beyond two. */
        formatsLabel(field) {
            const labels = this.chosenFormats().map(value => paramValueLabel(field, value));

            return labels.length > 2
                ? `${labels.slice(0, 2).join(', ')} +${labels.length - 2}`
                : labels.join(', ');
        },

        batchTimesAllowed(times) {
            return times * Math.max(1, this.chosenFormats().length) <= BATCH_MAX;
        },

        /** How many creations one click starts. */
        batchSize() {
            if (!this.batchOffered) {
                return 1;
            }

            return this.batchTimes * Math.max(1, this.chosenFormats().length);
        },

        /** The params each run overrides, in launch order. */
        batchRuns() {
            if (!this.batchOffered) {
                return [{}];
            }

            const field = this.formatField();
            const formats = this.chosenFormats();
            const shapes = field && formats.length > 1
                ? formats.map(value => ({ [field.key]: value }))
                : [{}];

            return Array.from({ length: this.batchTimes }, () => shapes).flat();
        },

        /**
         * Why the batch cannot start: the workspace has fewer credits than it
         * costs. Empty when it can, or when the workspace has no limit.
         */
        creditShortfall() {
            const left = this.$store?.workspace?.total_credit_count;

            // One run is the server's to refuse, as it always was.
            if (this.batchSize() <= 1) {
                return '';
            }

            const total = Number(this.generationEstimate?.() || 0);

            if (left === null || left === undefined || total <= Number(left)) {
                return '';
            }

            return __('Not enough credits: :total needed, :left left.', {
                ':total': Math.ceil(total).toLocaleString(),
                ':left': Math.max(0, Math.floor(Number(left))).toLocaleString(),
            });
        },

        /**
         * Send the request once per run and resolve with every result, in
         * order. Runs go one after the other, so a refusal (credits ran out
         * meanwhile) stops the rest instead of failing them all at once.
         */
        async postBatch(url, body, options = {}) {
            // One mark shared by the batch's creations, kept with their settings:
            // the Créations tab shows them on one row (creationRows()). Never sent
            // to a provider, which only reads the model's own settings.
            const mark = this.batchSize() > 1 ? batchMark() : null;
            const runs = this.batchRuns().map(run => (mark ? { ...run, batch: mark } : run));
            const results = [];

            // Enter skips the send button: the same refusal, before anything starts.
            const shortfall = this.creditShortfall();
            if (shortfall) {
                toast.error(shortfall);
                throw new Error(shortfall);
            }

            for (const run of runs) {
                try {
                    const response = await api.post(url, batchBody(body, run, this), options);
                    results.push(await response.json());
                } catch (error) {
                    if (!results.length) {
                        throw error;
                    }
                    break;
                }

                // ponytail: the balance read at page load, lowered locally by
                // each reservation; the server stays the judge.
                const workspace = this.$store?.workspace;
                if (workspace && typeof workspace.total_credit_count === 'number') {
                    workspace.total_credit_count -= this.runEstimate({ ...this.params, ...run });
                }
            }

            if (runs.length > 1) {
                toast.show(results.length === runs.length
                    ? __(':count creations started.', { ':count': runs.length })
                    : __(':done of :count creations started.', { ':done': results.length, ':count': runs.length }),
                'ti ti-stack-2');
            }

            return results;
        },

        /**
         * A batch's results, in launch order. The page stays where it is: the
         * Créations tab opens with the batch on one row, rather than the first
         * result alone. A page hosting the box takes each one, as it asks.
         */
        showBatch(items) {
            items.forEach(item => this.$store?.recents?.add(item));

            if (typeof this.onGenerated === 'function') {
                items.forEach(item => this.onGenerated(item));
                return;
            }

            if (this.activeTab !== 'creations') {
                this.selectTab('creations');
            }

            [...items].reverse().forEach(item => this.upsertCreation(item));
            this.followCreations();
        },
    };
}

/** A batch's mark: random, short, unique enough within one person's feed. */
function batchMark() {
    return globalThis.crypto?.randomUUID?.() || `${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

/**
 * One run's request: the shared body with this run's format, without the
 * model's own image count (a batch is the count now).
 */
export function batchBody(body, run, component) {
    const serialize = value => (typeof component?.serializeParamValue === 'function'
        ? component.serializeParamValue(value)
        : value);

    if (!(body instanceof FormData)) {
        const copy = { ...body, ...run };
        IMAGE_COUNT_KEYS.forEach(key => delete copy[key]);
        return copy;
    }

    const copy = new FormData();
    for (const [key, value] of body.entries()) {
        if (!(key in run) && !IMAGE_COUNT_KEYS.includes(key)) {
            copy.append(key, value);
        }
    }

    for (const [key, value] of Object.entries(run)) {
        copy.append(key, serialize(value));
    }

    return copy;
}
