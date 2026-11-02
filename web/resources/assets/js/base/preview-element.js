'use strict';

import '../../css/preview.css';
import { __ } from './translate.js';
import { width } from './scrollbar.js';
import { attachZoom } from './preview-zoom.js';

/**
 * Options for {@link PreviewController.open}.
 *
 * @typedef {Object} PreviewOpenOptions
 * @property {string} src URL or object URL of the resource to preview.
 * @property {string} title Display name and suggested download filename.
 * @property {'image' | 'video' | 'audio'} type Renderer to use in the preview slot.
 * @property {number} [size] File size in bytes, shown below the title.
 * @property {File} [file] Original file for download, copy, and share without fetching `src`.
 * @property {string} [download] URL downloaded, copied and shared when `src` is a lighter copy for the screen (a rendered film, t24).
 * @property {boolean} [revokeOnClose] When true, `src` is revoked with `URL.revokeObjectURL` on close. Set for blob URLs created from a `File`.
 */

/**
 * A set of items to page through, and which one to open on.
 *
 * @typedef {Object} PreviewGallery
 * @property {PreviewOpenOptions[]} items
 * @property {number} [index] Defaults to 0.
 */

export class PreviewElement extends HTMLElement {
    constructor() {
        super();
        this.controller = null;
    }

    connectedCallback() {
        if (this.dataset.built) {
            return;
        }

        this.dataset.built = 'true';
        this.innerHTML = `
            <div class="backdrop">
                <button type="button" class="close" aria-label="${__('Close')}">
                    <i class="ti ti-x text-2xl"></i>
                </button>
                <button type="button" class="nav prev" aria-label="${__('Previous')}" hidden>
                    <i class="ti ti-chevron-left text-2xl"></i>
                </button>
                <button type="button" class="nav next" aria-label="${__('Next')}" hidden>
                    <i class="ti ti-chevron-right text-2xl"></i>
                </button>
                <div class="zoom" hidden>
                    <button type="button" data-zoom="out" aria-label="${__('Zoom out')}" title="${__('Zoom out')}">
                        <i class="ti ti-minus"></i>
                    </button>
                    <button type="button" data-zoom="reset" class="level" title="${__('Fit to screen')}">100 %</button>
                    <button type="button" data-zoom="in" aria-label="${__('Zoom in')}" title="${__('Zoom in')}">
                        <i class="ti ti-plus"></i>
                    </button>
                </div>
                <div class="content">
                    <div class="media"></div>
                    <div class="meta">
                        <p class="title"></p>
                        <x-filesize class="size"></x-filesize>
                        <p class="counter" hidden></p>
                        <div class="actions">
                            <button type="button" data-action="download" title="${__('Download')}">
                                <i class="ti ti-download"></i>
                            </button>
                            <button type="button" data-action="copy" title="${__('Copy')}">
                                <i class="ti ti-copy"></i>
                            </button>
                            <button type="button" data-action="share" title="${__('Share')}">
                                <i class="ti ti-share-3"></i>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        `;

        this.backdrop = this.querySelector('.backdrop');
        this.closeBtn = this.querySelector('.close');
        this.content = this.querySelector('.content');
        this.mediaSlot = this.querySelector('.media');
        this.titleEl = this.querySelector('.title');
        this.sizeEl = this.querySelector('.size');
        this.actionsEl = this.querySelector('.actions');
        this.prevBtn = this.querySelector('.prev');
        this.nextBtn = this.querySelector('.next');
        this.counterEl = this.querySelector('.counter');
        this.downloadBtn = this.querySelector('[data-action="download"]');
        this.copyBtn = this.querySelector('[data-action="copy"]');
        this.shareBtn = this.querySelector('[data-action="share"]');
        this.zoomBar = this.querySelector('.zoom');
        this.zoomBar.addEventListener('click', (e) => e.stopPropagation());

        this.backdrop.addEventListener('click', () => this.controller?.close());
        this.closeBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            this.controller?.close();
        });
        this.content.addEventListener('click', (e) => e.stopPropagation());

        // On the backdrop rather than inside .content, so they stay put as
        // the media changes size between items.
        this.prevBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            this.controller?.prev();
        });

        this.nextBtn.addEventListener('click', (e) => {
            e.stopPropagation();
            this.controller?.next();
        });
        this.actionsEl.addEventListener('click', (e) => {
            const btn = e.target.closest('[data-action]');
            if (!btn || !this.controller) {
                return;
            }

            e.stopPropagation();

            switch (btn.dataset.action) {
                case 'download':
                    this.controller.download();
                    break;
                case 'copy':
                    this.controller.copy();
                    break;
                case 'share':
                    this.controller.share();
                    break;
            }
        });
    }

    render(state) {
        this.titleEl.textContent = state.title;

        if (state.size != null) {
            this.sizeEl.setAttribute('data-value', String(state.size));
            this.sizeEl.hidden = false;
        } else {
            this.sizeEl.removeAttribute('data-value');
            this.sizeEl.hidden = true;
        }

        this.detachZoom?.();
        this.detachZoom = null;
        this.mediaSlot.innerHTML = '';

        if (state.type === 'video') {
            const video = document.createElement('video');
            video.src = state.src;
            video.controls = true;
            video.playsInline = true;
            video.className = 'video';
            this.mediaSlot.appendChild(video);
        } else if (state.type === 'audio') {
            const audio = document.createElement('audio');
            audio.src = state.src;
            audio.controls = true;
            audio.className = 'audio';
            this.mediaSlot.appendChild(audio);
        } else {
            const img = document.createElement('img');
            img.src = state.src;
            img.alt = state.title;
            img.className = 'img';
            this.mediaSlot.appendChild(img);
            this.detachZoom = attachZoom(img, this.zoomBar);
        }

        this.updateActions(PreviewController.getActionSupport(state));
    }

    /**
     * @param {number} index
     * @param {number} total
     */
    updateGallery(index, total) {
        const many = total > 1;

        this.prevBtn.hidden = !many;
        this.nextBtn.hidden = !many;
        this.counterEl.hidden = !many;

        if (many) {
            this.counterEl.textContent = `${index + 1} / ${total}`;
        }
    }

    /**
     * @param {{ download: boolean, copy: boolean, share: boolean }} support
     */
    updateActions(support) {
        this.downloadBtn.hidden = !support.download;
        this.copyBtn.hidden = !support.copy;
        this.shareBtn.hidden = !support.share;
        this.actionsEl.hidden = !(support.download || support.copy || support.share);
    }

    clear() {
        const playable = this.mediaSlot?.querySelector('video, audio');
        if (playable) {
            playable.pause();
        }

        this.detachZoom?.();
        this.detachZoom = null;

        if (this.mediaSlot) {
            this.mediaSlot.innerHTML = '';
        }

        if (this.titleEl) {
            this.titleEl.textContent = '';
        }

        if (this.sizeEl) {
            this.sizeEl.removeAttribute('data-value');
            this.sizeEl.hidden = true;
        }

        this.updateActions({ download: false, copy: false, share: false });
        this.updateGallery(0, 0);
    }

    /** Video or audio -- whatever is playing and needs pausing. */
    getVideo() {
        return this.mediaSlot?.querySelector('video, audio') ?? null;
    }
}

