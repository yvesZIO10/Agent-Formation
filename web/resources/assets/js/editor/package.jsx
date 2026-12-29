/**
 * The editor of shared documents, as another project installs it: scripts/build-editor-package.mjs makes its files. Its
 * styles stay inside `.ds-editor`: on the page around it, and on that of its menus, nothing changes.
 */
import '../../css/editor.css';
import { useEffect, useMemo, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Toaster, toast } from 'sonner';
import messages from 'virtual:editor-messages';
import { setLayer } from '../product/ui/layer.js';
import { DocumentEditor } from './DocumentEditor.jsx';
import { configureEditor, host } from './host.js';
import { sharedExtensions } from './shared-document.jsx';
import { brandKitOf, deckDrawings, deckText, deckToHtml, openSharedDeck } from './shared-deck.js';
import { Presenter, SlidesEditor, SlidesView } from './Slides.jsx';

export { documentFromHtml, sharedFromHtml } from './shared-document.jsx';
export { deckFromHtml, deckText, sharedFromDeck, withoutDeck } from './shared-deck.js';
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

/** The editor whose settings are in use: the one it replaces goes away after it is drawn, and must leave them. */
let owner = null;

/** Before anything is drawn: the words and the menus read them. */
function Frame({ language, theme, services, children }) {
    const me = useRef({}).current;
    owner = me;
    const over = openLayer();
    if (globalThis.locale?.code !== language) globalThis.locale = { code: language, messages: messages[language] || {} };
    if (services) configureEditor(services);
    for (const name of ['theme', 'mode']) if (over.dataset[name] !== theme) over.dataset[name] = theme;
    useEffect(() => () => {
        if (owner === me) configureEditor({ imageUrl: async () => '', frame: null, useBrandKit: noKit });
    }, [me]);
    return (
        <div className="ds-editor" style={{ display: 'flex', flexDirection: 'column', flex: 1, minWidth: 0, minHeight: 0 }} data-theme={theme} data-mode={theme}>
            {children()}
            {createPortal(<Toaster theme={theme} position="bottom-center" />, over)}
        </div>
    );
}
const none = { brandTheme: null, configure: null };
const noKit = () => none;

export function SharedDocumentEditor({ ydoc, language = 'fr', theme = 'light', services = null, ...props }) {
    const shared = useMemo(() => sharedExtensions(ydoc), [ydoc]);
    return (
        <Frame language={language} theme={theme} services={services}>
            {() => <DocumentEditor key={language} shared={shared} autofocus={false} {...props} />}
        </Frame>
    );
}

/**
 * A presentation several people change at once. `brand`: `{ primary, accent, headingFont, bodyFont }`, the kit offered in the
 * themes. `onReady` receives `{ getHTML(), getText(), drawings() }`: what to keep.
 */
export function SharedSlidesEditor({ ydoc, language = 'fr', theme = 'light', services = null, brand = null, editable = true, footer = null, onReady = null, onUploadImage = null, ...props }) {
    const live = useMemo(() => openSharedDeck(ydoc), [ydoc]);
    const [deck, setDeck] = useState(() => live.read());
    const [start, setStart] = useState(null);
    const kit = useMemo(() => ({ brandTheme: brandKitOf(brand), configure: null }), [brand]);
    const given = useMemo(() => ({ ...services, useBrandKit: () => kit }), [services, kit]);
    useEffect(() => {
        const show = () => setDeck(live.read());
        show();
        return live.subscribe(show);
    }, [live]);
    // A picture the project refuses leaves the slide as it is, and says why.
    const upload = onUploadImage && ((file) => onUploadImage(file).catch((error) => { toast.error(host.errorMessage(error)); return ''; }));
    useEffect(() => { onReady?.({ getHTML: () => deckToHtml(live.read()), getText: () => deckText(live.read()), drawings: () => deckDrawings(live.read()) }); }, [live, onReady]);
    return (
        <Frame language={language} theme={theme} services={given}>
            {() => (
                <>
                    {editable ? <SlidesEditor key={language} live={live} onPresent={setStart} onUploadImage={upload} {...props} /> : (
                        <div className="min-h-0 flex-1 overflow-y-auto">
                            <SlidesView content={deck} onPresentSlide={setStart} />
                            {footer}
                        </div>
                    )}
                    {start !== null && <Presenter content={deck} start={start} onClose={() => setStart(null)} />}
                </>
            )}
        </Frame>
    );
}
