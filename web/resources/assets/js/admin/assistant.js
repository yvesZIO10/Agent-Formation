'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';
import { sourceRetryDelay } from '../app/chat-utils';
import { listResources } from './helpers';


export function assistantView() {
    Alpine.data('assistant', (assistant = null) => ({
        assistant: null,
        model: {},
        categories: [],
        categoriesFetched: false,
        isProcessing: false,
        resources: [],
        resourceIndex: 0,
        isDeleting: false,
        currentResource: null,
        isEditing: false,
        resourceQueueRunning: false,
        resourceControllers: new Map(),
        retryTimers: new Set(),
        maxResourceAttempts: 3,
        avatarPreviewUrl: null,

        init() {
            this.assistant = assistant;
            if (this.assistant) {
                this.assistant.dataset = this.assistant.dataset || [];
            }
            this.model = { ...this.model, ...this.assistant };
            this.normalizeCategory();
            this.fetchCategories();
        },

        destroy() {
            this.resourceControllers.forEach(controller => controller.abort());
            this.resourceControllers.clear();
            this.resources.forEach(resource => { resource.cancelled = true; });
            this.retryTimers.forEach(retry => {
                clearTimeout(retry.timer);
                retry.resolve();
            });
            this.retryTimers.clear();
            this.revokeAvatarPreview();
        },

        async submit() {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;

            try {
                const data = { ...this.model };
                data.status = this.model.status ? 1 : 0;

                if (this.model.file) {
                    data.avatar = await this.readFileAsBase64(this.model.file);
                    delete data.file;
                }

                await (this.assistant ? this.update(data) : this.create(data));
            } catch (error) {
                console.error('Unable to save assistant.', error);
                toast.error(__('Couldn’t save the assistant.'));
                this.isProcessing = false;
            }
        },

        async update(data) {
            try {
                const response = await api.patch(`/assistants/${this.assistant.id}`, data);
                this.assistant = response.data;
                this.model = { ...this.assistant };
                this.normalizeCategory();
                this.revokeAvatarPreview();
                this.isEditing = false;
                toast.success(__('Assistant updated.'));
            } finally {
                this.isProcessing = false;
            }
        },

        async create(data) {
            const response = await api.post('/assistants', data);
            this.assistant = response.data;
            this.model = { ...this.assistant };
            this.normalizeCategory();
            this.revokeAvatarPreview();

            const url = new URL(window.location.href);
            url.pathname = '/admin/assistants/' + this.assistant.id;
            url.search = '';
            window.history.pushState({}, '', url);

            this.isProcessing = false;
            this.isEditing = false;
            if (this.resources.some(resource => resource.status === 'pending')) {
                toast.success(__('Assistant created. Its resources are being prepared...'));
                this.processNextPendingResource();
            } else {
                toast.success(__('Assistant created.'));
            }
        },

        readFileAsBase64(file) {
            return new Promise((resolve, reject) => {
                const reader = new FileReader();
                reader.onload = function (e) {
                    const result = e.target?.result;
                    if (typeof result !== 'string' || !result.includes(',')) {
                        reject(new Error('Unable to read avatar file.'));
                        return;
                    }
                    resolve(result.split(',')[1]);
                };
                reader.onerror = function (error) {
                    reject(error);
                };
                reader.onabort = () => reject(new Error('Avatar file reading was cancelled.'));
                reader.readAsDataURL(file);
            });
        },

        setAvatarFile(file) {
            this.revokeAvatarPreview();
            this.model.file = file || null;
            if (file) {
                this.avatarPreviewUrl = URL.createObjectURL(file);
            }
        },

        avatarPreview() {
            return this.avatarPreviewUrl || this.assistant?.avatar || null;
        },

        revokeAvatarPreview() {
            if (this.avatarPreviewUrl) {
                URL.revokeObjectURL(this.avatarPreviewUrl);
                this.avatarPreviewUrl = null;
            }
        },

        cancelEditing() {
            this.revokeAvatarPreview();
            this.model = { ...(this.assistant || {}) };
            this.normalizeCategory();
            this.isEditing = false;
        },

        normalizeCategory() {
            this.model.category_id = this.model.category?.id
                || this.model.category_id
                || '';
        },

        async fetchCategories() {
            try {
                this.categories = await listResources('/categories', {
                    target: 'assistants',
                }) || [];
            } catch {
                this.categories = [];
            } finally {
                this.categoriesFetched = true;
            }
        },

        pushFiles(files) {
            for (let i = 0; i < files.length; i++) {
                const file = files[i];
                if (!this.resources.some((r) => r.type === 'file' && r.name === file.name)) {
                    this.resources.push({
                        type: 'file',
                        blob: file,
                        name: file.name,
                        mimeType: file.type,
                        extension: file.name.split('.').pop(),
                        size: file.size,
                        lastModified: file.lastModified,
                        status: 'pending',
                        error: null,
                        attempts: 0,
                        id: this.resourceIndex++,
                    });
                }
            }

            this.processNextPendingResource();
        },

        async processNextPendingResource() {
            if (!this.assistant || this.resourceQueueRunning) {
                return;
            }

            this.resourceQueueRunning = true;
            try {
                let pending;
                while ((pending = this.resources.find(resource => resource.status === 'pending'))) {
                    await this.uploadResource(pending);
                }
            } finally {
                this.resourceQueueRunning = false;
            }
        },

        async uploadResource(resource) {
            if (!resource || resource.cancelled || resource.status !== 'pending') {
                return;
            }

            resource.status = 'uploading';
            resource.error = null;
            resource.attempts = (resource.attempts || 0) + 1;
            const controller = new AbortController();
            this.resourceControllers.set(resource.id, controller);

            let data;
            if (resource.type === 'file') {
                data = new FormData();
                data.append('file', resource.blob);
            } else {
                data = { url: resource.url };
            }

            try {
                const response = await api.post(
                    `/assistants/${this.assistant.id}/dataset`,
                    data,
                    { signal: controller.signal, errorHandler: false }
                );
                if (resource.cancelled || !this.resources.some(item => item.id === resource.id)) {
                    await this.cleanupCancelledAttachment(response.data?.id);
                    return;
                }
                if (!this.assistant.dataset.some(unit => unit.id === response.data.id)) {
                    this.assistant.dataset.push(response.data);
                }
                this.removeResource(resource);
            } catch (error) {
                if (error?.name === 'AbortError' || resource.cancelled) {
                    this.removeResource(resource);
                    return;
                }

                resource.error = error?.message || __('Couldn’t add the resource.');
                if (resource.attempts < this.maxResourceAttempts) {
                    resource.status = 'retrying';
                    await this.waitForResourceRetry(sourceRetryDelay(resource.attempts));
                    if (!resource.cancelled) {
                        resource.status = 'pending';
                    }
                } else {
                    resource.status = 'failed';
                }
            } finally {
                this.resourceControllers.delete(resource.id);
            }
        },

        waitForResourceRetry(delay) {
            return new Promise(resolve => {
                const retry = { timer: null, resolve };
                const timer = setTimeout(() => {
                    this.retryTimers.delete(retry);
                    resolve();
                }, delay);
                retry.timer = timer;
                this.retryTimers.add(retry);
            });
        },

        retryResource(resource) {
            if (!resource || !['failed', 'error'].includes(resource.status)) {
                return;
            }
            resource.status = 'pending';
            resource.error = null;
            resource.attempts = 0;
            resource.cancelled = false;
            this.processNextPendingResource();
        },

        async cleanupCancelledAttachment(sourceId) {
            if (!this.assistant?.id || !sourceId) {
                return;
            }

            try {
                await api.delete(
                    `/assistants/${this.assistant.id}/dataset/${sourceId}`,
                    { errorHandler: false }
                );
            } catch {
                // The upload may have been cancelled before attachment.
            }
        },

        removeResource(resource) {
            if (!resource) {
                return;
            }
            resource.cancelled = true;
            this.resourceControllers.get(resource.id)?.abort();
            this.resources = this.resources.filter((r) => r.id !== resource.id);
        },

        deleteResource(resource) {
            this.isDeleting = true;

            api
                .delete(`/assistants/${this.assistant.id}/dataset/${resource.id}`)
                .then(() => {
                    this.assistant.dataset = this.assistant.dataset.filter(unit => unit.id !== resource.id);
                    window.modal.close();

                    this.currentResource = null;
                    toast.show(__('Resource deleted.'), 'ti ti-trash');
                })
                .finally(() => {
                    this.isDeleting = false;
                });
        },

        addPage(url) {
            if (!this.resources.some((r) => r.type === 'page' && r.url === url)) {
                this.resources.push({
                    type: 'page',
                    url,
                    status: 'pending',
                    error: null,
                    attempts: 0,
                    id: this.resourceIndex++,
                });

                this.$refs.url.value = '';
            }

            window.modal.close();
            this.processNextPendingResource();
        },
    }))
}
