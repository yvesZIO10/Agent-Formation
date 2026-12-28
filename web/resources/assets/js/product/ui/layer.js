/**
 * Where menus, dialogs and tooltips open: the page, or the element a project gives when the styles of the editor must not
 * touch its own page.
 */
let layer = null;

export const setLayer = (element) => {
    layer = element;
};
export const layerElement = () => document.fullscreenElement || layer || document.body;

/** The element whose `data-mode` says light or dark. */
export const themeElement = () => layer || document.documentElement;
