`use strict`;

import { CATALOG, GROUPS } from './shortcuts-catalog.js';

/** Apple keyboards carry ⌘; everywhere else the same role is Ctrl's. */
const IS_APPLE = /Mac|iPhone|iPad|iPod/i.test(
    navigator.userAgentData?.platform || navigator.platform || navigator.userAgent || ''
);

/**
 * Keys whose event name differs from how we spell them in a combo. Everything
 * else is compared literally, lower-cased.
 */
const ALIASES = {
    slash: '/',
    comma: ',',
    period: '.',
    space: ' ',
    esc: 'escape',
};

/** How each token is drawn. Never translated — these glyphs are universal. */
const GLYPHS = IS_APPLE
    ? { mod: '⌘', shift: '⇧', alt: '⌥', ctrl: '⌃', enter: '↵', escape: 'Esc' }
    : { mod: 'Ctrl', shift: 'Shift', alt: 'Alt', ctrl: 'Ctrl', enter: 'Enter', escape: 'Esc' };

/** Apple stacks the glyphs; everywhere else they are joined with a plus. */
const JOINER = IS_APPLE ? '' : '+';

/** Order the modifiers are drawn in, matching platform convention. */
const MODIFIER_ORDER = IS_APPLE
    ? ['ctrl', 'alt', 'shift', 'mod']
    : ['mod', 'alt', 'shift'];

/**
 * What counts as "the user is typing". A bare-letter shortcut must never fire
 * into one of these.
 *
 * The composer is the reason this walks composedPath() instead of looking at
 * event.target: <x-composer-input> is a Lexical custom element that puts
 * contentEditable on an inner div (see composer-input-element.js), so a plain
 * tagName check on the target misses it and `d` would delete a conversation
 * mid-sentence. isContentEditable on the path catches that div today; the
 * explicit tag test keeps working if the editor ever moves into a shadow root.
 */
const NON_TEXT_INPUTS = /^(checkbox|radio|button|submit|reset|file|range|color)$/;

function parse(keys) {
    const parts = String(keys).toLowerCase().split('+').map(p => p.trim()).filter(Boolean);
    const combo = { mod: false, shift: false, alt: false, ctrl: false, key: '' };

    for (const part of parts) {
        if (part === 'mod' || part === 'shift' || part === 'alt' || part === 'ctrl') {
            combo[part] = true;
        } else {
            combo.key = ALIASES[part] || part;
        }
    }

    return combo;
}

