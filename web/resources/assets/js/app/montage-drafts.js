'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { __ } from '../base/translate';
import { toast } from '../base/toast';

/**
 * The edits left to finish (t30), above the films of the Library's « Montages » tab: those never rendered, and
 * those a person left changes on that were not rendered. Each opens in the montage editor, which picks its draft up.
 */
export function montageDraftsView() {
    Alpine.data('montageDrafts', () => ({
        drafts: [],
        loaded: false,
        /** The draft the person is being asked about, or null. */
        asking: null,
        discarding: false,

        async init() {
            try {
                const response = await api.get('/missions/montage-drafts', {}, { errorHandler: false });
                this.drafts = response.data?.data || [];
            } catch {
                // The films below stay: a list that cannot be read is simply not shown.
                this.drafts = [];
            }
            this.loaded = true;
        },

        href(draft) {
            return `app/missions/${draft.mission_id}/timelines/${draft.timeline_id}`;
        },

        discardLabel(draft) {
            return draft.discard === 'montage' ? __('Delete this montage') : __('Discard the changes');
        },

        discardMessage(draft) {
            return draft.discard === 'montage'
                ? __(':name was never rendered: it will be deleted, with its draft. This can’t be undone.').replace(':name', draft.name)
                : __('The changes not rendered on :name will be lost. The rendered film stays as it is.').replace(':name', draft.name);
        },

        async discard(draft) {
            this.discarding = true;
            try {
                await api.delete(`/missions/${draft.mission_id}/timelines/${draft.timeline_id}`, { errorHandler: false });
                this.drafts = this.drafts.filter((item) => item !== draft);
                this.asking = null;
                toast.success(draft.discard === 'montage' ? __('Montage deleted.') : __('Changes discarded.'));
            } catch (error) {
                toast.error(error?.response?.data?.message || __('This could not be done. Try again in a moment.'));
            } finally {
                this.discarding = false;
            }
        },

        state(draft) {
            return draft.kind === 'new' ? __('Never rendered') : __('Changes not rendered');
        },

        shots(draft) {
            return draft.clips === 1 ? __('1 shot') : __(':count shots').replace(':count', draft.clips);
        },

        saved(draft) {
            const when = new Date(draft.saved_at * 1000);
            const lang = document.documentElement.lang || undefined;
            return __('Saved :date').replace(':date', `${when.toLocaleDateString(lang, { day: 'numeric', month: 'short' })}, ${when.toLocaleTimeString(lang, { hour: '2-digit', minute: '2-digit' })}`);
        },
    }));
}
