'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';
import { mergeById, pageCursor, sourceRetryDelay } from './chat-utils';
import { getCategoryList } from './helpers';


export function assistantView() {
  Alpine.data('assistant', (
    assistant = null,
    recommendedModelKeys = [],
    unavailableRecommendedModel = null
  ) => ({
    assistant: null,
    availableModels: Array.isArray(recommendedModelKeys) ? recommendedModelKeys : [],
    unavailableRecommendedModel,
    categories: [],
    categoriesFetched: false,
    model: {
      visibility: 0,
    },
    isProcessing: false,
    publicSourcesConfirmed: false,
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
      // Flagged, not cleared: wiping the key here would silently unset the
      // recommendation on the next save. The server resolves what it can use.
      if (this.model.model && !this.availableModels.includes(this.model.model)) {
        this.unavailableRecommendedModel = this.unavailableRecommendedModel || this.model.model;
      }

      this._onSourceAdded = (e) => {
        const resource = e.detail;
        resource.status = 'pending';
        resource.error = null;
        resource.attempts = 0;

        if (!this.isSourceSelected(resource)) {
          this.resources.push(resource);
        }
        this.processNextPendingResource();
      };
      window.addEventListener('source-added', this._onSourceAdded);

      this._onToggleSourceSelection = (e) => {
        this.toggleSourceSelection(e.detail);
      };
      window.addEventListener('toggle-source-selection', this._onToggleSourceSelection);

      this._onSourcesLoaded = (e) => {
        e.detail.forEach((source) => {
          source.selected = this.isSourceSelected(source);
        });
      };
      window.addEventListener('sources-loaded', this._onSourcesLoaded);
    },

    destroy() {
      window.removeEventListener('source-added', this._onSourceAdded);
      window.removeEventListener('toggle-source-selection', this._onToggleSourceSelection);
      window.removeEventListener('sources-loaded', this._onSourcesLoaded);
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

        // The stored URL is not an upload: the server re-stores whatever
        // `avatar` it receives, and fails when that URL cannot be read back.
        // Only a newly chosen file travels.
        delete data.avatar;
        delete data.file;

        if (this.model.file) {
          data.avatar = await this.readFileAsBase64(this.model.file);
        }

        if (this.requiresPublicSourcesConfirmation(data)) {
          if (!this.publicSourcesConfirmed) {
            this.isProcessing = false;
            window.modal.open('assistant-public-sources-modal');
            return;
          }
          data.confirm_public_sources = true;
        }

        await (this.assistant ? this.update(data) : this.create(data));
        window.modal.close();
      } catch (error) {
        console.error('Unable to save assistant.', error);
        window.modal.close();

        // Le serveur explique pourquoi il refuse : la taire laissait la
        // personne devant un bouton qui ne faisait rien.
        const refus = error?.response?.data?.message ?? null;

        toast.error(
          typeof refus === 'string' && refus !== ''
            ? refus
            : __('Couldn’t save the assistant.')
        );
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
      url.pathname = '/app/assistants/' + this.assistant.id;
      url.search = '';
      window.history.pushState({}, '', url);

      this.isEditing = false;
      this.isProcessing = false;

      if (this.resources.length > 0) {
        toast.success(__('Assistant created. Its resources are being prepared...'));
        this.processNextPendingResource();
      } else {
        toast.success(__('Assistant created.'));
      }
    },

    remove() {
      if (this.isProcessing || this.resourceQueueRunning) {
        return;
      }

      this.isProcessing = true;

      api
        .delete(`/assistants/${this.assistant.id}`)
        .then(() => {
          toast.defer(__('Assistant deleted.'));
          window.location.href = '/app/assistants';
        })
        .catch(() => {
          window.modal.close();
          toast.error(__('Couldn’t delete the assistant.'));
          this.isProcessing = false;
        });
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
      this.model = { visibility: 0, ...(this.assistant || {}) };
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
        this.categories = await getCategoryList('assistants') || [];
      } catch {
        this.categories = [];
      } finally {
        this.categoriesFetched = true;
      }
    },

    // Asked in a V5 modal (assistant-public-sources-modal) instead of
    // window.confirm: its confirm button re-runs submit() with the flag set.
    async confirmPublicSources() {
      this.publicSourcesConfirmed = true;
      try {
        await this.submit();
      } finally {
        this.publicSourcesConfirmed = false;
      }
    },

    requiresPublicSourcesConfirmation(data) {
      const becomingPublic = Number(data?.visibility) === 2
        && Number(this.assistant?.visibility) !== 2;
      const hasSources = (this.assistant?.dataset?.length || 0) > 0
        || this.resources.length > 0;

      return becomingPublic && hasSources;
    },

    async processNextPendingResource() {
      if (!this.assistant || this.resourceQueueRunning) {
        return;
      }

      this.resourceQueueRunning = true;

      try {
        let resource;
        while ((resource = this.resources.find(item => item.status === 'pending'))) {
          await this.attachResource(resource);
        }
      } finally {
        this.resourceQueueRunning = false;
      }
    },

    async attachResource(resource) {
      if (!resource || resource.cancelled || resource.status !== 'pending') {
        return;
      }

      resource.status = 'processing';
      resource.error = null;
      resource.attempts = (resource.attempts || 0) + 1;
      const controller = new AbortController();
      this.resourceControllers.set(resource.id, controller);

      try {
        await api.post(
          `/assistants/${this.assistant.id}/sources/${resource.id}`,
          {},
          { signal: controller.signal, errorHandler: false }
        );

        if (resource.cancelled || !this.resources.some(item => item.id === resource.id)) {
          await this.cleanupCancelledAttachment(resource);
          return;
        }

        if (!this.assistant.dataset.some(unit => unit.id === resource.id)) {
          this.assistant.dataset.push(resource);
        }
        this.removeResource(resource);
      } catch (error) {
        if (error?.name === 'AbortError' || resource.cancelled) {
          await this.cleanupCancelledAttachment(resource);
          this.removeResource(resource);
          return;
        }

        resource.error = error?.message || __('Couldn’t attach the source.');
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

    async cleanupCancelledAttachment(resource) {
      if (!this.assistant?.id || !resource?.id) {
        return;
      }

      try {
        await api.delete(
          `/assistants/${this.assistant.id}/sources/${resource.id}`,
          { errorHandler: false }
        );
      } catch {
        // The POST may have been cancelled before the server attached it.
      }
    },

    /**
     * Une pièce entrée sans vecteur reste lisible par l'agent, mais la
     * recherche sémantique ne la retrouve pas. La reprise coûte des crédits :
     * elle est demandée, jamais faite dans le dos.
     */
    reindexUnit(unit) {
      if (!unit?.id || unit.reindexing) {
        return;
      }

      unit.reindexing = true;

      api
        .post(`/sources/${unit.id}/index`, {}, { errorHandler: false })
        .then((response) => {
          Object.assign(unit, response.data, { reindexing: false });
          toast.success(__('The source is indexed.'));
        })
        .catch((error) => {
          unit.reindexing = false;
          toast.error(error?.message || __('Indexing didn’t complete.'));
        });
    },

    detachResource(resource, closeModal = false) {
      if (!resource?.id || this.isDeleting) {
        return;
      }

      this.isDeleting = true;

      api
        .delete(`/assistants/${this.assistant.id}/sources/${resource.id}`, { errorHandler: false })
        .then(() => {
          this.assistant.dataset = this.assistant.dataset.filter((unit) => unit.id !== resource.id);

          if (closeModal) {
            window.modal.close();
          }

          this.currentResource = null;
          toast.show(__('Resource detached.'), 'ti ti-trash');
        })
        .catch((error) => {
          console.error('Unable to detach assistant source.', error);
          toast.error(__('Couldn’t detach the resource.'));
        })
        .finally(() => {
          this.isDeleting = false;
        });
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
      this.detachResource(resource, true);
    },

    isSourceSelected(source) {
      if (this.assistant?.dataset?.some((unit) => unit.id === source.id)) {
        return true;
      }

      return this.resources.some((resource) => resource.id === source.id);
    },

    toggleSourceSelection(source) {
      this.isSourceSelected(source)
        ? this.deselectSource(source)
        : this.selectSource(source);
    },

    selectSource(source) {
      source.selected = true;
      source.status = 'pending';
      source.error = null;
      source.attempts = 0;
      source.cancelled = false;
      if (!this.resources.some(resource => resource.id === source.id)) {
        this.resources.push(source);
      }
      this.processNextPendingResource();
    },

    deselectSource(source) {
      source.selected = false;
      const queued = this.resources.find(resource => resource.id === source.id);
      if (queued) {
        this.removeResource(queued);
      }

      if (this.assistant?.dataset?.some(unit => unit.id === source.id)) {
        this.detachResource(source);
      }
    },
  }));

  Alpine.data('assistants', () => ({
    limit: 5,
    fetched: false,
    list: {
      private: {
        hasMore: true,
        isLoading: false,
        cursor: null,
        resources: [],
      },
      team: {
        hasMore: true,
        isLoading: false,
        cursor: null,
        resources: [],
      },
      community: {
        hasMore: true,
        isLoading: false,
        cursor: null,
        resources: [],
      },
      system: {
        hasMore: true,
        isLoading: false,
        cursor: null,
        resources: [],
      },
    },
    showSearchResults: false,

    init() {
      this.getResources();

      let timer = null;
      this._onFiltered = (e) => {
        clearTimeout(timer);
        timer = setTimeout(() => {
          this.showSearchResults = Object.entries(e.detail).some(
            ([key, value]) => key !== 'sort' && value !== '' && value !== null
          );
        }, 200);
      };
      this._filterTimer = () => timer;
      window.addEventListener('lc.filtered', this._onFiltered);
    },

    destroy() {
      window.removeEventListener('lc.filtered', this._onFiltered);
      clearTimeout(this._filterTimer?.());
    },

    loadMore(scope) {
      let cursor = null;
      let list = null;

      if (scope === 'private') {
        list = this.list.private;
      } else if (scope === 'team') {
        list = this.list.team;
      } else if (scope === 'community') {
        list = this.list.community;
      } else if (scope === 'system') {
        list = this.list.system;
      }

      if (list && list.hasMore) {
        list.isLoading = true;
        cursor = list.cursor;
        this.getResources({ scope, cursor }).finally(() => {
          list.isLoading = false;
        });
      }
    },

    getResources({ scope = null, cursor = null } = {}) {
      const data = {
        limit: this.limit,
        group: true,
      };

      if (scope) {
        data.scope = scope;
      }

      if (cursor) {
        data.starting_after = cursor;
      }

      return api.get('/assistants', data)
        .then((response) => response.json())
        .then((list) => {
          this.fetched = true;
          const data = list?.data && typeof list.data === 'object' ? list.data : {};

          if (data.private) {
            this.list.private.resources = mergeById(this.list.private.resources, data.private);
            this.list.private.cursor = pageCursor(data.private) || this.list.private.cursor;
            this.list.private.hasMore = data.private.length === this.limit;
          }

          if (data.team) {
            this.list.team.resources = mergeById(this.list.team.resources, data.team);
            this.list.team.cursor = pageCursor(data.team) || this.list.team.cursor;
            this.list.team.hasMore = data.team.length === this.limit;
          }

          if (data.community) {
            this.list.community.resources = mergeById(this.list.community.resources, data.community);
            this.list.community.cursor = pageCursor(data.community) || this.list.community.cursor;
            this.list.community.hasMore = data.community.length === this.limit;
          }

          if (data.system) {
            this.list.system.resources = mergeById(this.list.system.resources, data.system);
            this.list.system.cursor = pageCursor(data.system) || this.list.system.cursor;
            this.list.system.hasMore = data.system.length === this.limit;
          }
        })
        .catch((error) => {
          console.error('Unable to load assistants.', error);
          toast.error(__('Couldn’t load assistants.'));
          if (scope && this.list[scope]) {
            this.list[scope].hasMore = false;
          }
        })
        .finally(() => {
          this.fetched = true;
        });
    },

    deleteResource(resource) {
      this.isDeleting = true;

      api.delete(`/assistants/${resource.id}`)
        .then(() => {
          ['private', 'team', 'community', 'system'].forEach((list) => {
            this.list[list].resources = this.list[list].resources.filter((r) => r.id !== resource.id);
          });

          window.modal.close();
          this.currentResource = null;
          toast.show(__('Assistant deleted.'), 'ti ti-trash');
        })
        .finally(() => {
          this.isDeleting = false;
        });
    },

    resourceTitle(resource) {
      return resource?.name
        || resource?.title
        || resource?.description
        || resource?.id
        || __('Untitled resource');
    },
  }));
}
