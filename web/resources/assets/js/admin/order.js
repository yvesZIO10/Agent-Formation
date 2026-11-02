'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';

import { __ } from '../base/translate';

export function orderView() {
    Alpine.data('order', (order = {}) => ({
        order: order,
        isProcessing: false,
        action: null,
        paymentReference: '',

        submit() {
            if (this.isProcessing) {
                return;
            }

            if (
                this.action === 'approve'
                && this.paymentReference.trim().length < 3
            ) {
                return;
            }

            this.isProcessing = true;
            const options = this.action === 'approve'
                ? {
                    body: {
                        payment_reference: this.paymentReference.trim()
                    }
                }
                : {};

            api.delete(`/orders/${this.order.id}/${this.action}`, options)
                .then(response => {
                    this.order = response.data;
                    toast.success(__('Order has been updated successfully!'));
                    this.paymentReference = '';
                })
                .finally(() => {
                    this.isProcessing = false;
                    this.action = null;
                    window.modal.close();
                });
        }
    }))
}
