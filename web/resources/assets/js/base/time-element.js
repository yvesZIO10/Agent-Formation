'use strict';

/** More than this gap from now → auto mode uses date display instead of relative. */
const AUTO_RELATIVE_MAX_MS = 7 * 86400000;

/**
 * Usage:
 * <x-time datetime="{timestamp}" type="[datetime|date|time|relative|auto]" format="[short|long|narrow]"></x-time>
 * For type="relative" or type="auto" (within a week), format controls Intl.RelativeTimeFormat style (default: short).
 */
export class TimeElement extends HTMLElement {
    static observedAttributes = ['datetime', 'timezone', 'type', 'format'];

    constructor() {
        super();
    }

    connectedCallback() {
        this._clearLiveUpdates();
        this.render();
        this._startLiveUpdates();
    }

    disconnectedCallback() {
        this._clearLiveUpdates();
    }

    attributeChangedCallback() {
        this._clearLiveUpdates();
        this.render();
        this._startLiveUpdates();
    }

    /**
     * @param {Date} date
     * @param {string} lang
     * @param {'long'|'short'|'narrow'} style
     * @returns {string}
     */
    getRelativeTime(date, lang, style) {
        const diffMs = date.getTime() - Date.now();
        const abs = Math.abs(diffMs);

        const sec = 1000;
        const min = 60 * sec;
        const hour = 60 * min;
        const day = 24 * hour;
        const month = 30.44 * day;
        const year = 365.25 * day;

        let value;
        /** @type {Intl.RelativeTimeFormatUnit} */
        let unit;

        if (abs < 45 * sec) {
            value = Math.round(diffMs / sec);
            unit = 'second';
        } else if (abs < 45 * min) {
            value = Math.round(diffMs / min);
            unit = 'minute';
        } else if (abs < 22 * hour) {
            value = Math.round(diffMs / hour);
            unit = 'hour';
        } else if (abs < 26 * day) {
            value = Math.round(diffMs / day);
            unit = 'day';
        } else if (abs < 11 * month) {
            value = Math.round(diffMs / month);
            unit = 'month';
        } else {
            value = Math.round(diffMs / year);
            unit = 'year';
        }

        const rtf = new Intl.RelativeTimeFormat(lang, { numeric: 'auto', style });
        return rtf.format(value, unit);
    }

    /**
     * @returns {Date|null}
     */
    parseDate() {
        let timestamp = this.getAttribute('datetime') || this.textContent;
        if (!timestamp) return null;

        if (parseInt(timestamp, 10).toString() === timestamp && String(timestamp).length === 10) {
            timestamp = parseInt(timestamp, 10) * 1000;
        }

        const date = new Date(timestamp);
        if (isNaN(date.getTime())) {
            return null;
        }
        return date;
    }

    /**
     * @returns {number} delay in ms, or 0 to disable live updates
     */
    getRelativeUpdateDelay() {
        const date = this.parseDate();
        if (!date) return 0;
        const typeRaw = this.getAttribute('type') || this.dataset.type || 'datetime';
        if (
            typeRaw === 'auto' &&
            Math.abs(Date.now() - date.getTime()) > AUTO_RELATIVE_MAX_MS
        ) {
            return 0;
        }
        const diffSec = Math.abs(Date.now() - date.getTime()) / 1000;
        if (diffSec < 60) return 1000;
        if (diffSec < 3600) return 6000;
        if (diffSec < 86400) return 300000;
        return 0;
    }

    _clearLiveUpdates() {
        if (this._timerId != null) {
            clearTimeout(this._timerId);
            this._timerId = null;
        }
    }

    _startLiveUpdates() {
        this._clearLiveUpdates();
        const typeRaw = this.getAttribute('type') || this.dataset.type || 'datetime';
        if (typeRaw !== 'relative' && typeRaw !== 'auto') return;
        if (typeRaw === 'auto') {
            const date = this.parseDate();
            if (!date || Math.abs(Date.now() - date.getTime()) > AUTO_RELATIVE_MAX_MS) {
                return;
            }
        }

        const schedule = () => {
            this.render();
            this._clearLiveUpdates();
            const delay = this.getRelativeUpdateDelay();
            if (delay > 0) {
                this._timerId = setTimeout(schedule, delay);
            }
        };

        const delay = this.getRelativeUpdateDelay();
        if (delay > 0) {
            this._timerId = setTimeout(schedule, delay);
        }
    }

    render() {
        const date = this.parseDate();
        if (!date) return;

        const timezone = this.getAttribute('timezone') || this.dataset.timezone || null;
        const typeRaw = this.getAttribute('type') || this.dataset.type || 'datetime';
        const lang = this.lang || document.documentElement.lang || 'en';

        let effectiveType = typeRaw;
        if (typeRaw === 'auto') {
            const gap = Math.abs(Date.now() - date.getTime());
            effectiveType = gap > AUTO_RELATIVE_MAX_MS ? 'date' : 'relative';
        }

        if (effectiveType === 'relative') {
            const fmt =
                this.getAttribute('format') ||
                this.dataset.format ||
                'short';
            const style =
                fmt === 'long' || fmt === 'narrow' || fmt === 'short' ? fmt : 'short';
            this.textContent = this.getRelativeTime(date, lang, style);

            if (!this.hasAttribute('x-tooltip')) {
                this.setAttribute('title', date.toUTCString());
            }

            return;
        }

        const diff = Math.abs(Date.now() - date.getTime());
        let dtfOptions = {
            month: 'long',
            day: 'numeric',
        };

        if (timezone) {
            dtfOptions.timeZone = timezone;
        }

        if (effectiveType === 'time') {
            dtfOptions = {
                hour: '2-digit',
                minute: '2-digit',
            };
        } else if (effectiveType === 'date') {
            if (diff >= 86400000 * 365) {
                dtfOptions.month = 'short';
                dtfOptions.year = 'numeric';
            }
        } else {
            if (diff >= 86400000 * 365) {
                dtfOptions.month = 'short';
                dtfOptions.year = 'numeric';
            }

            dtfOptions.hour = '2-digit';
            dtfOptions.minute = '2-digit';
        }

        const formatter = new Intl.DateTimeFormat(lang, dtfOptions);
        this.textContent = formatter.format(date);

        if (!this.hasAttribute('x-tooltip')) {
            this.setAttribute('title', date.toUTCString());
        }
    }
}
