// @vitest-environment jsdom

import { describe, expect, it } from 'vitest';

import { assetCardHtml } from '../../resources/assets/js/app/asset-card.js';
import { assetStoredData } from '../../resources/assets/js/app/editor-asset-block.js';

const card = (data, options) => {
    const holder = document.createElement('div');
    holder.innerHTML = assetCardHtml(data, options);
    return holder.firstElementChild;
};

describe('the media card of documents and the Presenter', () => {
    it('says a held-back item is not shared, and nothing else about it', () => {
        const el = card({ asset_id: 'restricted', title: 'Secret', preview_url: 'https://cdn.example/s.png' });

        expect(el.dataset.assetType).toBe('restricted');
        expect(el.querySelector('.ti-lock')).not.toBeNull();
        expect(el.innerHTML).not.toContain('Secret');
        expect(el.innerHTML).not.toContain('cdn.example');
    });

    it('offers to annotate a finished render, never one still being made', () => {
        const ready = card({ asset_id: 'library:i1', library_item_id: 'i1', asset_type: 'image', title: 'Bouteille', preview_url: 'https://cdn.example/i1.png' }, { editable: true });
        const making = card({ asset_id: 'library:v1', library_item_id: 'v1', asset_type: 'video', title: 'Plan' }, { editable: true });

        expect(ready.querySelector('[data-asset-action="annotate"]')).not.toBeNull();
        expect(making.querySelector('[data-asset-action="annotate"]')).toBeNull();
        // Read-only, nothing to annotate.
        expect(card({ asset_id: 'library:i1', library_item_id: 'i1', asset_type: 'image', preview_url: 'https://cdn.example/i1.png' }).querySelector('[data-asset-action]')).toBeNull();
    });

    it('names a linked page by the page itself and opens it in the editor, in the app only', () => {
        const page = { asset_id: 'library:d1', library_item_id: 'd1', asset_type: 'document', presentation_mode: 'attachment', title: 'Note de cadrage' };
        const inApp = card(page, { editable: true, appLinks: true });

        expect(inApp.querySelector('[data-field="title"]').getAttribute('contenteditable')).toBeNull();
        expect(inApp.querySelector('a[href="app/editor/d1"]')).not.toBeNull();
        expect(inApp.querySelector('[data-asset-menu]')).toBeNull();
        // On the page a client reads, the card names the page and links nowhere.
        expect(card(page).querySelector('a')).toBeNull();
    });

    it('holds the place of a picture still being made, with the way back to its Studio', () => {
        const el = card({ asset_id: 'library:i1', library_item_id: 'i1', asset_type: 'image', title: 'Bissap' }, { editable: true });

        expect(el.querySelector('.ti-loader-2')).not.toBeNull();
        expect(el.querySelector('a[href="app/imagine/i1"]')).not.toBeNull();
        // Nothing to animate until the picture exists.
        expect(el.querySelector('[data-asset-action="animate"]')).toBeNull();
    });

    it('steps through its versions in the page, each kept by its id only', () => {
        const a = '01a0f6b7-22d0-7209-bffb-346fbff2bfc6';
        const b = '01a0f6b7-22d0-7209-bffb-346fbff2bfc7';
        const data = { asset_id: `library:${b}`, library_item_id: b, asset_type: 'image', title: 'Bissap', preview_url: '/uploads/b.jpg', versions: [a, b] };
        const el = card(data, { editable: true });

        expect(el.textContent).toContain('2/2');
        expect(el.querySelector('[data-asset-action="version-previous"]').disabled).toBe(false);
        expect(el.querySelector('[data-asset-action="version-next"]').disabled).toBe(true);
        expect(card(data).querySelector('[data-asset-action^="version"]')).toBeNull();

        expect(assetStoredData({ ...data, versions: [a, b, a, 'not-an-id', { id: a }] }).versions).toEqual([a, b]);
        expect(assetStoredData({ ...data, versions: [b] }).versions).toBeUndefined();
    });

    it('offers to animate a made picture in the page only, never on the client\'s page', () => {
        const data = { asset_id: 'library:i1', library_item_id: 'i1', asset_type: 'image', title: 'Bissap', preview_url: '/uploads/b.jpg' };

        expect(card(data, { editable: true }).querySelector('[data-asset-action="animate"]')).not.toBeNull();
        expect(card(data).querySelector('[data-asset-action="animate"]')).toBeNull();
        expect(card(data).querySelector('a[href^="app/"]')).toBeNull();
    });
});
