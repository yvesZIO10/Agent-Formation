'use strict';

import Alpine from 'alpinejs';
import api from './api.js';
import { toast } from '../base/toast';
import { __ } from '../base/translate';

let busy = false;

/** One montage takes 30 creations at most (CreateMontageRequestHandler::MAX_ITEMS). */
const MAX = 30;
const KEY = 'avatawork.montagePick';

/**
 * « Monter en vidéo » (t27): the creations given, in this order, become an edit that opens in the
 * montage editor at once. One at a time: a second click while the first is on its way does nothing.
 *
 * @param {string[]} ids library items (images, videos, a voice-over, a music)
 * @returns {Promise<void>}
 */
export function montageFrom(ids) {
    const items = [...new Set((ids || []).filter((id) => typeof id === 'string' && id))];
    if (busy || !items.length) return Promise.resolve();
    busy = true;
    toast.show(__('Preparing the montage…'), 'ti ti-movie');

    return api.post('/missions/montages', { items }, { errorHandler: false })
        .then((response) => {
            Alpine.store('montagePick')?.clear();
            window.location.href = response.data.edit_url;
        })
        .catch((error) => { toast.error(error?.response?.data?.message || __('The montage could not be opened. Try again in a moment.')); })
        .finally(() => { busy = false; });
}

/**
 * Several creations picked in the order of the clicks (t27 lot 3), numbered on their tiles. Kept for
 * the browser tab, so images picked on one Library page and videos on another make one montage.
 */
export function montagePick() {
    let ids = [];
    try { ids = JSON.parse(sessionStorage.getItem(KEY) || '[]'); } catch { /* private window */ }

    Alpine.store('montagePick', {
        ids: Array.isArray(ids) ? ids.slice(0, MAX) : [],

        rank(id) { return this.ids.indexOf(id) + 1; },

        toggle(id) {
            if (this.ids.includes(id)) {
                this.ids = this.ids.filter((other) => other !== id);
            } else if (this.ids.length >= MAX) {
                toast.error(__('30 creations at most in one montage.'));
                return;
            } else {
                this.ids = [...this.ids, id];
            }
            this.save();
        },

        clear() { this.ids = []; this.save(); },

        save() { try { sessionStorage.setItem(KEY, JSON.stringify(this.ids)); } catch { /* private window */ } },

        go() { return montageFrom(this.ids); },
    });
}
