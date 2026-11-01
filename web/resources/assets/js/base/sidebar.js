`use strict`;

/**
 * The right-hand panel host.
 *
 * One shell, several panes. `data-sidebar` on <html> drives the slide-in (see
 * the `-me-panel` / `group-data-sidebar/html:me-0` pair in layouts/main.twig);
 * `data-key` on the element says which pane is showing, so Details and Files in
 * chat share this chrome instead of each bringing their own.
 *
 * The open pane is remembered in localStorage and re-applied before paint by
 * the inline script in layouts/base.twig, so a panel the user left open does
 * not animate in again on the next page load.
 *
 * The <aside> is part of the layout and therefore present on every page, but
 * only pages that fill the `sidebar` block put a pane inside it. The remembered
 * state is applied only where a matching pane actually exists, so an empty
 * panel never shows on a page that has nothing to put in it — while the
 * preference survives, and the panel comes back on the next tool page.
 */
export class SidebarController {
    constructor() {
        this.sidebar = document.getElementById('sidebar');

        const restored = localStorage.getItem('sidebar');

        // Deliberately does not clear the stored key: this page simply has
        // nothing to show, which is not the same as the user closing the panel.
        if (!this.hasPane(restored)) {
            delete document.documentElement.dataset.sidebar;
            return;
        }

        this.sidebar.dataset.key = restored;
        this.reflectResizable(restored);
    }

    /** The pane element for a key, if this page renders one. */
    pane(key) {
        return key ? this.sidebar?.querySelector(`[data-pane="${key}"]`) : null;
    }

    hasPane(key) {
        return !!this.pane(key);
    }

    /**
     * A pane declares `data-resizable` when its width is the user's to choose.
     * The host mirrors it, so the shared resize handle — which lives in the
     * layout, not in any one pane — knows whether to show itself.
     */
    reflectResizable(key) {
        if (!this.sidebar) {
            return;
        }

        if (this.pane(key)?.hasAttribute('data-resizable')) {
            this.sidebar.dataset.resizable = 'true';
        } else {
            delete this.sidebar.dataset.resizable;
        }
    }

    /** The pane currently showing, or null when the panel is closed. */
    get key() {
        return this.sidebar?.dataset.key || null;
    }

    isOpen(key) {
        return !!document.documentElement.dataset.sidebar
            && (key === undefined || this.key === key);
    }

    open(key) {
        if (!this.hasPane(key)) {
            return;
        }

        document.documentElement.dataset.sidebar = true;
        this.sidebar.dataset.key = key;
        this.reflectResizable(key);
        localStorage.setItem('sidebar', key);

        this.announce();
    }

    close() {
        delete document.documentElement.dataset.sidebar;

        if (this.sidebar) {
            delete this.sidebar.dataset.key;
            delete this.sidebar.dataset.resizable;
        }

        localStorage.removeItem('sidebar');

        this.announce();
    }

    /**
     * Clicking the button for the pane that is already showing closes it,
     * which is what makes a single button read as a toggle.
     */
    toggle(key) {
        return this.isOpen(key) ? this.close() : this.open(key);
    }

    /**
     * State lives on the DOM rather than in a store, so components that want to
     * highlight an active toggle need telling when it changes.
     */
    announce() {
        window.dispatchEvent(new CustomEvent('sidebar-change', {
            detail: { key: this.key, open: this.isOpen() },
        }));
    }
}

/** @type {SidebarController} */
const sc = new SidebarController();
export default sc;
