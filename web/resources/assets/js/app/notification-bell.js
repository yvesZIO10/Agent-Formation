'use strict';

import Alpine from 'alpinejs';
import api from './api';

/**
 * The bell of the head bar (e21): mentions, a client's comments, Routines
 * that finished or stopped, a watch's alerts. Its dot is asked for once a
 * minute while the page is in view; the list when it is opened.
 */
const ICONS = {
    mention: 'ti-at',
    client_comment: 'ti-message-circle',
    routine: 'ti-repeat',
    watch: 'ti-radar',
    budget: 'ti-wallet',
};

export function notificationBellView() {
    Alpine.data('notificationBell', () => ({
        open: false,
        loading: false,
        unread: 0,
        items: [],
        timer: null,

        init() {
            this.count();
            this.timer = setInterval(() => document.visibilityState === 'visible' && this.count(), 60000);
        },

        destroy() {
            clearInterval(this.timer);
        },

        count() {
            return api.get('/notifications', { count: 1 }, { errorHandler: false })
                .then((response) => { this.unread = Number(response.data?.unread || 0); })
                .catch(() => {});
        },

        async toggle() {
            this.open = !this.open;
            if (!this.open) return;

            this.loading = true;
            try {
                const response = await api.get('/notifications');
                this.items = response.data?.data || [];
                this.unread = Number(response.data?.unread || 0);
            } catch {
                this.items = [];
            } finally {
                this.loading = false;
            }
        },

        icon(item) {
            return ICONS[item.kind] || 'ti-bell';
        },

        when(item) {
            const seconds = (Number(item.created_at) * 1000 - Date.now()) / 1000;
            const format = new Intl.RelativeTimeFormat(document.documentElement.lang || undefined, { numeric: 'auto' });
            const [unit, size] = [['day', 86400], ['hour', 3600], ['minute', 60]].find(([, length]) => Math.abs(seconds) >= length) || ['second', 1];

            return format.format(Math.round(seconds / size), unit);
        },

        /** Opened: read, then where it points (the same page too, for a thread of this document). */
        go(item) {
            if (!item.read) {
                item.read = true;
                this.unread = Math.max(0, this.unread - 1);
                api.post('/notifications/read', { ids: [item.id] }).catch(() => {});
            }
            this.open = false;

            const target = new URL(item.href, window.location.origin);
            if (target.pathname === window.location.pathname && target.hash) {
                if (window.location.hash === target.hash) {
                    window.dispatchEvent(new HashChangeEvent('hashchange'));
                } else {
                    window.location.hash = target.hash;
                }
                return;
            }
            window.location.href = target.href;
        },

        readAll() {
            this.items.forEach((item) => { item.read = true; });
            this.unread = 0;
            api.post('/notifications/read', {}).catch(() => {});
        },
    }));
}
