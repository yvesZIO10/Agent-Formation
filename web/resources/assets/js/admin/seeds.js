'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';

import { __, n__ } from '../base/translate';

/**
 * How much of a set this installation has, in words. Built in JS rather than
 * in the template because the counts change after an import, and the plural
 * form has to follow them.
 */
function importStatus(set) {
    const args = { ':imported': set.imported, ':total': set.total };

    if (set.imported <= 0) {
        return n__(':total entry', ':total entries', set.total, args);
    }

    if (set.imported >= set.total) {
        return n__(
            'The only entry is already imported',
            'All of :total entries already imported',
            set.total,
            args
        );
    }

    return n__(
        ':imported of :total entry imported',
        ':imported of :total entries imported',
        set.total,
        args
    );
}

/** What an import did, in words. */
function resultSummary(result) {
    const parts = [
        `${result.created} ${__('created')}`,
        `${result.updated} ${__('updated')}`,
    ];

    if (result.skipped) {
        parts.push(`${result.skipped} ${__('already present')}`);
    }

    if (result.unavailable) {
        parts.push(`${result.unavailable} ${__('not available')}`);
    }

    if (result.failed) {
        parts.push(`${result.failed} ${__('failed')}`);
    }

    return parts.join(', ');
}

/**
 * Tell the admin how an import went. Failures come as an error, with the
 * reason the first of them failed: a bare count gives nothing to act on.
 *
 * @param {object} result
 * @param {string|null} label  the set's name, when more than one is in play
 */
function announceResult(result, label = null) {
    const summary = label
        ? `${label}: ${resultSummary(result)}`
        : resultSummary(result);

    if (!result.failed) {
        toast.success(summary);
        return;
    }

    toast.error(result.error ? `${summary}. ${result.error}` : summary);
}

/**
 * Import a set, or the chosen entries of it.
 *
 * @param {string} key
 * @param {string[]|null} ids  entries picked out of the set; null for all of it
 * @returns {Promise<object|null>} the result, with the refreshed set and the
 *                                 ids now imported; null when it failed
 */
async function importSeeds(key, ids = null) {
    const body = { set: key };

    if (ids !== null) {
        body.ids = ids;
    }

    try {
        const response = await api.post('/seeds/import', body);
        return response.data?.data ?? response.data;
    } catch (error) {
        toast.error(__('Import failed. Check the logs for details.'));
        return null;
    }
}


