'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { listResources } from './helpers';
import { toast } from '../base/toast';

import { __ } from '../base/translate';

export function presetView() {
    /**
     * @param preset       the preset being edited, or {} for a new one
     * @param defaultType  what a new preset starts as
     * @param models       registry entries keyed by preset type, then by model
     *                     key, each with the params it exposes for pinning
     */
    Alpine.data('preset', (preset, defaultType = 'completion', models = {}) => ({
        preset: {},
        model: {},
        settings: {},
        defaultType: defaultType,
        models: models,
        isProcessing: false,
        categories: [],
        categoriesFethed: false,

        /**
         * Artwork chosen but not yet saved. The files ride along with the
         * create/update request, so a template that has never been saved can
         * have its card illustrated before it exists.
         *
         * @type {{preview: File|null, hover: File|null}}
         */
        artwork: { preview: null, hover: null },

        /** Object URLs for the pending files, revoked when they are dropped. */
        artworkUrls: { preview: null, hover: null },

        init() {
            this.setPreset(preset);

            listResources('/categories', { target: 'promptkit' })
                .then(categories => {
                    this.categories = categories;
                    this.categoriesFethed = true;
                });
        },

        /** Image and video presets are templates; Writer presets are not. */
        get isTemplate() {
            return this.model.type === 'image-generation'
                || this.model.type === 'video-generation';
        },

        /**
         * Switching type invalidates the model and everything pinned to it:
         * an LLM key means nothing to an image model, and the params one
         * exposes are not the params the other does.
         */
        onTypeChange() {
            this.model.model = '';
            this.settings.params = {};
        },

        setPreset(preset) {
            // Whatever the server just returned is the truth; anything still
            // pending has either landed in it or been rejected with it.
            this.clearArtwork('preview');
            this.clearArtwork('hover');

            this.preset = preset;
            this.model = { ...this.preset };
            this.model.type = preset.type || 'completion';
            this.model.category_id = preset.category?.id;
            this.model.is_locked = !!preset.is_locked;

            // Fixed once saved; chosen in the form until then.
            this.model.type = preset.type || this.defaultType;

            this.model.remove_preview = false;
            this.model.remove_hover = false;

            // The select needs '' rather than null to land on its None option,
            // and '' is also what clears the recommendation on submit.
            this.model.model = preset.model || '';

            const settings = preset.settings || {};
            this.settings = {
                // Spread, not the value itself: an empty map arriving as `[]`
                // would make this an Array, and a pinned value written to it
                // by key would vanish on JSON.stringify. Copying also keeps
                // setParam from writing through into `preset`.
                params: { ...(settings.params || {}) },
                inputs: {
                    required: settings.inputs?.required || false,
                    min: settings.inputs?.min ?? 0,
                    max: settings.inputs?.max ?? '',
                },
                // Defaults on: a locked template with no prompt and no inputs
                // would leave the user nothing to do.
                allow_extra_prompt: settings.allow_extra_prompt !== false,
            };
        },

        // -- what the chosen model offers ------------------------------------

        /** The models this preset's kind can nominate. */
        get typeModels() {
            return this.models[this.model.type] || {};
        },

        get modelConfig() {
            return this.typeModels[this.model.model] || null;
        },

        /** Only params with options can be pinned to a specific value. */
        get modelParams() {
            return (this.modelConfig?.params || [])
                .filter(param => param.options?.length);
        },

        get modelInputLimit() {
            return this.modelConfig?.images?.limit || null;
        },

        setParam(key, value) {
            if (value === '') {
                delete this.settings.params[key];
                return;
            }

            this.settings.params[key] = value;
        },

        // -- artwork ---------------------------------------------------------

        /** What the preview slot should show: the pending file, else what is saved. */
        get previewSrc() {
            return this.artworkUrls.preview || this.preset.preview?.url || null;
        },

        get hoverSrc() {
            return this.artworkUrls.hover || this.preset.hover_preview?.url || null;
        },

        /**
         * A GIF or an animated WebP is stored as an image and renders in an
         * <img>; MP4 and WebM need a <video>.
         */
        get hoverIsVideo() {
            if (this.artwork.hover) {
                const file = this.artwork.hover;

                // Some browsers hand over a file with no type at all.
                return file.type
                    ? file.type.startsWith('video/')
                    : /\.(mp4|webm)$/i.test(file.name);
            }

            return !!this.preset.hover_preview
                && this.preset.hover_preview.object !== 'image_file';
        },

        /**
         * Holds the file for the next save rather than uploading it now, so
         * the artwork and the rest of the form commit together -- and so a
         * template can be illustrated before it has an id to upload against.
         */
        selectArtwork(slot, event) {
            const file = event.target.files[0];
            event.target.value = '';

            if (!file) {
                return;
            }

            this.clearArtwork(slot);

            this.artwork[slot] = file;
            this.artworkUrls[slot] = URL.createObjectURL(file);

            // Replacing supersedes a pending removal: the slot ends up filled
            // either way, and the old object is discarded by the same save.
            if (slot === 'hover') {
                this.model.remove_hover = false;
            } else {
                this.model.remove_preview = false;
            }
        },

        /**
         * Drops a pending file, or marks a saved one for removal -- clicking
         * Remove should not be destructive before Save is pressed. The server
         * unlinks it and discards the object on save.
         */
        removeArtwork(slot) {
            if (this.artwork[slot]) {
                this.clearArtwork(slot);
                return;
            }

            if (slot === 'hover') {
                this.model.remove_hover = true;
                this.preset = { ...this.preset, hover_preview: null };
                return;
            }

            this.model.remove_preview = true;
            this.preset = { ...this.preset, preview: null };
        },

        clearArtwork(slot) {
            if (this.artworkUrls[slot]) {
                URL.revokeObjectURL(this.artworkUrls[slot]);
            }

            this.artwork[slot] = null;
            this.artworkUrls[slot] = null;
        },

        // -- saving ----------------------------------------------------------

        submit() {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;

            // Multipart rather than JSON so the artwork travels with the rest
            // of the form: one request, and nothing is saved unless all of it
            // is. Fields left untouched are omitted so the server can tell
            // "unchanged" from "cleared".
            const body = new FormData();
            const set = (key, value) => {
                if (value === undefined || value === null) {
                    return;
                }

                body.append(key, value);
            };

            set('title', this.model.title);
            set('description', this.model.description);
            set('status', this.model.status ? 1 : 0);
            set('template', this.model.template);
            set('image', this.model.image);
            set('color', this.model.color);
            set('model', this.model.model);
            set('category', this.model.category_id);

            // Fixed once saved, so it only goes out on the first write.
            if (!this.preset.id) {
                set('type', this.model.type);
            }

            if (this.isTemplate) {
                set('is_locked', this.model.is_locked ? 1 : 0);
                set('remove_preview', this.model.remove_preview ? 1 : 0);
                set('remove_hover', this.model.remove_hover ? 1 : 0);

                // As JSON, not as bracketed fields: form data has no null, and
                // an empty `inputs.max` has to stay "no ceiling" rather than
                // becoming a ceiling of zero.
                set('settings', JSON.stringify({
                    params: this.settings.params,
                    inputs: {
                        required: !!this.settings.inputs.required,
                        min: Number(this.settings.inputs.min) || 0,
                        max: this.settings.inputs.max === ''
                            ? null
                            : Number(this.settings.inputs.max),
                    },
                    allow_extra_prompt: !!this.settings.allow_extra_prompt,
                }));

                if (this.artwork.preview) {
                    body.append('preview', this.artwork.preview);
                }

                if (this.artwork.hover) {
                    body.append('hover', this.artwork.hover);
                }
            }

            this.preset.id ? this.update(body) : this.create(body);
        },

        /**
         * POST rather than PATCH: PHP only populates the uploaded files of a
         * POST, so a multipart PATCH would arrive with no artwork at all. The
         * route accepts both.
         */
        update(body) {
            api.post(`/presets/${this.preset.id}`, body)
                .then(response => {
                    this.setPreset(response.data);
                    this.isProcessing = false;

                    toast.success(__('Template has been updated successfully!'));
                }).catch(error => this.isProcessing = false);
        },

        create(body) {
            api.post('/presets', body)
                .then(response => {
                    // Deferred: the message has to survive the navigation.
                    toast.defer(__('Template has been created successfully!'));
                    window.location = '/admin/templates/';
                })
                .catch(error => this.isProcessing = false);
        },

        sanitizeColor(input, el) {
            const sanitizedInput = input.replace(/[^0-9A-Fa-f]/g, '').toUpperCase();

            if (/^([0-9A-Fa-f]{3}){1,2}$/.test(sanitizedInput)) {
                this.model.color = `#${sanitizedInput.length === 3 ? sanitizedInput.replace(/./g, (c) => c + c) : sanitizedInput}`;
            } else {
                this.model.color = "#000000";
            }
        }
    }))
}
