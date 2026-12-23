/**
 * The saves of a document, one at a time: what is changed while one is on its way waits for the next, and what could
 * not be saved stays here. Nothing typed leaves this queue before the server has it.
 *
 * `send(patch, force)` rejects when it failed; with a 409, someone else saved first and the queue waits for a choice:
 * `flush({ force: true })` keeps this side, `clear()` drops it.
 */
export function createDraftQueue({ send, onState = () => {}, onError = () => {}, retryDelay = 5000 }) {
    let pending = null;
    let running = null;
    let timer = null;
    let held = false;
    let forced = false;
    let failed = false;

    const later = (delay) => {
        clearTimeout(timer);
        timer = setTimeout(() => queue.flush(), delay);
    };

    const run = async () => {
        while (pending) {
            const patch = pending;
            const force = forced;
            pending = null;
            forced = false;
            onState('saving');
            try {
                await send(patch, force);
                failed = false;
            } catch (err) {
                pending = { ...patch, ...pending };
                held = err?.status === 409;
                onState('dirty');
                // The network comes back by itself: said once, tried again until it does.
                const passing = !err?.status || err.status >= 500;
                if (!passing || !failed) onError(err);
                failed = passing;
                if (passing) later(retryDelay);
                return false;
            }
        }
        onState('saved');
        return true;
    };

    const queue = {
        /** Something is not on the server yet. */
        get dirty() { return pending !== null || running !== null; },
        /** A save is on its way or about to leave. */
        get busy() { return running !== null || timer !== null; },
        push(patch, delay = 1000) {
            pending = { ...pending, ...patch };
            onState('dirty');
            if (!held && !running) later(delay);
        },
        /** Saves what waits, now. Resolves to false when something is still not saved. */
        flush({ force = false } = {}) {
            clearTimeout(timer);
            timer = null;
            if (force) {
                forced = true;
                held = false;
            }
            if (held) return Promise.resolve(false);
            if (!pending && !running) return Promise.resolve(true);
            running ??= run().finally(() => { running = null; });
            return running;
        },
        clear() {
            clearTimeout(timer);
            timer = null;
            pending = null;
            held = false;
            failed = false;
            onState('saved');
        },
    };
    return queue;
}
