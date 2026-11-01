'use strict';

import Alpine from 'alpinejs';
import api from './api';

export function superchargedView() {
    Alpine.data('supercharged', (disabledTools = []) => ({
        disabledTools: Array.isArray(disabledTools) ? [...disabledTools] : [],
        isSaving: false,

        toggle(key) {
            const idx = this.disabledTools.indexOf(key);
            if (idx >= 0) {
                this.disabledTools.splice(idx, 1);
            } else {
                this.disabledTools.push(key);
            }
            this.save();
        },

        isEnabled(key) {
            return !this.disabledTools.includes(key);
        },

        async save() {
            if (this.isSaving) return;
            this.isSaving = true;

            api.put('/account', { preferences: { disabled_tools: this.disabledTools } })
                .catch(() => {
                    // Revert on error
                    this.disabledTools = Array.isArray(disabledTools) ? [...disabledTools] : [];
                })
                .finally(() => {
                    this.isSaving = false;
                });
        },
    }));
}
