'use strict';

import api from './api';
import { isAgentConversation } from './conversation-kind';
import { toast } from '../base/toast';
import { __ } from '../base/translate';
import { isUnread, isSuccess, ItemState } from './item-state';

/**
 * The actions that can be taken on a library item: rename, share, delete,
 * read/unread, open in a new tab, and the popover that offers them.
 *
 * Shared because the same set is reachable from two places — the Recents row
 * menu in the left nav and the "…" menu in the tool head bar — and they have
 * to agree. Spread into an Alpine component:
 *
 *     Alpine.data('recents', (config) => ({ ...itemActions(), config, … }))
 *
 * The host component supplies:
 *   config       { api_type, item_url, select, delete_modal }
 *   currentItem() the open library item, or null
 *   select(item) / remove(item)  lent by the tool through the Alpine scope
 *                                chain, when `config.select` says to expect them
 *
 * Note: no getters below. The result is consumed with object spread, and spread
 * *invokes* getters rather than carrying them across — `get store()` here read
 * `this.$store` before Alpine had bound the component and took the whole
 * component down with it. Anything lazy has to be a method.
 */
export function itemActions() {
    return {
        isAgentConversation,
        // Inline rename
        renamingId: null,
        renameValue: '',

        // A single popover, positioned fixed so a scrolling container cannot
        // clip it. `menu` holds the item it belongs to.
        menu: null,
        menuX: 0,
        menuY: 0,
        menuUp: false,
        menuEnd: false,

        // Delete confirmation
        pendingDelete: null,
        isRemoving: false,

        // Save (make a private-mode item permanent)
        isSaving: false,

        // Ids the user explicitly marked unread, so the "opening it reads it"
        // rule does not immediately undo them while the item stays open.
        manualUnread: {},

        itemUrl(item) {
            return `${this.config.item_url}/${item.id}`;
        },

        isCurrent(item) {
            const current = this.currentItem();
            return !!current && !!item && current.id === item.id;
        },

        /**
         * The same item is usually held twice — once as the open item and once
         * as a Recents row — and they are separate objects. Carry a change to
         * whichever copy is not the one acted on.
         */
        syncTwin(item, patch) {
            const twin = item === this.currentItem()
                ? this.$store.recents.find(item.id)
                : this.currentItem();

            if (twin && twin !== item && twin.id === item.id) {
                Object.assign(twin, patch);
            }
        },

        // Read state ---------------------------------------------------------

        /** Only a finished item has a meaningful read state. */
        canToggleRead(item) {
            return !!item && isSuccess(item.state);
        },

        markUnread(item) {
            this.closeMenu();

            if (!item || item.state !== ItemState.COMPLETED) {
                return;
            }

            this.manualUnread[item.id] = true;
            this.setRead(item, false);
            // From the head bar the dot sits in a closed side menu: say it happened (r28).
            toast.success(__('Marked as unread.'));
        },

        markReadFromMenu(item) {
            this.closeMenu();
            this.markRead(item);
        },

        /**
         * Optimistic: the dot updates immediately and a failed request just
         * leaves the previous state, which the user can retry from the menu.
         */
        setRead(item, read) {
            const next = read ? ItemState.COMPLETED : ItemState.UNREAD;

            item.state = next;
            this.syncTwin(item, { state: next });

            api.post(`/library/${item.id}`, { read: read })
                .catch(() => {});
        },

        /**
         * Clear the unread marker. Optimistic: the dot updates immediately and
         * a failed request just leaves the item unread, which is recoverable by
         * opening it again.
         */
        markRead(item) {
            if (!item) {
                return;
            }

            delete this.manualUnread[item.id];

            if (!isUnread(item.state)) {
                return;
            }

            this.setRead(item, true);
        },

        // Popover ------------------------------------------------------------

        /**
         * `align` is 'start' for a row menu, which hangs off the button's left
         * edge, or 'end' for the head bar's "…", which is flush against the
         * right of the window and has to hang the other way.
         */
        toggleMenu(item, event, align = 'start') {
            if (this.menu && this.menu.id === item.id) {
                return this.closeMenu();
            }

            const rect = event.currentTarget.getBoundingClientRect();
            const spaceBelow = window.innerHeight - rect.bottom;

            this.menuUp = spaceBelow < 280;
            this.menuEnd = align === 'end';
            this.menuX = this.menuEnd
                ? window.innerWidth - rect.right
                : rect.left;
            this.menuY = Math.max(8, this.menuUp
                ? window.innerHeight - rect.top
                : rect.bottom);
            this.menu = item;
        },

        closeMenu() {
            this.menu = null;
        },

        /**
         * Single-letter shortcuts for the open menu — R to rename, D to
         * delete, and so on.
         *
         * Dispatched here rather than by the shortcut controller because the
         * condition is `this.menu`: per-component state the singleton cannot
         * see, and there are two of these menus on a chat page at once. The
         * keys and the user's opt-outs still come from the registry, so the
         * settings page governs these exactly like any other shortcut.
         *
         * A method, not a getter — see the note at the top of this file.
         */
        menuKeydown(event) {
            if (!this.menu || this.renamingId) {
                return;
            }

            const shortcuts = window.shortcuts;

            if (!shortcuts || shortcuts.isTyping(event)) {
                return;
            }

            const id = shortcuts.matchIn('item', event);

            if (!id) {
                return;
            }

            const item = this.menu;

            // Each case mirrors the condition the matching menu row is
            // rendered under, so a key can never reach an action the menu is
            // not currently offering.
            switch (id) {
                case 'item_rename':
                    this.startRename(item);
                    break;

                case 'item_delete':
                    this.confirmRemove(item);
                    break;

                case 'item_share':
                    if (!this.config.select || item.is_temporary) return;
                    this.share(item);
                    break;

                case 'item_new_tab':
                    this.openInNewTab(item);
                    break;

                case 'item_read':
                    if (!this.canToggleRead(item)) return;

                    if (isUnread(item.state)) {
                        this.markReadFromMenu(item);
                    } else {
                        this.markUnread(item);
                    }
                    break;

                default:
                    return;
            }

            event.preventDefault();
            event.stopPropagation();
        },

        /** Inline style for the popover, given where toggleMenu() put it. */
        menuStyle() {
            // .menu pins `end-0`; the other side has to be released or the
            // popover stretches to the window's edge instead of fitting its rows.
            const x = this.menuEnd
                ? `right:${this.menuX}px;left:auto`
                : `left:${this.menuX}px;right:auto`;

            // Above the page's own layers (the chat composer, sticky bars).
            return this.menuUp
                ? `position:fixed;z-index:50;${x};bottom:${this.menuY}px;top:auto;margin:0 0 0.25rem 0`
                : `position:fixed;z-index:50;${x};top:${this.menuY}px;margin:0.25rem 0 0 0`;
        },

        // Actions ------------------------------------------------------------

        openInNewTab(item) {
            this.closeMenu();
            window.open(this.itemUrl(item), '_blank', 'noopener');
        },

        share(item) {
            this.closeMenu();

            // audience.twig is bound to the tool's current item, so the item
            // has to become current before the modal can act on it.
            if (this.config.select && !this.isCurrent(item)) {
                this.select(item);
            }

            // Avatawork: library items — or the tool's own `access_type` —
            // are shared through the scoped access panel
            // (snippets/audience.twig renders no audience modal for them).
            if (window.openResourceAccessPanel && item?.id) {
                window.openResourceAccessPanel(this.config.access_type || 'library_item', item.id);
                return;
            }

            window.modal.open('audience-modal');
        },

        /**
         * Keep a private-mode item: it leaves the session, stops expiring and
         * becomes shareable. It stays in this session's Recents until the
         * list is next fetched, where it then shows up outside private mode.
         */
        save(item) {
            this.closeMenu();

            if (!item || !item.is_temporary || this.isSaving) {
                return;
            }

            this.isSaving = true;

            api.post(`/library/${item.id}`, { temporary: false })
                .then(() => {
                    const patch = { is_temporary: false, expires_at: null };

                    Object.assign(item, patch);
                    this.syncTwin(item, patch);

                    toast.show(__('Saved. It will be kept after private mode.'), 'ti ti-device-floppy');
                })
                .catch(() => {})
                .finally(() => this.isSaving = false);
        },

        startRename(item) {
            this.closeMenu();
            this.renameValue = item.title || '';
            this.renamingId = item.id;
        },

        cancelRename() {
            this.renamingId = null;
            this.renameValue = '';
        },

        commitRename(item) {
            if (this.renamingId !== item.id) {
                return;
            }

            const title = this.renameValue.trim();
            this.cancelRename();

            if (!title || title === item.title) {
                return;
            }

            // Avatawork: an item that is not a library item names the tool's
            // own rename method, as `remove_fn` does for deletion.
            const rename = this.config.rename_fn && this[this.config.rename_fn];
            if (typeof rename === 'function') {
                return rename.call(this, item, title);
            }

            api.post(`/library/${item.id}`, { title: title })
                .then(response => response.json())
                .then(resp => {
                    const updated = resp.data ?? resp;

                    item.title = updated.title;
                    this.syncTwin(item, { title: updated.title });
                })
                .catch(() => {});
        },

        confirmRemove(item) {
            this.closeMenu();
            this.pendingDelete = item;
            window.modal.open(this.config.delete_modal || 'recents-delete-modal');
        },

        deleteItem(item) {
            // The tool's own remove() clears the open item and rewrites the
            // URL, which is only correct when the deleted item IS the open one.
            // Tools do not agree on the name — writer calls theirs
            // deleteDocument() — so the template can say which one.
            if (this.isCurrent(item)) {
                const fn = this[this.config.remove_fn || 'remove'];

                if (typeof fn === 'function') {
                    return fn.call(this, item);
                }
            }

            this.isRemoving = true;

            api.delete(`/library/${this.config.api_type}/${item.id}`)
                .then(() => {
                    this.$store.recents.remove(item.id);
                    // Other lists holding the item (a studio's Créations feed)
                    // drop it on this.
                    window.dispatchEvent(new CustomEvent('library-item-deleted', { detail: { id: item.id } }));

                    window.modal.close();
                    this.pendingDelete = null;
                    this.isRemoving = false;

                    toast.show(__('Item has been deleted successfully.'), 'ti ti-trash');
                })
                .catch(() => this.isRemoving = false);
        },
    };
}
