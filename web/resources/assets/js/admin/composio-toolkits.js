'use strict';

import Alpine from 'alpinejs';
import api from './api.js';
import { p__ } from '../base/translate.js';

/** A catalogue item becomes an open toolkit: reading only until someone decides otherwise. */
export function rowFromCatalogue(item, configs) {
    const usable = (configs || []).find(config => config.enabled) || null;
    return { slug: item.slug, name: item.name || '', logo: item.logo || '', description: item.description || '', category: item.category || '',
        mode: 'read', auth_config_id: usable ? usable.id : '' };
}

// The shelves are shared with the members' Connectors page.
export { SHELVES, SHELF_SIZE } from '../base/composio-shelves.js';
import { SHELVES, SHELF_SIZE } from '../base/composio-shelves.js';
/** How many open toolkits show before « Show all ». */
export const OPEN_SIZE = 12;
/** Composio refuses a shorter search (400, checked live on 25/09). */
export const MIN_SEARCH = 3;

/** The open toolkits a filter and a search keep, in the order they were opened. */
export function filterOpen(rows, filter, query) {
    const needle = String(query || '').trim().toLowerCase();
    return rows.filter(row => {
        if (filter === 'setup' && row.auth_config_id.trim()) return false;
        if (filter === 'write' && row.mode !== 'write') return false;
        if (filter === 'off' && row.mode !== 'off') return false;
        return needle === '' || `${row.name} ${row.slug}`.toLowerCase().includes(needle);
    });
}

/**
 * Settings › Composio: the toolkits opened to the assistant, and Composio's
 * catalogue (about 1,500 of them) to open more from, shelf by shelf.
 */
