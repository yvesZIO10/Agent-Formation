'use strict';

import Alpine from 'alpinejs';
import api from './api.js';

export function audienceView() {
    Alpine.data('audience', (item) => ({
        item,
        isProcessing: null,

        /**
         * `visibility` says who can reach the item; `community` says whether
         * it is listed in the feed (V5). The server refuses a listed item
         * that is not public.
         */
        changeAudience(visibility, community = false) {
            this.isProcessing = community ? 'community' : visibility;

            api.post(`/library/${this.item.id}`, { visibility, community })
                .then((response) => response.json())
                .then((response) => {
                    window.modal.close();
                    this.item = response;
                })
                .finally(() => {
                    this.isProcessing = null;
                });
        },

        get isShared() {
            return !!this.item.is_community;
        },
    }));
}
