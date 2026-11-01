'use strict';

import api from './api';

/**
 * Template, tab and shelf behaviour shared by the Imagine and Video tools,
 * and -- for the tab strip and the Créations feed only -- by Musique.
 *
 * Spread into the tool component and initialised from init():
 *
 *   ...toolTemplates,
 *   init() { this.initTemplates({ ... }); }
 *
 * Everything here is a method, never a getter. The mixin is applied with
 * object spread, and spread *reads* accessor properties -- a getter would be
 * evaluated once against this object, where nothing is initialised yet, and
 * the result copied in as a dead value. `showTabs` came out permanently false
 * that way, and the tab strip never rendered.
 *
 * The composer's contract with a *locked* template is the important part: the
 * browser is never given its prompt, its model or the params its author
 * pinned, so this cannot render them and must not pretend to. What the user
 * gets instead is a chip naming the template, the inputs it requires, and any
 * params the admin left free.
 */
export const toolTemplates = {
    // The first few templates, rendered server-side for the shelf.
    shelf: [],

    // The full set, paged in once the Templates tab is first opened.
    templates: [],
    templatesLoading: false,
    templatesLoaded: false,
    templateCount: 0,

    // Community feed, likewise fetched on demand.
    community: [],
    communityLoading: false,
    communityLoaded: false,
    communityAvailable: false,
    // The feature is on, whether or not enough has been shared to show the
    // tab: a link to it (/app/explore) still opens it, empty.
    communityEnabled: false,

    // Avatawork: the Créations tab -- this person's own generations as a
    // feed, prompt first, the way the studios showed them before version 5.
    // `creationsKind` is the library type listed: the tool's own, or images
    // in the video studio, to start a video from one.
    creations: [],
    creationsLoading: false,
    creationsLoaded: false,
    creationsKind: null,
    creationsQuery: '',
    _creationsTimer: null,

    // Avatawork: the workshop mode -- Créations open and the Réglages pane
    // beside it. Remembered per browser; off, the studio is plain version 5.
    atelier: false,

    /**
     * null | 'templates' | 'community' | 'creations'
     *
     * The Library tab is a link out to app/library/images rather than a pane,
     * so it never becomes the active tab.
     *
     * Not `tab`: imagine.js already has a tab() keydown handler, and the
     * spread that applies this mixin let the method win -- leaving `tab`
     * permanently truthy, which hid the whole content column.
     */
    activeTab: null,

    /**
     * The template the composer is running under.
     *
     * Not `template`: the shelf and the Templates tab both iterate with
     * `x-for="template in ..."`, and Alpine's scope proxy writes a property to
     * the innermost object that already owns the key. `this.template = ...`
     * from inside a card therefore landed in that card's own loop scope and
     * died with it, so the composer chip never appeared.
     */
    selectedTemplate: null,
    hoveredTemplate: null,

    // Per-tab cursors, built in initTemplates() so each component instance
    // gets its own rather than sharing the mixin's object.
    paging: {},

    _presetType: null,
    _itemType: null,

    /** A shelf shorter than this looks accidental rather than curated. */
    SHELF_MIN: 5,

    /** Rows per request. Matches the library page's own page size. */
    PAGE_SIZE: 23,

    /**
     * Wording for the states only this mixin knows about, handed in from the
     * template so it goes through the translator like everything else.
     */
    labels: {},

    initTemplates({
        shelf = [],
        count = 0,
        presetType,
        itemType,
        communityAvailable = false,
        communityEnabled = false,
        labels = {},
        embedded = false,
    }) {
        this.labels = labels;
        this.shelf = shelf;
        this.templateCount = count;
        this._presetType = presetType;
        this._itemType = itemType;
        this.communityAvailable = communityAvailable;
        this.communityEnabled = communityEnabled || communityAvailable;

        this.paging = {
            templates: { cursor: null, more: true },
            community: { cursor: null, more: true },
            creations: { cursor: null, more: true },
        };
        this.creationsKind = itemType;

        this.watchTabScroll();
        this.$watch('activeTab', tab => tab === 'creations' ? this.followCreations() : this.stopFollowingCreations());

        // ← → page through the creations while one is open (27/10). Not in a
        // page hosting the box: the page's own keys stay its own.
        if (!embedded) {
            window.addEventListener('keydown', event => this.stepCreationByKey(event));
            // The arrows over an open creation need the feed to know its ends.
            this.$watch('preview', preview => {
                if (preview && !this.creationsLoaded) this.loadTab('creations')?.then(() => this.prefetchNeighbours());
                this.prefetchNeighbours();
            });
            this.$nextTick(() => this.preview && !this.creationsLoaded && this.loadTab('creations'));
        }

        // Avatawork: `?tab=community` opens on that tab -- where the old
        // Explorer page (/app/explore) now leads. Consumed once.
        const url = new URL(window.location.href);
        const tab = url.searchParams.get('tab');

        if (tab && (this.tabs()[tab] || (tab === 'community' && this.communityEnabled))) {
            url.searchParams.delete('tab');
            window.history.replaceState({}, '', url);
            this.selectTab(tab);
        } else if (this.readAtelier()) {
            this.atelier = true;
            this.selectTab('creations');
            this.$nextTick(() => window.sidebar?.open('settings'));
        }
    },

    // -- tabs ---------------------------------------------------------------

    tabs() {
        return {
            templates: this.templateCount > 0,
            // Version 5 shows it past a threshold of shared items; once open
            // from a link it stays in the strip, so it can be closed again.
            community: this.communityAvailable || this.activeTab === 'community',
            creations: true,
        };
    },

    /**
     * Version 5 kept the strip down while only Library had anything behind
     * it. Avatawork's Créations tab always has a place, so the strip is always
     * up.
     *
     * It used to stand down whenever a generation was open or running,
     * which made the one piece of navigation in the head bar come and go
     * with the content beneath it -- open an image and the way back to the
     * templates went with it.
     */
    showTabs() {
        return true;
    },

    showShelf() {
        return !this.activeTab
            && !this.preview
            && !this.isProcessing
            && !this.selectedTemplate
            && this.templateCount >= this.SHELF_MIN;
    },

    selectTab(name) {
        this.activeTab = this.activeTab === name ? null : name;

        if (this.activeTab && !this[`${this.activeTab}Loaded`]) {
            this.loadTab(this.activeTab);
        }
    },

    closeTab() {
        this.activeTab = null;
    },

    // -- Créations (Avatawork) ----------------------------------------------

    /** Start the feed over: another type, or a new search. */
    resetCreations() {
        this.creations = [];
        this.creationsLoaded = false;
        this.creationsLoading = false;
        this.paging.creations = { cursor: null, more: true };
        this.loadTab('creations');
    },

    setCreationsKind(kind) {
        if (this.creationsKind !== kind) {
            this.creationsKind = kind;
            this.resetCreations();
        }
    },

    /** What the feed lists for a returned item, from its object name. */
    creationKindOf(item) {
        return { video: 'videos', composition: 'compositions' }[item?.object] || 'images';
    },

    creationModelLabel(item) {
        const adapter = item?.model ? this.findAdapter?.(item.model) : null;

        if (adapter?.model?.name) {
            return adapter.model.name;
        }

        // Another studio's model (images in the video studio): read a name
        // off its key -- "fal-ai/ideogram/v4" reads "Ideogram V4".
        const parts = (item?.model || '').split('/').filter(Boolean);

        return (parts.length > 2 ? parts.slice(1) : parts.slice(-1))
            .join(' ')
            .replace(/[-_]+/g, ' ')
            .replace(/\b\w/g, letter => letter.toUpperCase());
    },

    /**
     * The open creation, large, in V5's viewer (download, copy, share), paging
     * through the feed's creations of its kind (28/10). The page itself shows
     * it whole, fitted to the screen.
     */
    viewCreation(item = this.preview) {
        if (!item?.output_file?.url) {
            return;
        }

        const type = item.object === 'video' ? 'video' : 'image';
        const feed = this.creations.filter(c => c.object === item.object && c.output_file?.url);
        const list = feed.some(c => c.id === item.id) ? feed : [item];

        window.preview?.open({
            items: list.map(c => ({
                src: (c.id === item.id ? item : c).output_file.url,
                title: c.title || c.params?.prompt || '',
                type,
            })),
            index: Math.max(0, list.findIndex(c => c.id === item.id)),
        });
    },

    /**
     * The pictures on either side of the open one, fetched ahead so ← → show
     * them at once. Videos stream on their own and are left alone.
     */
    prefetchNeighbours() {
        const index = this.creations.findIndex(item => item.id === this.preview?.id);
        if (index < 0) return;

        for (const step of [1, -1, 2]) {
            const url = this.creations[index + step]?.object === 'image' && this.creations[index + step].output_file?.url;
            if (url) new Image().src = url;
        }
    },

    /** Whether ‹ (-1) or › (1) leads anywhere; unknown until the feed is in. */
    creationStepAvailable(step) {
        if (!this.creationsLoaded) {
            return true;
        }

        const index = this.creations.findIndex(item => item.id === this.preview?.id);
        if (index < 0) {
            return true;
        }

        return !!this.creations[index + step] || (step > 0 && this.hasMore('creations'));
    },

    stepCreationByKey(event) {
        if (!['ArrowLeft', 'ArrowRight'].includes(event.key) || !this.preview || this.form) {
            return;
        }

        if (event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) {
            return;
        }

        // Typing, a menu or a modal keeps its arrows.
        // The viewer pages with the same keys: the page behind keeps still.
        const typing = event.target?.closest?.('input, textarea, select, [contenteditable]');
        if (typing || document.querySelector('modal-element.open, x-preview.open')) {
            return;
        }

        event.preventDefault();
        this.stepCreation(event.key === 'ArrowRight' ? 1 : -1);
    },

    /**
     * The next (1) or previous (-1) creation of the feed, newest first: → goes
     * back in time, ← forward. The feed loads, or loads more, on the way.
     */
    async stepCreation(step) {
        if (!this.creationsLoaded || !this.creations.some(item => item.id === this.preview?.id)) {
            await this.loadTab('creations');
        }

        const index = this.creations.findIndex(item => item.id === this.preview?.id);
        if (index < 0) {
            return;
        }

        if (step > 0 && index + step >= this.creations.length && this.hasMore('creations')) {
            await this.loadTab('creations');
        }

        const next = this.creations[index + step];
        if (next) {
            this.openCreation(next);
        }
    },

    /** Opens a generation of the tool's own kind, as a Recents click does. */
    openCreation(item) {
        if (this.creationKindOf(item) !== this._itemType) {
            window.location = `app/imagine/${item.id}`;
            return;
        }

        this.select(item);
    },

    /**
     * A generation sent while the feed is showing lands at its top and the
     * composer stays open, so the next one can follow -- the studios' flow
     * before version 5. Anywhere else the tool opens it, as version 5 does.
     */
    showGenerated(item) {
        // A page hosting the Studio's box (a document, e06) takes the
        // generation where it was asked for.
        if (typeof this.onGenerated === 'function') {
            this.onGenerated(item);
            return;
        }

        if (this.activeTab !== 'creations') {
            this.select(item);
            return;
        }

        this.upsertCreation(item);
        this.followCreations();
    },

    /**
     * The feed's rows: one per creation, and one per batch (studio-batch.js),
     * whose creations sit side by side in launch order.
     */
    creationRows() {
        const rows = [];

        for (const item of this.creations) {
            const mark = item.params?.batch;
            const last = rows[rows.length - 1];

            if (mark && last?.mark === mark) {
                last.items.push(item);
                continue;
            }

            rows.push({ key: mark || item.id, mark, items: [item] });
        }

        for (const row of rows) {
            row.items.sort((a, b) => String(a.created_at).localeCompare(String(b.created_at)) || String(a.id).localeCompare(String(b.id)));
            row.head = row.items[0];
            row.ratios = [...new Set(row.items.map(item => item.params?.aspect_ratio).filter(Boolean))].join(', ');
            this.layoutCreationRow(row);
        }

        return rows;
    },

    /**
     * A batch of pictures reads as justified lines of four, all one height:
     * each takes the width its format asks for. A short line keeps the size of
     * a full one (the spacer stands for the missing pictures). A single
     * creation, or music, keeps the feed's own layout.
     */
    layoutCreationRow(row, perLine = 4) {
        row.justify = row.items.length > 1 && row.head.object !== 'composition';

        if (!row.justify) {
            row.lines = [{ key: 0, items: row.items, spacer: 0 }];
            return;
        }

        const ratios = row.items.map(item => this.creationRatio(item));
        const average = ratios.reduce((sum, ratio) => sum + ratio, 0) / ratios.length;

        row.lines = [];
        for (let start = 0; start < row.items.length; start += perLine) {
            const items = row.items.slice(start, start + perLine);
            row.lines.push({ key: start, items, spacer: (perLine - items.length) * average });
        }
    },

    /** Width over height: the file's own, else the format asked for. */
    creationRatio(item) {
        const file = item.output_file;
        if (file?.width && file?.height) {
            return file.width / file.height;
        }

        const format = String(item.params?.aspect_ratio || '').match(/^(\d+(?:\.\d+)?):(\d+(?:\.\d+)?)$/);
        if (format && Number(format[2]) > 0) {
            return Number(format[1]) / Number(format[2]);
        }

        return item.object === 'video' ? 16 / 9 : 1;
    },

    upsertCreation(item) {
        if (!item?.id || this.creationKindOf(item) !== this.creationsKind) {
            return;
        }

        const index = this.creations.findIndex(row => row.id === item.id);

        if (index >= 0) {
            this.creations.splice(index, 1, item);
        } else {
            this.creations.unshift(item);
        }
    },

    /**
     * The tool only follows the generation it has open, so the feed follows
     * its own: every in-flight row is read again until it settles, and only
     * while the tab is showing.
     */
    followCreations() {
        this.stopFollowingCreations();

        const pending = this.creations.filter(item => this.$itemState.inFlight(item.state));

        if (pending.length === 0 || this.activeTab !== 'creations') {
            return;
        }

        this._creationsTimer = setTimeout(() => {
            Promise.all(pending.map(item => api.get(`/library/${this.creationKindOf(item)}/${item.id}`)
                .then(response => response.json())
                .then(fresh => {
                    this.upsertCreation(fresh);
                    this.$store.recents?.upsert(fresh);
                })
                .catch(() => {})))
                .finally(() => this.followCreations());
        }, 5000);
    },

    stopFollowingCreations() {
        clearTimeout(this._creationsTimer);
        this._creationsTimer = null;
    },

    readAtelier() {
        try {
            return localStorage.getItem('studio.atelier') === '1';
        } catch {
            return false;
        }
    },

    /** Créations and Réglages together, or back to plain version 5. */
    toggleAtelier() {
        this.atelier = !this.atelier;

        try {
            localStorage.setItem('studio.atelier', this.atelier ? '1' : '0');
        } catch {
            // Private mode: the switch still works for this visit.
        }

        if (this.atelier) {
            if (this.activeTab !== 'creations') {
                this.selectTab('creations');
            }

            window.sidebar?.open('settings');
            return;
        }

        if (this.activeTab === 'creations') {
            this.closeTab();
        }

        if (window.sidebar?.isOpen('settings')) {
            window.sidebar.close();
        }
    },

    // -- loading ------------------------------------------------------------

    /**
     * Where each tab's rows come from, and the params that are constant
     * across its pages.
     */
    tabRequest(name) {
        if (name === 'templates') {
            // `all=1` opts out of the plan whitelist so withheld templates
            // still render, as upgrade tiles. `granted` on each says which.
            return ['/presets', { type: this._presetType, all: 1 }];
        }

        if (name === 'creations') {
            const query = this.creationsQuery.trim();

            return [`/library/${this.creationsKind}`, query ? { query } : {}];
        }

        return [`/community/${this._itemType}`, {}];
    },

    /**
     * Fetch the next page of a tab.
     *
     * Cursor paging rather than one big request: a busy community feed and
     * an install carrying hundreds of templates are both too much for one
     * response. `starting_after` is the id of the last row held, which is
     * what both endpoints expect.
     */
    loadTab(name) {
        const page = this.paging[name];

        if (!page || !page.more || this[`${name}Loading`]) {
            return;
        }

        const [path, params] = this.tabRequest(name);

        params.limit = this.PAGE_SIZE;

        if (page.cursor) {
            params.starting_after = page.cursor;
        }

        this[`${name}Loading`] = true;

        return api.get(path, params)
            .then(response => response.json())
            .then(list => {
                // Started over meanwhile (Créations: another type or search).
                if (this.paging[name] !== page) {
                    return;
                }

                const rows = list.data || [];

                // A batch upserted while this page was on its way is already there.
                const known = new Set(this[name].map(row => row.id));
                this[name] = this[name].concat(rows.filter(row => !known.has(row.id)));
                this[`${name}Loaded`] = true;

                // A short page is the end of the set. A full one only means
                // there may be more, so the next scroll asks again.
                page.more = rows.length >= this.PAGE_SIZE;

                if (rows.length) {
                    page.cursor = rows[rows.length - 1].id;
                }
            })
            .finally(() => {
                if (this.paging[name] === page) {
                    this[`${name}Loading`] = false;
                }
            });
    },

    /**
     * Whether a tab still has rows the server has not handed over.
     *
     * False until the first page lands, so the button it drives does not
     * appear over an empty pane, and false again the moment a short page says
     * that was the end.
     */
    hasMore(name) {
        return !!this[`${name}Loaded`] && !!this.paging[name]?.more;
    },

    /**
     * The panes have no scrollbar of their own -- they sit in the app's single
     * scrolling column -- so paging hangs off that element, the same hook the
     * library page uses. The 500px of runway keeps the next page in flight
     * before the user reaches the bottom.
     *
     * Scroll alone is not enough: on a tall screen the first page can fit
     * without overflowing, no scroll event ever fires, and paging stalls with
     * rows still to come. Hence the Load more button beneath each pane, which
     * the library pages carry for the same reason.
     */
    watchTabScroll() {
        const el = document.getElementById('content');

        if (!el) {
            return;
        }

        el.addEventListener('scroll', () => {
            if (!this.activeTab) {
                return;
            }

            if (el.clientHeight + el.scrollTop + 500 < el.scrollHeight) {
                return;
            }

            this.loadTab(this.activeTab);
        });
    },

    // -- selection ----------------------------------------------------------

    isTemplateGranted(template) {
        return template.granted !== false;
    },

    selectTemplate(template) {
        if (!this.isTemplateGranted(template)) {
            window.location = 'app/billing';
            return;
        }

        // Opening a generation hides the composer behind it (select() drops
        // `form`). Choosing a template is a request to make something new, so
        // the composer has to come back with it -- otherwise the template is
        // selected, the options panel opens over nothing, and there is no way
        // to act on any of it until New is pressed.
        if (this.preview) {
            this.actionNew();
        }

        this.selectedTemplate = template;
        this.activeTab = null;

        if (template.is_locked) {
            // The prompt and the pinned values stay on the server, so there is
            // nothing to prefill -- but the model still has to be applied.
            // Everything the composer offers is read off it: how many images
            // may be attached, which params the options modal lists, how long
            // a prompt may be. Left pointing at whatever ran last, the
            // composer describes a model this template will not use.
            //
            // Applied, never shown: the model chip and the modal's switcher
            // are both hidden while a locked template is selected.
            this.prompt = null;

            if (template.model) {
                const adapter = this.findAdapter(template.model);

                if (adapter) {
                    this.applyModel(adapter.model.key);
                }
            }

            // Also covers the case above not finding an adapter at all: what
            // the admin pinned still has to leave the options modal.
            this.refreshQuickParams();
            this.promptForInputs();
            return;
        }

        // Unlocked: the template is a starting point the user may rewrite.
        this.prompt = template.template || null;

        if (template.model) {
            const adapter = this.findAdapter(template.model);

            if (adapter && adapter.model.granted) {
                // The key, not the adapter -- applyModel looks one up.
                this.applyModel(adapter.model.key);
            }
        }

        // Deferred, because pointing the picker at a model fires the adapter
        // watcher, and that runs reset(): every param goes back to what the
        // model itself defaults to. Assigned here they would be undone a
        // microtask later, which is why actionRemix defers its own the same
        // way. Merged rather than replacing -- a template pins some params,
        // not all of them.
        const params = { ...(template.params || {}) };

        this.$nextTick(() => {
            Object.entries(params).forEach(([key, value]) => {
                this.params[key] = value;
            });
        });

        this.promptForInputs();
    },

    clearTemplate() {
        this.selectedTemplate = null;
        this.prompt = null;

        // Nothing is pinned any more, so the options modal gets its full set
        // of params back.
        this.refreshQuickParams();
    },

    isTemplateLocked() {
        return !!(this.selectedTemplate && this.selectedTemplate.is_locked);
    },

    /**
     * A param the admin pinned is not the user's to change.
     *
     * The payload carries the pinned *keys* but not their values -- enough to
     * withdraw the chip, not enough to read the recipe off it.
     */
    isParamPinned(key) {
        if (!this.isTemplateLocked()) {
            return false;
        }

        return (this.selectedTemplate.pinned_params || []).includes(key);
    },

    // -- submission ---------------------------------------------------------

    /**
     * The input-image rule the chosen template imposes, if any. Falls back to
     * the model's own limits when no template is selected.
     */
    templateInputs() {
        return this.selectedTemplate ? this.selectedTemplate.inputs : null;
    },

    inputsSatisfied(count) {
        const inputs = this.templateInputs();

        if (!inputs) {
            return true;
        }

        if (count < (inputs.min || 0)) {
            return false;
        }

        return inputs.max === null || count <= inputs.max;
    },

    allowsExtraPrompt() {
        return !this.selectedTemplate
            || this.selectedTemplate.allow_extra_prompt !== false;
    },

    /** Whether the chosen template cannot run without images. */
    inputsRequired() {
        const inputs = this.templateInputs();

        return !!(inputs && inputs.required);
    },

    /** How many more images the chosen template still wants. */
    inputsMissing(count) {
        if (!this.inputsRequired()) {
            return 0;
        }

        return Math.max(0, (this.templateInputs().min || 0) - count);
    },

    /**
     * A template that cannot run without images says so the moment it is
     * chosen, rather than leaving the send button greyed out with no
     * explanation: the options panel opens on the image slot, and the picker
     * with it.
     */
    promptForInputs() {
        if (!this.inputsRequired() || this.inputCount() > 0) {
            return;
        }

        window.modal.open('options');

        // Still inside the activation from the click that chose the template,
        // so the browser lets us ask for the picker.
        this.$nextTick(() => this.$refs.file?.click());
    },

    /**
     * Whether the composer has everything it needs.
     *
     * A locked template carries its own instructions, so an empty box there
     * is a complete request rather than an empty one.
     */
    canSubmit() {
        if (!this.isTemplateLocked() && !(this.prompt || '').trim()) {
            return false;
        }

        if (this.toolBlock()) {
            return false;
        }

        return this.inputsMissing(this.inputCount()) === 0;
    },

    /**
     * A reason the tool itself is not ready, over and above anything the
     * chosen template asks for -- a model that will not run without a
     * starting image, say. Empty unless a tool overrides it.
     */
    toolBlock() {
        return '';
    },

    /** Why the send button is not available yet, in the user's own terms. */
    submitHint() {
        if (this.canSubmit()) {
            return '';
        }

        if (!this.isTemplateLocked() && !(this.prompt || '').trim()) {
            return this.labels.needs_prompt || '';
        }

        const blocked = this.toolBlock();

        if (blocked) {
            return blocked;
        }

        return this.templateInputsHint(this.inputsMissing(this.inputCount()));
    },

    /**
     * What the chosen template still wants, naming it: « Model » meant both the
     * AI model and the template, so « add a photo to use this model » read as if
     * Nano Banana itself wanted one (15/10).
     */
    templateInputsHint(missing) {
        if (missing <= 0) {
            return '';
        }

        const label = missing === 1 ? this.labels.needs_one_image : this.labels.needs_images;

        return (label || '')
            .replace(':name', this.selectedTemplate?.title || '')
            .replace(':count', missing)
            .trim();
    },

    /**
     * Start again from the template a finished generation was made with. The
     * credit shown beside a generation carries only a title and a thumbnail,
     * so the template itself is fetched before it can be applied.
     */
    useTemplate(credit) {
        if (!credit || !credit.id) {
            return;
        }

        const start = (template) => this.selectTemplate(template);

        const known = (this.templates || [])
            .concat(this.shelf || [])
            .find(t => t.id === credit.id);

        if (known) {
            start(known);
            return;
        }

        api.get(`/presets/${credit.id}`)
            .then(response => response.json())
            .then(template => template?.id && start(template))
            .catch(() => {});
    },
};
