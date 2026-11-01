import { describe, expect, it } from 'vitest';
import { interrupted } from '../../resources/assets/js/app/recording-backup.js';

// 27/10 : un nouvel enregistrement effaçait celui d'un autre onglet ; chacun garde sa copie.
describe('recording backup', () => {
    const now = 1_000_000;
    const chunk = (recording, at) => ({ recording, mimeType: 'audio/webm', blob: `${recording}@${at}`, at });

    it('offers the latest interrupted recording, not one still being saved', () => {
        const rows = [
            chunk('a', now - 600_000), chunk('a', now - 599_000),
            chunk('b', now - 300_000), chunk('b', now - 299_000),
            chunk('live', now - 3_000), chunk('live', now - 2_000),
        ];
        const found = interrupted(rows, now);
        expect(found.id).toBe('b');
        expect(found.rows.map((row) => row.blob)).toEqual([`b@${now - 300_000}`, `b@${now - 299_000}`]);
    });

    it('keeps reading copies made before recordings had names', () => {
        const found = interrupted([{ mimeType: 'audio/webm', blob: 'old' }, { mimeType: 'audio/webm', blob: 'old2' }], now);
        expect(found.id).toBeNull();
        expect(found.rows).toHaveLength(2);
    });

    it('finds nothing when the only recording is going on', () => {
        expect(interrupted([chunk('live', now - 1_000)], now)).toBeNull();
        expect(interrupted([], now)).toBeNull();
    });
});
