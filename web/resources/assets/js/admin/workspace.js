'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { listResources } from './helpers';

import { __ } from '../base/translate';

export function workspaceView() {
    Alpine.data('workspace', (workspace, ranges = [], range = 'last_30_days', knowledge = {}) => ({
        workspace: workspace,
        knowledge: {
            globally_authorized: false,
            platform_operational: false,
            workspace_enabled: false,
            effective_access_approved: false,
            ...knowledge,
        },
        knowledgeProcessing: false,
        knowledgeVerifying: false,

        // One state for the badge, the service tile and the alert, so they
        // can never contradict each other (it said « Operational » during the
        // 30/09 outage because it only looked at the platform settings).
        get knowledgeState() {
            if (this.workspace.kind !== 'shared') {
                return 'personal';
            }
            const k = this.knowledge;
            if (k.workspace_enabled && k.connection_healthy === false && k.status !== 'not_configured') {
                return 'interrupted';
            }
            if (!k.globally_authorized || !k.platform_operational || !k.workspace_enabled || !k.effective_access_approved) {
                return 'setup';
            }

            return k.status === 'ready' ? 'operational' : 'verifying';
        },
        kindSelection: workspace.kind || 'shared',
        isProcessing: false,
        plans: [],
        orders: [],
        voices: [],
        assistants: [],
        ranges: ranges,
        range: null,
        datasets: {
            usage: []
        },

        init() {
            this.range = ranges.find(r => r.range === range);

            this.getPlans();
            this.getOrders();
            this.getVoices();
            this.getAssistants();
            this.getDatasets();
            this.$watch('range', () => this.getDatasets());
        },

        getDatasets() {
            let params = this.rangeToDate(this.range.range);
            params.wsid = this.workspace.id;

            this.getUsageDataset(params);
        },

        getUsageDataset(params = {}) {
            api.get(`/reports/dataset/usage`, params)
                .then(response => {
                    this.datasets.usage = response.data;
                });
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

        updateKnowledgeApproval(approved) {
            if (this.knowledgeProcessing) {
                return;
            }
            // Approuver passe par la fenêtre de confirmation, qui appelle
            // saveKnowledgeApproval(true).
            if (approved) {
                window.modal.open('workspace-knowledge-approval-modal');
                return;
            }

            this.saveKnowledgeApproval(false);
        },

        verifyKnowledge() {
            if (this.knowledgeVerifying) {
                return;
            }

            this.knowledgeVerifying = true;
            api.post(`/workspaces/${this.workspace.id}/knowledge/verify`)
                .then(response => {
                    this.knowledge = response.data;
                    if (this.knowledge.connection_healthy) {
                        toast.success(__('The document service answers again. AX BRAIN is back for this workspace.'));
                    } else {
                        toast.error(this.knowledge.error_label || __('The document service still doesn’t answer.'));
                    }
                })
                .finally(() => this.knowledgeVerifying = false);
        },

        saveKnowledgeApproval(approved) {
            if (this.knowledgeProcessing) {
                return;
            }

            this.knowledgeProcessing = true;
            api.patch(`/workspaces/${this.workspace.id}/knowledge`, {
                effective_access_approved: approved,
            }).then(response => {
                this.knowledge = response.data;
                toast.success(approved
                    ? __('Secure check V2 approved for this workspace.')
                    : __('Secure check approval withdrawn.'));
                window.modal.close();
            }).finally(() => this.knowledgeProcessing = false);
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

        adjustCredits(count, total = false) {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;

            api.patch(`/workspaces/${this.workspace.id}`, {
                credit_count: total ? count : 1 * count + this.workspace.credit_count
            })
                .then(response => {
                    this.workspace = { ...this.workspace, ...response.data };
                    this.isProcessing = false;

                    toast.success(__('Add-on credits adjusted successfully!'));

                    window.modal.close();
                }).catch(error => this.isProcessing = false);
        },

        getPlans() {
            let cycles = ['monthly', 'yearly', 'lifetime'];

            listResources('/plans')
                .then(plans => {
                    plans.forEach(plan => {
                        if (cycles.includes(plan.billing_cycle)) {
                            this.plans.push(plan);
                        }
                    });
                });
        },

        getOrders() {
            api.get(`/orders?workspace=${this.workspace.id}&sort=created_at:desc&limit=3`)
                .then(response => {
                    this.orders = response.data.data;
                });
        },

        rangeToDate(range) {
            let today = new Date();
            let start = new Date(today);
            let end = new Date(today);

            switch (range) {
                case 'today':
                    // Start and end are the same (today)
                    break;
                case 'last_7_days':
                    start.setDate(today.getDate() - 6);
                    break;
                case 'last_30_days':
                    start.setDate(today.getDate() - 29);
                    break;
                case 'month_to_date':
                    start.setDate(1);
                    break;
                case 'last_month':
                    // Set end to the last day of the previous month
                    end = new Date(today.getFullYear(), today.getMonth(), 0);
                    // Set start to the first day of the previous month
                    start = new Date(today.getFullYear(), today.getMonth() - 1, 1);
                    break;
                case 'last_3_months':
                    start.setDate(today.getDate() - 89); // Set start to 90 days ago
                    break;
            }

            return {
                start: this.formatDate(start),
                end: this.formatDate(end)
            };
        },

        formatDate(date) {
            return date.getFullYear() + '-' +
                String(date.getMonth() + 1).padStart(2, '0') + '-' +
                String(date.getDate()).padStart(2, '0');
        },

        getVoices() {
            api.get(`/voices?workspace=${this.workspace.id}&limit=3`)
                .then(response => this.voices = response.data.data);
        },

        getAssistants() {
            api.get(`/assistants?workspace=${this.workspace.id}&limit=3`)
                .then(response => this.assistants = response.data.data);
        }
    }))
}
