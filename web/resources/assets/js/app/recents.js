'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';
import { ItemState } from './item-state';
import { itemActions } from './item-actions';

/**
 * Sidebar "Recents" section.
 *
 * The list itself lives in the `recents` store, so this renders the same on a
 * tool page and on a page that merely belongs to a tool (the voice picker, the
 * preset list) where there is no tool component to borrow from.
 *
 * Where a tool component *is* present it still lends `select()` and `remove()`
 * through the Alpine scope chain, so opening a row stays a client-side switch
 * rather than a page load. `config.select` says whether to expect them.
 *
 * `config` is passed in from the template and describes the current tool:
 *   { item_url, library_url, api_type }
 *
 * `labels` maps a State value to its translated name, built in the template
 * because the Twig helpers carry translation context that JS `__()` does not.
 *
 * Rename, share, delete, read/unread and the popover itself come from
 * `itemActions()`, shared with the tool head bar so the two menus agree.
 */
export function recentsView() {
    Alpine.data('recents', (config = {}, labels = {}) => ({
        ...itemActions(),

        config: config,
        statusLabels: labels,

        // Declared here rather than in itemActions(): that object is consumed
        // with spread, which would invoke this getter before Alpine binds.
        get store() {
            return this.$store.recents;
        },

        get items() {
            return this.store.ordered;
        },

        get pinnedItems() {
            return this.store.pinnedOrdered;
        },

        get recentItems() {
            return this.store.unpinned;
        },

        get loaded() {
            return this.store.loaded;
        },

        fetchMore() {
            this.store.fetch();
        },

        init() {
            this.store.configure(this.config.api_type);
            this.store.fetchPinned();
            this.store.fetch();

            // Deliberately an effect rather than $watch('conversation') /
            // $watch('preview'): $watch compiles its argument as an expression,
            // so a name the tool does not define throws a ReferenceError, and
            // its deep comparison JSON.stringify()s the value, which blows up
            // on chat's PreviewController (circular el/controller reference).
            // Reading the properties here tracks them without either problem.
            this.$nextTick(() => {
                Alpine.effect(() => {
                    this.readOpenItem();
                    this.syncOpenRow();
                });
            });
        },

        /**
         * The open item counts as read — on load, when another row is selected,
         * and when a generation finishes while the user is looking at it.
         */
        readOpenItem() {
            const item = this.currentItem();

            if (!item || this.manualUnread[item.id]) {
                return;
            }

            this.markRead(item);
        },

        /**
         * The open item and its Recents row are separate objects, and history
         * is fetched async, so the row usually arrives after the open item was
         * already marked read. Carry the state across without a second request.
         */
        syncOpenRow() {
            const item = this.currentItem();

            if (!item) {
                return;
            }

            const row = this.store.find(item.id);

            if (row && row !== item && row.state !== item.state) {
                row.state = item.state;
            }
        },

        /**
         * The open library item, if there is one. Guarded by an id check
         * because `preview` is not a library item in every tool — in chat it
         * is a PreviewController element.
         */
        currentItem() {
            const candidates = [this.conversation, this.preview];

            for (const candidate of candidates) {
                if (candidate && typeof candidate.id === 'string') {
                    return candidate;
                }
            }

            return null;
        },

        /**
         * Avatawork keeps pinned items at the top of Recents. Optimistic, like
         * read/unread: the row moves at once and moves back if the save fails.
         */
        togglePin(item) {
            const pinned = !item.is_pinned;
            const previous = item.pinned_at || null;

            this.closeMenu();
            this.store.setPinned(item, pinned);

            api.post(`/library/${item.id}`, { is_pinned: pinned })
                .catch(() => {
                    this.store.setPinned(item, !pinned);
                    item.pinned_at = previous;
                    toast.error(__('The pin could not be saved.'));
                });
        },

        statusLabel(item) {
            // Falls back to the "completed" label, which is the same case the
            // dot falls back to when an item carries no state at all.
            return this.statusLabels[item.state]
                ?? this.statusLabels[ItemState.COMPLETED]
                ?? '';
        },

        /**
         * Open a row: seen items stop being unread. Pages that are part of a
         * tool but are not the tool itself have no select(), so they navigate.
         */
        open(item) {
            this.markRead(item);

            if (this.isCurrent(item)) {
                return;
            }

            if (!this.config.select) {
                window.location.href = this.itemUrl(item);
                return;
            }

            this.select(item);
        },
    }));
}
