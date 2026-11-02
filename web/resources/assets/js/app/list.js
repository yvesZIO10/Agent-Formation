'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { isAgentConversation } from './conversation-kind';
import { getCategoryList, getPlanList } from './helpers';
import { toast } from '../base/toast';
import { __ } from '../base/translate';
import { getBillingCycleLabel } from '../helpers';
import { pins } from '../base/pin';
import { cleanModelKeyLabel } from './model-workflows';
import { libraryMediaActions } from './library-media-actions';
import { libraryWorkFolderLinkBindings } from './library-work-folder-link';
export function listView() {
    Alpine.data('lc', (filters = [], sort = [], tabs = null) => ({
        filters: filters,
        sort: sort,
        tabs: tabs,

        orderby: null,
        dir: null,

        params: {
            query: null,
            sort: null
        },

        // total: null,

        init() {
            this.filters.forEach(filter => this.params[filter.model] = null);

            if (this.tabs) {
                // A tab with a URL of its own is the one at that path.
                const here = this.tabs.options.find(o => o.url && this.tabPath(o) == window.location.pathname);
                this.params[this.tabs.model] = here?.value ?? this.tabs.value ?? null;
            }
            this.getCategories();
            this.getPlans();

            let sortparams = ['orderby', 'dir'];
            sortparams.forEach(param => {
                this.$watch(param, () => {
                    this.params.sort = null;
                    if (this.orderby) {
                        this.params.sort = this.orderby;

                        if (this.dir) {
                            this.params.sort += `:${this.dir}`;
                        }
                    }
                })
            });

            this.$watch('params', (params) => {
                this.$dispatch('lc.filtered', params)
                this.updateUrl();
            });

            this.parseUrl();

            window.addEventListener('lc.reset', () => this.resetFilters());

            // Lets the page set a param itself, such as the tab it opens on.
            window.addEventListener('lc.set', (e) => Object.assign(this.params, e.detail));
        },

        resetFilters() {
            for (const key in this.params) {
                // A tab is where the list is, not a filter on it.
                if (key != 'sort' && key != this.tabs?.model) {
                    this.params[key] = null;
                }
            }
        },

        getCategories() {
            let filter = this.filters.find(filter => filter.model == 'category');

            // A page that already knows which categories hold its items
            // passes them in: categories are shared, and not every one fits.
            if (!filter || filter.options.length > 0) {
                return;
            }

            getCategoryList(filter.category_target || null)
                .then(categories => {
                    (categories || []).forEach(category => {
                        filter.options.push({
                            value: category.id,
                            label: category.title
                        });

                        this.parseUrl();
                    });
                });
        },

        getPlans() {
            let filter = this.filters.find(filter => filter.model == 'plan');
            if (!filter) {
                return;
            }

            let cycles = filter.billing_cycle || [];

            getPlanList()
                .then(plans => {
                    plans.forEach(plan => {
                        if (cycles.length == 0 || cycles.includes(plan.billing_cycle)) {
                            filter.options.push({
                                value: plan.id,
                                label: plan.title + ' / ' + getBillingCycleLabel(plan.billing_cycle)
                            });
                        }
                    });

                    this.parseUrl();
                });
        },

        parseUrl() {
            let url = new URL(window.location.href);
            let params = new URLSearchParams(url.search.slice(1));

            for (const key in this.params) {
                if (!params.has(key)) {
                    continue;
                }

                if (key == 'query') {
                    this.params.query = params.get(key);
                    continue;
                }

                if (key == this.tabs?.model) {
                    if (this.tabs.options.some(o => o.value == params.get(key))) {
                        this.params[key] = params.get(key);
                    }

                    continue;
                }

                let filter = this.filters.find(f => f.model == key);

                if (!filter) {
                    continue;
                }

                let option = filter.options?.find(o => o.value == params.get(key));

                if (!option && !filter.hidden) {
                    continue;
                }

                this.params[key] = params.get(key);
            }

            if (this.params.sort) {
                let sort = this.params.sort.split(':');
                this.orderby = sort[0];
                this.dir = sort[1] || 'asc';
            }
        },

        tabPath(tab) {
            return new URL(tab.url, window.location.origin).pathname;
        },

        updateUrl() {
            let url = new URL(window.location.href);
            let params = new URLSearchParams(url.search.slice(1));
            let path = url.pathname;

            for (const key in this.params) {
                let tab = key == this.tabs?.model
                    ? this.tabs.options.find(o => o.value == this.params[key])
                    : null;

                if (tab?.url) {
                    path = this.tabPath(tab);
                    params.delete(key);
                } else if (this.params[key]) {
                    params.set(key, this.params[key]);
                } else {
                    params.delete(key);
                }
            }

            const query = params.toString();
            window.history.pushState({}, '', `${url.origin}${path}${query ? `?${query}` : ''}`);
        }
    }));

    Alpine.data('list', (basePath, strings = [], limit = 25, count = true, namespace = null) => ({
        ...libraryWorkFolderLinkBindings(),
        ...libraryMediaActions(basePath),
        isAgentConversation,

        state: 'initial',

        params: {},
        total: null,
        all: null,
        cursor: null,
        resources: [],
        isLoading: false,
        hasMore: true,
        isFiltered: false,
        currentResource: null,
        isDeleting: false,
        transcriptionActionResourceId: null,
        transcriptionAction: null,

        init() {
            this.loadMore();

            if (count) {
                this.getTotalCount();
            }

            let timer = null;
            timer = setTimeout(() => this.retrieveResources(), 200);

            window.addEventListener('lc.filtered', (e) => {
                clearTimeout(timer);
                timer = setTimeout(() => {
                    this.params = e.detail;
                    this.retrieveResources(true);
                    // The total follows the search and the filters (r11), on every list.
                    if (count) this.getTotalCount();
                }, 200);
            });

            // Private mode shows only that session's items: the list follows it (r28).
            window.addEventListener('private-mode:change', () => {
                this.retrieveResources(true);
                if (count) this.getTotalCount();
            });

            window.addEventListener('source-added', (e) => {
                this.resources.unshift(e.detail);
            });
        },

        isConversationList() {
            return namespace === 'conversation' || basePath === '/library/conversations';
        },

        hydrateResource(item) {
            if (this.isConversationList()) {
                item.is_pinned = Boolean(item.is_pinned);
                item.pinned = item.is_pinned;
                item.pinned_at = item.pinned_at || null;
                return item;
            }

            item.pinned = pins.isPinned(item.id, namespace);
            return item;
        },

        publicModelName(value = '') {
            return cleanModelKeyLabel(value);
        },

        compareConversationResources(a, b) {
            const pinnedDelta = Number(Boolean(b?.is_pinned)) - Number(Boolean(a?.is_pinned));
            if (pinnedDelta !== 0) {
                return pinnedDelta;
            }

            const pinnedAtDelta = (b?.pinned_at || 0) - (a?.pinned_at || 0);
            if (pinnedAtDelta !== 0) {
                return pinnedAtDelta;
            }

            const activityDelta = (b?.updated_at || b?.created_at || 0) - (a?.updated_at || a?.created_at || 0);
            if (activityDelta !== 0) {
                return activityDelta;
            }

            return String(b?.id || '').localeCompare(String(a?.id || ''));
        },

        applyQueryParams(params) {
            // Append the current query to the params (get from the URL)
            let url = new URL(window.location.href);
            let searchParams = new URLSearchParams(url.search.slice(1));

            // Append all the query params to the params object
            searchParams.forEach((value, key) => {
                params[key] = value;
            });
        },

        getTotalCount() {
            const request = (this.countRequest || 0) + 1;
            this.countRequest = request;
            let params = {};
            this.applyQueryParams(params);
            // What the list is filtered on, so the total counts what it shows (r11).
            for (const key in this.params || {}) {
                if (this.params[key] && key !== 'sort') params[key] = this.params[key];
            }

            api.get(`${basePath}/count`, params)
                .then(response => response.json())
                .then(response => { if (request === this.countRequest) this.total = response.count; });

            // Count all resources
            if (!params.hasOwnProperty('all')) {
                params.all = true;
                api.get(`${basePath}/count`, params)
                    .then(response => response.json())
                    .then(response => { if (request === this.countRequest) this.all = response.count; });
            }
        },

        /** What the viewer may do with an item (r14), read from its access envelope; older items without one stay open. */
        can(item, capability) {
            const capabilities = item?.access?.capabilities;
            return capabilities ? capabilities[capability] === true : true;
        },

        /** An item gone from the list leaves the totals too (r11). */
        uncount() {
            if (Number.isFinite(this.total) && this.total > 0) this.total -= 1;
            if (Number.isFinite(this.all) && this.all > 0) this.all -= 1;
        },

        retrieveResources(reset = false) {
            this.isLoading = true;
            let params = {
                limit: limit
            };
            let isFiltered = false;

            if (!reset) {
                this.applyQueryParams(params);
            }

            for (const key in this.params) {
                if (this.params[key]) {
                    if (key != 'sort') {
                        isFiltered = true;
                    }

                    params[key] = this.params[key];
                }
            }

            this.isFiltered = isFiltered;

            // The trash view (e22) stays the trash while filtering.
            if (new URLSearchParams(window.location.search).get('trash')) {
                params.trash = 1;
            }

            if (!reset && this.cursor) {
                params.starting_after = this.cursor;
            }

            api.get(basePath, params)
                .then(response => response.json())
                .then(list => {
                    this.state = 'loaded';

                    let data = list.data.map(item => this.hydrateResource(item));
                    const nextCursor = data.length > 0
                        ? data[data.length - 1].id
                        : null;

                    this.resources = reset
                        ? data
                        : this.resources.concat(data);

                    this.sortResources();

                    if (nextCursor) {
                        this.cursor = nextCursor;
                    } else if (this.resources.length === 0) {
                        // Only an empty list is « empty » (r12): with exactly 25 or 50 items,
                        // the last, empty page turned the whole list into the empty state.
                        this.state = 'empty';
                    }

                    this.isLoading = false;
                    this.hasMore = data.length >= limit;
                    this.fillScreen();
                })
                .catch(() => {
                    // A lost connection left the grey placeholders up, silently (r28).
                    this.state = 'loaded';
                    this.isLoading = false;
                    toast.error(__('Couldn’t load the list. Check your connection and try again.'));
                });
        },

        /**
         * The next page loads on scroll; when the first one fits the screen there is
         * no scroll, and the rest never came (r12). Load until the list scrolls or ends.
         */
        fillScreen() {
            const el = document.getElementById('content');
            if (!el || !this.hasMore || this.isLoading) return;
            requestAnimationFrame(() => {
                if (this.hasMore && !this.isLoading && el.scrollHeight <= el.clientHeight + 500) this.retrieveResources();
            });
        },

        loadMore() {
            const el = document.getElementById('content');

            el.addEventListener('scroll', () => {
                if (
                    this.hasMore
                    && !this.isLoading
                    && (el.clientHeight + el.scrollTop + 500) >= el.scrollHeight
                ) {
                    this.retrieveResources();
                }
            });
        },

        toggleStatus(resource) {
            resource.status = resource.status == 1 ? 0 : 1;

            api.post(`${basePath}/${resource.id}`, {
                status: resource.status
            });
        },

        /**
         * Reprendre l'indexation sémantique d'une source entrée sans vecteur.
         * Le geste coûte des crédits, donc il est explicite, et son échec se
         * voit — au contraire de celui qui accompagne l'entrée d'un document.
         */
        reindex(resource) {
            if (resource.reindexing) {
                return;
            }

            resource.reindexing = true;

            api.post(`${basePath}/${resource.id}/index`)
                .then(response => {
                    Object.assign(resource, response.data, { reindexing: false });
                    toast.success(__('The source is indexed.'));
                })
                .catch(() => { resource.reindexing = false; });
        },

        // The trash (e22): an item back where it was, or gone for good.
        restoreResource(resource) {
            api.post(`/access/library_item/${resource.id}/restore`)
                .then(() => {
                    this.resources = this.resources.filter(item => item.id !== resource.id);
                    this.uncount();
                    toast.success(__('Restored.'));
                })
                .catch(() => {});
        },

        purgeResource(resource) {
            this.isDeleting = true;
            api.delete(`/access/library_item/${resource.id}/permanent`)
                .then(() => {
                    this.resources = this.resources.filter(item => item.id !== resource.id);
                    this.uncount();
                    this.currentResource = null;
                    window.modal.close();
                    toast.show(__('Permanently deleted.'), 'ti ti-trash');
                })
                .catch(() => {})
                .finally(() => { this.isDeleting = false; });
        },

        deleteResource(resource) {
            this.isDeleting = true;

            api.delete(`${basePath}/${resource.id}`)
                .then(() => {
                    const index = this.resources.findIndex(item => item.id === resource.id);
                    if (index >= 0) this.resources.splice(index, 1);
                    this.uncount();
                    this.afterMediaDelete?.(resource);
                    window.modal.close();

                    this.currentResource = null;
                    toast.show(strings.delete_success || 'Resource has been deleted successfully.', 'ti ti-trash')

                    this.isDeleting = false;
                })
                .catch(error => { this.isDeleting = false; });
        },

        linkTypeForResource() {
            return this.isConversationList() ? 'conversation' : 'library_item';
        },


        openTranscriptionInEditor(resource) {
            if (!resource?.id) {
                return;
            }

            api.post('/editor/documents/from-transcription', {
                transcription_id: resource.id,
            }, { errorHandler: false })
                .then((response) => {
                    if (response.data?.id) {
                        window.location.href = `/app/editor/${response.data.id}`;
                        return;
                    }

                    toast.error(__('Unable to open transcription in editor.'));
                })
                .catch(() => {
                    toast.error(__('Unable to open transcription in editor.'));
                });
        },

        runTranscriptionAction(resource, action) {
            if (!resource?.id || this.transcriptionActionResourceId) {
                return;
            }

            this.transcriptionActionResourceId = resource.id;
            this.transcriptionAction = action;

            api.post(`/library/transcriptions/${resource.id}/actions`, {
                action,
            }, { errorHandler: false })
                .then((response) => {
                    if (response.data?.id) {
                        window.location.href = `/app/editor/${response.data.id}`;
                        return;
                    }

                    toast.error(__('Unable to create transcript workspace document.'));
                })
                .catch(() => {
                    toast.error(__('Unable to create transcript workspace document.'));
                })
                .finally(() => {
                    this.transcriptionActionResourceId = null;
                    this.transcriptionAction = null;
                });
        },

        getBillingCycleLabel(cycle) {
            return getBillingCycleLabel(cycle);
        },

        sortResources() {
            if (this.isConversationList()) {
                // Pinned first, then activity, only for the default order: a chosen
                // sort (title, date) keeps the server's order (r28).
                if (!this.params?.sort) {
                    this.resources.sort((a, b) => this.compareConversationResources(a, b));
                }
                return;
            }

            // Sort adapters by granted first, then by pinned status and order
            this.resources.sort((a, b) => {
                const grantedA = a.granted || false;
                const grantedB = b.granted || false;

                // First sort by granted status (granted models first)
                if (grantedA !== grantedB) {
                    return grantedB - grantedA; // Sort granted models first (true values come before false)
                }

                // If granted status is the same, sort by pinned status
                const pinnedA = a.pinned || false;
                const pinnedB = b.pinned || false;

                if (pinnedA !== pinnedB) {
                    return pinnedB - pinnedA; // Sort pinned models first
                }

                // If both are pinned, sort by pin order (most recently pinned first)
                if (pinnedA && pinnedB) {
                    const orderA = pins.getPinOrder(a.id, namespace);
                    const orderB = pins.getPinOrder(b.id, namespace);
                    return orderA - orderB; // Lower index (earlier pinned) comes first
                }

                return 0; // Both unpinned, maintain original order
            });
        },

        async togglePin(object) {
            if (this.isConversationList()) {
                const previous = {
                    is_pinned: Boolean(object.is_pinned),
                    pinned_at: object.pinned_at || null,
                };
                object.is_pinned = !previous.is_pinned;
                object.pinned = object.is_pinned;
                object.pinned_at = object.is_pinned
                    ? Math.floor(Date.now() / 1000)
                    : null;
                this.sortResources();

                try {
                    const response = await api.post(`/library/conversations/${object.id}`, {
                        is_pinned: object.is_pinned,
                    });
                    Object.assign(object, this.hydrateResource(response.data));
                    this.sortResources();
                } catch (error) {
                    object.is_pinned = previous.is_pinned;
                    object.pinned = previous.is_pinned;
                    object.pinned_at = previous.pinned_at;
                    this.sortResources();
                    toast.error(__('Couldn’t update the conversation’s pin.'));
                    console.error(error);
                }
                return;
            }

            pins.toggle(object.id, namespace);
            object.pinned = !object.pinned;
            this.sortResources();
        },
    }));

    /**
     * Distributes a list into balanced columns.
     *
     * `sourceKey` names the array to read off the surrounding scope. It
     * defaults to the `list` component's `resources`, which is where every
     * library page's grid gets its rows; the tool tabs pass their own
     * (`library`, `community`) because they hold several lists at once.
     *
     * Worth preferring over CSS multi-column for anything paged: `columns`
     * fills the first column to the bottom before starting the second, so a
     * newest-first feed reads top-to-bottom-then-across rather than across,
     * and every appended page reshuffles what is already on screen.
     */
    Alpine.data('masonry', (sourceKey = 'resources') => ({
        set: [],
        columnCount: 2,
        sourceKey: sourceKey,

        init() {
            this.updateColumnCount();
            this.distributeItems();

            const resizeObserver = new ResizeObserver(entries => {
                this.updateColumnCount();
            });

            resizeObserver.observe(this.$el);

            this.$watch(this.sourceKey, () => {
                this.distributeItems();
            });
        },

        updateColumnCount() {
            const container = this.$el;
            const style = window.getComputedStyle(container);
            let columns;

            // First try to get grid columns
            if (style.display === 'grid') {
                const gridColumns = style.gridTemplateColumns;
                columns = gridColumns.split(' ').length;
            }
            // If not grid, try to get CSS columns
            else {
                columns = parseInt(style.columnCount) ||
                    parseInt(style.columns) ||
                    parseInt(style.WebkitColumnCount) ||
                    parseInt(style.MozColumnCount);
            }

            // Fallback to default if we couldn't detect
            columns = columns || 2;

            if (this.columnCount !== columns) {
                this.columnCount = columns;
                this.distributeItems();
            }
        },

        distributeItems() {
            // Create column arrays with IDs regardless of resources
            const newSet = Array.from({ length: this.columnCount }, (_, index) => ({
                id: `column-${index}`,
                items: [],
                height: 0 // Track estimated height
            }));

            const items = this[this.sourceKey];

            if (items?.length) {
                items.forEach((item) => {
                    // Estimate item height (fallback to 1 if missing data).
                    // A video's output_file is an mp4 and often carries no
                    // dimensions, so fall back to the cover it is postered
                    // with -- otherwise every clip counts as a square and the
                    // columns come out visibly uneven.
                    const file = item.output_file?.width && item.output_file?.height
                        ? item.output_file
                        : item.cover_image;

                    let aspect = 1;
                    if (file?.height && file?.width) {
                        aspect = file.height / file.width;
                    }

                    // Find the column with the smallest height
                    let minCol = newSet[0];
                    for (const col of newSet) {
                        if (col.height < minCol.height) minCol = col;
                    }

                    minCol.items.push(item);
                    minCol.height += aspect;
                });
            }

            // Remove the height property before setting
            this.set = newSet.map(({ id, items }) => ({ id, items }));
        }
    }));
}
