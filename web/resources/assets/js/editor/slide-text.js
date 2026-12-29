/** The text of a slide, read from its HTML: the PowerPoint file and `slide-ops.js` start from the same runs. */
import { sanitizeSlideHtml } from './slide-deck.js';

const decode = (text) => text
    .replace(/&nbsp;|&#160;/g, '\u00a0').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"')
    .replace(/&#0?39;|&apos;/g, "'").replace(/&amp;/g, '&');

/** The text of a slide as the runs of PowerPoint: one that ends a paragraph has `breakLine`. */
export function htmlToRuns(html, linkColor = null) {
    const runs = [];
    const lists = [];
    const on = {};
    let href = null;
    let bullet = null; // set by an item, taken by its first text
    let open = false; // a paragraph has text and is not ended
    const end = () => {
        if (open) runs[runs.length - 1].options.breakLine = true;
        open = false;
    };
    for (const [, closing, tag, attrs, text] of sanitizeSlideHtml(html).matchAll(/<(\/?)([a-z]+)([^>]*)>|([^<]+)/g)) {
        if (text !== undefined) {
            if (!text.trim() && !open) continue;
            const depth = lists.length - 1;
            const options = {
                ...(on.strong || on.b ? { bold: true } : {}),
                ...(on.em || on.i ? { italic: true } : {}),
                ...(on.u ? { underline: { style: 'sng' } } : {}),
                ...(on.s || on.del ? { strike: 'sngStrike' } : {}),
                ...(on.sub ? { subscript: true } : {}),
                ...(on.sup ? { superscript: true } : {}),
                ...(on.code ? { fontFace: 'Consolas' } : {}),
                ...(on.mark ? { highlight: 'FEF08A' } : {}),
                ...(href ? { hyperlink: { url: href }, ...(linkColor ? { color: linkColor } : {}) } : {}),
                ...(bullet && !open ? { bullet } : {}),
                ...(depth > 0 ? { indentLevel: depth } : {}),
            };
            runs.push({ text: decode(text), options });
            open = true;
            bullet = null;
        } else if (tag === 'br') {
            if (open) end();
            else runs.push({ text: '', options: { breakLine: true } });
        } else if (tag === 'ul' || tag === 'ol') {
            end();
            if (closing) lists.pop();
            else lists.push(tag);
        } else if (tag === 'li') {
            end();
            bullet = closing ? null : (lists[lists.length - 1] === 'ol' ? { type: 'number' } : true);
        } else if (tag === 'p') {
            end();
        } else if (tag === 'a') {
            const url = closing ? null : decode((attrs.match(/href="([^"]*)"/) || [])[1] || '');
            href = url && /^(https?:|mailto:|tel:)/i.test(url) ? url : null;
        } else {
            on[tag] = !closing;
        }
    }
    if (runs.length) delete runs[runs.length - 1].options.breakLine;
    return runs;
}
