/**
 * Carries a composed message from a hosted composer to the Chat page.
 *
 * A composer mounted outside the Chat (the Veille briefing, for instance)
 * cannot generate the answer itself: the reply streams over the request that
 * posts the message, so navigating away mid-generation would lose it, and
 * waiting for it would strand the reader on a page that shows nothing.
 *
 * So nothing is generated on the host page. The prompt, its attachments and
 * the chosen model are parked here, the reader is taken to the Chat, and the
 * Chat sends the message and streams the answer where it belongs. IndexedDB
 * is what makes this possible: unlike session storage, it stores File objects
 * as they are, so attachments survive the navigation.
 */

const DATABASE = 'avatawork-chat-handoff';
const STORE = 'payloads';

const database = () => new Promise((resolve, reject) => {
    if (!globalThis.indexedDB) {
        reject(new Error('IndexedDB is unavailable.'));
        return;
    }

    const request = globalThis.indexedDB.open(DATABASE, 1);
    request.onupgradeneeded = () => {
        if (!request.result.objectStoreNames.contains(STORE)) {
            request.result.createObjectStore(STORE);
        }
    };
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error);
});

const transact = async (mode, work) => {
    const db = await database();

    try {
        return await new Promise((resolve, reject) => {
            const transaction = db.transaction(STORE, mode);
            const request = work(transaction.objectStore(STORE));
            request.onsuccess = () => resolve(request.result);
            request.onerror = () => reject(request.error);
        });
    } finally {
        db.close();
    }
};

/**
 * Parks a payload and returns the ticket that reclaims it, or null when the
 * browser offers no storage — the caller then falls back to the URL, which
 * carries the prompt but not the attachments.
 */
export const storeHandoff = async (payload) => {
    const ticket = globalThis.crypto?.randomUUID?.();

    if (!ticket) {
        return null;
    }

    try {
        await transact('readwrite', (store) => store.put(payload, ticket));

        return ticket;
    } catch {
        return null;
    }
};

/**
 * Reclaims a payload. It is consumed on read, so reloading the Chat never
 * sends the same message twice.
 */
export const takeHandoff = async (ticket) => {
    if (!ticket) {
        return null;
    }

    try {
        const payload = await transact('readonly', (store) => store.get(ticket));
        await transact('readwrite', (store) => store.delete(ticket));

        return payload ?? null;
    } catch {
        return null;
    }
};
