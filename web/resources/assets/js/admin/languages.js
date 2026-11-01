'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';

/**
 * The admin Languages page.
 *
 * Holds the one rule the server also enforces, so the operator meets it as a
 * disabled switch rather than as an error after saving: the default language
 * cannot be turned off. The default is picked from its own dropdown, which only
 * offers enabled languages — a "make default" button belongs on the row, but
 * each row is a <label> for its switch, and a button inside a label is both
 * invalid HTML and a click that would toggle the switch underneath it.
 */
export function languagesView() {
    Alpine.data('languages', (
        languages = [],
        initialDefault = null,
        source = 'en-US',
        labels = {},
    ) => ({
        languages: languages,
        enabled: languages.filter(l => l.enabled).map(l => l.code),
        // Not `default`: Alpine evaluates expressions as JavaScript, where a
        // bare `default` is a reserved word and a syntax error.
        defaultCode: initialDefault,
        isProcessing: false,

        isEnabled(code) {
            return this.enabled.includes(code);
        },

        isDefault(code) {
            return this.defaultCode === code;
        },

        enabledLanguages() {
            return this.languages.filter(l => this.isEnabled(l.code));
        },

        toggle(code) {
            // The switch is already disabled for the default; this guards the
            // keyboard path to it.
            if (this.isDefault(code)) {
                return;
            }

            this.enabled = this.isEnabled(code)
                ? this.enabled.filter(c => c !== code)
                : [...this.enabled, code];
        },

        /** The second line of a row: how complete the translation is. */
        summary(language) {
            if (language.code === source) {
                return labels.source;
            }

            if (language.progress === null) {
                return labels.unknown;
            }

            // Counted, not read off the percentage, which rounds down: a
            // language one string short reads 99%, never "fully translated".
            if (language.complete) {
                return labels.complete;
            }

            return (labels.translated || '')
                .replace(':percent', `${language.progress}%`);
        },

        submit() {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;

            api.post('/options/locale', {
                enabled: this.enabled,
                default: this.defaultCode,
            })
                .then(() => {
                    toast.success(__('Changes saved successfully!'));
                })
                .finally(() => this.isProcessing = false);
        },
    }));
}