export function seedsView() {
    /**
     * The Starter content page: every set, and importing them whole.
     *
     * @param sets  what is on offer, rendered into the page server-side. The
     *              settings page is server-rendered, so there is nothing to
     *              wait for and no loading state to show.
     */
    Alpine.data('seeds', (sets = []) => ({
        sets: sets,
        importing: null,

        importStatus,

        /**
         * One request per set, in manifest order.
         *
         * Not one request for all of them: importing the image templates
         * uploads a preview for each, and three sets together would outrun a
         * normal request timeout. Sequential also means the categories land
         * before the presets that reference them.
         */
        async importAll() {
            // Sets a plugin adds are browsed and picked from, never taken whole.
            for (const set of this.sets.filter(s => s.bulk !== false)) {
                await this.importSet(set.key);
            }
        },

        async importSet(key) {
            this.importing = key;

            const result = await importSeeds(key);

            if (result) {
                const i = this.sets.findIndex(s => s.key === key);

                announceResult(result, i !== -1 ? this.sets[i].label : null);

                // The response carries the refreshed row, so the counts update
                // without going back for the whole list.
                if (result.set && i !== -1) {
                    this.sets[i] = result.set;
                }
            }

            this.importing = null;
        },
    }));

    /**
     * One set's page: browse its entries and import the chosen ones.
     *
     * Searching and filtering go through the shared filter bar (the `lc`
     * component), which announces its params with an `lc.filtered` event. The
     * entries are already on the page, so this narrows them in place rather
     * than asking the server.
     *
     * @param set      the set, with its counts
     * @param entries  what it holds, each marked imported or not
     */
    Alpine.data('seed', (set = {}, entries = []) => ({
        set: set,
        entries: entries,
        selected: [],
        params: {},

        // A plugin's set can hold thousands of entries; rendering all of them
        // at once would stall the page. Filtering still covers every entry.
        limit: 200,

        // Read by the filter bar.
        isLoading: false,
        isFiltered: false,

        importing: false,

        importStatus,

        init() {
            // Pre-select what is missing: that is what someone opening the
            // list after an upgrade is looking for. Re-importing entries they
            // already have is a click on the select-all box away.
            // A set a plugin adds is a catalogue to pick from, not a batch to
            // take whole, so nothing starts selected there.
            this.selected = this.set.bulk === false ? [] : this.entries
                .filter(entry => entry.available && !entry.imported)
                .map(entry => entry.id);

            window.addEventListener('lc.filtered', (e) => {
                this.params = { ...e.detail };
                this.limit = 200;
                this.isFiltered = Object.entries(this.params)
                    .some(([key, value]) => key !== 'sort' && value);
            });
        },

        /** The filter bar's total: what the current filters leave. */
        get all() {
            return this.visibleEntries.length;
        },

        /** Entries narrowed by the filter bar. */
        get visibleEntries() {
            const query = (this.params.query ?? '').trim().toLowerCase();
            const status = this.params.status;
            const group = this.params.group;

            return this.entries.filter(entry => {
                if (status === 'imported' && !(entry.available && entry.imported)) {
                    return false;
                }

                if (status === 'missing' && !(entry.available && !entry.imported)) {
                    return false;
                }

                if (status === 'unavailable' && entry.available) {
                    return false;
                }

                if (group && entry.group !== group) {
                    return false;
                }

                return !query || [entry.title, entry.description, entry.group]
                    .some(value => value && value.toLowerCase().includes(query));
            });
        },

        /** The first of what the filters show, as many as are rendered. */
        get shownEntries() {
            return this.visibleEntries.slice(0, this.limit);
        },

        showMore() {
            this.limit += 200;
        },

        /** What the filters show that can be picked at all. */
        get selectableEntries() {
            return this.visibleEntries.filter(entry => entry.available);
        },

        /** Whether everything selectable the filters show is selected. */
        get allVisibleSelected() {
            const selectable = this.selectableEntries;

            return selectable.length > 0
                && selectable.every(entry => this.selected.includes(entry.id));
        },

        /** Select or clear what the filters currently show. */
        toggleVisible() {
            const ids = this.selectableEntries.map(entry => entry.id);

            this.selected = this.allVisibleSelected
                ? this.selected.filter(id => !ids.includes(id))
                : [...new Set([...this.selected, ...ids])];
        },

        /**
         * Why an entry cannot be imported yet, and where that is fixed: a
         * model waits for its server to be imported, or for its integration
         * to be set up.
         */
        requirement(entry) {
            if (!entry.requires) {
                return null;
            }

            if (entry.requires.type === 'integration') {
                return {
                    text: __('Available with the :name integration', { ':name': entry.requires.name }),
                    url: `admin/settings/${entry.requires.name.toLowerCase()}`,
                };
            }

            return {
                text: __('Available once the :name server is imported', { ':name': entry.requires.name }),
                url: 'admin/settings/seeds/llm-servers',
            };
        },

        previewUrl(entry) {
            return `/admin/seeds/${this.set.key}/${entry.id}/preview`;
        },

        async importSelected() {
            if (this.importing || this.selected.length === 0) {
                return;
            }

            this.importing = true;

            // In chunks, so a large selection does not outrun a request's
            // time limit. The last response carries the final state.
            const ids = [...this.selected];
            const totals = { created: 0, updated: 0, skipped: 0, unavailable: 0, failed: 0, error: null };
            let result = null;

            for (let i = 0; i < ids.length; i += 200) {
                result = await importSeeds(this.set.key, ids.slice(i, i + 200));

                if (!result) {
                    break;
                }

                Object.keys(totals).forEach(key => {
                    totals[key] = key === 'error'
                        ? totals.error ?? result.error ?? null
                        : totals[key] + (result[key] ?? 0);
                });
            }

            if (result) {
                announceResult({ ...result, ...totals });

                if (result.set) {
                    this.set = result.set;
                }

                // Marked from what the server says is here now, not from
                // what was asked for: an entry that failed stays unmarked.
                const imported = new Set(result.imported ?? []);

                this.entries.forEach(entry => {
                    entry.imported = imported.has(entry.id);
                });

                this.selected = this.selected.filter(id => !imported.has(id));
            }

            this.importing = false;
        },
    }));
}
