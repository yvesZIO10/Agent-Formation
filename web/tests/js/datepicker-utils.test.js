import { describe, expect, it } from 'vitest';
import {
    datePickerDateFromTimestamp,
    datePickerFieldValue,
    datePickerTimeFromDate,
    datePickerTimestamp,
    normalizeDatePickerTime,
    pickerAttribute,
} from '../../resources/assets/js/base/datepicker-utils.js';

describe('datepicker values', () => {
    it('keeps date-only selections anchored to the chosen calendar day', () => {
        const selected = new Date(2026, 6, 17);
        const timestamp = datePickerTimestamp(selected);
        const restored = datePickerDateFromTimestamp(timestamp);

        expect(timestamp).toBe(Date.UTC(2026, 6, 17) / 1000);
        expect(restored.getFullYear()).toBe(2026);
        expect(restored.getMonth()).toBe(6);
        expect(restored.getDate()).toBe(17);
    });

    it('combines the reminder date with the selected local time', () => {
        const selected = new Date(2026, 6, 17);
        const timestamp = datePickerTimestamp(selected, true, '14:30');
        const restored = datePickerDateFromTimestamp(timestamp, true);

        expect(restored.getFullYear()).toBe(2026);
        expect(restored.getMonth()).toBe(6);
        expect(restored.getDate()).toBe(17);
        expect(datePickerTimeFromDate(restored)).toBe('14:30');
    });

    it('rejects invalid times in favor of a safe default', () => {
        expect(normalizeDatePickerTime('25:90')).toBe('09:00');
        expect(normalizeDatePickerTime('08:05')).toBe('08:05');
    });

    it('posts a plain form the day, and the time when there is one', () => {
        const selected = new Date(2026, 9, 2);

        expect(datePickerFieldValue(selected)).toBe('2026-10-02');
        expect(datePickerFieldValue(selected, true, '9:05')).toBe('2026-10-02T09:00');
        expect(datePickerFieldValue(selected, true, '14:30')).toBe('2026-10-02T14:30');
        expect(datePickerFieldValue(null)).toBe('');
        expect(pickerAttribute(`Pas d'heure "fixe" <b>`)).toBe('Pas d&#39;heure &quot;fixe&quot; &lt;b&gt;');
    });
});
