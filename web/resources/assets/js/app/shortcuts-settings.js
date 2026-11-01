'use strict';

import Alpine from 'alpinejs';
import api from './api';

/**
 * The Keyboard shortcuts settings page.
 *
 * Mirrors app/supercharged.js: an opt-out list of ids, written optimistically
 * and reverted if the request fails. The rows themselves come from the
 * shortcut catalogue via /snippets/shortcuts-list.twig — this only owns which
 * ids are switched off.
 */
export function shortcutsSettings() {
    Alpine.data('shortcutsSettings', (disabled = []) => ({
        disabled: Array.isArray(disabled) ? [...disabled] : [],
        isSaving: false,

        isEnabled(id) {
            return !this.disabled.includes(id);
        },

        toggle(id) {
            const idx = this.disabled.indexOf(id);

            if (idx >= 0) {
                this.disabled.splice(idx, 1);
            } else {
                this.disabled.push(id);
            }

            this.save();
        },

        restoreDefaults() {
            if (this.disabled.length === 0) {
                return;
            }

            this.disabled = [];
            this.save();
        },

        get isDefault() {
            return this.disabled.length === 0;
        },

        async save() {
            if (this.isSaving) {
                return;
            }

            this.isSaving = true;

            // Apply straight away so the keys and every rendered chip follow
            // the switch without waiting for the round trip.
            window.shortcuts.setDisabled(this.disabled);

            api.put('/account', { preferences: { disabled_shortcuts: this.disabled } })
                .catch(() => {
                    this.disabled = Array.isArray(disabled) ? [...disabled] : [];
                    window.shortcuts.setDisabled(this.disabled);
                })
                .finally(() => {
                    this.isSaving = false;
                });
        },
    }));
}
