/** The files of a presentation, downloaded with a word on the screen while they are made: a failure never leaves the page. */
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ApiError, api, humanError } from '../lib';

async function download(url) {
    const response = await fetch(url, { credentials: 'same-origin' }).catch(() => {
        throw new ApiError(0, { code: 'network' });
    });
    if (!response.ok) throw new ApiError(response.status, await response.json().catch(() => ({})));
    const link = document.createElement('a');
    link.href = URL.createObjectURL(await response.blob());
    link.download = (response.headers.get('Content-Disposition') || '').match(/filename="([^"]+)"/)?.[1] || 'presentation.pdf';
    link.click();
    setTimeout(() => URL.revokeObjectURL(link.href), 60000);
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
