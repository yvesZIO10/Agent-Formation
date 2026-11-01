'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';

import { __ } from '../base/translate';

const GIGABYTE = 1073741824;

export function planView() {
    Alpine.data('plan', (currency, plan = null, isDuplicate = false) => ({
        tab: 'overview',
        isDuplicate: isDuplicate,
        plan: plan || {},
        currency: currency,
        model: {
            billing_cycle: 'monthly',
            update_snapshots: false,
        },
        isProcessing: false,

        init() {
            if (this.isDuplicate) {
                this.applyDuplicate();
            } else {
                this.setModel({ ...this.plan });
            }
            this.watch();
        },

        applyDuplicate() {
            const data = JSON.parse(JSON.stringify(this.plan));

            delete data.id;
            delete data.created_at;
            delete data.updated_at;

            if (data.billing_cycle === 'monthly') {
                data.billing_cycle = 'yearly';
            } else if (data.billing_cycle === 'yearly') {
                data.billing_cycle = 'monthly';
            }

            data.status = 0;

            this.setModel(data);
        },

        setModel(model) {
            this.model = { ...this.model, ...model };
            this.model.price = (model.price / Math.pow(10, currency.fraction_digits)).toFixed(currency.fraction_digits);
            this.model.status = parseInt(model.status) || 0;
            this.model.storage_cap_gb = model.storage_cap_bytes === null || model.storage_cap_bytes === undefined
                ? null
                : Number(model.storage_cap_bytes) / GIGABYTE;
            this.model.is_featured = model.is_featured == 1;

            const event = new Event("input", { bubbles: true });
            this.$refs.price.dispatchEvent(event);
        },

        watch() {
            ['member_cap', 'storage_cap_gb', 'video_minutes_cap'].forEach((cap) => {
                this.$watch(
                    `model.${cap}`,
                    (value) => {
                        this.model[cap] = value < 0 || value === null || value === undefined || value.toString().trim() === "" ? null : value;
                    }
                );
            });

        },

        submit() {
            if (this.isProcessing) {
                return;
            }

            let data = { ...this.model }

            data.storage_cap_bytes = data.storage_cap_gb === null
                ? null
                : Math.round(data.storage_cap_gb * GIGABYTE);
            delete data.storage_cap_gb;
            data.is_featured = data.is_featured ? 1 : 0;
            data.price = (data.price.replaceAll(' ', '') * Math.pow(10, currency.fraction_digits)).toFixed(0);

            this.isProcessing = true;
            this.plan.id && !this.isDuplicate ? this.update(data) : this.create(data);
        },

        update(data) {
            api.patch(`/plans/${this.plan.id}`, data)
                .then(response => {
                    this.plan = response.data;
                    this.setModel({ ...this.plan });

                    this.isProcessing = false;

                    toast.success(__('Plan has been updated successfully!'));
                })
                .catch(error => this.isProcessing = false);
        },

        create(data) {
            api.post('/plans', data)
                .then(response => {
                    toast.defer(__('Plan has been created successfully!'));
                    window.location = `/admin/plans/`;
                })
                .catch(error => this.isProcessing = false);
        }
    }))
}
