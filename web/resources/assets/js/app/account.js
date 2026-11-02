'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';
import { IpService } from '../ip';
import { CustomFormData } from '../formdata';

export function accountView() {
    Alpine.data('account', (user) => ({
        isProcessing: false,
        generatingApiKey: false,
        revokingApiKey: false,
        isDeleting: false,
        user: user,
        acknowledged: false,
        password: '',
        emailConfirmation: '',
        deletionConfirmation: '',
        erasurePreview: null,
        erasureReceipt: null,
        isLoadingErasure: false,
        erasurePollTimer: null,
        loginMethodProcessing: null,
        loginMethodError: '',
        loginMethodReauthenticationRequired: false,

        init() {
            const callback = new URLSearchParams(window.location.search || '');
            if (callback.get('error') === 'sso') {
                const reason = callback.get('reason');
                this.loginMethodError = ['account_already_linked', 'account_link_required'].includes(reason)
                    ? __('This Microsoft account is already linked to another Avatawork account. Sign in to that Avatawork account or choose another Microsoft account.')
                    : reason === 'consent_cancelled'
                        ? __('Microsoft linking was canceled. You can try again.')
                        : __('Microsoft linking didn’t go through. Sign back in to Avatawork, then try again from this page.');
            }
            // The email and password pages mount this component without a
            // user payload, so there may be nothing here to look up.
            if (this.user?.ip) {
                this.fetchIpLocation();
            }
        },

        destroy() {
            clearTimeout(this.erasurePollTimer);
        },

        get canDeleteAccount() {
            if (!this.acknowledged) {
                return false;
            }

            if (this.deletionConfirmation.trim().toUpperCase() !== 'DELETE') {
                return false;
            }

            if (this.user.has_password) {
                return this.password.length > 0;
            }

            return this.emailConfirmation === this.user.email;
        },

        resetDeleteForm() {
            this.acknowledged = false;
            this.password = '';
            this.emailConfirmation = '';
            this.deletionConfirmation = '';
            this.isDeleting = false;
        },

        erasureStatusLabel(status) {
            const labels = {
                blocked_governance: __('Blocked by governance'),
                legal_hold: __('Legal hold'),
                queued: __('Queued'),
                processing: __('Processing'),
                failed_retriable: __('Failed, retry possible'),
                completed: __('Erasure completed'),
            };

            return labels[status] || status;
        },

        erasureCategoryLabel(category) {
            const labels = {
                owned_workspaces: __('Owned workspaces'),
                shared_workspace_memberships: __('Shared workspace memberships'),
                subscriptions_to_cancel: __('Subscriptions to cancel'),
                private_library_items: __('Private library items'),
                shared_library_items_retained: __('Shared library items retained'),
                private_data_units: __('Private data units'),
                files_to_delete: __('Files to delete'),
                files_retained_as_shared: __('Shared files retained'),
                embeddings_to_delete: __('Embeddings to delete'),
                legal_records_to_anonymize: __('Legal records to anonymize'),
            };

            return labels[category] || category;
        },

        openDeleteModal() {
            this.resetDeleteForm();
            this.isLoadingErasure = true;
            window.modal.open('delete-account-modal');

            api.get('/account/erasure')
                .then(response => {
                    this.erasurePreview = response.data.preview;
                    this.erasureReceipt = response.data.receipt;
                    this.scheduleErasurePoll();
                })
                .finally(() => {
                    this.isLoadingErasure = false;
                });
        },

        scheduleErasurePoll() {
            clearTimeout(this.erasurePollTimer);
            const status = this.erasureReceipt?.status;
            if (!status || ['completed', 'blocked_governance', 'legal_hold'].includes(status)) {
                return;
            }

            this.erasurePollTimer = setTimeout(() => {
                api.get('/account/erasure')
                    .then(response => {
                        this.erasurePreview = response.data.preview;
                        this.erasureReceipt = response.data.receipt;
                    })
                    .finally(() => this.scheduleErasurePoll());
            }, 5000);
        },

        async fetchIpLocation() {
            const locationData = await IpService.getIpInfo(this.user.ip);
            if (locationData) {
                this.user.latitude = locationData.latitude;
                this.user.longitude = locationData.longitude;
            }
        },

        generateApiKey() {
            if (this.generatingApiKey) {
                return;
            }

            this.generatingApiKey = true;

            api.post('/account/rest-api-keys')
                .then(response => {
                    this.user = { ...this.user, ...response.data };
                    window.modal.open('api-modal');

                    this.generatingApiKey = false;
                })
                .catch(error => this.generatingApiKey = false);
        },

        linkMicrosoftLogin() {
            if (this.loginMethodProcessing) {
                return;
            }
            this.loginMethodProcessing = 'microsoft';
            this.loginMethodError = '';
            this.loginMethodReauthenticationRequired = false;
            return api.post('/account/login-methods/microsoft/link/start', {}, { errorHandler: false })
                .then(response => {
                    const url = response?.data?.authorization_url;
                    if (typeof url !== 'string' || !url.startsWith('https://login.microsoftonline.com/')) {
                        throw new Error('Invalid Microsoft authorization URL');
                    }
                    window.location.assign(url);
                })
                .catch(error => this.showMicrosoftLoginMethodError(error));
        },

        unlinkMicrosoftLogin() {
            if (this.loginMethodProcessing) {
                return;
            }
            this.loginMethodProcessing = 'microsoft';
            this.loginMethodError = '';
            this.loginMethodReauthenticationRequired = false;
            return api.delete('/account/login-methods/microsoft', { errorHandler: false })
                .then(() => window.location.reload())
                .catch(error => this.showMicrosoftLoginMethodError(error));
        },

        showMicrosoftLoginMethodError(error) {
            this.loginMethodProcessing = null;
            const code = error?.response?.data?.code;
            const status = error?.response?.status;
            this.loginMethodReauthenticationRequired = code === 'reauthentication_required' || status === 401;
            this.loginMethodError = this.loginMethodReauthenticationRequired
                ? __('For security, sign back in to the same Avatawork account, then try again within five minutes.')
                : code === 'last_login_method'
                    ? __('Add a password or another method before removing Microsoft.')
                    : code === 'microsoft_login_disabled' || status === 503
                        ? __('Microsoft sign-in is temporarily unavailable. Try again later.')
                        : status === 403
                            ? __('The request was rejected by the security check. Refresh this page on the same Avatawork address, then try again.')
                            : __('Changing your Microsoft sign-in didn’t go through. Check your connection, then try again.');
            toast.error(this.loginMethodError);
        },

        revokeApiKey() {
            if (this.revokingApiKey) {
                return;
            }

            this.revokingApiKey = true;

            api.delete('/account/rest-api-keys')
                .then(response => {
                    this.user = { ...this.user, ...response.data };
                    window.modal.close();
                    toast.success(__('API key has been revoked.'));
                })
                .finally(() => this.revokingApiKey = false);
        },

        submit() {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;

            let data = new CustomFormData(this.$refs.form);

            api.post(`/account${this.$refs.form.dataset.path || ''}`, data)
                .then(response => response.json())
                .then(data => {
                    this.user = { ...this.user, ...data };
                    this.isProcessing = false;

                    toast.success(
                        this.$refs.form.dataset.successMsg || 'Changes saved successfully!'
                    );
                })
                .catch(error => {
                    this.isProcessing = false
                });
        },

        deleteAccount() {
            if (this.isDeleting || !this.canDeleteAccount) {
                return;
            }

            this.isDeleting = true;

            const body = this.user.has_password
                ? {
                    password: this.password,
                    confirmation: this.deletionConfirmation
                }
                : {
                    email_confirmation: this.emailConfirmation,
                    confirmation: this.deletionConfirmation
                };

            api.delete('/account', { body })
                .then(response => {
                    this.erasureReceipt = response.data;
                    this.password = '';
                    this.emailConfirmation = '';
                    this.deletionConfirmation = '';
                    this.acknowledged = false;
                    this.isDeleting = false;
                    this.scheduleErasurePoll();
                    toast.success(__('Your erasure request has been recorded.'));
                })
                .catch(() => {
                    this.isDeleting = false;
                });
        },

        resendIn: 0,
        resendVerificationEmail() {
            if (this.resent) {
                return;
            }

            this.resendIn = 60;

            let interval = setInterval(() => {
                this.resendIn--;

                if (this.resendIn <= 0) {
                    clearInterval(interval);
                }
            }, 1000);

            api.post('/account/verification')
                .then(() => toast.success(__('Email sent again. Remember to check your spam folder.')))
                .catch(() => { this.resendIn = 0; });
        }
    }))
}
