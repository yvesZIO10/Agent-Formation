/**
 * The editor of shared documents, as another project installs it: scripts/build-editor-package.mjs makes its files. Its
 * styles stay inside `.ds-editor`: on the page around it, and on that of its menus, nothing changes.
 */
import '../../css/editor.css';
import { useEffect, useMemo } from 'react';
import { createPortal } from 'react-dom';
import { Toaster } from 'sonner';
import messages from 'virtual:editor-messages';
import { setLayer } from '../product/ui/layer.js';
import { DocumentEditor } from './DocumentEditor.jsx';
import { configureEditor } from './host.js';
import { sharedExtensions } from './shared-document.jsx';

export { documentFromHtml, sharedFromHtml } from './shared-document.jsx';
export { drawingToJpeg, pictureToJpeg } from './shared-pictures.js';
export { drawingsOf, visualText } from './visuals/visual-node.jsx';

let layer = null;
/** Menus, dialogs and messages open here, at the end of the page and with our styles. */
function openLayer() {
    if (!layer) {
        layer = document.createElement('div');
        layer.className = 'ds-editor';
        document.body.appendChild(layer);
        setLayer(layer);
    }
    return layer;
}

export function SharedDocumentEditor({ ydoc, language = 'fr', theme = 'light', services = null, ...props }) {
    // Before anything is drawn: the words and the menus read them.
    const over = openLayer();
    if (globalThis.locale?.code !== language) globalThis.locale = { code: language, messages: messages[language] || {} };
    if (services) configureEditor(services);
    for (const name of ['theme', 'mode']) if (over.dataset[name] !== theme) over.dataset[name] = theme;
    const shared = useMemo(() => sharedExtensions(ydoc), [ydoc]);
    useEffect(() => () => configureEditor({ imageUrl: async () => '' }), []);
    return (
        <div className="ds-editor" style={{ display: 'flex', flexDirection: 'column', flex: 1, minWidth: 0, minHeight: 0 }} data-theme={theme} data-mode={theme}>
            <DocumentEditor key={language} shared={shared} autofocus={false} {...props} />
            {createPortal(<Toaster theme={theme} position="bottom-center" />, over)}
        </div>
    );
}
