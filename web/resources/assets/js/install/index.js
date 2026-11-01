`use strict`;

import Alpine from 'alpinejs';
import { Api, ApiError } from '../api.js';

const api = new Api();
api.base = '/install/api';

function initialModel() {
    return {
        db: {
            driver: 'pdo_mysql',
            host: 'localhost',
            port: '3306',
            name: '',
            user: '',
            password: '',
        },
        account: {
            first_name: '',
            last_name: '',
            email: '',
            password: '',
        },
        hasData: false,
        migrate: false,
        seeds: [],
    };
}

function installer(version = null, ip = null) {
    return {
        version,
        ip,
        step: 'welcome',
        error: null,
        isProcessing: false,
        requirements: {
            is_satisfied: false,
            config: [],
            ext: [],
            write_access: [],
        },
        model: initialModel(),
        seeds: null,
        failedSeeds: [],

        init() {
            this.$nextTick(() => {
                this.$refs.loading?.remove();
            });
        },

        view(step) {
            this.error = null;
            this.step = step;
        },

        async viewRequirement() {
            await this.run(async () => {
                const response = await api.get('/requirements');
                this.requirements = response.data;
                this.view('requirements');
            }, 'requirements');
        },

        async submitDbForm() {
            await this.run(async () => {
                const response = await api.post('/database', this.model.db);
                const data = response.data || {};

                this.model.hasData = Boolean(data.has_data);
                this.model.migrate = Boolean(data.migrate);

                if (data.user) {
                    this.model.account.first_name = data.user.first_name || '';
                    this.model.account.last_name = data.user.last_name || '';
                    this.model.account.email = data.user.email || '';
                }

                this.view(this.model.migrate ? 'migration' : 'account');
            }, 'db');
        },

        async viewSeeds() {
            this.view('seeds');

            if (this.seeds === null) {
                try {
                    const response = await api.get('/seeds');
                    this.seeds = response.data || [];
                } catch (error) {
                    this.seeds = [];
                }
            }

            // Migrating keeps the existing templates: only the recommended sets.
            this.model.seeds = this.seeds
                .filter((set) => set.recommended || !this.model.migrate)
                .map((set) => set.key);
        },

        async install() {
            await this.run(async () => {
                await api.post('/env', { db: this.model.db });
                await api.post('/database/scheme', {
                    migrate: this.model.migrate,
                });

                if (!this.model.migrate) {
                    await api.post('/users', this.model.account);
                }

                // One set per request: image and video templates upload
                // their artwork and would not fit a single request timeout.
                this.failedSeeds = [];
                for (const key of this.model.seeds) {
                    try {
                        await api.post('/seeds/import', { set: key });
                    } catch (error) {
                        this.failedSeeds.push(
                            this.seeds?.find((set) => set.key === key)?.label || key
                        );
                    }
                }

                await api.post('/finalize');

                this.view('success');
            }, 'seeds', 'failure');
        },

        async run(callback, fallbackStep = null, failureStep = null) {
            this.error = null;
            this.isProcessing = true;

            try {
                await callback();
            } catch (error) {
                this.error = this.messageFromError(error);

                if (failureStep) {
                    this.step = failureStep;
                } else if (fallbackStep) {
                    this.step = fallbackStep;
                }
            } finally {
                this.isProcessing = false;
            }
        },

        messageFromError(error) {
            if (error instanceof ApiError) {
                return error.message;
            }

            return error?.message || 'An unexpected error occurred! Please try again later!';
        },
    };
}

Alpine.data('installer', installer);
window.installer = installer;
window.Alpine = Alpine;

Alpine.start();
