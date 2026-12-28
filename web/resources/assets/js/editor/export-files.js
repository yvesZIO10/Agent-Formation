/** The Word and PowerPoint files, downloaded with a word on the screen while they are made: a failure never leaves the page. */
import { toast } from 'sonner';
import { __ } from '../base/translate';
import { host } from './host.js';

export function save(blob, name) {
    const link = document.createElement('a');
    link.href = URL.createObjectURL(blob);
    link.download = name;
    link.click();
    setTimeout(() => URL.revokeObjectURL(link.href), 60000);
}

const failed = (error) => host.errorMessage(error);

/** `read()` gives the text of the presentation. */
export function downloadPptx({ read, title }) {
    const make = async () => {
        const [{ exportPptx }, content] = await Promise.all([import('./slide-pptx.js'), read()]);
        return exportPptx(content, title);
    };
    toast.promise(make(), {
        loading: __('Preparing the PowerPoint file…'),
        success: (missing) => (missing > 0
            ? __('PowerPoint downloaded. :n picture(s) could not be read: add them again in PowerPoint.', { n: missing })
            : __('PowerPoint downloaded.')),
        error: failed,
    });
}

/** `read()` gives `{ content, details }`: the text of the document and the rows `[label, value]` shown under its title. */
export function downloadDocx({ read, title }) {
    const make = async () => {
        const [{ exportDocx }, { content, details = [] }] = await Promise.all([import('./document-docx.js'), read()]);
        const { blob, missing } = await exportDocx(content, title, details);
        const name = String(title || '').replace(/[\\/:*?"<>|\u0000-\u001f]+/g, ' ').trim().slice(0, 120); // eslint-disable-line no-control-regex
        save(blob, `${name || 'Document'}.docx`);
        return missing;
    };
    toast.promise(make(), {
        loading: __('Preparing the Word file…'),
        success: (missing) => (missing > 0
            ? __('Word file downloaded. :n picture(s) could not be read: add them again in Word.', { n: missing })
            : __('Word file downloaded.')),
        error: failed,
    });
}
