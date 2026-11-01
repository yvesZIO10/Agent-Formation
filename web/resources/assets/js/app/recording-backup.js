'use strict';

/**
 * The meetings being recorded, kept second by second in this browser (t05, 28/09):
 * a crash or a closed tab no longer loses them. Each recording keeps its own copy
 * (27/10): a new one, in this tab or another, used to wipe the one before. Every
 * call fails quietly (private browsing, no IndexedDB), the recording going on.
 */
const DATABASE = 'avatawork-recording';
const STORE = 'chunks';
// A recording still saving a chunk every second is going on in another tab, not interrupted.
const LIVE_MS = 10000;

function open() {
    return new Promise((resolve, reject) => {
        const request = indexedDB.open(DATABASE, 1);
        request.onupgradeneeded = () => request.result.createObjectStore(STORE, { autoIncrement: true });
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
    });
}

async function run(mode, use) {
    const db = await open();
    try {
        return await new Promise((resolve, reject) => {
            const transaction = db.transaction(STORE, mode);
            const result = use(transaction.objectStore(STORE));
            transaction.oncomplete = () => resolve(result?.result ?? result);
            transaction.onerror = () => reject(transaction.error);
        });
    } finally {
        db.close();
    }
}

/** A name for a new recording's copy. */
export function newRecordingId() {
    return globalThis.crypto?.randomUUID?.() ?? `${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

export async function saveChunk(recording, mimeType, blob) {
    try { await run('readwrite', (store) => store.add({ recording, mimeType, blob, at: Date.now() })); } catch { /* the recording goes on */ }
}

/** Forgets one recording's copy; the others stay. */
export async function clearBackup(recording) {
    try {
        await run('readwrite', (store) => {
            store.openCursor().onsuccess = (event) => {
                const cursor = event.target.result;
                if (!cursor) return;
                if ((cursor.value.recording ?? null) === recording) cursor.delete();
                cursor.continue();
            };
        });
    } catch { /* nothing kept */ }
}

/**
 * The latest interrupted recording among the rows kept, or null. One still being
 * saved (another tab recording now) is left alone. Rows written before 27/10 have
 * no recording name: they are one recording, named null.
 *
 * @returns {{id: string|null, rows: Array<{mimeType: string, blob: Blob}>}|null}
 */
export function interrupted(rows, now = Date.now()) {
    const recordings = new Map();
    for (const row of rows) {
        const id = row.recording ?? null;
        if (!recordings.has(id)) recordings.set(id, []);
        recordings.get(id).push(row);
    }
    let latest = null;
    for (const [id, chunks] of recordings) {
        const last = chunks[chunks.length - 1].at ?? 0;
        if (last && now - last < LIVE_MS) continue;
        if (!latest || last > latest.last) latest = { id, rows: chunks, last };
    }
    return latest && { id: latest.id, rows: latest.rows };
}

/** @returns {Promise<{id: string|null, blob: Blob, mimeType: string, seconds: number}|null>} */
export async function readBackup() {
    try {
        const rows = await run('readonly', (store) => store.getAll());
        const found = Array.isArray(rows) ? interrupted(rows) : null;
        if (!found) return null;
        const mimeType = found.rows[0].mimeType || 'audio/webm';
        // One chunk per second (MediaRecorder timeslice of 1000 ms).
        return {
            id: found.id,
            blob: new Blob(found.rows.map((row) => row.blob), { type: mimeType }),
            mimeType,
            seconds: found.rows.length,
        };
    } catch {
        return null;
    }
}
