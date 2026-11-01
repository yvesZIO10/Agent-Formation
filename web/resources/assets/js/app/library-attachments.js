'use strict';

import api from './api';
import { isSuccess } from './item-state';

/**
 * Joindre au chat des éléments de la Bibliothèque, par leur identifiant.
 *
 * Rien n'est téléchargé ici. Une image, le serveur la relit (même accès que
 * les Studios) et la joint au message : le modèle du chat la voit, un Agent la
 * reçoit. Une vidéo ou un son va, par identifiant, aux sources d'un Agent.
 *
 * Alimente la modale partagée media-library-picker-modal.twig
 * (libraryPicker, fetchReferenceLibrary, isReferenceLibrarySelected,
 * toggleReferenceLibraryItem, confirmReferenceLibrary).
 */
export const LIBRARY_MODAL = 'chat-library';

export function libraryAttachmentsState() {
    return {
        libraryAttachments: [],
        libraryPicker: { label: '', kind: 'images', multiple: true, remaining: 0, items: [], selected: [], loading: false, loaded: false },
    };
}

/** Les listes de la Bibliothèque qu'on peut joindre, et le type de pièce qu'elles donnent. */
export const LIBRARY_KINDS = { images: 'image', videos: 'video', compositions: 'audio', speeches: 'audio' };

/** Un élément fini de la liste, tel que la pile de pièces jointes l'affiche. */
export function libraryAttachment(resource, kind = 'images') {
    return { id: resource.id, url: resource.output_file?.url, title: resource.title || resource.params?.prompt || '', kind: LIBRARY_KINDS[kind] || 'image' };
}

/** Les images reçues d'une page de la liste qu'on peut joindre : finies, avec un fichier, pas déjà vues. */
export function selectableLibraryItems(data, seenIds) {
    const seen = new Set(seenIds);
    return (data || []).filter(item => {
        // Une musique n'a pas d'état : son fichier suffit à dire qu'elle est finie.
        if (!item?.id || seen.has(item.id) || (item.state !== undefined && !isSuccess(item.state)) || !item.output_file?.url) {
            return false;
        }
        seen.add(item.id);
        return true;
    });
}

export const libraryAttachmentsMethods = {
    /** La place qui reste, pièces envoyées et images de la Bibliothèque comprises. */
    remainingAttachments() {
        return Math.max(0, this.maxFiles - this.files.length - this.libraryAttachments.length);
    },

    openLibraryPicker(label) {
        this.libraryPicker.label = label;
        this.libraryPicker.kind = this.libraryPicker.kind || 'images';
        this.libraryPicker.remaining = this.remainingAttachments();
        this.libraryPicker.multiple = this.libraryPicker.remaining > 1;
        this.libraryPicker.selected = [];
        window.modal.open(LIBRARY_MODAL);
        if (!this.libraryPicker.loaded) {
            this.fetchReferenceLibrary();
        }
    },

    fetchReferenceLibrary(more = false) {
        if (this.libraryPicker.loading) {
            return;
        }
        const params = { limit: 24 };
        const items = this.libraryPicker.items;
        if (more && items.length > 0) {
            params.starting_after = items[items.length - 1].id;
        }
        this.libraryPicker.loading = true;
        const kind = this.libraryPicker.kind || 'images';
        api.get(`/library/${kind}`, params)
            .then(response => response.json())
            .then(list => {
                // Un changement d'onglet pendant la requête : ce n'est plus la liste affichée.
                if (kind !== (this.libraryPicker.kind || 'images')) {
                    return;
                }
                this.libraryPicker.items.push(...selectableLibraryItems(list.data, this.libraryPicker.items.map(item => item.id)));
                if ((list.data || []).length < params.limit) {
                    this.libraryPicker.loaded = true;
                }
            })
            .finally(() => { this.libraryPicker.loading = false; });
    },

    /** Changer de liste (Images, Vidéos, Sons) ; ce qui est déjà choisi reste choisi. */
    switchLibraryKind(kind) {
        if (!LIBRARY_KINDS[kind] || kind === this.libraryPicker.kind) {
            return;
        }
        this.libraryPicker.kind = kind;
        this.libraryPicker.items = [];
        this.libraryPicker.loaded = false;
        this.libraryPicker.loading = false;
        this.fetchReferenceLibrary();
    },

    isReferenceLibrarySelected(resource) {
        return this.libraryPicker.selected.some(item => item.id === resource.id);
    },

    toggleReferenceLibraryItem(resource) {
        if (this.isReferenceLibrarySelected(resource)) {
            this.libraryPicker.selected = this.libraryPicker.selected.filter(item => item.id !== resource.id);
            return;
        }
        const picked = { ...resource, libraryKind: this.libraryPicker.kind || 'images' };
        if (!this.libraryPicker.multiple) {
            this.libraryPicker.selected = [picked];
            return;
        }
        if (this.libraryPicker.selected.length < this.libraryPicker.remaining) {
            this.libraryPicker.selected = [...this.libraryPicker.selected, picked];
        }
    },

    confirmReferenceLibrary() {
        const seen = new Set(this.libraryAttachments.map(item => item.id));
        const added = this.libraryPicker.selected.filter(resource => !seen.has(resource.id)).map(resource => libraryAttachment(resource, resource.libraryKind));
        this.libraryAttachments = [...this.libraryAttachments, ...added].slice(0, this.maxFiles - this.files.length);
        this.libraryPicker.selected = [];
        window.modal.close();
    },

    removeLibraryAttachment(id) {
        this.libraryAttachments = this.libraryAttachments.filter(item => item.id !== id);
    },
};
