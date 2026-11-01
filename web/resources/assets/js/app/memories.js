'use strict';

import Alpine from 'alpinejs';
import api from './api.js';

/** Aligne le compteur de caracteres sur la validation serveur. */
export const MEMORY_MAX_LENGTH = 2000;

/**
 * Un souvenir se lit, s'ecrit et s'oublie depuis cet ecran. Sans cela, un
 * utilisateur qui voit un souvenir faux ne peut que le supprimer et esperer que
 * l'assistant le re-enregistre correctement.
 */
export function memoriesView() {
    Alpine.data('memoryEditor', () => ({
        draft: '',
        editing: null,
        isSaving: false,
        error: null,
        quota: null,

        init() {
            this.refreshQuota();

            // La liste vit dans un autre composant : on se resynchronise sur
            // ses evenements plutot que de dupliquer son etat.
            window.addEventListener('memory-changed', () => this.refreshQuota());
        },

        get maxLength() {
            return MEMORY_MAX_LENGTH;
        },

        get remaining() {
            return MEMORY_MAX_LENGTH - this.draft.length;
        },

        get isValid() {
            const value = this.draft.trim();
            return value.length > 0 && value.length <= MEMORY_MAX_LENGTH;
        },

        get isFull() {
            return Boolean(this.quota && this.quota.is_full);
        },

        get percent() {
            return this.quota ? this.quota.percent : 0;
        },

        openNew() {
            this.editing = null;
            this.draft = '';
            this.error = null;
            window.modal.open('memory-editor-modal');
        },

        openEdit(memory) {
            this.editing = memory;
            this.draft = memory.content || '';
            this.error = null;
            window.modal.open('memory-editor-modal');
        },

        save() {
            if (!this.isValid || this.isSaving) {
                return;
            }

            this.isSaving = true;
            this.error = null;

            const content = this.draft.trim();
            const request = this.editing
                ? api.post(`/library/${this.editing.id}`, { content })
                : api.post('/library/memories', { content });

            request
                .then((response) => response.json())
                .then((memory) => {
                    window.modal.close();
                    this.draft = '';
                    this.editing = null;
                    window.dispatchEvent(
                        new CustomEvent('memory-changed', { detail: memory })
                    );
                })
                .catch((error) => {
                    this.error =
                        (error && error.message) ||
                        __('Couldn’t save this memory.');
                })
                .finally(() => {
                    this.isSaving = false;
                });
        },

        togglePin(memory) {
            const isPinned = !memory.is_pinned;

            api.post(`/library/${memory.id}`, { is_pinned: isPinned })
                .then((response) => response.json())
                .then((updated) => {
                    memory.is_pinned = updated.is_pinned;
                });
        },

        refreshQuota() {
            api.get('/library/memories/quota')
                .then((response) => response.json())
                .then((quota) => {
                    this.quota = quota;
                })
                .catch(() => {
                    // Le quota est une aide a la lecture : son absence ne doit
                    // pas empecher de gerer ses souvenirs.
                    this.quota = null;
                });
        },
    }));
}
