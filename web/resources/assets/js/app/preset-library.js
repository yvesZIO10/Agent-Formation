'use strict';

import Alpine from 'alpinejs';
import api from './api';

const DEFAULT_ICON = 'sparkles';
const DEFAULT_COLOR = '#111827';

function normalizeIcon(icon) {
    return String(icon || '')
        .trim()
        .replace(/^ti\s+ti-/, '')
        .replace(/^ti-/, '')
        .replace(/^ti\s+/, '')
        .trim() || DEFAULT_ICON;
}

function normalizeColor(color) {
    return /^#[0-9a-f]{6}$/i.test(color || '')
        ? color
        : DEFAULT_COLOR;
}

function compareText(left, right, dir = 'asc') {
    const a = String(left || '').toLocaleLowerCase();
    const b = String(right || '').toLocaleLowerCase();

    return dir === 'desc'
        ? b.localeCompare(a)
        : a.localeCompare(b);
}

export function writerPresetLibraryView() {
    Alpine.data('writerPresetLibrary', (config = {}) => ({
        resources: [],
        params: {},
        total: null,
        all: 0,
        isLoading: false,
        isFiltered: false,
        state: 'initial',
        families: config.families || [],
        specialFamily: config.specialFamily || 'Outils spéciaux de contenu',

        init() {
            this.fetchPresets();

            let timer = null;
            window.addEventListener('lc.filtered', (event) => {
                clearTimeout(timer);
                timer = setTimeout(() => {
                    this.params = event.detail || {};
                    this.refreshState();
                }, 150);
            });
        },

        async fetchPresets() {
            this.isLoading = true;
            this.state = 'initial';

            try {
                const items = [];
                const pageSize = 100;
                let cursor = null;

                while (true) {
                    const params = { limit: pageSize };
                    if (cursor) {
                        params.starting_after = cursor;
                    }

                    const response = await api.get('/presets', params);
                    const payload = await response.json();
                    const batch = Array.isArray(payload.data) ? payload.data : [];
                    items.push(...batch);

                    if (batch.length < pageSize) {
                        break;
                    }

                    cursor = batch[batch.length - 1]?.id || null;
                    if (!cursor) {
                        break;
                    }
                }

                // Normalised once here, so the shared V5 preset card
                // (snippets/cards/preset.twig) can bind them as they are.
                this.resources = items
                    .filter((preset) => preset.scope === 'system' && preset.type !== 'style')
                    .map((preset) => ({
                        ...preset,
                        image: normalizeIcon(preset.image),
                        color: normalizeColor(preset.color),
                    }));
                this.refreshState();
            } catch (error) {
                this.resources = [];
                this.total = 0;
                this.all = 0;
                this.state = 'error';
            } finally {
                this.isLoading = false;
            }
        },

        refreshState() {
            const filtered = this.filteredPresets();
            this.isFiltered = !!(this.params.query || this.params.family || this.params.sort);
            this.total = filtered.length;
            this.all = filtered.length;
            this.state = filtered.length > 0 ? 'loaded' : 'empty';
        },

        filteredPresets() {
            let items = [...this.resources];

            if (this.params.query) {
                const query = String(this.params.query).toLocaleLowerCase().trim();
                items = items.filter((preset) => (
                    String(preset.title || '').toLocaleLowerCase().includes(query)
                    || String(preset.description || '').toLocaleLowerCase().includes(query)
                    || String(preset.category?.title || '').toLocaleLowerCase().includes(query)
                ));
            }

            if (this.params.family) {
                items = items.filter((preset) => preset.category?.title === this.params.family);
            }

            const sort = this.params.sort || null;
            if (sort) {
                const [field, dir = 'asc'] = String(sort).split(':');
                if (field === 'title') {
                    items.sort((left, right) => compareText(left.title, right.title, dir));
                }
            } else {
                items.sort((left, right) => {
                    const familyA = this.familyIndex(left.category?.title);
                    const familyB = this.familyIndex(right.category?.title);

                    if (familyA !== familyB) {
                        return familyA - familyB;
                    }

                    return compareText(left.title, right.title, 'asc');
                });
            }

            return items;
        },

        familyIndex(title) {
            const index = this.families.indexOf(title);
            return index === -1 ? this.families.length + 1 : index;
        },

        groupedCorePresets() {
            const grouped = this.families
                .filter((family) => family !== this.specialFamily)
                .map((family) => ({
                    family,
                    items: this.filteredPresets().filter((preset) => preset.category?.title === family),
                }))
                .filter((section) => section.items.length > 0);

            return grouped;
        },

        specialPresets() {
            return this.filteredPresets().filter((preset) => preset.category?.title === this.specialFamily);
        },
    }));
}