export class ShortcutController {
    constructor(catalog = CATALOG) {
        this.catalog = catalog;

        /** id -> parsed combo, done once rather than per keystroke. */
        this.combos = new Map(
            Object.entries(catalog).map(([id, def]) => [id, parse(def.keys)])
        );

        /** id -> handler, filled by bind() as each surface loads. */
        this.handlers = new Map();

        /**
         * Ids the user has switched off. Seeded straight from the page: the
         * <head> writes window.state before any script runs, so this is known
         * before the first keystroke and without a request.
         */
        this.disabled = new Set(
            window.state?.user?.preferences?.disabled_shortcuts || []
        );

        // Capture phase on purpose. The three Escape handlers that already
        // exist (ModalController, PreviewController, and two Alpine
        // .window listeners) are all bubble-phase, so capturing gives this
        // first refusal on mod-combos without reordering any of them. Nothing
        // is consumed unless a handler actually ran.
        document.addEventListener('keydown', this.handle.bind(this), true);

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', () => this.paint());
        } else {
            this.paint();
        }
    }

    /** Attach behaviour to a catalogue entry. */
    bind(id, handler) {
        if (this.catalog[id]) {
            this.handlers.set(id, handler);
        }

        return this;
    }

    unbind(id) {
        this.handlers.delete(id);

        return this;
    }

    /**
     * A shortcut runs when the catalogue has it and the user has not switched
     * it off. Entries that are documentation only never run.
     */
    isEnabled(id) {
        const def = this.catalog[id];

        return !!def && def.toggleable !== false && !this.disabled.has(id);
    }

    isTyping(event) {
        const path = event.composedPath?.() || [event.target];

        for (const el of path) {
            if (!el || !el.tagName) {
                continue;
            }

            if (el.tagName === 'X-COMPOSER-INPUT') return true;
            if (el.isContentEditable) return true;
            if (el.tagName === 'TEXTAREA' || el.tagName === 'SELECT') return true;
            if (el.tagName === 'INPUT' && !NON_TEXT_INPUTS.test(el.type)) return true;
            if (el.hasAttribute?.('data-no-shortcuts')) return true;
        }

        return false;
    }

    /**
     * Whether this event is that combination.
     *
     * Every modifier is compared, including the ones the combo does not ask
     * for: without that, `mod+k` also fires on Ctrl+K on a Mac, and a bare `n`
     * fires on ⌘N and steals the browser's new window.
     *
     * The key itself matches on either event.key or event.code. event.key
     * alone breaks under Option on macOS (⌥o arrives as "ø"); event.code alone
     * breaks non-QWERTY layouts, where the physical KeyZ is not what is
     * printed on the cap. Accepting either covers both.
     */
    matches(combo, event) {
        const mod = IS_APPLE ? event.metaKey : event.ctrlKey;
        const ctrl = IS_APPLE ? event.ctrlKey : false;

        if (mod !== combo.mod) return false;
        if (event.shiftKey !== combo.shift) return false;
        if (event.altKey !== combo.alt) return false;
        if (ctrl !== combo.ctrl) return false;

        const key = (event.key || '').toLowerCase();

        if (key === combo.key) {
            return true;
        }

        return combo.key.length === 1
            && /[a-z0-9]/.test(combo.key)
            && event.code === (/[a-z]/.test(combo.key)
                ? `Key${combo.key.toUpperCase()}`
                : `Digit${combo.key}`);
    }

    /** The id this event triggers, or null. Honours the user's opt-outs. */
    match(event) {
        for (const [id, combo] of this.combos) {
            if (this.isEnabled(id) && this.matches(combo, event)) {
                return id;
            }
        }

        return null;
    }

    /** Same, narrowed to one scope — how itemActions() asks about its menu. */
    matchIn(scope, event) {
        for (const [id, combo] of this.combos) {
            if (this.catalog[id].scope === scope
                && this.isEnabled(id)
                && this.matches(combo, event)) {
                return id;
            }
        }

        return null;
    }

    handle(event) {
        // Mid-composition keystrokes belong to the IME, not to us.
        if (event.isComposing || event.keyCode === 229) {
            return;
        }

        const id = this.match(event);

        if (!id || this.catalog[id].scope !== 'global') {
            return;
        }

        const combo = this.combos.get(id);

        // Chorded shortcuts stay live while typing — ⇧⌘O should work from
        // inside the composer. Bare letters must not.
        if (!combo.mod && !combo.alt && this.isTyping(event)) {
            return;
        }

        // A modal owns the keyboard while it is open.
        if (document.body.hasAttribute('data-modal')) {
            return;
        }

        if (!this.run(id, event)) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
    }

    /**
     * Run a shortcut, returning whether anything actually happened — the
     * caller only swallows the keystroke if something did.
     *
     * With no bound handler this falls back to clicking whatever carries the
     * matching `data-shortcut`. That is what lets ten admin list pages opt in
     * with one attribute and no JavaScript of their own, and resolving it here
     * rather than scanning up front means Alpine-rendered and
     * mobile/desktop-twin buttons need no observer: the one that is visible
     * right now is the one that wins.
     */
    run(id, event) {
        const handler = this.handlers.get(id);

        if (handler) {
            handler(event);

            return true;
        }

        for (const el of document.querySelectorAll(`[data-shortcut="${id}"]`)) {
            if (el.offsetParent === null) continue;
            if (el.disabled || el.getAttribute('aria-disabled') === 'true') continue;

            el.click();

            return true;
        }

        return false;
    }

    /** The combination, drawn for this platform: "⇧⌘O" or "Ctrl+Shift+O". */
    label(id) {
        const combo = this.combos.get(id);

        if (!combo) {
            return '';
        }

        const tokens = MODIFIER_ORDER
            .filter(name => combo[name])
            .map(name => GLYPHS[name]);

        tokens.push(GLYPHS[combo.key] || combo.key.toUpperCase());

        return tokens.join(JOINER);
    }

    /**
     * What a chip beside an action should read: the combination, or nothing at
     * all when the user has switched that shortcut off.
     *
     * Distinct from label() on purpose. label() always answers, because the
     * settings page has to show the keys of a shortcut you have disabled —
     * that is how you know what you would be turning back on. Anywhere the
     * chip advertises a key that should work *right now*, this is the one to
     * use.
     */
    hint(id) {
        return this.isEnabled(id) ? this.label(id) : '';
    }

    /**
     * Tooltip body: the surface's own text with the chip appended, or just the
     * text when the shortcut is off. Pairs with the `.tippy-content kbd` rule
     * already in components.css.
     */
    tooltip(text, id) {
        if (!this.isEnabled(id)) {
            return text;
        }

        return `${text} <kbd>${this.label(id)}</kbd>`;
    }

    /** The catalogue as rows, for the settings page and the cheat sheet. */
    list(group = null) {
        return Object.entries(this.catalog)
            .filter(([, def]) => group === null || def.group === group)
            .map(([id, def]) => ({
                id,
                group: def.group,
                toggleable: def.toggleable !== false,
                enabled: this.isEnabled(id),
                label: def.label(),
                keys: this.label(id),
            }));
    }

    /** The groups that actually have rows, in catalogue order. */
    groups() {
        return GROUPS
            .map(g => ({ key: g.key, label: g.label(), items: this.list(g.key) }))
            .filter(g => g.items.length > 0);
    }

    /**
     * Replace the opt-out set and re-draw, so a change on the settings page
     * takes effect — chips included — without a reload.
     */
    setDisabled(ids) {
        this.disabled = new Set(ids || []);
        this.paint();

        // The rendered lists hold a snapshot, so they need telling — the same
        // way SidebarController announces itself.
        window.dispatchEvent(new CustomEvent('shortcuts-change'));

        return this;
    }

    /**
     * Fill the server-rendered chips. They ship empty because the platform is
     * not knowable until there is a browser, so an unpainted chip is blank
     * rather than wrong. Chips inside Alpine templates bind
     * x-text="shortcuts.label(id)" instead and need nothing here.
     */
    paint(root = document) {
        for (const el of root.querySelectorAll('kbd[data-shortcut]')) {
            const id = el.dataset.shortcut;

            const hint = this.catalog[id] ? this.hint(id) : '';

            el.hidden = !hint;
            el.textContent = hint;
        }
    }
}

/** @type {ShortcutController} */
const shortcuts = new ShortcutController();

export default shortcuts;