export function composioToolkitsView() {
    Alpine.data('composioToolkits', (rows = []) => {
    // Kept out of Alpine's reactive proxy: the browser refuses to call an IntersectionObserver through it.
    let observer = null;
    return {
        rows: rows.map(row => ({ name: '', logo: '', description: '', category: '', ...row })),
        q: '', filter: 'all', openLimit: OPEN_SIZE,
        shelves: SHELVES.map(([id, label]) => ({ id, label: label(), items: [], cursor: null, total: null, shown: SHELF_SIZE, loaded: false, loading: false })),
        results: [], cursor: null, total: null, searching: false, failed: false,
        opening: null, creating: null, createFailed: null, current: null, timer: null,

        init() {
            // A shelf loads when it comes near the screen: twenty at once would be twenty calls for nothing.
            observer = new IntersectionObserver(entries => entries.forEach(entry => {
                if (!entry.isIntersecting) return;
                observer.unobserve(entry.target);
                this.loadShelf(this.shelves[Number(entry.target.dataset.shelf)]);
            }), { rootMargin: '400px' });
        },

        watch(el) { observer?.observe(el); },

        get openSlugs() { return this.rows.map(row => row.slug.trim().toLowerCase()); },
        isOpen(slug) { return this.openSlugs.includes(slug); },
        letters(row) { return String(row.name || row.slug || '?').slice(0, 1).toUpperCase(); },

        /** Something still on its way from Composio: saving now would lose it. */
        get busy() { return !!(this.opening || this.creating); },

        get searchable() { return this.q.trim().length >= MIN_SEARCH; },

        get visibleOpen() { return filterOpen(this.rows, this.filter, this.q); },
        count(filter) { return filterOpen(this.rows, filter, '').length; },
        modeLabel(row) {
            return { read: p__('composio', 'Reading only'), write: p__('composio', 'Reading and writing'), off: p__('composio', 'Disabled') }[row.mode] || '';
        },

        /** One search box: it narrows the open toolkits and searches the catalogue. */
        queue() {
            this.openLimit = OPEN_SIZE;
            clearTimeout(this.timer);
            if (this.q.trim().length < MIN_SEARCH) { this.results = []; this.total = null; this.cursor = null; this.failed = false; this.searching = false; return; }
            this.searching = true; this.results = [];
            this.timer = setTimeout(() => this.search(), 300);
        },

        async fetchPage(params) {
            return (await api.get(`/composio/catalogue?${new URLSearchParams(params)}`, { errorHandler: false })).data;
        },

        async search(more = false) {
            this.searching = true; this.failed = false;
            const query = this.q;
            try {
                const page = await this.fetchPage({ q: query, ...(more && this.cursor ? { cursor: this.cursor } : {}) });
                if (query !== this.q) return; // an older answer, overtaken by typing
                this.results = more ? [...this.results, ...(page.items || [])] : (page.items || []);
                this.cursor = page.next_cursor || null;
                this.total = page.total ?? null;
            } catch {
                this.failed = true;
                if (!more) this.results = [];
            } finally { this.searching = false; }
        },

        async loadShelf(shelf, more = false) {
            if (shelf.loading || (shelf.loaded && !more)) return;
            shelf.loading = true;
            try {
                const page = await this.fetchPage({ q: '', category: shelf.id, ...(more && shelf.cursor ? { cursor: shelf.cursor } : {}) });
                shelf.items = more ? [...shelf.items, ...(page.items || [])] : (page.items || []);
                shelf.cursor = page.next_cursor || null;
                shelf.total = page.total ?? shelf.items.length;
            } catch {
                this.failed = true;
            } finally { shelf.loading = false; shelf.loaded = true; }
        },

        /** « See more »: what is already loaded first, then the next page. */
        async moreOf(shelf) {
            if (shelf.shown < shelf.items.length) { shelf.shown = Math.min(shelf.shown + 12, shelf.items.length); return; }
            if (shelf.cursor) { await this.loadShelf(shelf, true); shelf.shown = Math.min(shelf.shown + 12, shelf.items.length); }
        },

        /** « See Airtable, ClickUp and 68 more », as the store does it. */
        moreLabel(shelf) {
            const next = shelf.items.slice(shelf.shown, shelf.shown + 2).map(item => item.name);
            const rest = Math.max((shelf.total ?? shelf.items.length) - shelf.shown - next.length, 0);
            if (!next.length) return p__('composio', 'See more');
            return rest > 0
                ? p__('composio', 'See :names and :count more').replace(':names', next.join(', ')).replace(':count', rest.toLocaleString())
                : p__('composio', 'See :names').replace(':names', next.join(', '));
        },
        hasMore(shelf) { return shelf.shown < shelf.items.length || !!shelf.cursor; },

        /**
         * The row shows at once; the auth configuration already made in
         * Composio fills in when it answers.
         */
        async open(item) {
            if (this.isOpen(item.slug) || this.opening) return;
            this.opening = item.slug;
            this.rows.push(rowFromCatalogue(item, []));
            try {
                const configs = (await api.get(`/composio/catalogue/${encodeURIComponent(item.slug)}/auth-configs`, { errorHandler: false })).data.data || [];
                const filled = rowFromCatalogue(item, configs).auth_config_id;
                const kept = this.rows.find(candidate => candidate.slug === item.slug);
                if (kept && filled && !kept.auth_config_id) kept.auth_config_id = filled;
            } catch { /* the row says there is none */ }
            finally { this.opening = null; }
        },

        /** Composio creates its managed auth configuration: its own OAuth application. */
        async createConfig(row) {
            if (this.creating) return;
            this.creating = row.slug; this.createFailed = null;
            try {
                row.auth_config_id = (await api.post(`/composio/catalogue/${encodeURIComponent(row.slug)}/auth-configs`, {}, { errorHandler: false })).data.id || '';
            } catch { this.createFailed = row.slug; }
            finally { this.creating = null; }
        },

        configure(row) {
            this.current = row;
            window.modal.open('composio-toolkit-modal');
        },

        addManually() {
            this.rows.push({ slug: '', name: '', logo: '', description: '', category: '', mode: 'read', auth_config_id: '' });
            this.configure(this.rows[this.rows.length - 1]);
        },

        remove(row) {
            this.rows = this.rows.filter(candidate => candidate !== row);
            this.current = null;
            window.modal.close();
        },

        countLabel(item) {
            return item.actions ? p__('composio', ':count actions').replace(':count', item.actions) : '';
        },
    };
    });
}
