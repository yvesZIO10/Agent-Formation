'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { listResources } from './helpers';
import { toast } from '../base/toast';

import { __ } from '../base/translate';

export function connectorsView() {
    /** Adding a connector to the catalogue, or editing one. */
    Alpine.data('connector', (connector = null) => ({
        connector: connector || {},
        model: {
            name: '',
            slug: '',
            tagline: '',
            description: '',
            icon_url: '',
            category_id: '',
            publisher_name: '',
            publisher_url: '',
            links: { documentation: '', support: '', privacy: '' },
            server_url: '',
            auth_mode: 'none',
            oauth_client_id: '',
            oauth_client_secret: '',
            oauth_scopes: '',
            header_specs: [],
            max_tools: null,
        },
        clientMode: 'dynamic',
        enabled: true,
        verified: false,
        categories: [],
        sharedValues: {},
        slugTouched: false,
        report: null,
        isProbing: false,
        isRefreshing: false,
        isProcessing: false,

        init() {
            listResources('/categories')
                .then(categories => this.categories = categories);

            if (!connector) {
                return;
            }

            this.model = {
                ...this.model,
                name: connector.name || '',
                slug: connector.slug || '',
                tagline: connector.tagline || '',
                description: connector.description || '',
                icon_url: connector.icon_url || '',
                category_id: connector.category?.id || '',
                publisher_name: connector.publisher?.name || '',
                publisher_url: connector.publisher?.url || '',
                links: {
                    documentation: connector.links?.documentation || '',
                    support: connector.links?.support || '',
                    privacy: connector.links?.privacy || '',
                },
                server_url: connector.server_url || '',
                auth_mode: connector.auth_mode || 'none',
                oauth_client_id: connector.oauth_client_id || '',
                oauth_client_secret: connector.oauth_client_secret || '',
                oauth_scopes: connector.oauth_scopes || '',
                header_specs: (connector.header_specs || []).map(h => ({ ...h })),
                max_tools: connector.max_tools,
            };

            this.sharedValues = { ...(connector.shared_headers || {}) };
            this.clientMode = connector.oauth_client_mode === 'manual' ? 'manual' : 'dynamic';
            this.enabled = connector.status == 1;
            this.verified = connector.verification == 1;
            this.slugTouched = true;
        },

        suggestSlug() {
            if (this.connector.id || this.slugTouched) {
                return;
            }

            this.model.slug = (this.model.name || '')
                .toLowerCase()
                .replace(/[^a-z0-9]+/g, '-')
                .replace(/^-+|-+$/g, '');
        },

        /** Whether a check step's detail is an HTTP status code. */
        isStatus(detail) {
            return /^\d{3}$/.test(detail || '');
        },

        probe() {
            if (this.isProbing || !this.model.server_url) {
                return;
            }

            this.isProbing = true;
            this.report = null;

            api.post('/connectors/probe', {
                server_url: this.model.server_url,
                headers: this.headerValues(),
            })
                .then(response => {
                    this.report = response.data;

                    // A new connector takes what the server reported.
                    if (!this.connector.id && this.report.auth) {
                        this.model.auth_mode = this.report.auth;
                    }

                    if (!this.connector.id && this.report.server_name) {
                        this.model.name = this.report.server_name;
                        this.suggestSlug();
                    }

                    if (this.report.client_id_required) {
                        this.clientMode = 'manual';
                    }
                })
                .finally(() => this.isProbing = false);
        },

        /** Reads the tool preview from the server again. */
        refreshTools() {
            if (this.isRefreshing) {
                return;
            }

            this.isRefreshing = true;

            api.post(`/connectors/${this.connector.id}/tool-preview`)
                .then(response => this.connector.tool_preview = response.data.tool_preview)
                .finally(() => this.isRefreshing = false);
        },

        /** Shared values typed in, for the headers still declared. */
        headerValues() {
            const values = {};

            this.model.header_specs.forEach(h => {
                if (h.name && this.sharedValues[h.name]) {
                    values[h.name] = this.sharedValues[h.name];
                }
            });

            return values;
        },

        payload() {
            const data = {
                name: this.model.name,
                tagline: this.model.tagline,
                description: this.model.description,
                icon_url: this.model.icon_url,
                category_id: this.model.category_id || null,
                publisher_name: this.model.publisher_name,
                publisher_url: this.model.publisher_url,
                links: { ...this.model.links },
                verification: this.verified ? 1 : 0,
                server_url: this.model.server_url,
                auth_mode: this.model.auth_mode,
                header_specs: this.model.header_specs.map(h => ({ name: h.name, required: !!h.required })),
                max_tools: this.model.max_tools === '' ? null : this.model.max_tools,
                status: this.enabled ? 1 : 0,
            };

            if (!this.connector.id) {
                data.slug = this.model.slug;
            }

            if (this.model.auth_mode !== 'none') {
                data.oauth_client_id = this.clientMode === 'manual' ? this.model.oauth_client_id : '';
                data.oauth_scopes = this.model.oauth_scopes;

                // An empty secret removes the saved one.
                if (this.clientMode === 'manual') {
                    data.oauth_client_secret = this.model.oauth_client_secret;
                }
            }

            // The form shows the saved values, so what it sends replaces
            // them; an empty set removes them.
            data.shared_headers = this.headerValues();

            return data;
        },

        submit() {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;

            const request = this.connector.id
                ? api.patch(`/connectors/${this.connector.id}`, this.payload())
                : api.post('/connectors', this.payload());

            request
                .then(response => {
                    if (this.connector.id) {
                        this.connector = response.data;
                        toast.success(__('Changes saved successfully!'));
                    } else {
                        toast.defer(__('Connector added successfully!'));
                        window.location = '/admin/connectors';
                    }
                })
                .finally(() => this.isProcessing = false);
        },
    }));
}
