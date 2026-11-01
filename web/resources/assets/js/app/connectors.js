'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';

/** The order groups are shown in; unavailable tools come last. */
const GROUPS = ['read_only', 'write', 'other'];

/**
 * Requests made from a form in a modal handle their own errors: the
 * default handler closes the modal, and would throw away what was typed.
 */
const QUIET = { errorHandler: false };

function showError(error) {
    toast.error(error?.message || __('Something went wrong. Please try again.'));
}

export function connectorsView() {
    /**
     * The member's connectors (Yours) and the ones they can add (Discover),
     * the latter grouped by category.
     */
    /** The connectors to add (Discover) and the member's connections. */
    Alpine.data('connectorList', (tab) => ({
        connectors: null,
        query: '',
        tab: tab,
        category: null,

        // Read by the filter bar's reset button.
        isLoading: false,

        get isFiltered() {
            return !!this.query;
        },

        init() {
            this.category = new URLSearchParams(window.location.search).get('category');

            // The filter bar holds the search and the tab, and keeps them in
            // the URL.
            window.addEventListener('lc.filtered', (e) => {
                this.query = e.detail.query || '';

                if (e.detail.tab && e.detail.tab != this.tab) {
                    this.switchTab(e.detail.tab);
                }
            });

            api.get('/connectors')
                .then(response => this.connectors = response.data.data);

            this.$watch('category', () => this.syncUrl());
        },

        setTab(tab) {
            this.switchTab(tab);
            window.dispatchEvent(new CustomEvent('lc.set', { detail: { tab } }));
        },

        switchTab(tab) {
            if (this.tab != tab) {
                this.category = null;
            }

            this.tab = tab;
        },

        syncUrl() {
            const url = new URL(window.location.href);

            if (this.category) {
                url.searchParams.set('category', this.category);
            } else {
                url.searchParams.delete('category');
            }

            window.history.replaceState(null, '', url);
        },

        matches(connector) {
            const query = this.query.trim().toLowerCase();

            return !query
                || [connector.name, connector.tagline, connector.description, connector.publisher?.name, connector.server_url]
                    .some(value => (value || '').toLowerCase().includes(query));
        },

        /** Connections, and the servers the workspace added itself. */
        get connections() {
            return (this.connectors || [])
                .filter(c => (c.connection || c.is_custom) && this.matches(c));
        },

        /** Every connector offered to the member, connected or not. */
        get discoverable() {
            return (this.connectors || [])
                .filter(c => c.is_available && c.is_enabled);
        },

        /** The section a connector is listed under on Discover. */
        sectionOf(connector) {
            if (connector.is_custom) {
                return { id: 'custom', title: __('Custom') };
            }

            return {
                id: connector.category?.id || 'other',
                title: connector.category?.title || __('Other'),
            };
        },

        /**
         * Every section with something in it: the categories by name, then
         * "Other", then the workspace's own servers -- already on Yours.
         */
        get categories() {
            const byId = new Map();

            this.discoverable.forEach(c => {
                const section = this.sectionOf(c);
                const entry = byId.get(section.id) || { ...section, count: 0 };

                entry.count++;
                byId.set(section.id, entry);
            });

            const rank = id => ({ other: 1, custom: 2 }[id] || 0);

            return [...byId.values()].sort((a, b) =>
                rank(a.id) - rank(b.id) || a.title.localeCompare(b.title));
        },

        /** Discover's sections: one per category, or the one chosen. */
        get sections() {
            const items = this.discoverable.filter(c => this.matches(c));

            return this.categories
                .filter(c => !this.category || c.id === this.category)
                .map(c => ({
                    ...c,
                    // Verified first: those are the ones worth a look.
                    items: items
                        .filter(i => this.sectionOf(i).id === c.id)
                        .sort((a, b) => (b.is_verified ? 1 : 0) - (a.is_verified ? 1 : 0)),
                }))
                .filter(section => section.items.length > 0);
        },
    }));

    /** Other connectors in the same category, for a listing page. */
    Alpine.data('connectorRelated', (connector) => ({
        related: [],

        init() {
            if (!connector.category) {
                return;
            }

            api.get('/connectors').then(response => {
                this.related = response.data.data
                    .filter(c => c.id !== connector.id
                        && c.category?.id === connector.category.id
                        && c.is_available && c.is_enabled)
                    .slice(0, 6);
            });
        },
    }));

    /**
     * Adding a server by its address, or editing one the workspace added:
     * name and address, then a check of the server, then how it signs in.
     */
    Alpine.data('connectorForm', (connector = null, agents = []) => ({
        connector: connector,

        // Avatawork (k05): the Agents the connector can be opened to.
        agents: agents,
        step: connector ? 'configure' : 'details',
        model: {},
        clientMode: 'dynamic',
        report: null,
        isProbing: false,
        isProcessing: false,

        init() {
            this.reset();

            window.addEventListener('connector-updated', e => {
                this.connector = e.detail;
                this.reset();
            });

            // A check says nothing about an address it was not run on.
            this.$watch('model.server_url', () => this.report = null);
        },

        reset() {
            const c = this.connector || {};

            this.model = {
                name: c.name || '',
                server_url: c.server_url || '',
                description: c.description || '',
                auth_mode: c.auth_mode || 'none',
                oauth_client_id: c.oauth_client_id || '',
                oauth_client_secret: '',
                header_specs: (c.header_specs || []).map(h => ({ name: h.name, required: !!h.required, shared: !!h.shared, value: '' })),
                // Null: every Agent that accepts connectors.
                agent_ids: Array.isArray(c.agent_ids) ? [...c.agent_ids] : null,
            };

            this.clientMode = c.oauth_client_mode === 'manual' ? 'manual' : 'dynamic';
            this.step = c.id ? 'configure' : 'details';
            this.report = null;
        },

        authLabel(mode) {
            return {
                none: __('No sign-in'),
                oauth: __('Sign in first'),
                oauth_on_demand: __('Sign in when needed'),
            }[mode] || mode;
        },

        /** Whether a check step's detail is an HTTP status code. */
        isStatus(detail) {
            return /^\d{3}$/.test(detail || '');
        },

        /**
         * Check the server, and move on only if it was found; a failed
         * check stays on screen. An address already found is not checked
         * again.
         */
        next() {
            if (this.report?.found) {
                this.step = 'configure';
                return;
            }

            this.probe().then(() => {
                if (this.report?.found) {
                    this.step = 'configure';
                }
            });
        },

        probe() {
            if (this.isProbing || !this.model.server_url) {
                return Promise.resolve();
            }

            this.isProbing = true;
            this.report = null;

            return api.post('/connectors/probe', { server_url: this.model.server_url }, QUIET)
                .then(response => {
                    this.report = response.data;

                    // A new connector takes what the server reported.
                    if (!this.connector?.id && this.report.auth) {
                        this.model.auth_mode = this.report.auth;
                    }

                    if (this.report.client_id_required) {
                        this.clientMode = 'manual';
                    }
                })
                .catch(showError)
                .finally(() => this.isProbing = false);
        },

        payload() {
            const data = {
                name: this.model.name,
                server_url: this.model.server_url,
                description: this.model.description,
                auth_mode: this.model.auth_mode,
                header_specs: this.model.header_specs.map(h => ({ name: h.name, required: h.required })),
                // Workspace-wide values: an empty field keeps what is saved.
                shared_headers: Object.fromEntries(
                    this.model.header_specs.filter(h => h.name && h.value).map(h => [h.name, h.value])
                ),
                // null opens the connector to every Agent; otherwise the ids chosen (k05).
                agent_ids: Array.isArray(this.model.agent_ids) ? [...this.model.agent_ids] : null,
            };

            if (this.model.auth_mode !== 'none') {
                data.oauth_client_id = this.clientMode === 'manual' ? this.model.oauth_client_id : '';

                if (this.clientMode === 'manual' && this.model.oauth_client_secret) {
                    data.oauth_client_secret = this.model.oauth_client_secret;
                }
            }

            return data;
        },

        submit() {
            if (this.step === 'details') {
                this.next();
                return;
            }

            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;

            if (this.connector?.id) {
                api.patch(`/connectors/${this.connector.id}`, this.payload(), QUIET)
                    .then(response => {
                        window.dispatchEvent(new CustomEvent('connector-updated', { detail: response.data }));
                        window.modal.close();
                        toast.success(__('Changes saved successfully!'));
                    })
                    .catch(showError)
                    .finally(() => this.isProcessing = false);

                return;
            }

            api.post('/connectors', this.payload(), QUIET)
                .then(response => {
                    toast.defer(__('Connector added. Connect to it to start using its tools.'));
                    window.location.href = `/app/settings/connectors/${response.data.id}`;
                })
                .catch(error => {
                    showError(error);
                    this.isProcessing = false;
                });
        },
    }));

    /** One connector: connecting to it, and its tool permissions. */
    /**
     * One connector: its listing page, or its management page.
     *
     * @param options.manageAfterConnect  go to the management page once
     *   connected -- the listing page has nothing more to show.
     */
    Alpine.data('connectorView', (connector, options = {}) => ({
        connector: connector,
        options: options,
        headerValues: {},
        openGroups: {},
        isConnecting: false,
        isRefreshing: false,
        isDisconnecting: false,
        isDeleting: false,
        isSavingHeaders: false,

        init() {
            window.addEventListener('connector-updated', e => this.connector = e.detail);
        },

        get connection() {
            return this.connector.connection;
        },

        get tools() {
            return this.connection?.tools || [];
        },

        /**
         * Tool names for the listing: what the member's own connection
         * found, else what the listing says the server offers.
         */
        get toolNames() {
            const own = this.tools
                .filter(t => t.is_valid && !t.is_app_only)
                .map(t => t.remote_name);

            return own.length > 0 ? own : (this.connector.tool_preview || []);
        },

        /**
         * Groups that have tools, in order, then the tools only the server's
         * own interface calls, then the unavailable ones.
         */
        get groups() {
            const groups = GROUPS
                .map(key => ({
                    key,
                    tools: this.tools.filter(t => t.is_valid && !t.is_app_only && t.group === key),
                }))
                .filter(g => g.tools.length > 0);

            const appOnly = this.tools.filter(t => t.is_valid && t.is_app_only);

            if (appOnly.length > 0) {
                groups.push({ key: 'app_only', tools: appOnly });
            }

            const unavailable = this.tools.filter(t => !t.is_valid);

            if (unavailable.length > 0) {
                groups.push({ key: 'unavailable', tools: unavailable });
            }

            return groups;
        },

        /** Headers the member fills in; those with a shared value are not theirs. */
        get ownHeaders() {
            return (this.connector.header_specs || []).filter(h => !h.shared);
        },

        hasSaved(name) {
            return (this.connection?.headers || [])
                .some(h => h.toLowerCase() === name.toLowerCase());
        },

        /** Whether connecting needs values the member has not given yet. */
        needsHeaders() {
            return this.ownHeaders.some(h => h.required && !this.hasSaved(h.name));
        },

        groupPermission(group) {
            const values = [...new Set(group.tools.map(t => t.permission))];
            return values.length === 1 ? values[0] : 'custom';
        },

        connect() {
            if (this.needsHeaders()) {
                this.headerValues = {};
                window.modal.open('connector-headers');
                return;
            }

            this.doConnect({});
        },

        doConnect(headers) {
            if (this.isConnecting) {
                return;
            }

            this.isConnecting = true;

            api.post(`/connectors/${this.connector.id}/connect`, { headers }, QUIET)
                .then(response => {
                    if (response.data.authorization_url) {
                        // Stays "connecting" while the browser leaves.
                        window.location.href = response.data.authorization_url;
                        return;
                    }

                    if (this.options.manageAfterConnect) {
                        window.location.href = `/app/settings/connections/${response.data.connector.connection.id}`;
                        return;
                    }

                    this.connector = response.data.connector;
                    this.isConnecting = false;
                    window.modal.close();
                    toast.success(__('Connected'));
                })
                .catch(error => {
                    showError(error);
                    this.isConnecting = false;
                    this.reload();
                });
        },

        /** Save the header values entered in the modal. */
        saveHeaders() {
            const values = {};

            this.ownHeaders.forEach(h => {
                if (this.headerValues[h.name]) {
                    values[h.name] = this.headerValues[h.name];
                }
            });

            if (!this.connection || this.connection.state !== 'ready') {
                this.doConnect(values);
                return;
            }

            this.isSavingHeaders = true;

            api.patch(`/connectors/${this.connector.id}/connection`, { headers: values }, QUIET)
                .then(response => {
                    this.connector = response.data;
                    window.modal.close();
                    toast.success(__('Changes saved successfully!'));
                })
                .catch(showError)
                .finally(() => this.isSavingHeaders = false);
        },

        editHeaders() {
            this.headerValues = {};
            window.modal.open('connector-headers');
        },

        refresh() {
            if (this.isRefreshing) {
                return;
            }

            this.isRefreshing = true;

            api.post(`/connectors/${this.connector.id}/refresh`)
                .then(response => {
                    this.connector = response.data;
                    toast.success(__('Tools refreshed'));
                })
                .catch(() => this.reload())
                .finally(() => this.isRefreshing = false);
        },

        /** Pick up a state the server recorded while failing. */
        reload() {
            api.get(`/connectors/${this.connector.id}`, {}, { errorHandler: false })
                .then(response => this.connector = response.data)
                .catch(() => { });
        },

        toggle(el) {
            const status = this.connection.status == 1 ? 0 : 1;

            api.patch(`/connectors/${this.connector.id}/connection`, { status })
                .then(response => this.connector = response.data)
                .catch(() => el.checked = this.connection.status == 1);
        },

        setPermission(tool, permission) {
            if (tool.permission === permission) {
                return;
            }

            const previous = tool.permission;
            tool.permission = permission;

            api.patch(`/connectors/${this.connector.id}/tools/${tool.key}`, { permission })
                .catch(() => tool.permission = previous);
        },

        setGroupPermission(group, permission) {
            if (!permission || permission === 'custom') {
                return;
            }

            api.patch(`/connectors/${this.connector.id}/groups/${group.key}`, { permission })
                .then(response => this.connector = response.data);
        },

        disconnect() {
            this.isDisconnecting = true;

            // The connection's page goes with it: back to the listing.
            api.delete(`/connectors/${this.connector.id}/connection`)
                .then(() => {
                    toast.defer(__('Disconnected'));
                    window.location.href = `/app/settings/connectors/${this.connector.id}`;
                })
                .catch(() => this.isDisconnecting = false);
        },

        deleteConnector() {
            this.isDeleting = true;

            api.delete(`/connectors/${this.connector.id}`)
                .then(() => {
                    toast.defer(__('Connector removed.'));
                    window.location.href = '/app/settings/connections';
                })
                .catch(() => this.isDeleting = false);
        },
    }));
}
