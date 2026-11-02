'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { listResources } from './helpers';

import { __ } from '../base/translate';

export function workspaceView() {
    Alpine.data('workspace', (workspace, ranges = [], range = 'last_30_days') => ({
        workspace: workspace,
        kindSelection: workspace.kind || 'shared',
        isProcessing: false,
        plans: [],
        orders: [],

        init() {
            this.getPlans();
            this.getOrders();
        },

        rename(name) {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;

            api.patch(`/workspaces/${this.workspace.id}`, { name: name })
                .then(response => {
                    this.workspace = response.data;
                    this.isProcessing = false;

                    toast.success(__('Workspace name updated!'));

                    window.modal.close();
                }).catch(error => this.isProcessing = false);
        },

        updateKind() {
            const confirmsSuggestedKind = this.workspace.kind_review_required
                && this.kindSelection === this.workspace.kind;

            if (this.isProcessing || (!confirmsSuggestedKind && this.kindSelection === this.workspace.kind)) {
                return;
            }
            // Passer en personnel coupe Microsoft 365 : la fenêtre de
            // confirmation appelle saveKind().
            if (this.kindSelection === 'personal') {
                window.modal.open('workspace-kind-modal');
                return;
            }

            this.saveKind();
        },

        saveKind() {
            if (this.isProcessing) {
                return;
            }

            const confirmsSuggestedKind = this.workspace.kind_review_required
                && this.kindSelection === this.workspace.kind;

            this.isProcessing = true;
            api.patch(`/workspaces/${this.workspace.id}`, { kind: this.kindSelection })
                .then(response => {
                    this.workspace = response.data;
                    this.kindSelection = response.data.kind;
                    toast.success(confirmsSuggestedKind
                        ? __('Workspace classification confirmed.')
                        : __('Workspace type updated.'));
                    window.modal.close();
                })
                .catch(() => {
                    this.kindSelection = this.workspace.kind;
                })
                .finally(() => this.isProcessing = false);
        },

        subscribe(plan_id) {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;

            api.post(`/subscriptions/`, {
                workspace_id: this.workspace.id,
                plan_id: plan_id
            })
                .then(response => {
                    this.workspace.subscription = response.data;
                    this.isProcessing = false;

                    toast.success(__('Subscription created successfully!'));

                    window.modal.close();
                }).catch(error => this.isProcessing = false);
        },

        getPlans() {

            listResources('/plans')
                .then(plans => {
                    this.plans = plans;
                });
        },

        getOrders() {
            api.get(`/orders?workspace=${this.workspace.id}&sort=created_at:desc&limit=3`)
                .then(response => {
                    this.orders = response.data.data;
                });
        },

    }))
}
