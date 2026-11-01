'use strict';

import Alpine from 'alpinejs';
import api from './api';
import helper from '../redirect';

export function dashboardView() {
    Alpine.data('quickAccess', () => ({
        processing: false,
        showResults: false,
        results: [],
        prompt: '',

        init() {
            this.bindKeyboardShortcuts();
        },

        bindKeyboardShortcuts() {
            // The combination, and whether the user still wants it, come from
            // the shortcut registry — this only says what to focus. It used to
            // test `e.metaKey` alone, so it never fired outside macOS.
            window.shortcuts.bind('search', () => this.$refs.input.focus());

            // Escape stays a plain listener: it is shared with the modal and
            // preview controllers and deliberately sits outside the registry,
            // where it could otherwise be switched off.
            window.addEventListener('keydown', (e) => {
                if (e.key === 'Escape') {
                    this.$refs.input.blur();
                    this.showResults = false;
                }
            });
        },

        enter(e) {
            if (e.key === 'Enter' && !e.shiftKey && !this.processing && this.prompt && this.prompt.trim() !== '') {
                e.preventDefault();
                this.processing = true;
                this.$refs.form.submit();
            }
        },
    }));

    Alpine.data('dashboard', () => ({
        usageDataset: [],
        recentFolders: [],
        recentFoldersLoading: true,

        init() {
            this.checkPendingRedirection();
            this.getUsageDataset();
            this.getRecentFolders();
        },

        checkPendingRedirection() {
            let path = helper.getRedirectPath();
            if (path) {
                // Remove the redirect path from local storage
                helper.clearRedirectPath();

                // Redirect the user to the path
                window.location.href = path;
            }
        },

        getUsageDataset() {
            api.get('/workspaces/' + this.$store.workspace.id + '/datasets/usage', {
                limit: 30
            })
                .then(response => response.json())
                .then(list => {
                    this.usageDataset = list;
                });
        },

        // Avatawork: the "Dossiers de travail" section
        // (sections/dashboard/work-folders.twig).
        getRecentFolders() {
            api.get('/work-folders', { limit: 6, sort: 'created_at:desc' }, { errorHandler: false })
                .then(response => this.recentFolders = response.data.data || [])
                .catch(() => this.recentFolders = [])
                .finally(() => this.recentFoldersLoading = false);
        }
    }));
}
