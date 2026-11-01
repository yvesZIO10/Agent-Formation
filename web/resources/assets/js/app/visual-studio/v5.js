// V5 markup the Visual Studio's React needs as class strings, since
// it cannot include the Twig snippets that carry them.

// The icon button of snippets/head.twig (share, "…").
export const ICON_BUTTON = 'flex size-8 shrink-0 items-center justify-center rounded-lg text-xl transition-colors hover:bg-intermediate hover:text-intermediate-content disabled:opacity-50 disabled:pointer-events-none';

// The round close button of snippets/modal-close.twig.
export const MODAL_CLOSE = 'flex justify-center items-center rounded-full border border-transparent shrink-0 size-8 bg-line-dimmed hover:border-line';

// The small icon button of the studios' option rows (model-param-field.twig:
// remove a LoRA, a storyboard moment, a recording).
export const ROW_ICON_BUTTON = 'flex justify-center items-center rounded-xl size-8 shrink-0 text-content-dimmed hover:bg-line-dimmed hover:text-content disabled:opacity-50 disabled:pointer-events-none';

// The action button under a result (snippets/generation-actions.twig).
export const ACTION_BUTTON = 'inline-flex gap-2 items-center px-2.5 py-2 rounded-[10px] border transition-colors cursor-pointer bg-main border-line hover:bg-line-super-dimmed disabled:opacity-50 disabled:pointer-events-none';

// The reference tiles of the studios' options modal (studio-options-modal.twig):
// a picked medium, and the dashed tiles that add one.
export const MEDIA_TILE = 'overflow-hidden relative w-28 h-36 rounded-lg border group border-line bg-line-dimmed';
export const ADD_TILE = 'flex flex-col gap-2 justify-between items-start p-4 w-28 h-36 rounded-lg border border-dashed text-start border-line hover:bg-intermediate hover:text-intermediate-content disabled:opacity-50';
export const TILE_REMOVE = 'hidden absolute top-2 justify-center items-center rounded-full group-hover:flex end-2 size-6 bg-button text-button-content';
