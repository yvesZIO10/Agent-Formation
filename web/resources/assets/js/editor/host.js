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
 * - `errorMessage(error)`: what a person reads when an export fails.
 *
 * `space` is the `workspaceId` given to the editor. Call `configureEditor` once, before the first editor is shown.
 */
import { __ } from '../base/translate';

const none = { brandTheme: null, configure: null };

export const host = {
    generateVisual: null,
    useBoards: () => null,
    useBrandKit: () => none,
    imageUrl: async (src) => src,
    errorMessage: (error) => error?.message || __('Something went wrong. Please try again.'),
};

export const configureEditor = (services) => Object.assign(host, services);
