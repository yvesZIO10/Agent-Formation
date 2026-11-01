import { describe, expect, it, vi } from 'vitest';
import { createConfirmationController } from '../../resources/assets/js/app/visual-studio/confirmation-controller.js';
describe('confirmation lifecycle', () => {
    it('does not run the action on cancellation', async () => {
        const action = vi.fn();
        const state = vi.fn();
        const dialog = createConfirmationController(state);
        const pending = dialog.request({ title: 'Delete' }).then((ok) => { if (ok) action(); });
        dialog.settle(false); await pending;
        expect(action).not.toHaveBeenCalled();
        expect(state).toHaveBeenLastCalledWith(null);
    });
    it('refuses concurrent requests and accepts the first exactly once', async () => {
        const dialog = createConfirmationController(vi.fn());
        const first = dialog.request({});
        expect(await dialog.request({})).toBe(false);
        dialog.settle(true); dialog.settle(false);
        expect(await first).toBe(true);
        expect(dialog.busy).toBe(false);
    });
    it('cancels pending work on scope cleanup and accepts a later request', async () => {
        const dialog = createConfirmationController(vi.fn());
        const old = dialog.request({});
        dialog.settle(false);
        expect(await old).toBe(false);
        const next = dialog.request({}); dialog.settle(true);
        expect(await next).toBe(true);
    });
});
