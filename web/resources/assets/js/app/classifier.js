'use strict';

import Alpine from 'alpinejs';
import api from './api';

import { __ } from '../base/translate';

export function classifier() {
    Alpine.data('classifier', (classification = null) => ({
        isProcessing: false,
        isDeleting: false,

        preview: classification,
        prompt: null,
        currentResource: null,

        init() {
            this.$watch('preview', (value) => {
                // Update the item in the history list
                if (value) {
                    this.$store.recents.upsert(value);
                }
            });
        },

        submit() {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;

            let data = {
                input: this.prompt,
            };

            api.post('/ai/classifications', data)
                .then(response => response.json())
                .then((classification) => {
                    this.$store.recents.add(classification);
                    this.preview = classification;
                    this.isProcessing = false;
                    this.prompt = null;

                    this.select(classification);
                })
                .catch(error => {
                    this.isProcessing = false;
                    console.error(error);
                });
        },

        select(classification) {
            this.preview = classification;

            let url = new URL(window.location.href);
            url.pathname = '/app/classifier/' + classification.id;
            window.history.pushState({}, '', url);
        },

        save(classification) {
            api.post(`/library/classifications/${classification.id}`, {
                title: classification.title,
            });
        },

        remove(classification) {
            this.isDeleting = true;

            api.delete(`/library/classifications/${classification.id}`)
                .then(() => {
                    this.preview = null;
                    window.modal.close();

                    toast.show(__("Classification has been deleted successfully."), 'ti ti-trash');
                    this.isDeleting = false;

                    let url = new URL(window.location.href);
                    url.pathname = '/app/classifier/';
                    window.history.pushState({}, '', url);

                    this.$store.recents.remove(classification.id);
                })
                .catch(error => this.isDeleting = false);
        },
    }));
}