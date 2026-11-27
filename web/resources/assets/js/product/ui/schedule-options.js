import { __ } from '../../base/translate';

/**
 * Curated webinar durations within the live WebRTC GPT-Live 60-minute session ceiling.
 */
export const WEBINAR_DURATION_PRESETS = [10, 15, 20, 30, 45, 60];

const formatDurationLabel = (min) => (min === 60 ? '60 min (1 h)' : `${min} min`);

export function webinarDurationOptions({ current, includePlatformDefault = false, platformValue = '__platform__' } = {}) {
    const values = new Set(WEBINAR_DURATION_PRESETS);
    const parsed = current !== undefined && current !== null && current !== '' ? Number(current) : null;
    if (parsed !== null && Number.isInteger(parsed) && parsed > 0 && parsed <= 60) {
        values.add(parsed);
    }
    const items = [...values]
        .sort((a, b) => a - b)
        .map((min) => ({ value: String(min), label: formatDurationLabel(min) }));

    return includePlatformDefault
        ? [{ value: platformValue, label: __('Platform default') }, ...items]
        : items;
}

const CURATED_TIMEZONES = [
    ['Europe/Paris', 'Paris'],
    ['Europe/Brussels', 'Bruxelles'],
    ['Europe/Zurich', 'Zurich'],
    ['Europe/Luxembourg', 'Luxembourg'],
    ['Europe/London', 'Londres'],
    ['Europe/Madrid', 'Madrid'],
    ['Europe/Berlin', 'Berlin'],
    ['Europe/Rome', 'Rome'],
    ['Africa/Abidjan', 'Abidjan'],
    ['Africa/Dakar', 'Dakar'],
    ['Africa/Douala', 'Douala'],
    ['Africa/Casablanca', 'Casablanca'],
    ['Africa/Tunis', 'Tunis'],
    ['Africa/Algiers', 'Alger'],
    ['Africa/Kinshasa', 'Kinshasa'],
    ['Africa/Lagos', 'Lagos'],
    ['Africa/Nairobi', 'Nairobi'],
    ['Africa/Johannesburg', 'Johannesburg'],
    ['Indian/Reunion', 'La Réunion'],
    ['Indian/Antananarivo', 'Antananarivo'],
    ['America/Toronto', 'Montréal / Toronto'],
    ['America/New_York', 'New York'],
    ['America/Chicago', 'Chicago'],
    ['America/Los_Angeles', 'Los Angeles'],
    ['America/Martinique', 'Martinique'],
    ['America/Guadeloupe', 'Guadeloupe'],
    ['America/Cayenne', 'Cayenne'],
    ['America/Sao_Paulo', 'São Paulo'],
    ['Asia/Dubai', 'Dubaï'],
    ['Asia/Singapore', 'Singapour'],
    ['Asia/Tokyo', 'Tokyo'],
    ['Australia/Sydney', 'Sydney'],
    ['Pacific/Noumea', 'Nouméa'],
    ['UTC', 'UTC'],
];

function utcOffsetOf(tz) {
    try {
        const parts = new Intl.DateTimeFormat('en-US', { timeZone: tz, timeZoneName: 'shortOffset' }).formatToParts(new Date());
        const raw = parts.find((p) => p.type === 'timeZoneName')?.value || '';
        return raw ? raw.replace(/^GMT/, 'UTC') : '';
    } catch {
        return '';
    }
}

function formatTimezoneLabel(tz, city) {
    const offset = utcOffsetOf(tz);
    const suffix = offset ? ` (${offset})` : '';
    if (tz === 'UTC') {
        return 'UTC (UTC+0)';
    }
    return city ? `${city} — ${tz}${suffix}` : `${tz}${suffix}`;
}

export function timezoneOptions({ current, includePlatformDefault = false, platformValue = '__platform__' } = {}) {
    const seen = new Set();
    const list = [];

    const add = (tz, city = null) => {
        const clean = String(tz || '').trim();
        if (!clean || clean === platformValue || seen.has(clean)) {
            return;
        }
        seen.add(clean);
        list.push({ value: clean, label: formatTimezoneLabel(clean, city) });
    };

    for (const [tz, city] of CURATED_TIMEZONES) {
        add(tz, city);
    }

    try {
        const local = Intl.DateTimeFormat().resolvedOptions().timeZone;
        if (local) {
            add(local);
        }
    } catch {
        // Ignore environments without Intl timezone detection.
    }

    if (current) {
        add(current);
    }

    return includePlatformDefault
        ? [{ value: platformValue, label: __('Platform default') }, ...list]
        : list;
}