export class PreviewController {
    /** Types PreviewElement.render() knows how to draw. */
    static RENDERABLE = ['image', 'video', 'audio'];

    constructor(el) {
        this.el = el;
        this.el.controller = this;
        this.state = null;

        /** @type {PreviewOpenOptions[]} */
        this.items = [];
        this.index = 0;

        document.body.addEventListener('keydown', (e) => {
            if (!this.state) {
                return;
            }

            if (e.key === 'Escape') {
                this.close();
                return;
            }

            if (this.items.length < 2) {
                return;
            }

            // Follows the reading direction rather than the array, so the
            // arrows do what they look like they do in an RTL layout.
            const rtl = document.documentElement.dir === 'rtl';

            if (e.key === 'ArrowLeft') {
                rtl ? this.next() : this.prev();
            } else if (e.key === 'ArrowRight') {
                rtl ? this.prev() : this.next();
            }
        });
    }

    /**
     * Build preview options from a local `File` (image or video).
     *
     * @param {File} file
     * @returns {PreviewOpenOptions | null} `null` when the file type is not supported.
     */
    static optionsFromFile(file) {
        if (!file.type.startsWith('image/') && !file.type.startsWith('video/')) {
            return null;
        }

        return {
            src: URL.createObjectURL(file),
            title: file.name,
            size: file.size,
            type: file.type.startsWith('video/') ? 'video' : 'image',
            file,
            revokeOnClose: true,
        };
    }

    /**
     * @param {string} src
     */
    static isBlobOrSameOrigin(src) {
        if (src.startsWith('blob:')) {
            return true;
        }

        try {
            return new URL(src, window.location.href).origin === window.location.origin;
        } catch {
            return false;
        }
    }

    /**
     * @param {string} src
     */
    static isRemoteUrl(src) {
        return src.startsWith('http://') || src.startsWith('https://');
    }

