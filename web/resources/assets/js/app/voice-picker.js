'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { __ } from '../base/translate';

/**
 * The card the user picks a voice from when the model pauses a turn to offer
 * some.
 *
 * The list is fetched here rather than carried in the tool call: the model
 * chooses the filters, not the voices. It never sees the library -- there are
 * hundreds -- and asking it to name twelve of them from memory is how a voice
 * that speaks no Turkish came to be offered for Turkish text.
 *
 * Submission goes through the same window event as the questions card, for the
 * same reason: this renders deep inside the message list, and the request has
 * to go out with the conversation's model and assistant, which only chat.js
 * knows.
 */
export function voicePicker() {
    Alpine.data('voicePicker', (messageId, part) => ({
        messageId,
        reason: part.params?.reason || '',

        voices: [],
        isLoading: true,
        isSubmitting: false,
        failed: false,

        /** Widened once, when the model's filters leave nothing to show. */
        relaxed: false,

        init() {
            this.load();
        },

        get params() {
            const p = { limit: 24 };

            if (!this.relaxed) {
                // Language is the filter worth keeping longest, so it is the
                // last one dropped rather than the first.
                for (const key of ['gender', 'age', 'query']) {
                    if (part.params?.[key]) {
                        p[key] = part.params[key];
                    }
                }
            }

            if (part.params?.language) {
                p.language = part.params.language;
            }

            return p;
        },

        async load() {
            this.isLoading = true;
            this.failed = false;

            try {
                let voices = await this.request();

                // The model can filter its way down to nothing -- a young male
                // Turkish voice may simply not exist. Widening once beats
                // showing an empty card and making the user start over.
                if (!voices.length && !this.relaxed) {
                    this.relaxed = true;
                    voices = await this.request();
                }

                this.voices = voices;
            } catch (error) {
                this.failed = true;
            } finally {
                // Both requests sit inside the one loading window on purpose.
                // Clearing the flag around each of them paints the empty state
                // in the gap between the two -- "no voices matched", for a
                // fifth of a second, immediately before the voices arrive.
                this.isLoading = false;
            }
        },

        /**
         * One page of voices, ready to render.
         *
         * The per-row derivations happen here rather than in the template
         * because Alpine re-reads a template expression on every reactive pass,
         * and an expression that builds an array hands back a new one each
         * time. x-for cannot see that as the same list, so it tears down and
         * rebuilds every flag in every row -- twenty-four rows' worth, on a
         * card that lives inside a message list already re-rendering as the
         * reply streams.
         */
        async request() {
            const list = await api.get('/voices', this.params)
                .then(response => response.json());

            return (list?.data || []).map(voice => ({
                ...voice,
                flags: this.orderFlags(voice),
                traits: [voice.age, voice.accent, voice.gender]
                    .filter(Boolean)
                    .join(' \u00b7 '),
            }));
        },

        /**
         * The three flags a row shows, the asked-for language first.
         *
         * The API hands back a voice's languages shuffled, which is fine on
         * the voice library page and wrong here: a list the user asked to be
         * Turkish that shows three flags at random looks like it ignored them.
         */
        orderFlags(voice) {
            const wanted = (part.params?.language || '').toLowerCase();
            const all = voice.supported_languages || [];

            const matches = all.filter(
                l => wanted && l.code?.toLowerCase() === wanted
            );

            return [...matches, ...all.filter(l => !matches.includes(l))]
                .slice(0, 3);
        },

        get emptyLabel() {
            return __('No voices matched — try asking in your own words.');
        },

        pick(voice) {
            if (this.isSubmitting) {
                return;
            }

            this.isSubmitting = true;

            this.$dispatch('questions:submit', {
                messageId: this.messageId,
                payload: { declined: false, voice: voice.id },
            });
        },

        /**
         * Close the card and take the floor.
         *
         * Resolves the call without choosing anything, so the composer comes
         * back and the user says what they wanted in their own words.
         */
        dismiss() {
            if (this.isSubmitting) {
                return;
            }

            this.isSubmitting = true;
            this.$dispatch('questions:dismiss', { messageId: this.messageId });
        },
    }));
}
