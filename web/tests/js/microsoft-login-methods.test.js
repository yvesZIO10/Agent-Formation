import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({
    register: vi.fn(), post: vi.fn(), remove: vi.fn(), toastError: vi.fn(),
}));
vi.mock('alpinejs', () => ({ default: { data: mocks.register } }));
vi.mock('../../resources/assets/js/app/api', () => ({ default: { post: mocks.post, delete: mocks.remove } }));
vi.mock('../../resources/assets/js/base/toast', () => ({ toast: { error: mocks.toastError } }));
vi.mock('../../resources/assets/js/base/translate', () => ({ __: value => value }));
vi.mock('../../resources/assets/js/ip', () => ({ IpService: class {} }));
vi.mock('../../resources/assets/js/formdata', () => ({ CustomFormData: class {} }));

import { accountView } from '../../resources/assets/js/app/account.js';

describe('Microsoft login methods errors and recovery', () => {
    let account;
    beforeEach(() => {
        vi.clearAllMocks();
        vi.stubGlobal('window', { location: { assign: vi.fn(), reload: vi.fn() }, avataworkLogout: vi.fn() });
        accountView();
        account = mocks.register.mock.calls.find(([name]) => name === 'account')[1]({ has_password: true });
    });
    afterEach(() => vi.unstubAllGlobals());

    it.each(['unlinkMicrosoftLogin', 'linkMicrosoftLogin'])('keeps reauthentication visible for %s without claiming the password is missing', async method => {
        const request = method === 'unlinkMicrosoftLogin' ? mocks.remove : mocks.post;
        request.mockRejectedValueOnce({ response: { status: 403, data: { code: 'reauthentication_required' } } });
        await account[method]();
        expect(account.loginMethodReauthenticationRequired).toBe(true);
        expect(account.loginMethodError).toContain('same Avatawork account');
        expect(account.loginMethodError).toContain('five minutes');
        expect(account.loginMethodError).not.toContain('another method');
        expect(account.loginMethodProcessing).toBeNull();
        expect(mocks.toastError).toHaveBeenCalledExactlyOnceWith(account.loginMethodError);
        expect(window.avataworkLogout).not.toHaveBeenCalled();
        expect(window.location.assign).not.toHaveBeenCalled();
        if (method === 'unlinkMicrosoftLogin') {
            expect(request).toHaveBeenCalledWith('/account/login-methods/microsoft', { errorHandler: false });
        } else {
            expect(request).toHaveBeenCalledWith('/account/login-methods/microsoft/link/start', {}, { errorHandler: false });
        }
    });

    it('explains actual last-method protection separately', async () => {
        mocks.remove.mockRejectedValueOnce({ response: { status: 422, data: { code: 'last_login_method' } } });
        await account.unlinkMicrosoftLogin();
        expect(account.loginMethodReauthenticationRequired).toBe(false);
        expect(account.loginMethodError).toContain('Add a password');
        expect(mocks.toastError).toHaveBeenCalledOnce();
    });

    it('explains a CSRF or origin refusal without replacing it by last-method protection', async () => {
        mocks.remove.mockRejectedValueOnce({ response: { status: 403, data: { message: 'The request could not be verified.' } } });
        await account.unlinkMicrosoftLogin();
        expect(account.loginMethodError).toContain('security check');
        expect(account.loginMethodError).toContain('same Avatawork address');
        expect(account.loginMethodError).not.toContain('another method');
        expect(account.loginMethodReauthenticationRequired).toBe(false);
    });

    it('does not mask Microsoft service unavailability as a required login', async () => {
        mocks.post.mockRejectedValueOnce({ response: { status: 503, data: { code: 'microsoft_login_disabled' } } });
        await account.linkMicrosoftLogin();
        expect(account.loginMethodError).toContain('temporarily unavailable');
        expect(account.loginMethodReauthenticationRequired).toBe(false);
    });

    it('keeps network failure actionable without exposing raw errors', async () => {
        mocks.remove.mockRejectedValueOnce(new Error('raw-server-secret'));
        await account.unlinkMicrosoftLogin();
        expect(account.loginMethodError).toContain('Check your connection');
        expect(account.loginMethodError).not.toContain('raw-server-secret');
        expect(account.loginMethodReauthenticationRequired).toBe(false);
    });

    it('clears stale guidance and reloads only after successful unlink', async () => {
        account.loginMethodError = 'Earlier error';
        account.loginMethodReauthenticationRequired = true;
        mocks.remove.mockResolvedValueOnce({ data: { status: 'unlinked' } });
        await account.unlinkMicrosoftLogin();
        expect(account.loginMethodError).toBe('');
        expect(account.loginMethodReauthenticationRequired).toBe(false);
        expect(window.location.reload).toHaveBeenCalledOnce();
        expect(window.avataworkLogout).not.toHaveBeenCalled();
    });

    it('rejects an invalid authorization URL without sending the user away', async () => {
        mocks.post.mockResolvedValueOnce({ data: { authorization_url: 'https://unexpected.example.test' } });
        await account.linkMicrosoftLogin();
        expect(window.location.assign).not.toHaveBeenCalled();
        expect(account.loginMethodError).toContain('didn’t go through');
        expect(account.loginMethodProcessing).toBeNull();
    });

    it.each(['account_already_linked', 'account_link_required'])('preserves callback collision guidance for %s', reason => {
        window.location.search = '?error=sso&reason=' + reason;
        account.init();
        expect(account.loginMethodError).toContain('already linked to another Avatawork account');
        expect(account.loginMethodError).toContain('Sign in to that Avatawork account');
    });
    it('explains cancelled consent persistently', () => {
        window.location.search = '?error=sso&reason=consent_cancelled';
        account.init();
        expect(account.loginMethodError).toContain('canceled');
    });
    it('does not expose an arbitrary callback reason', () => {
        window.location.search = '?error=sso&reason=untrusted-secret';
        account.init();
        expect(account.loginMethodError).toContain('didn’t go through');
        expect(account.loginMethodError).not.toContain('untrusted-secret');
    });
    it('keeps normal account navigation free of callback errors', () => {
        account.init();
        expect(account.loginMethodError).toBe('');
    });
});