    static hasClipboardImageSupport() {
        if (!window.isSecureContext) {
            return false;
        }

        if (!navigator.clipboard?.write || !window.ClipboardItem) {
            return false;
        }

        if (typeof ClipboardItem.supports === 'function') {
            return ClipboardItem.supports('image/png');
        }

        return true;
    }

    /**
     * @param {string} src
     */
    static async canFetchSrc(src) {
        try {
            let response = await fetch(src, { mode: 'cors', method: 'HEAD' });

            if (!response.ok && (response.status === 405 || response.status === 501)) {
                response = await fetch(src, { mode: 'cors', method: 'GET' });
            }

            return response.ok;
        } catch {
            return false;
        }
    }

    /**
     * @param {PreviewOpenOptions} state
     * @returns {{ download: boolean, copy: boolean, share: boolean }}
     */
    static getActionSupport(state) {
        return {
            download: PreviewController.isDownloadSupported(state),
            copy: PreviewController.isCopySupported(state),
            share: PreviewController.isShareSupported(state),
        };
    }

    /**
     * @param {PreviewOpenOptions} state
     * @returns {Promise<{ download: boolean, copy: boolean, share: boolean }>}
     */
    static async resolveActionSupport(state) {
        const support = PreviewController.getActionSupport(state);

        const needsRemoteProbe = PreviewController.isRemoteUrl(state.src)
            && !state.file
            && !PreviewController.isBlobOrSameOrigin(state.src);

        if (!needsRemoteProbe) {
            return support;
        }

        const canFetch = await PreviewController.canFetchSrc(state.src);

        if (canFetch) {
            support.download = true;

            if (state.type === 'image' && PreviewController.hasClipboardImageSupport()) {
                support.copy = true;
            }
        }

        return support;
    }

    /**
     * @param {PreviewOpenOptions} state
     */
    static isDownloadSupported(state) {
        if (!state?.src) {
            return false;
        }

        return Boolean(
            state.file
            || PreviewController.isBlobOrSameOrigin(state.src)
        );
    }

    /**
     * @param {PreviewOpenOptions} state
     */
    static isCopySupported(state) {
        if (!PreviewController.hasClipboardImageSupport()) {
            return false;
        }

        if (state.type !== 'image') {
            return false;
        }

        return Boolean(
            state.file
            || PreviewController.isBlobOrSameOrigin(state.src)
        );
    }

    /**
     * @param {PreviewOpenOptions} state
     */
    static isShareSupported(state) {
        if (!navigator.share) {
            return false;
        }

        if (state.file) {
            return !navigator.canShare || navigator.canShare({ files: [state.file] });
        }

        if (PreviewController.isRemoteUrl(state.src)) {
            const payload = { url: state.src, title: state.title };

            return !navigator.canShare || navigator.canShare(payload);
        }

        return false;
    }

    /**
     * Open the preview overlay.
     *
     * @param {File | PreviewOpenOptions | PreviewGallery} input A `File`, a single
     * {@link PreviewOpenOptions}, or a {@link PreviewGallery} to page through.
     * A single item is a gallery of one, so callers that pass one keep their
     * existing behaviour and simply get no arrows.
     */
    open(input) {
        this.close();

        const gallery = PreviewController.normalise(input);

        if (!gallery) {
            return;
        }

        this.items = gallery.items;
        this.index = gallery.index;

        this.show();

        if (document.body.scrollHeight > document.body.clientHeight) {
            document.body.style.setProperty('--scrollbar-width', `${width}px`);
        }

        document.body.setAttribute('data-modal', '');
        this.el.classList.add('open');

        this.el.closeBtn?.focus();
    }

    /**
     * Coerce any accepted input into a gallery, dropping anything the element
     * cannot render.
     *
     * @param {File | PreviewOpenOptions | PreviewGallery} input
     * @returns {{items: PreviewOpenOptions[], index: number} | null}
     */
    static normalise(input) {
        const list = Array.isArray(input?.items)
            ? input.items
            : [input instanceof File ? PreviewController.optionsFromFile(input) : input];

        const items = list
            .map((o) => (o instanceof File ? PreviewController.optionsFromFile(o) : o))
            .filter((o) => o?.src && o?.title && PreviewController.RENDERABLE.includes(o?.type));

        if (items.length === 0) {
            return null;
        }

        const wanted = Number.isInteger(input?.index) ? input.index : 0;

        // An index pointing at an item that was just filtered out would open
        // on the wrong thing, so clamp rather than trust it.
        return {
            items,
            index: Math.min(Math.max(wanted, 0), items.length - 1),
        };
    }

