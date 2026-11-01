`use strict`;

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { __, p__ } from '../base/translate';
import { SHELVES, SHELF_SIZE, shelfId } from '../base/composio-shelves';

export const MINE_SIZE = 8;

/**
 * The page's two lists of apps (Composio, rendered by the server). Yours:
 * the connected ones. Browse: everything offered, what is still to connect
 * first -- a catalogue that empties as you connect reads as lost. The one
 * search narrows both. MCP servers live on the Connectors page (k06).
 */
export function connectorLists(apps, query) {
    const needle = String(query || '').trim().toLowerCase();
    const keep = text => needle === '' || String(text).toLowerCase().includes(needle);

    return {
        mine: (apps || [])
            .filter(app => app.connected && keep(`${app.label} ${app.slug}`))
            .map(app => ({ kind: 'app', key: 'app:' + app.slug, app })),
        browse: (apps || [])
            .filter(app => keep(`${app.label} ${app.slug} ${app.category || ''} ${app.description || ''}`))
            .map(app => ({ kind: 'app', key: 'app:' + app.slug, app, done: !!app.connected }))
            .sort((a, b) => a.done - b.done),
    };
}

/**
 * Browse laid out as the store shelves of the admin catalogue: one shelf per
 * category, in the catalogue's order, then the categories it does not name.
 */
export function shelvesOf(entries) {
    const known = new Map(SHELVES.filter(([id]) => id).map(([id, label], index) => [id, { index, label }]));
    const shelves = new Map();
    for (const entry of entries) {
        const id = shelfId(entry.app.category) || 'other';
        if (!shelves.has(id)) {
            const raw = String(entry.app.category || '').trim();
            shelves.set(id, {
                id,
                order: known.get(id)?.index ?? (id === 'other' ? Infinity : SHELVES.length),
                label: known.get(id)?.label() ?? (raw ? raw.charAt(0).toUpperCase() + raw.slice(1) : __('Others')),
                items: [],
            });
        }
        shelves.get(id).items.push(entry);
    }
    return [...shelves.values()].sort((a, b) => a.order - b.order || a.label.localeCompare(b.label));
}

export function composioCatalogueView() {
    Alpine.data('composioCatalogue', (apps = [], strings = {}) => ({
        apps,
        q: '',
        mineAll: false,
        shown: {},
        pending: null,
        disconnectTarget: null,
        actionsApp: null,
        actions: null,
        actionsFailed: false,

        get lists() { return connectorLists(this.apps, this.q); },
        get mine() { return this.mineAll ? this.lists.mine : this.lists.mine.slice(0, MINE_SIZE); },
        get shelves() { return shelvesOf(this.lists.browse); },
        visible(shelf) { return shelf.items.slice(0, this.shown[shelf.id] ?? SHELF_SIZE); },
        hidden(shelf) { return shelf.items.slice(this.shown[shelf.id] ?? SHELF_SIZE); },
        more(shelf) { this.shown[shelf.id] = (this.shown[shelf.id] ?? SHELF_SIZE) + 12; },

        /** « See Airtable, ClickUp and 68 more », as the admin catalogue says it. */
        moreLabel(shelf) {
            const rest = this.hidden(shelf);
            const names = rest.slice(0, 2).map(entry => entry.app.label);
            return rest.length > 2
                ? p__('composio', 'See :names and :count more').replace(':names', names.join(', ')).replace(':count', (rest.length - 2).toLocaleString())
                : p__('composio', 'See :names').replace(':names', names.join(', '));
        },

        /**
         * The row only goes once the server confirms the revocation: removing
         * it first would show an account gone while it is still live at Composio.
         */
        disconnect(slug) {
            if (this.pending) return;
            this.disconnectTarget = slug;
            window.modal.open('composio-disconnect-modal');
        },

        confirmDisconnect() {
            const slug = this.disconnectTarget;
            if (this.pending || !slug) return;
            this.pending = slug;

            api.delete(`/account/composio/${encodeURIComponent(slug)}`)
                .then(() => {
                    toast.success(strings.disconnect_success);
                    window.location.reload();
                })
                .catch(() => {
                    this.pending = null;
                    window.modal.close();
                    toast.error(strings.disconnect_error);
                });
        },

        /** Toujours / Demander / Jamais for each action of a connected app (k07). */
        openActions(app) {
            this.actionsApp = app;
            this.actions = null;
            this.actionsFailed = false;
            window.modal.open('composio-actions');

            api.get(`/account/composio/${encodeURIComponent(app.slug)}/actions`)
                .then(response => { this.actions = response.data.data; })
                .catch(() => { this.actionsFailed = true; });
        },

        setPermission(action, permission) {
            const previous = action.permission;
            if (previous === permission) return;
            action.permission = permission;

            api.post(`/account/composio/${encodeURIComponent(this.actionsApp.slug)}/actions`, { action: action.slug, permission })
                // A choice moves the action ahead (trou n°17): the list is read again in its new order.
                .then(() => api.get(`/account/composio/${encodeURIComponent(this.actionsApp.slug)}/actions`))
                .then(response => { this.actions = response.data.data; })
                .catch(() => {
                    action.permission = previous;
                    toast.error(strings.permission_error);
                });
        },

        /** How many actions the AI receives, out of all those shown (trou n°17). */
        offeredCount() {
            return (this.actions || []).filter(action => action.offered).length;
        },

        /** Letters for an app without a logo: « Google Drive » → « GD ». */
        initials(name) {
            return String(name || '?').replace(/[^\p{L}\p{N} ]/gu, ' ').trim().split(/\s+/).slice(0, 2).map(word => word[0]).join('').toUpperCase() || '?';
        },
    }));
}
