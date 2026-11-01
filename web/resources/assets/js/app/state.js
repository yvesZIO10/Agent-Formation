'use strict';

import Alpine from 'alpinejs';
import api from './api.js';
import { initRecentsStore } from './recents-store.js';
import { initPrivateMode } from './private-mode.js';

export function initState() {
    const state = window.state || {};
    const shell = state.shell || {};
    const page = state.page || {};

    const user = { ...(shell.user || {}), ...(page.user || state.user || {}) };
    const workspace = { ...(shell.workspace || {}), ...(page.workspace || state.workspace || {}) };

    // Compatibility aliases are kept for one release while extensions move
    // to the explicit shell/page contract.
    state.user = user;
    state.workspace = workspace;

    Alpine.store('user', user);
    Alpine.store('workspace', workspace);

    // Unlike the two above, this one starts empty — the Recents component
    // fills it once it knows which tool's items to ask for.
    initRecentsStore();

    initPrivateMode();
}

/**
 * @param {string} [id] Workspace id; defaults to the current Alpine store workspace.
 * @returns {Promise<void>}
 */
export async function refreshWorkspace(id) {
    const workspaceId = id ?? Alpine.store('workspace')?.id;

    if (!workspaceId) {
        return;
    }

    try {
        const response = await api.get(
            `/workspaces/${workspaceId}`,
            {},
            { errorHandler: false }
        );

        Alpine.store('workspace', response.data);
    } catch {
        // Background refresh — keep stale store data on failure.
    }
}
