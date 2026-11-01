'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { __, n__ } from '../base/translate';

/**
 * Private mode.
 *
 * While it is on, everything the user creates is temporary: listed only to
 * this browser's private session, unreachable from anywhere else, and deleted
 * after the retention period. The state lives in localStorage so it survives
 * navigation and new tabs, and is mirrored into a cookie because full page
 * loads cannot carry the X-Private-Mode header the API calls do — the server
 * reads either one (PrivateModeMiddleware).
 *
 * The session id is minted lazily, on the first write made while the mode is
 * on (see api.js). Turning the mode on and straight back off therefore leaves
 * nothing behind and needs no confirmation: there is no session to ask about.
 */

const STORAGE_KEY = 'private_mode';
const COOKIE_NAME = 'private_mode';
const MODAL_NAME = 'private-off-modal';

function read() {
    try {
        const stored = JSON.parse(localStorage.getItem(STORAGE_KEY) || 'null');

        if (stored && stored.active) {
            return {
                active: true,
                sessionId: typeof stored.sessionId === 'string' ? stored.sessionId : null,
            };
        }
    } catch {
        // Unreadable storage reads as off.
    }

    return { active: false, sessionId: null };
}

function write(active, sessionId) {
    try {
        if (active) {
            localStorage.setItem(STORAGE_KEY, JSON.stringify({ active, sessionId }));
        } else {
            localStorage.removeItem(STORAGE_KEY);
        }
    } catch {
        // Storage can be unavailable (private windows, blocked site data);
        // the cookie still carries the mode for this browser session.
    }

    const value = active ? (sessionId || 'on') : '';
    const age = active ? 60 * 60 * 24 * 365 : 0;

    document.cookie = `${COOKIE_NAME}=${value}; max-age=${age}; path=/; SameSite=Lax`;
}

/**
 * RFC 4122 v4. crypto.randomUUID() needs a secure context, which a plain
 * http:// install is not.
 */
function uuid() {
    if (window.crypto?.randomUUID) {
        try {
            return window.crypto.randomUUID();
        } catch {
            // Fall through.
        }
    }

    const bytes = window.crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;

    const hex = [...bytes].map(b => b.toString(16).padStart(2, '0')).join('');

    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

/** Pages that show a single item carry its id at the end of the path. */
function isShowingItem() {
    return /\/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\/?$/i
        .test(window.location.pathname);
}

export function initPrivateMode() {
    const config = window.state?.private_mode || {};
    const stored = read();

    // The install or the plan stopped offering it: whatever the browser
    // remembers is void, and must not keep dimming pages or tagging requests.
    if (!config.available && stored.active) {
        write(false, null);
        stored.active = false;
        stored.sessionId = null;
    }

    Alpine.store('privateMode', {
        available: !!config.available,

        // Avatawork: a screen private mode does not cover (private_mode_excluded
        // in its template). The mode stays as it is for the other pages.
        excluded: !!config.excluded,
        active: stored.active,
        sessionId: stored.sessionId,
        retentionDays: config.retention_days || 1,

        /** What the turn-off prompt shows: `{ total, in_flight }`. */
        summary: null,
        isChecking: false,

        // The turn-off prompt's sentences. Built here rather than in the
        // template: the counts are only known in the browser, and n__ picks
        // the locale's plural form for them, which a `count == 1` ternary
        // cannot do for languages with more than two.

        itemsText() {
            const count = this.summary?.total || 0;

            return n__(
                'You won’t be able to access :count item you’ve created in this private session.',
                'You won’t be able to access :count items you’ve created in this private session.',
                count,
                { ':count': count }
            );
        },

        inFlightText() {
            const count = this.summary?.in_flight || 0;

            return n__(
                ':count generation is still running. It will finish and count toward your usage, but you won’t be able to see the result.',
                ':count generations are still running. They will finish and count toward your usage, but you won’t be able to see the results.',
                count,
                { ':count': count }
            );
        },

        retentionText() {
            const days = this.retentionDays;

            if (days <= 1) {
                return __('For safety, we may keep a copy for up to 24 hours.');
            }

            return n__(
                'For safety, we may keep a copy for up to :count day.',
                'For safety, we may keep a copy for up to :count days.',
                days,
                { ':count': days }
            );
        },

        /** Value of the X-Private-Mode header, or null when off. */
        header() {
            if (!this.available || !this.active) {
                return null;
            }

            if (this.excluded) {
                return 'off';
            }

            return this.sessionId || 'on';
        },

        /** Called before every write made while the mode is on. */
        ensureSession() {
            if (!this.available || !this.active || this.sessionId || this.excluded) {
                return;
            }

            this.sessionId = uuid();
            write(true, this.sessionId);
        },

        toggle() {
            this.active ? this.requestOff() : this.on();
        },

        on() {
            if (!this.available || this.active || this.excluded) {
                return;
            }

            this.active = true;
            this.sessionId = null;
            write(true, null);
            this.apply();
        },

        /**
         * Turning off ends the session. Asks first when the session holds
         * anything, and warns when some of it is still generating: those
         * finish and count toward usage, but the user loses the way back to them.
         */
        async requestOff() {
            if (!this.active || this.isChecking) {
                return;
            }

            if (!this.sessionId) {
                return this.off();
            }

            this.isChecking = true;

            try {
                const response = await api.get('/library/private-session');
                this.summary = response.data;
            } catch {
                // Without the numbers, err on the side of asking.
                this.summary = { total: 1, in_flight: 0 };
            } finally {
                this.isChecking = false;
            }

            if (!this.summary || this.summary.total < 1) {
                return this.off();
            }

            window.modal.open(MODAL_NAME);
        },

        off() {
            window.modal?.close();

            this.active = false;
            this.sessionId = null;
            this.summary = null;
            write(false, null);
            this.apply();
        },

        /** Brings the page in line with the current state. */
        apply() {
            const root = document.documentElement;

            if (this.active && !this.excluded) {
                root.dataset.temporary = '';
            } else {
                delete root.dataset.temporary;
            }

            // Turning off, an item page may be showing what just went out of
            // reach. Let the server decide: it redirects to the tool when the
            // item is no longer reachable, and renders it as before when not.
            if (!this.active && isShowingItem()) {
                window.location.reload();
                return;
            }

            Alpine.store('recents').reset();
            window.dispatchEvent(new CustomEvent('private-mode:change', {
                detail: { active: this.active },
            }));
        },
    });

    /** Takes the state another page left in storage, if it differs. */
    const sync = () => {
        const store = Alpine.store('privateMode');
        const next = store.available ? read() : { active: false, sessionId: null };

        if (next.active === store.active) {
            store.sessionId = next.sessionId;
            return;
        }

        store.active = next.active;
        store.sessionId = next.sessionId;
        store.summary = null;
        window.modal?.close();
        store.apply();
    };

    // Another tab turned the mode on or off, or started the session.
    window.addEventListener('storage', (e) => {
        if (e.key === STORAGE_KEY) {
            sync();
        }
    });

    // Back/forward restores a page as it was left, list and all, even when
    // the mode was switched on another page since.
    window.addEventListener('pageshow', (e) => {
        if (e.persisted) {
            sync();
        }
    });
}
