'use strict';

export function normalizeDatePickerTime(value, fallback = '09:00') {
    const match = String(value || '').match(/^([01]\d|2[0-3]):([0-5]\d)$/);

    return match ? `${match[1]}:${match[2]}` : fallback;
}

export function datePickerDateFromTimestamp(value, withTime = false) {
    const timestamp = Number(value);
    if (!Number.isFinite(timestamp)) {
        return null;
    }

    const instant = new Date(timestamp * 1000);
    if (Number.isNaN(instant.getTime())) {
        return null;
    }

    if (withTime) {
        return instant;
    }

    // Date-only values are stored at UTC midnight. Rebuild the same calendar
    // day locally so users west of UTC do not see the previous day selected.
    return new Date(
        instant.getUTCFullYear(),
        instant.getUTCMonth(),
        instant.getUTCDate()
    );
}

export function datePickerTimeFromDate(date, fallback = '09:00') {
    if (!(date instanceof Date) || Number.isNaN(date.getTime())) {
        return fallback;
    }

    return `${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`;
}

/** Text written into a picker's markup as an attribute value. */
export function pickerAttribute(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');
}

/** The value a form posts for a picked day (and time): 2026-10-02 or 2026-10-02T09:00. */
export function datePickerFieldValue(date, withTime = false, time = '09:00') {
    if (!(date instanceof Date) || Number.isNaN(date.getTime())) {
        return '';
    }

    const day = `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;

    return withTime ? `${day}T${normalizeDatePickerTime(time)}` : day;
}

/**
 * A picker's menu under its field, or above when there is more room there,
 * always inside the viewport: fixed, so a modal's overflow never cuts it.
 */
export function placeFloatingMenu(anchor, menu, width = 288, zIndex = 1200) {
    if (!anchor || !menu) {
        return;
    }

    const anchorRect = anchor.getBoundingClientRect();
    const gap = 8;
    const viewportPadding = 16;
    const maxViewportWidth = Math.max(0, window.innerWidth - (viewportPadding * 2));
    const menuWidth = Math.min(width, maxViewportWidth);
    const availableBelow = window.innerHeight - anchorRect.bottom - gap - viewportPadding;
    const availableAbove = anchorRect.top - gap - viewportPadding;
    const naturalHeight = menu.scrollHeight || menu.offsetHeight || 320;
    const openUp = availableBelow < naturalHeight && availableAbove > availableBelow;
    const availableHeight = Math.max(
        160,
        Math.min(naturalHeight, openUp ? availableAbove : availableBelow)
    );
    const preferredLeft = anchorRect.left;
    const shiftedLeft = anchorRect.right - menuWidth;
    const left = Math.min(
        Math.max(
            preferredLeft + menuWidth <= window.innerWidth - viewportPadding
                ? preferredLeft
                : shiftedLeft,
            viewportPadding
        ),
        Math.max(viewportPadding, window.innerWidth - viewportPadding - menuWidth)
    );
    const top = openUp
        ? Math.max(viewportPadding, anchorRect.top - gap - availableHeight)
        : Math.min(anchorRect.bottom + gap, window.innerHeight - viewportPadding - availableHeight);

    Object.assign(menu.style, {
        position: 'fixed',
        left: `${Math.round(left)}px`,
        top: `${Math.round(top)}px`,
        right: 'auto',
        bottom: 'auto',
        width: `${Math.round(menuWidth)}px`,
        maxHeight: `${Math.round(availableHeight)}px`,
        marginTop: '0',
        transform: 'none',
        zIndex: String(zIndex),
    });
}

export function datePickerTimestamp(date, withTime = false, time = '09:00') {
    if (!(date instanceof Date) || Number.isNaN(date.getTime())) {
        return null;
    }

    if (!withTime) {
        return Math.floor(Date.UTC(
            date.getFullYear(),
            date.getMonth(),
            date.getDate(),
            0,
            0,
            0,
            0
        ) / 1000);
    }

    const [hours, minutes] = normalizeDatePickerTime(time).split(':').map(Number);
    const localDateTime = new Date(
        date.getFullYear(),
        date.getMonth(),
        date.getDate(),
        hours,
        minutes,
        0,
        0
    );

    return Math.floor(localDateTime.getTime() / 1000);
}
