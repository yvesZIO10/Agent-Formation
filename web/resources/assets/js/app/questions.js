'use strict';

import Alpine from 'alpinejs';
import { __ } from '../base/translate.js';

/**
 * The card the user answers when the model pauses a turn to ask clarifying
 * questions.
 *
 * One question at a time, paged. Whether a question takes several answers, and
 * whether it offers a free-form one, is decided by the model and arrives in the
 * tool call's params — nothing here assumes either.
 *
 * Submission is handed to the chat component through a window event rather than
 * called directly: this card is rendered deep inside the message list, and the
 * request has to go out with the conversation's model and assistant, which only
 * chat.js knows.
 */
export function questions() {
    Alpine.data('questions', (messageId, part) => ({
        messageId,
        preamble: part.params?.preamble || '',
        items: Array.isArray(part.params?.questions) ? part.params.questions : [],

        index: 0,
        answers: [],
        other: '',
        isSubmitting: false,

        init() {
            this.answers = this.items.map(() => ({ selected: [], other: null }));
            this.syncOther();

            // The composer is hidden while this is up, so focus has to land
            // somewhere or the keyboard shortcuts below are unreachable.
            this.$nextTick(() => this.$refs.card?.focus());
        },

        get total() {
            return this.items.length;
        },

        get current() {
            return this.items[this.index] || { question: '', options: [] };
        },

        get pagerLabel() {
            return __(':index of :total')
                .replace(':index', this.index + 1)
                .replace(':total', this.total);
        },

        isSelected(i) {
            const option = this.current.options?.[i];

            if (!option) {
                return false;
            }

            return this.answers[this.index]?.selected.includes(option.label);
        },

        select(i) {
            const option = this.current.options?.[i];

            if (!option) {
                return;
            }

            const answer = this.answers[this.index];
            const at = answer.selected.indexOf(option.label);

            if (at >= 0) {
                answer.selected.splice(at, 1);
                return;
            }

            // Only the model knows whether these answers combine.
            if (!this.current.multiple) {
                answer.selected.splice(0, answer.selected.length);

                // One answer means one answer: a typed alternative cannot stand
                // alongside a picked option.
                answer.other = null;
                this.other = '';
            }

            answer.selected.push(option.label);
        },

        /**
         * Typing an answer of their own retracts the picked option, but only
         * where the two genuinely conflict: a multi-select question is happy to
         * carry both.
         */
        onOtherInput(value) {
            if (this.current.multiple || !value.trim()) {
                return;
            }

            this.answers[this.index]?.selected.splice(0);
        },

        /** Carries the free-form box between questions without leaking it. */
        syncOther() {
            this.other = this.answers[this.index]?.other || '';
        },

        stashOther() {
            const answer = this.answers[this.index];

            if (answer) {
                answer.other = this.other.trim() || null;
            }
        },

        prev() {
            if (this.index === 0) {
                return;
            }

            this.stashOther();
            this.index--;
            this.syncOther();
        },

        next() {
            if (this.index >= this.total - 1) {
                return;
            }

            this.stashOther();
            this.index++;
            this.syncOther();
        },

        /** Leaves the current question empty; the server reads that as skipped. */
        skip() {
            const answer = this.answers[this.index];

            if (answer) {
                answer.selected.splice(0, answer.selected.length);
                answer.other = null;
            }

            this.other = '';

            this.index === this.total - 1 ? this.submit(false) : this.next();
        },

        advance() {
            this.index === this.total - 1 ? this.submit(false) : this.next();
        },

        /**
         * Close the card and take the floor.
         *
         * Not the same as skipping every question: that submits, and the model
         * answers on its own assumptions. This resolves the call without
         * generating anything, so the composer comes back and the user says
         * what they actually wanted in their own words.
         */
        dismiss() {
            if (this.isSubmitting) {
                return;
            }

            this.isSubmitting = true;
            this.$dispatch('questions:dismiss', { messageId: this.messageId });
        },

        submit(declined) {
            if (this.isSubmitting) {
                return;
            }

            this.stashOther();
            this.isSubmitting = true;

            this.$dispatch('questions:submit', {
                messageId: this.messageId,
                payload: {
                    declined,
                    answers: this.items.map((question, i) => ({
                        id: question.id,
                        selected: this.answers[i]?.selected || [],
                        other: this.answers[i]?.other || null,
                    })),
                },
            });
        },

        /** 1-6 pick an option, arrows page, Enter continues. */
        onKey(event) {
            // The free-form box needs its digits and arrows. Enter still means
            // "done with this question" there.
            if (event.target instanceof HTMLInputElement) {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    this.advance();
                }

                return;
            }

            if (event.key >= '1' && event.key <= '9') {
                const i = Number(event.key) - 1;

                if (i < (this.current.options?.length || 0)) {
                    event.preventDefault();
                    this.select(i);
                }

                return;
            }

            if (event.key === 'ArrowLeft') {
                event.preventDefault();
                this.prev();
            } else if (event.key === 'ArrowRight') {
                event.preventDefault();
                this.next();
            } else if (event.key === 'Enter') {
                event.preventDefault();
                this.advance();
            }
        },
    }));
}
