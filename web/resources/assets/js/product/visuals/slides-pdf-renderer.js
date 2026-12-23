/**
 * The slides of a presentation in the PDF of the server (`resources/guide/deck.php`), drawn as the editor prints them.
 * The page has no network: `images` holds the pictures of the workspace by their path, any other one is left out.
 */
import slideTextCss from '../../../css/slide-text.css';
import { parseDeck } from '../canvas/slide-deck.js';
import { renderSlidePrintHtml } from '../canvas/slide-print.js';

export function withLocalImages(value, images) {
    if (Array.isArray(value)) return value.map((v) => withLocalImages(v, images));
    if (!value || typeof value !== 'object') return value;
    return Object.fromEntries(Object.entries(value).map(([key, v]) => {
        if (key !== 'src' || typeof v !== 'string') return [key, withLocalImages(v, images)];
        return [key, v.startsWith('data:image/') ? v : images[v.replace(/^https?:\/\/[^/]+/i, '').split(/[?#]/)[0]] || ''];
    }));
}

if (typeof document !== 'undefined') {
    const { deck: source, images } = JSON.parse(document.getElementById('slides-data').textContent);
    const deck = parseDeck(source);
    document.head.insertAdjacentHTML('beforeend', `<style>${slideTextCss}</style>`);
    document.body.innerHTML = withLocalImages(deck.slides, images).map((slide) => renderSlidePrintHtml(slide, deck.theme)).join('');
}
