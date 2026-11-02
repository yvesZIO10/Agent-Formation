'use strict';

import { decodeBlurHash } from 'fast-blurhash';

/**
 * The one rule for every name shown as initials (27/10): the first letter of the first and
 * of the last word (« Yann N'DOUFFOU » → YN), punctuation skipped, an e-mail read before its @.
 */
export function avatarInitials(title, length = 2) {
    const name = String(title || '').trim();
    const source = /^\S+@\S+$/.test(name) ? name.split('@')[0].replace(/[._-]+/g, ' ') : name;
    const words = source
        .split(/\s+/)
        .map(word => word.replace(/^[^\p{L}\p{N}]+/u, ''))
        .filter(word => word.length > 0);
    if (!words.length) {
        return null;
    }
    const letters = words.length > 1 ? [words[0], words[words.length - 1]] : [words[0]];

    return letters.map(word => [...word][0]).join('').slice(0, length).toUpperCase();
}

export class AvatarElement extends HTMLElement {
    static observedAttributes = [
        'data-title',
        'title',
        'data-src',
        'src',
        'data-mask',
        'mask',
        'data-icon',
        'icon',
        'data-length',
        'length',
        'data-hash',
        'hash',
    ];

    constructor() {
        super();
        this.failedSrc = null;
    }

    connectedCallback() {
        this.render();
    }

    attributeChangedCallback(name, oldValue, newValue) {
        this.render();
    }

    render() {
        let title = this.normalizeOptionalValue(this.getAttribute('title') || this.dataset.title);
        let icon = this.normalizeOptionalValue(this.getAttribute('icon') || this.dataset.icon);
        let src = this.normalizeOptionalValue(this.getAttribute('src') || this.dataset.src);
        let mask = this.normalizeOptionalValue(this.getAttribute('mask') || this.dataset.mask);
        let hash = this.getAttribute('hash') || this.dataset.hash;
        let initials = title ? avatarInitials(title, this.initialsLength()) : null;

        this.innerHTML = '';

        if (src && src !== this.failedSrc) {
            let el = document.createElement('img');
            el.alt = title || '';
            el.addEventListener('error', () => {
                if (this.contains(el)) {
                    this.failedSrc = src;
                    this.render();
                }
            }, { once: true });
            el.src = src;

            if (el) {
                this.appendChild(el);
            }
        } else if (icon) {
            if (icon.startsWith('<svg')) {
                this.innerHTML += icon;
            } else {
                let iconDom = document.createElement('i');
                iconDom.classList.add('ti');
                iconDom.classList.add('ti-' + icon);
                this.appendChild(iconDom);
            }
        } else if (initials) {
            let initialsDom = document.createElement('span');
            initialsDom.textContent = initials;
            this.appendChild(initialsDom);
        } else if (this.hasAttribute('icon')) {
            let initialsDom = document.createElement('i');
            initialsDom.classList.add('ti');
            initialsDom.classList.add('ti-line-dotted');
            this.appendChild(initialsDom);
        }

        if (hash) {
            // Draw the blurhash on a plain canvas. The previous customized built-in
            // (`createElement('canvas', { is: 'x-blurhash' })`) throws NotSupportedError
            // in some engines and crashed the surrounding render.
            const size = 56;
            const blurhashDom = document.createElement('canvas');
            blurhashDom.width = size;
            blurhashDom.height = size;

            try {
                const pixels = decodeBlurHash(hash, size, size);
                const ctx = blurhashDom.getContext('2d');
                const imageData = ctx.createImageData(size, size);
                imageData.data.set(pixels);
                ctx.putImageData(imageData, 0, 0);
            } catch (error) {
                // Invalid blurhash — keep the blank canvas rather than breaking the avatar.
            }

            this.appendChild(blurhashDom);
        }

        if (mask) {
            let el = document.createElement('div');
            el.classList.add('mask');
            el.style.mask = 'url(' + mask + ')';

            this.appendChild(el);
        }
    }

    /** Two letters, one on the smallest avatar where two do not fit (27/10); `length` still wins when given. */
    initialsLength() {
        const given = parseInt(this.getAttribute('length') || this.dataset.length || '', 10);
        if (given > 0) {
            return given;
        }

        return this.classList.contains('avatar-xs') ? 1 : 2;
    }

    normalizeOptionalValue(value) {
        if (typeof value !== 'string') {
            return value || null;
        }

        const normalized = value.trim();
        if (!normalized || ['undefined', 'null', 'false'].includes(normalized.toLowerCase())) {
            return null;
        }

        return normalized;
    }

}
