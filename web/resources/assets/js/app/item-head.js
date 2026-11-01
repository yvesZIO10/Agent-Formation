'use strict';

import Alpine from 'alpinejs';
import sidebar from '../base/sidebar';
import { itemActions } from './item-actions';

/**
 * The tool head bar: the open item's title, share, and the "…" overflow.
 *
 * Bound to whichever scope variable the tool keeps its open item in — `preview`
 * in most tools, `conversation` in chat, `docs[index]` in writer —
 * through the same `x-modelable` handshake `audience.twig` already uses, which
 * is what lets one snippet serve every tool.
 *
 * The actions themselves come from `itemActions()`, shared with the Recents row
 * menu so the two offer the same things and behave the same way.
 */
export function itemHeadView() {
    Alpine.data('itemHead', (item = null, config = {}) => ({
        ...itemActions(),

        item: item,
        config: config,

        /** Which pane the panel is showing, mirrored from the DOM. */
        pane: sidebar.key,

        init() {
            // The panel's state lives on <html>, not in a store, so the active
            // state of the Details toggle has to be told when it changes —
            // including by the panel's own close button.
            window.addEventListener('sidebar-change', e => this.pane = e.detail.key);
        },

        /** itemActions() asks the host which item is open; here there is one. */
        currentItem() {
            return this.item;
        },

        get isRenaming() {
            return !!this.item && this.renamingId === this.item.id;
        },

        get menuOpen() {
            return !!this.menu && !!this.item && this.menu.id === this.item.id;
        },

        // Panel ---------------------------------------------------------------

        isPaneOpen(key) {
            return this.pane === key && sidebar.isOpen(key);
        },

        togglePane(key) {
            this.closeMenu();
            sidebar.toggle(key);
            this.pane = sidebar.key;
        },

        closePane() {
            sidebar.close();
            this.pane = sidebar.key;
        },
    }));
}
