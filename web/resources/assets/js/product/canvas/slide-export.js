/** The files of a document or of a presentation, downloaded with a word on the screen while they are made: a failure never leaves the page. */
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ApiError, api, humanError } from '../lib';

function save(blob, name) {
    const link = document.createElement('a');
    link.href = URL.createObjectURL(blob);
    link.download = name;
    link.click();
    setTimeout(() => URL.revokeObjectURL(link.href), 60000);
}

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

/** `content`: the text of the editor, or the address of the document in the knowledge base. */
export function downloadSlidesPptx({ content = null, url = null, title }) {
    const make = async () => {
        const { exportPptx } = await import('./slide-pptx.js');
        return exportPptx(content ?? (await api('GET', url)).data.draft_markdown, title);
    };
    toast.promise(make(), {
        loading: __('Preparing the PowerPoint file…'),
        success: (missing) => (missing > 0
            ? __('PowerPoint downloaded. :n picture(s) could not be read: add them again in PowerPoint.', { n: missing })
            : __('PowerPoint downloaded.')),
        error: humanError,
    });
}

/** `content` and `meta`: the text of the editor and its properties, or `url`, the address of the document. */
export function downloadDocx({ content = null, meta = null, url = null, title }) {
    const make = async () => {
        const [{ exportDocx }, sop] = await Promise.all([
            import('./document-docx.js'),
            content === null ? api('GET', url).then((answer) => answer.data) : { draft_markdown: content, sop_meta: meta },
        ]);
        const known = sop.sop_meta || {};
        const details = [
            [__('Objective'), known.objective], [__('Owner'), known.owner], [__('Target roles'), known.roles],
            [__('Tools / Software'), known.tools], [__('Frequency'), known.frequency], [__('Target SLA'), known.sla],
        ].map(([label, value]) => [label, String(value || '').trim()]).filter(([, value]) => value);
        const { blob, missing } = await exportDocx(sop.draft_markdown, title, details);
        const name = String(title || '').replace(/[\\/:*?"<>|\u0000-\u001f]+/g, ' ').trim().slice(0, 120); // eslint-disable-line no-control-regex
        save(blob, `${name || 'Document'}.docx`);
        return missing;
    };
    toast.promise(make(), {
        loading: __('Preparing the Word file…'),
        success: (missing) => (missing > 0
            ? __('Word file downloaded. :n picture(s) could not be read: add them again in Word.', { n: missing })
            : __('Word file downloaded.')),
        error: humanError,
    });
}
