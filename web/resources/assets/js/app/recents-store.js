'use strict';

import Alpine from 'alpinejs';
import api from './api';

/**
 * The Recents list.
 *
 * Owned here rather than by each tool component, because Recents also has to
 * appear on pages that are part of a tool but are not the tool itself — the
 * voice picker, the preset list — where the page's x-data is the generic
 * `list()` component and there is no tool to borrow a history array from.
 *
 * Tools keep the list current through add/upsert/remove as they generate,
 * rename and delete. Ordering is newest-first everywhere; before this was
 * centralised half the tools appended instead, so new items landed at the
 * bottom of the sidebar.
 */
export function initRecentsStore() {
    Alpine.store('recents', {
        /** Library API type of the tool this page belongs to, e.g. 'images'. */
        type: null,

        items: [],

        /**
         * Pinned items, fetched on their own so they lead the list however old
         * they are. Kept apart from `items`, whose last row is the paging cursor.
         */
        pinned: [],

        pinnedLoaded: false,

        /** True once the last page of results has been seen. */
        loaded: false,

        isFetching: false,

        /** Items per request. Matches what the tools used to ask for. */
        limit: 25,

        /**
         * Bumped whenever what the list holds stops applying — another tool,
         * private mode switched. A response that left under an older one is
         * dropped on arrival: it answers a question nobody is asking any
         * more, and merging it would mix the regular list into the private
         * one, or the other way round.
         */
        generation: 0,

        configure(type) {
            if (this.type === type) {
                return;
            }

            this.type = type;
            this.clear();
        },

        clear() {
            this.generation++;
            this.items = [];
            this.pinned = [];
            this.pinnedLoaded = false;
            this.loaded = false;
            this.isFetching = false;
        },

        /** Most recently pinned on top. */
        get pinnedOrdered() {
            return this.pinned
                .filter(i => i.is_pinned)
                .sort((a, b) => (b.pinned_at || 0) - (a.pinned_at || 0));
        },

        /** Everything not pinned, newest first as fetched. */
        get unpinned() {
            const ids = new Set(this.pinnedOrdered.map(i => i.id));

            return this.items.filter(i => !ids.has(i.id) && !i.is_pinned);
        },

        /** Pinned first, then everything else. */
        get ordered() {
            return [...this.pinnedOrdered, ...this.unpinned];
        },

        fetchPinned() {
            if (!this.type || this.pinnedLoaded) {
                return Promise.resolve();
            }

            this.pinnedLoaded = true;

            return api.get(`/library/${this.type}`, { pinned: 1, limit: 50 })
                .then(response => response.json())
                .then(list => {
                    for (const item of list.data || []) {
                        // Only conversation resources carry the flag; the
                        // filter already says these are pinned.
                        item.is_pinned ??= true;

                        if (!this.pinned.some(i => i.id === item.id)) {
                            this.pinned.push(item);
                        }
                    }
                })
                .catch(() => {});
        },

        /** Pin or unpin: the row moves between the pinned group and the rest. */
        setPinned(item, pinned) {
            item.is_pinned = pinned;
            item.pinned_at = pinned ? Math.floor(Date.now() / 1000) : null;

            if (pinned && !this.pinned.includes(item)) {
                this.pinned.push(item);
            }

            if (!pinned) {
                this.pinned = this.pinned.filter(i => i.id !== item.id);

                if (!this.items.some(i => i.id === item.id)) {
                    this.items.unshift(item);
                }
            }
        },

        fetch() {
            if (!this.type || this.loaded || this.isFetching) {
                return Promise.resolve();
            }

            // Private mode on but nothing written yet: the session does not
            // exist, so it has no history to ask for. Items made from here
            // on arrive through add().
            const privateMode = Alpine.store('privateMode');

            if (privateMode?.active && !privateMode.sessionId) {
                this.loaded = true;
                return Promise.resolve();
            }

            this.isFetching = true;

            const generation = this.generation;
            const params = { limit: this.limit };

            if (this.items.length > 0) {
                params.starting_after = this.items[this.items.length - 1].id;
            }

            return api.get(`/library/${this.type}`, params)
                .then(response => response.json())
                .then(list => {
                    if (generation !== this.generation) {
                        return;
                    }

                    const data = list.data || [];

                    // Guard against a page arriving twice: the cursor is the
                    // last id we hold, but a concurrent add() can shift it.
                    for (const item of data) {
                        if (!this.find(item.id)) {
                            this.items.push(item);
                        }
                    }

                    if (data.length < this.limit) {
                        this.loaded = true;
                    }
                })
                .catch(() => {})
                .finally(() => {
                    if (generation === this.generation) {
                        this.isFetching = false;
                    }
                });
        },

        /**
         * Start over and refetch. Private mode changing swaps what the list
         * may show — the session's items, or everything but them — so what is
         * held no longer applies.
         */
        reset() {
            this.clear();

            return this.fetch();
        },

        /**
         * Whether an item belongs in the list as private mode stands: the
         * session's items while it is on, everything else while it is off.
         * Items that do not say (older payloads) are let through.
         */
        belongs(item) {
            if (typeof item.is_temporary !== 'boolean') {
                return true;
            }

            return item.is_temporary === !!Alpine.store('privateMode')?.active;
        },

        find(id) {
            return this.items.find(i => i.id === id)
                || this.pinned.find(i => i.id === id)
                || null;
        },

        /** A newly created item goes to the top. */
        add(item) {
            if (!item || !item.id || this.find(item.id) || !this.belongs(item)) {
                return;
            }

            this.items.unshift(item);
        },

        /**
         * Copy a changed item's fields onto the row, in place. Assigning the
         * row wholesale would break the identity the tools rely on, and copying
         * keeps a row the sidebar is already rendering reactive.
         */
        upsert(item) {
            if (!item || !item.id) {
                return;
            }

            const row = this.find(item.id);

            if (!row) {
                // add() keeps out what does not belong: a saved chat opened
                // in private mode, or a private reply landing after the mode
                // went off.
                return this.add(item);
            }

            if (row !== item) {
                Object.assign(row, item);
            }
        },

        remove(id) {
            const index = this.items.findIndex(i => i.id === id);

            if (index >= 0) {
                this.items.splice(index, 1);
            }

            this.pinned = this.pinned.filter(i => i.id !== id);
        },
    });
}
