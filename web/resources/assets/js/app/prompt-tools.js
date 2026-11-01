'use strict';

import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';

/**
 * The composer's two prompt tools, shared by the Imagine and Video views the
 * same way `toolTemplates` is -- spread into the Alpine component.
 *
 * Both call POST /api/ai/prompts. The wand rewrites what the user typed; the
 * chip in an empty composer asks for a prompt outright. Neither keeps a list
 * of canned prompts: the 51 hardcoded strings this replaces lived in a Twig
 * `{% set samples %}` block, were never translated, and only ever existed for
 * the Imagine tool.
 */
export const promptTools = {
    /**
     * Which prompt tool is running -- 'enhance', 'generate', or null.
     *
     * A single boolean was not enough: the two buttons trade places on
     * emptiness, so each has to know whether *it* is the one working. It also
     * stays set through the typewriter, not just the request, so the wand
     * cannot appear halfway through Surprise me filling the field.
     */
    promptMode: null,

    /** Which tool the prompt is for. Overridden by the Video view. */
    promptTool: 'image',

    /** Handle for the typewriter's pending tick. */
    timer: 0,

    /**
     * Reveal a generated prompt as if it were being typed.
     *
     * Driven by elapsed time on animation frames, not one timer per
     * character. Every write to the Alpine `prompt` costs ~95ms end to end --
     * the composer rebuilds its document and every binding that reads the
     * prompt re-evaluates -- so a per-character timer at 10ms buried the main
     * thread and crawled at a few characters a second. This writes straight
     * to the composer element, which is ~1.7ms, and hands Alpine the finished
     * string once at the end.
     */
    typeWrite(field, value) {
        const input = this.$refs.prompt;

        // No composer element to write to (or a plain field): set it outright
        // rather than animating something that cannot keep up.
        if (!input || typeof input.value !== 'string') {
            this[field] = value;
            return Promise.resolve();
        }

        // Long prompts reveal faster per character, so the whole thing always
        // lands in about a second whatever its length.
        const duration = Math.min(1500, Math.max(400, value.length * 6));

        return new Promise((resolve) => {
            const started = performance.now();

            const frame = () => {
                // Progress comes from the clock, not the tick count, so a slow
                // or throttled tick reveals more characters rather than
                // dragging the whole animation out.
                const progress = Math.min(1, (performance.now() - started) / duration);
                input.value = value.slice(0, Math.round(value.length * progress));

                if (progress < 1) {
                    // A timer, not requestAnimationFrame: rAF stops dead in a
                    // background tab, which would freeze the reveal half-done
                    // and leave promptMode set, so the buttons never settle.
                    this.timer = setTimeout(frame, 33);
                    return;
                }

                // Settle Alpine once, so everything reading the prompt
                // recomputes a single time instead of on every frame.
                this[field] = value;
                resolve();
            };

            this[field] = '';
            input.value = '';
            frame();
        });
    },

    /** Rewrite the prompt in the composer into a fuller one. */
    async enhance() {
        if (!(this.prompt || '').trim()) {
            return;
        }

        await this.composePrompt('enhance', this.prompt);
    },

    /** Ask for a prompt outright, for an empty composer. */
    async surprise() {
        await this.composePrompt('generate');
    },

    async composePrompt(mode, prompt = null) {
        if (this.promptMode) {
            return;
        }

        this.promptMode = mode;

        try {
            const response = await api.post('/ai/prompts', {
                mode,
                tool: this.promptTool,
                ...(prompt === null ? {} : { prompt }),
            });

            const next = response.data?.prompt;

            if (!next) {
                throw new Error('empty prompt');
            }

            this.$refs.prompt?.focus();

            // Awaited, so promptMode stays set until the last character has
            // landed and the buttons settle only once.
            await this.typeWrite('prompt', next);
        } catch (e) {
            // The api client toasts the server's own message when there is
            // one. When there is not -- a bare 404 because an admin switched
            // the feature off mid-session, or a malformed response -- it
            // stays silent, and a button that does nothing looks broken.
            if (!e?.response?.data?.message) {
                toast.error(__('Could not write a prompt. Please try again.'));
            }
        } finally {
            this.promptMode = null;
        }
    },
};
