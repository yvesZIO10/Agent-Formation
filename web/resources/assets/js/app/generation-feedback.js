'use strict';

import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';
import { PRODUCT_EVENTS, trackProductEvent } from './product-events';

const EMPTY_FEEDBACK = Object.freeze({
    itemId: null,
    sentiment: null,
    category: null,
    comment: '',
    status: null,
    loading: false,
    saving: false,
});

export function generationFeedbackBindings(surface) {
    return {
        feedback: { ...EMPTY_FEEDBACK },
        feedbackPanelOpen: false,

        generationFeedbackCategories: [
            'result_quality',
            'prompt_adherence',
            'visual_artifact',
            'audio_quality',
            'safety',
            'performance',
            'other',
        ],

        generationFeedbackCategoryLabel(category) {
            return ({
                result_quality: __('Result quality'),
                prompt_adherence: __("Prompt adherence"),
                visual_artifact: __('Visual artifact'),
                audio_quality: __('Audio quality'),
                safety: __('Safety'),
                performance: __('Generation time'),
                other: __('Other'),
            })[category] || category;
        },

        resetGenerationFeedback(itemId = null) {
            this.feedbackPanelOpen = false;
            this.feedback = { ...EMPTY_FEEDBACK, itemId };
        },

        loadGenerationFeedback(item) {
            if (!item?.id || ![3, 4, 6].includes(Number(item.state))) {
                this.resetGenerationFeedback(item?.id || null);
                return;
            }

            const itemId = item.id;
            this.resetGenerationFeedback(itemId);
            this.feedback.loading = true;

            api.get(`/generation-feedback/${itemId}`, {}, { errorHandler: false })
                .then((response) => {
                    if (this.feedback.itemId !== itemId) {
                        return;
                    }

                    const saved = response.data.feedback;
                    if (saved) {
                        this.feedback = {
                            ...this.feedback,
                            sentiment: saved.sentiment,
                            category: saved.category,
                            comment: saved.comment || '',
                            status: saved.status,
                        };
                    }
                })
                .finally(() => {
                    if (this.feedback.itemId === itemId) {
                        this.feedback.loading = false;
                    }
                });
        },

        selectGenerationFeedback(sentiment, item = this.preview) {
            if (!item?.id) {
                return false;
            }

            if (this.feedback.itemId !== item.id) {
                this.resetGenerationFeedback(item.id);
            }
            this.feedback.sentiment = sentiment;
            this.feedback.category ||= sentiment === 'useful' ? 'result_quality' : 'other';
            return true;
        },

        openGenerationFeedback(sentiment, item = this.preview) {
            if (!this.selectGenerationFeedback(sentiment, item)) {
                return;
            }

            this.feedbackPanelOpen = false;
            window.modal.open('generation-feedback');
        },

        openGenerationFeedbackPanel(sentiment, item = this.preview) {
            if (!this.selectGenerationFeedback(sentiment, item)) {
                return;
            }

            this.feedbackPanelOpen = true;
        },

        closeGenerationFeedbackPanel() {
            this.feedbackPanelOpen = false;
        },

        submitGenerationFeedback(closeModal = true) {
            if (!this.feedback.itemId || !this.feedback.sentiment || !this.feedback.category) {
                return;
            }

            this.feedback.saving = true;
            return api.post(`/generation-feedback/${this.feedback.itemId}`, {
                sentiment: this.feedback.sentiment,
                category: this.feedback.category,
                comment: this.feedback.comment,
                surface,
            }, {
                // The global API handler closes every modal on failure. A
                // feedback error must leave the result lightbox in place.
                errorHandler: (_response, message) => toast.error(message),
            }).then((response) => {
                this.feedback = {
                    ...this.feedback,
                    sentiment: response.data.sentiment,
                    category: response.data.category,
                    comment: response.data.comment || '',
                    status: response.data.status,
                    saving: false,
                };
                this.feedbackPanelOpen = false;
                if (closeModal) {
                    window.modal.close();
                }
                toast.success(__('Thanks, your feedback has been sent.'));
                trackProductEvent(PRODUCT_EVENTS.FEEDBACK_SENT, response.data.sentiment || '');
                window.dispatchEvent(new CustomEvent('avatawork:feedback-sent', {
                    detail: {
                        surface,
                        media_type: response.data.result_type,
                        sentiment: response.data.sentiment,
                    },
                }));
            }).catch((error) => {
                if (!error?.response?.data?.message) {
                    toast.error(__("We couldn’t send your feedback right now."));
                }
            }).finally(() => {
                this.feedback.saving = false;
            });
        },

        generationFeedbackSelected(sentiment, item = this.preview) {
            return this.feedback.itemId === item?.id
                && this.feedback.sentiment === sentiment;
        },
    };
}
