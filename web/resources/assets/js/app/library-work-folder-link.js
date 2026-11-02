'use strict';

import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';

/**
 * "Lier à un dossier": attach a library item (or a conversation) to a work
 * folder. The one implementation, spread into the library list (list.js) and
 * the media studios (head bar "…" menu); the modal is
 * snippets/library/work-folder-link-modal.twig.
 *
 * A host may provide linkTypeForResource() (the conversation list does);
 * otherwise the link is a library item.
 */
export function libraryWorkFolderLinkBindings() {
    return {
        currentResource: null,
        workFoldersForLink: [],
        workFoldersForLinkLoaded: false,
        isLoadingWorkFoldersForLink: false,
        isLinkingWorkFolder: false,
        libraryWorkFolderLink: {
            folder_id: '',
            title: '',
            query: '',
        },

        resourceTitle(resource) {
            return resource?.title
                || resource?.params?.prompt
                || resource?.content?.title
                || __('Untitled resource');
        },

        folderLabel(folder) {
            if (!folder) {
                return '';
            }

            return [...(folder.ancestors || []).map((ancestor) => ancestor.name), folder.name].join(' / ');
        },

        filteredWorkFoldersForLink() {
            const query = (this.libraryWorkFolderLink.query || '').trim().toLowerCase();

            if (!query) {
                return this.workFoldersForLink;
            }

            return this.workFoldersForLink.filter(folder => {
                return this.folderLabel(folder).toLowerCase().includes(query)
                    || (folder.type_label || '').toLowerCase().includes(query)
                    || (folder.summary || '').toLowerCase().includes(query);
            });
        },

        openWorkFolderLinkModal(resource) {
            if (!resource?.id) {
                return;
            }

            this.currentResource = resource;
            this.libraryWorkFolderLink = {
                folder_id: '',
                title: this.resourceTitle(resource),
                query: '',
            };

            this.fetchWorkFoldersForLink();
            window.modal.open('library-work-folder-link-modal');
        },

        fetchWorkFoldersForLink() {
            if (this.workFoldersForLinkLoaded || this.isLoadingWorkFoldersForLink) {
                return;
            }

            this.isLoadingWorkFoldersForLink = true;

            api.get('/work-folders', { limit: 100, sort: 'name:asc', status: 'active' })
                .then(response => {
                    this.workFoldersForLink = response.data.data || [];
                    this.workFoldersForLinkLoaded = true;
                })
                .finally(() => {
                    this.isLoadingWorkFoldersForLink = false;
                });
        },

        linkCurrentResourceToWorkFolder() {
            if (
                this.isLinkingWorkFolder
                || !this.currentResource?.id
                || !this.libraryWorkFolderLink.folder_id
                || !this.libraryWorkFolderLink.title
            ) {
                return;
            }

            this.isLinkingWorkFolder = true;

            api.post(`/work-folders/${this.libraryWorkFolderLink.folder_id}/links`, {
                type: this.linkTypeForResource?.() || 'library_item',
                resource_id: this.currentResource.id,
                title: this.libraryWorkFolderLink.title,
            }, { errorHandler: false })
                .then(() => {
                    window.modal.close('library-work-folder-link-modal');
                    toast.success(__('Item linked to the folder.'));
                    this.currentResource = null;
                })
                .catch(error => {
                    toast.error(error?.message || __('Couldn’t link this item to the folder.'));
                })
                .finally(() => {
                    this.isLinkingWorkFolder = false;
                });
        },
    };
}
