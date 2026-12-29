/**
 * What the editor asks of the project it lives in. All of it is optional: without it, the editor works on its own.
 *
 * - `generateVisual(space, { text, instruction, style, palette, aspectRatio })`: the diagram an AI draws from a text.
 *   Without it, the diagram is made from the lines of the text.
 * - `useBoards(space)`: a hook giving `{ load(), save(boards) }`, the library of diagrams shared in the space, or null.
 *   The same object as long as the space is the same. Without it, the library stays in this browser.
 * - `useBrandKit()`: a hook giving `{ brandTheme, configure }`, the colours and fonts of the company
 *   (`buildBrandKitSnapshot`) and the function that opens their settings, each of them or null.
 * - `imageUrl(src)`: the address the browser can show for the picture of a shared document, when its own needs an account.
 * - `frame`: `{ band, logo, mention }`, what the project adds on every slide (`frameOps` of `slide-ops.js`), or null.
 * - `errorMessage(error)`: what a person reads when an export fails.
 *
 * `space` is the `workspaceId` given to the editor. Call `configureEditor` once, before the first editor is shown.
 */
import { useEffect, useState } from 'react';
import { __ } from '../base/translate';

const none = { brandTheme: null, configure: null };
const sameUrl = async (src) => src;

export const host = {
    generateVisual: null,
    useBoards: () => null,
    useBrandKit: () => none,
    imageUrl: sameUrl,
    frame: null,
    errorMessage: (error) => error?.message || __('Something went wrong. Please try again.'),
};

export const configureEditor = (services) => Object.assign(host, services);

/** The address to show for a picture: null while the project looks for it, empty when there is none. */
export function useImageUrl(src) {
    const direct = !src || host.imageUrl === sameUrl || src.startsWith('data:');
    const [url, setUrl] = useState(null);
    useEffect(() => {
        if (direct) return undefined;
        let on = true;
        setUrl(null);
        Promise.resolve(host.imageUrl(src)).then((found) => on && setUrl(found || ''), () => on && setUrl(''));
        return () => { on = false; };
    }, [src, direct]);
    return direct ? src : url;
}
