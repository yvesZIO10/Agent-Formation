'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { modelPicker } from './model-picker.js';
import { pins } from '../base/pin';
import { toast } from '../base/toast';

/**
 * The Writer preset wizard: one question per screen, then a review, then a
 * chat.
 *
 * Submitting hands the answers to the server, which creates the conversation
 * with its first turn already in place and hands back an id. The page then
 * navigates to the chat, which streams the reply. The wizard never sees the
 * preset's prompt — it only knows which questions to ask.
 */
export function presetWizard() {
    Alpine.data('presetWizard', () => ({
        ...modelPicker,

        config: {},

        steps: [],
        values: {},
        index: 0,
        isReviewing: false,

        adapters: [],
        adapter: null,
        query: '',

        isProcessing: false,

        /** The knowledge source the reply draws on, if any. */
        source: null,

        init() {
            this.config = JSON.parse(this.$refs.config?.textContent || '{}');
            this.source = this.config.source || null;

            // The source picker is the shared V5 modal; it reports clicks and
            // loaded pages as window events rather than knowing who opened it.
            window.addEventListener('toggle-source-selection', (event) => {
                const item = event.detail;
                this.setSource(this.source?.id === item?.id ? null : item);
                window.modal.close();
            });

            window.addEventListener('sources-loaded', (event) => {
                (event.detail || []).forEach((item) => {
                    item.selected = item.id === this.source?.id;
                });
            });

            this.steps = (this.config.placeholders || [])
                .map(p => this.toStep(p))
                .filter(Boolean);

            this.steps.forEach(step => {
                this.values[step.name] = step.value ?? '';
            });

            this.config.services?.forEach(service => {
                service.models.forEach(model => {
                    let adapter = { ...service };
                    adapter.model = model;
                    delete adapter.models;
                    adapter.pinned = pins.isPinned(model.key, 'model');
                    this.adapters.push(adapter);
                });
            });

            this.sortAdapters();

            this.recommendation = this.config.preset?.model || null;

            // Applied, not remembered. Opening a template is not choosing its
            // model: a user who backs out of the wizard should find their chat
            // on the model they last picked themselves.
            this.applyModel(this.findModel());

            // A preset with no placeholders has nothing to ask.
            if (this.steps.length === 0) {
                this.isReviewing = true;
            }

            this.focusField();
        },

        /**
         * Placeholders come off the domain in two shapes. A builtin carries
         * only its name, because its label and options are translated and
         * translation lives in Twig — those arrive separately in `builtins`.
         */
        toStep(placeholder) {
            if (placeholder.is_builtin) {
                const builtin = this.config.builtins?.[placeholder.name];

                if (!builtin) {
                    return null;
                }

                return {
                    name: placeholder.name,
                    label: builtin.label,
                    info: null,
                    required: false,
                    value: builtin.value || '',
                    type: builtin.options?.length ? 'enum' : 'text',
                    options: builtin.options || [],
                    multiline: false,
                    placeholder: '',
                };
            }

            // The wizard has no row editor, so a table is asked as free text,
            // one row per line, with its columns as the hint. Any other type
            // it cannot draw falls back to text: a step with no field would be
            // required and unanswerable, and the user stuck on it.
            const isTable = placeholder.type === 'table';
            const type = placeholder.type === 'enum' ? 'enum' : 'text';

            return {
                name: placeholder.name,
                label: placeholder.label,
                info: placeholder.info,
                required: !!placeholder.required,
                value: placeholder.value || '',
                type,
                options: placeholder.options || [],
                multiline: isTable || !!placeholder.multiline,
                placeholder: isTable
                    ? (placeholder.columns || []).map((column) => column.label || column.name).join(' · ')
                    : placeholder.placeholder || '',
            };
        },

        get total() {
            return this.steps.length;
        },

        get current() {
            return this.steps[this.index] || null;
        },

        get progress() {
            if (this.total === 0) {
                return 100;
            }

            const done = this.isReviewing ? this.total : this.index;
            return Math.round((done / this.total) * 100);
        },

        get canAdvance() {
            const step = this.current;

            if (!step || !step.required) {
                return true;
            }

            return String(this.values[step.name] ?? '').trim() !== '';
        },

        /** The answered steps, in the order the template asks them. */
        get rows() {
            return this.steps
                .map(step => ({
                    name: step.name,
                    label: step.label,
                    value: String(this.values[step.name] ?? '').trim(),
                }))
                .filter(row => row.value !== '');
        },

        next() {
            if (!this.canAdvance) {
                return;
            }

            if (this.index === this.total - 1) {
                this.isReviewing = true;
                return;
            }

            this.index++;
            this.focusField();
        },

        prev() {
            if (this.index === 0) {
                return;
            }

            this.index--;
            this.focusField();
        },

        /** Jump back to one question from the review, to correct it. */
        goto(name) {
            const i = this.steps.findIndex(step => step.name === name);

            if (i === -1) {
                return;
            }

            this.index = i;
            this.isReviewing = false;
            this.focusField();
        },

        back() {
            this.isReviewing = false;
            this.focusField();
        },

        focusField() {
            this.$nextTick(() => this.$refs.field?.focus());
        },

        onKey(event) {
            // Digits pick an option, but only where they cannot also be an
            // answer — a text step needs them for typing.
            if (
                this.current?.type === 'enum'
                && /^[1-9]$/.test(event.key)
                && !event.metaKey
                && !event.ctrlKey
            ) {
                const option = this.current.options[Number(event.key) - 1];

                if (option) {
                    event.preventDefault();
                    this.values[this.current.name] = option.value;
                }

                return;
            }

            if (event.key !== 'Enter') {
                return;
            }

            // A textarea owns Enter for newlines, so advancing there needs a
            // modifier. Everywhere else Enter is the fastest way through.
            if (this.current?.multiline && !(event.metaKey || event.ctrlKey)) {
                return;
            }

            event.preventDefault();
            this.next();
        },

        openSources() {
            window.dispatchEvent(new CustomEvent('sync-selected-source', {
                detail: { selectedId: this.source?.id || null },
            }));

            window.modal.open('select-source-modal');
        },

        /** Picking a source also makes it this template's default. */
        setSource(source) {
            const previous = this.source;
            this.source = source;

            api.put(`/presets/${this.config.preset.id}/default-source`, {
                source_id: source?.id || null,
            }).catch(() => this.source = previous);
        },

        chooseAdapter(adapter) {
            this.applyModel(adapter.model.key);
            window.modal.close();
        },

        submit() {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;

            // Submitting is where the model is finally put to work, so this
            // is where it becomes the user's last-used -- not when the wizard
            // merely opened on the template's recommendation.
            this.rememberModel();

            api.post('/ai/conversations/preset/' + this.config.preset.id, {
                model: this.adapter.model.key,
                answers: this.rows,
                source_id: this.source?.id || null,
            })
                .then(resp => {
                    // A full navigation rather than a history push: the chat
                    // page reads `?generate` at boot to start the first turn.
                    window.location = 'app/chat/' + resp.data.id + '?generate=1';
                })
                .catch(err => {
                    this.isProcessing = false;
                    toast.error(err.response?.data?.message || err.message);
                });
        },
    }));
}
