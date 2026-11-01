'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { listResources } from './helpers';

export function planSnapshowView() {
    Alpine.data('plansnapshot', (snapshot) => ({
        tab: 'overview',
        snapshot: snapshot,
        isProcessing: false,
        orders: [],

        init() {
            if (!this.snapshot.config.coach) {
                this.snapshot.config.coach = {
                    is_enabled: true,
                    monthly_cost_cap: null
                };
            }

            this.getOrders();
        },
        getOrders() {
            api.get(`/orders?plan_snapshot=${this.snapshot.id}&sort=created_at:desc&limit=3`)
                .then(response => {
                    this.orders = response.data.data;
                });
        },

        resync() {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;

            api.post(`/plan-snapshots/${this.snapshot.id}/resync`)
                .then(response => {
                    this.isProcessing = false;
                    this.snapshot = response.data;
                    window.modal.close();
                })
                .catch(error => this.isProcessing = false);
        },

        assistants: null,
        async fetchAssistants() {
            if (this.assistants == null) {
                this.assistants = await listResources('/assistants', { scope: 'system' });
            }

            return this.assistants;
        },

        connectors: null,
        async fetchConnectors() {
            if (this.connectors == null) {
                this.connectors = await listResources('/connectors', { scope: 'catalogue' });
            }
        },

        presets: null,
        async fetchPresets() {
            if (this.presets == null) {
                this.presets = await listResources('/presets');
            }
        }
    }))
}
