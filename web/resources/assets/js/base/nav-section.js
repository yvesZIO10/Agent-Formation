'use strict';

import Alpine from 'alpinejs';

const STORAGE_KEY = 'nav_sections';

function readAll() {
    try {
        return JSON.parse(localStorage.getItem(STORAGE_KEY) || '{}');
    } catch {
        return {};
    }
}

function readState(namespace, key) {
    const id = `${namespace}.${key}`;
    const stored = readAll();

    if (typeof stored[id] === 'boolean') {
        return stored[id];
    }

    return null;
}

function writeState(namespace, key, expanded) {
    const id = `${namespace}.${key}`;

    try {
        const stored = readAll();
        stored[id] = expanded;
        localStorage.setItem(STORAGE_KEY, JSON.stringify(stored));
    } catch (error) {
        console.error('Failed to save navigation section state to localStorage:', error);
    }
}

export function navSectionView() {
    Alpine.data('navSection', (namespace, key, defaultOpen = true) => {
        const stored = readState(namespace, key);

        return {
            // Deliberately not named `open`: a section can wrap a nested
            // component (Recents does), and Alpine resolves both the state and
            // `this` inside toggleSection() through the merged scope chain, so
            // a name the child also uses would be read and written there.
            expanded: stored !== null ? stored : defaultOpen,

            toggleSection() {
                this.expanded = !this.expanded;
                writeState(namespace, key, this.expanded);
            },
        };
    });
}
