'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';

import { __ } from '../base/translate';

export function voiceIsolator() {
    Alpine.data('voiceIsolator', (voice = null) => ({
        isProcessing: false,
        isDeleting: false,

        preview: voice,
        previewTime: 0,
        file: null,
        viewInputFile: false,

        init() {
            this.$watch('preview', (value) => {
                // Update the item in the history list
                if (value) {
                    this.$store.recents.upsert(value);
                }
            });
        },

        /** @param {HTMLFormElement} el */
        submit(el) {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;

            api
                .post('/ai/isolated-voices', new FormData(el))
                .then((response) => response.json())
                .then((voice) => {
                    this.$store.recents.add(voice);
                    this.select(voice);

                    this.isProcessing = false;
                    el.reset();
                    this.file = null;
                })
                .catch((error) => this.isProcessing = false);
        },

        save(voice) {
            api.post(`/library/isolated-voices/${voice.id}`, {
                title: voice.title,
            });
        },

        select(voice) {
            this.preview = voice;

            let url = new URL(window.location.href);
            url.pathname = '/app/voice-isolator/' + voice.id;
            window.history.pushState({}, '', url);
        },

        remove(voice) {
            this.isDeleting = true;

            api.delete(`/library/isolated-voices/${voice.id}`)
                .then(() => {
                    this.preview = null;
                    window.modal.close();

                    toast.show(__("Resource has been deleted successfully."), 'ti ti-trash');
                    this.isDeleting = false;

                    let url = new URL(window.location.href);
                    url.pathname = '/app/voice-isolator/';
                    window.history.pushState({}, '', url);

                    this.$store.recents.remove(voice.id);
                })
                .catch(error => this.isDeleting = false);
        },
    }));
}