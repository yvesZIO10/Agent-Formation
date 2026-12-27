/** The files of a document or of a presentation, downloaded with a word on the screen while they are made: a failure never leaves the page. */
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { downloadDocx as downloadWord, downloadPptx, save } from '../../editor/export-files.js';
import '../editor-host.js';
import { ApiError, api, humanError } from '../lib';

async function download(url) {
    const response = await fetch(url, { credentials: 'same-origin' }).catch(() => {
        throw new ApiError(0, { code: 'network' });
    });
    if (!response.ok) throw new ApiError(response.status, await response.json().catch(() => ({})));
    save(await response.blob(), (response.headers.get('Content-Disposition') || '').match(/filename="([^"]+)"/)?.[1] || 'presentation.pdf');
}

/** The PDF the server makes, one slide a page. */
export function downloadSlidesPdf(url) {
    toast.promise(download(url), {
        loading: __('Preparing the PDF…'),
        success: __('PDF downloaded.'),
        error: humanError,
    });
}

/** `content`: the text of the editor, or `url`, the address of the document in the knowledge base. */
export const downloadSlidesPptx = ({ content = null, url = null, title }) => downloadPptx({
    title,
    read: async () => content ?? (await api('GET', url)).data.draft_markdown,
});

/** `content` and `meta`: the text of the editor and its properties, or `url`, the address of the document. */
export const downloadDocx = ({ content = null, meta = null, url = null, title }) => downloadWord({
    title,
    read: async () => {
        const sop = content === null ? (await api('GET', url)).data : { draft_markdown: content, sop_meta: meta };
        const known = sop.sop_meta || {};
        const details = [
            [__('Objective'), known.objective], [__('Owner'), known.owner], [__('Target roles'), known.roles],
            [__('Tools / Software'), known.tools], [__('Frequency'), known.frequency], [__('Target SLA'), known.sla],
        ].map(([label, value]) => [label, String(value || '').trim()]).filter(([, value]) => value);
        return { content: sop.draft_markdown, details };
    },
});
