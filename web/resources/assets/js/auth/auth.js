'use strict';

import Alpine from 'alpinejs';
import api from './api';
import helper from '../redirect';
import { toast } from '../base/toast';
import { ApiError } from '../api';
import { getCookie } from '../helpers';
import { __ } from '../base/translate';

export function authView() {
    Alpine.data('auth', (appPath = '/app') => ({
        isProcessing: false,
        success: false,
        lastAuthMethod: localStorage.getItem('last_auth_method'),

        init() {
            helper.saveRedirectPath();
        },

        async submit() {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;

            let fd = new FormData(this.$refs.form);
            this.$refs.form.querySelectorAll('input[type="checkbox"]').forEach((element) => {
                fd.append(element.name, element.checked ? '1' : '0');
            });

            fd.append('locale', document.documentElement.lang);

            const data = {};
            fd.forEach((value, key) => (data[key] = value));

            let ref = getCookie('ref');
            if (ref) {
                data.ref = ref;

                // Remove the ref cookie
                document.cookie = `ref=; expires=Thu, 01 Jan 1970 00:00:00 UTC; path=/;`;
            }

            api.post(this.$refs.form.dataset.apiPath, data)
                .then(response => {
                    if (response.data.authenticated) {
                        // Redirect user to the app or admin dashboard
                        let path = response.data.is_admin ? '/admin' : appPath;

                        // If the user was redirected to the login page
                        let redirectPath = helper.getRedirectPath();
                        if (redirectPath) {
                            // Redirect the user to the path they were trying to access
                            path = redirectPath;
                        }

                        localStorage.setItem('last_auth_method', 'email');

                        // Redirect the user to the path
                        window.location.href = path;

                        // Authentication is carried only by the HttpOnly
                        // session cookie set by the response.
                    } else {
                        this.isProcessing = true;
                        this.success = true;
                    }
                })
                .catch(error => {
                    if (error instanceof ApiError) {
                        let msg = null;

                        if (error.response.status == 401) {
                            msg = __("Invalid credentials. Please try again.");
                        }

                        if (error.response.status == 409 && error.response.data.param == 'email') {
                            msg = __("The email you entered is already taken.");
                        }

                        if (msg) {
                            toast.error(msg);
                        }
                    }

                    if (window.captcha) {
                        window.captcha.reset();
                    }

                    this.isProcessing = false;
                });
        }
    }));
}
