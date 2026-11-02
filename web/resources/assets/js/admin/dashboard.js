'use strict';

import Alpine from 'alpinejs';
import api from './api';

export function dashboardView() {
    Alpine.data('dashboard', () => ({
        isProcessing: false,
        users: null,
        subscriptions: [],
        orders: [],
        datasets: {
            usage: [],
            countries: null
        },

        init() {
            this.getUsers();
            this.getSubscriptions();
            this.getOrders();
        },

        getUsers() {
            api.get(`/users?sort=created_at:desc&limit=5`)
                .then(response => {
                    this.users = response.data.data;
                }).catch(error => {
                    this.users = [];
                });
        },

        getSubscriptions() {
            api.get(`/subscriptions?sort=created_at:desc&limit=5`)
                .then(response => {
                    this.subscriptions = response.data.data;
                });
        },

        getOrders() {
            api.get(`/orders?sort=created_at:desc&limit=5`)
                .then(response => {
                    this.orders = response.data.data;
                });
        },
    }));
}