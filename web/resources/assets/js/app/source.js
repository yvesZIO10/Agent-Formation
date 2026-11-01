'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';

export function source() {
  Alpine.data('source', (options = { source: null, fetch: false }) => ({
    source: null,
    isProcessing: null,

    sources: [],
    isLoading: false,
    hasMore: true,

    resources: [],
    resourceIndex: 0,

    query: '',

    init() {
      if (options.source) {
        this.source = { ...options.source };
      }

      this.$watch('query', (query) => {
        this.hasMore = true;
        this.fetchSources(true);
      });

      window.addEventListener('sync-selected-source', (event) => {
        const selectedId = event.detail?.selectedId || null;

        this.sources.forEach((item) => {
          item.selected = selectedId ? item.id === selectedId : false;
        });
      });

      if (options.fetch) {
        this.fetchSources();
      }
    },

    create() {
      this.processNextPendingResource();
    },

    edit() {
      this.isProcessing = true;

      api.post(`/sources/${this.source.id}`, {
        title: this.source.title,
        visibility: this.source.visibility,
      })
        .then(resp => resp.json())
        .then(data => {
          this.source = { ...data };
          if (options.source) {
            Object.assign(options.source, data);
          }
          window.modal.close();
          // Said, as the other gestures are (r20).
          toast.success(__('Source saved.'));
        })
        .finally(() => {
          this.isProcessing = false;
        });
    },

    fetchSources(reset = false) {
      if (this.isLoading || !this.hasMore) {
        return;
      }

      this.isLoading = true;

      let params = {
        limit: 25
      };

      if (this.query.trim()) {
        params.query = this.query.trim();
      }

      if (this.sources.length > 0 && !reset) {
        params.starting_after = this.sources[this.sources.length - 1].id;
      }

      api.get('/sources', params)
        .then(response => response.json())
        .then(list => {
          if (!this.sources || reset) {
            this.sources = [];
          }

          this.sources.push(...list.data);
          this.isLoading = false;
          this.hasMore = list.data.length === params.limit;

          // Dispatch event so parent can mark selected sources
          this.$dispatch('sources-loaded', this.sources);
        })
        .catch(() => {
          this.isLoading = false;
          this.hasMore = false;
        });
    },

    toggleSelection(source) {
      this.$dispatch('toggle-source-selection', source);
    },

    /**
    * Adds selected files to the resources array
    * @param {File[]} files - Array of File objects selected by file input
    */
    pushFiles(files) {
      for (let i = 0; i < files.length; i++) {
        const file = files[i];
        if (
          !this.resources.some((r) => r.type === 'file' && r.name === file.name)
        ) {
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
            id: this.resourceIndex++,
          });
        }
      }
    },

    processNextPendingResource() {
      // First, process all pending resources
      const pending = this.resources.find(
        (r) => r.status === 'pending'
      );
      const uploading = this.resources.some(
        (r) => r.status === 'uploading'
      );

      if (pending && !uploading) {
        this.uploadResource(pending);
        return;
      }

      window.modal.close();
      // Une ressource en échec n'est plus « en attente » : sans ce partage,
      // l'écran annonçait une réussite pour un téléversement qui n'a rien
      // ajouté, et la section restait vide sans rien dire.
      const failed = this.resources.filter((r) => r.status === 'error');
      const added = this.resources.length - failed.length;
      this.resources = [];

      this.isProcessing = false;

      if (failed.length > 0) {
        toast.error(failed[0].error || __('Couldn’t add the resource.'));
        return;
      }

      if (added > 0) {
        toast.success(__('Sources have been added successfully!'));
      }
    },

    uploadResource(resource) {
      this.isProcessing = true;
      resource.status = 'uploading';

      let data;
      if (resource.type === 'file') {
        data = new FormData();
        data.append('file', resource.blob);
      } else {
        data = { url: resource.url };
      }

      api
        .post(`/sources`, data)
        .then((response) => {
          Object.assign(resource, response.data);
          resource.status = 'success';
          this.$dispatch('source-added', response.data);
        })
        .catch((error) => {
          resource.status = 'error';
          resource.error = error.message;
        })
        .finally(() => this.processNextPendingResource());
    },

    removeSource(resource) {
      this.resources = this.resources.filter((r) => r !== resource);
    },

    addPage(url) {
      if (!this.resources.some((r) => r.type === 'page' && r.url === url)) {
        this.resources.push({
          type: 'page',
          url: url,
          status: 'pending',
          error: null,
          id: this.resourceIndex++,
        });
      }
    },
  }));
}
