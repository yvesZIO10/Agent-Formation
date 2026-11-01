export function createConfirmationController(onChange) {
    let pending = null;
    return {
        request(options) {
            if (pending) return Promise.resolve(false);
            return new Promise((resolve) => {
                pending = { resolve };
                onChange(options);
            });
        },
        settle(accepted = false) {
            if (!pending) return;
            const { resolve } = pending;
            pending = null;
            onChange(null);
            resolve(accepted === true);
        },
        get busy() { return pending !== null; },
    };
}