    /** Render whatever `index` currently points at. */
    show() {
        const opts = this.items[this.index];

        if (!opts) {
            return;
        }

        this.state = { ...opts };

        this.el.render(this.state);
        this.el.updateGallery(this.index, this.items.length);
        this.probeActionSupport(opts);
    }

    /** Wraps, because a gallery of a few images is quicker to circle than to reverse. */
    next() {
        if (this.items.length < 2) {
            return;
        }

        this.index = (this.index + 1) % this.items.length;
        this.show();
    }

    prev() {
        if (this.items.length < 2) {
            return;
        }

        this.index = (this.index - 1 + this.items.length) % this.items.length;
        this.show();
    }

    /**
     * @param {PreviewOpenOptions} opts
     */
    async probeActionSupport(opts) {
        const support = await PreviewController.resolveActionSupport(opts);

        if (this.state?.src === opts.src && this.state?.title === opts.title) {
            this.el.updateActions(support);
        }
    }

    close() {
        if (!this.state) {
            return;
        }

        this.el.getVideo()?.pause();

        // Every item, not just the visible one: paging through a gallery of
        // staged files would otherwise leak the ones already seen.
        for (const item of this.items) {
            if (item.revokeOnClose && item.src?.startsWith('blob:')) {
                URL.revokeObjectURL(item.src);
            }
        }

        this.state = null;
        this.items = [];
        this.index = 0;
        this.el.clear();
        document.body.removeAttribute('data-modal');
        this.el.classList.remove('open');

        if (document.activeElement) {
            document.activeElement.blur();
        }
    }

    async getBlob() {
        if (this.state.file) {
            return this.state.file;
        }

        const response = await fetch(this.state.download || this.state.src, { mode: 'cors' });

        if (!response.ok) {
            throw new Error('Failed to fetch resource');
        }

        return response.blob();
    }

    download() {
        if (!this.state) {
            return;
        }

        if (
            this.state.file
            || PreviewController.isBlobOrSameOrigin(this.state.download || this.state.src)
        ) {
            const a = document.createElement('a');
            a.href = this.state.download || this.state.src;
            a.download = this.state.title;
            a.click();
            return;
        }

        this.downloadRemote();
    }

    async downloadRemote() {
        try {
            const blob = await this.getBlob();
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = this.state.title;
            a.click();
            URL.revokeObjectURL(url);
        } catch {
            window.open(this.state.src, '_blank', 'noopener,noreferrer');
        }
    }

    async copyImageToClipboard(blob) {
        if (blob.type === 'image/png') {
            await navigator.clipboard.write([
                new ClipboardItem({ 'image/png': blob }),
            ]);
            return;
        }

        const bitmap = await createImageBitmap(blob);
        const canvas = document.createElement('canvas');
        canvas.width = bitmap.width;
        canvas.height = bitmap.height;
        canvas.getContext('2d').drawImage(bitmap, 0, 0);
        bitmap.close();

        const pngBlob = await new Promise((resolve) => {
            canvas.toBlob(resolve, 'image/png');
        });

        if (!pngBlob) {
            throw new Error('Failed to convert image');
        }

        await navigator.clipboard.write([
            new ClipboardItem({ 'image/png': pngBlob }),
        ]);
    }

    async copy() {
        if (!this.state) {
            return;
        }

        try {
            const blob = await this.getBlob();
            await this.copyImageToClipboard(blob);
            window.toast.show(__('Copied to clipboard'), 'ti ti-copy');
        } catch {
            window.toast.error(__('Copy is not supported in this browser'));
        }
    }

    async share() {
        if (!this.state) {
            return;
        }

        if (!navigator.share) {
            window.toast.error(__('Share is not supported in this browser'));
            return;
        }

        try {
            if (this.state.file) {
                const payload = { files: [this.state.file], title: this.state.title };

                if (!navigator.canShare || navigator.canShare(payload)) {
                    await navigator.share(payload);
                    return;
                }
            }

            if (PreviewController.isRemoteUrl(this.state.src)) {
                const payload = { url: this.state.src, title: this.state.title };

                if (!navigator.canShare || navigator.canShare(payload)) {
                    await navigator.share(payload);
                    return;
                }
            }

            const blob = await this.getBlob();
            const file = new File([blob], this.state.title, { type: blob.type });
            const payload = { files: [file], title: this.state.title };

            if (!navigator.canShare || navigator.canShare(payload)) {
                await navigator.share(payload);
            }
        } catch (e) {
            if (e?.name === 'AbortError') {
                return;
            }

            window.toast.error(__('Share is not supported in this browser'));
        }
    }
}
