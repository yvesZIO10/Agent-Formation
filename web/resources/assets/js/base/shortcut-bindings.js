`use strict`;

import shortcuts from './shortcuts.js';

/**
 * Behaviour for the app-chrome shortcuts.
 *
 * Kept apart from the controller so that file stays about matching keys, and
 * because these reach for other singletons (window.sidebar) that base/index.js
 * sets up alongside it.
 *
 * `create` is deliberately absent: it has no handler at all, so the controller
 * falls through to clicking whatever carries data-shortcut="create" on the
 * page. That is what lets every list page opt in with one attribute.
 */

/**
 * Collapse or expand the left nav.
 *
 * The same state the collapse handle in sections/aside.twig writes, and the
 * same key layouts/base.twig reads back before paint. Note this is the *left*
 * nav — window.sidebar is the right-hand panel host, a different thing.
 */
export function toggleNav() {
    const html = document.documentElement;

    if (html.dataset.collapsed) {
        delete html.dataset.collapsed;
        delete localStorage.collapsed;
    } else {
        html.dataset.collapsed = localStorage.collapsed = true;
    }
}

export function bindShortcuts() {
    // Follows whatever the sidebar's "+" currently points at — New chat on
    // chat, New image on imagine, and on a page with no context of its own the
    // last one the user was in, which the inline script in new-button.twig has
    // already restored by the time this runs.
    shortcuts.bind('new', () => {
        const el = document.querySelector('[data-new-button][href]');

        if (el) {
            window.location.href = el.getAttribute('href');
        }
    });

    shortcuts.bind('toggle_sidebar', toggleNav);

    // No-ops on a page without a details pane: SidebarController.open()
    // already returns early when the pane does not exist.
    shortcuts.bind('toggle_panel', () => window.sidebar?.toggle('details'));

    shortcuts.bind('help', () => window.modal?.open('shortcuts'));

    // Bound rather than left to the data-shortcut fallback: the sidebar
    // toggle is hidden below lg and in the settings area, and the fallback only
    // clicks what is on screen. The store only exists in the app, and only
    // does anything where the install and plan offer private mode.
    shortcuts.bind('incognito', () => {
        const store = window.Alpine?.store('privateMode');

        if (store?.available) {
            store.toggle();
        }
    });

    // Bound rather than left to the data-shortcut fallback: the account menu
    // this link lives in is closed most of the time, and the fallback only
    // clicks something that is actually on screen.
    shortcuts.bind('settings', () => {
        window.location.href = 'app/settings/general';
    });

    // Follows the "Switch to admin" / "Switch to app" link the page already
    // renders, so the destination stays in one place, the template. Bound
    // rather than left to the data-shortcut fallback for the same reason as
    // `settings`: that link sits in a menu that is closed most of the time.
    // Non-admins have no such link, which makes this a no-op for them.
    shortcuts.bind('switch_area', () => {
        const href = document
            .querySelector('a[data-shortcut="switch_area"]')
            ?.getAttribute('href');

        if (href) {
            window.location.href = href;
        }
    });

    // Falls back to the page's own search field. Pages with something better —
    // the dashboard's quick access — bind over this with their own handler.
    shortcuts.bind('search', () => {
        const el = document.querySelector('input[type="search"]');

        if (el) {
            el.focus();
            el.select?.();
        }
    });
}
