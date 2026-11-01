'use strict';

import { __, p__ } from '../base/translate';

/**
 * The card a media block is shown with — in a document, in the Presenter and
 * on the page a client reads. One markup, made of the app's own pieces: the
 * chat's media card (snippets/cards/media.twig) for the frame, the studios'
 * wave player (snippets/audio.twig) for a sound, and a message's file chip
 * (snippets/cards/message.twig) for anything that is not a media.
 *
 * No editor in here, so the public page can load it on its own.
 */

const ICONS = {
  image: 'ti-photo',
  video: 'ti-video',
  audio: 'ti-music',
  document: 'ti-file-text',
  transcription: 'ti-file-text',
  conversation: 'ti-messages',
  task: 'ti-list-check',
  note: 'ti-note',
  artifact: 'ti-sparkles',
  folder_context: 'ti-folder',
  memory: 'ti-bulb',
  code_document: 'ti-code',
  classification: 'ti-list-details',
  assistant: 'ti-robot',
  link: 'ti-link',
  file: 'ti-paperclip',
  file_unit: 'ti-paperclip',
  link_unit: 'ti-link',
  contact: 'ti-user',
  visual_studio: 'ti-vector',
  work_folder: 'ti-folder',
};

export function assetIcon(type) {
  return ICONS[type] || 'ti-package';
}

export function assetTypeLabel(type) {
  return {
    image: __('Image'),
    video: __('Video'),
    audio: __('Audio'),
    document: __('Document'),
    transcription: __('Meeting'),
    conversation: __('Conversation'),
    task: __('Task'),
    note: __('Note'),
    artifact: __('AI output'),
    folder_context: __('Folder context'),
    memory: __('Memory'),
    code_document: __('Code'),
    classification: __('Classification'),
    assistant: __('Assistant'),
    link: __('Link'),
    file: __('File'),
    file_unit: __('File'),
    link_unit: __('Link'),
    contact: __('Contact'),
    visual_studio: __('Canvas'),
    work_folder: __('Folder'),
  }[type] || __('Asset');
}

function escape(value) {
  return String(value ?? '').replace(/[&<>"']/g, (char) => (
    { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]
  ));
}

/** The studios' player, as snippets/audio.twig draws it. */
function wavePlayer(url) {
  const src = escape(url);

  return `<div class="flex gap-4 items-center p-2 box bg-line-super-dimmed border-line">
    <span class="flex justify-center items-center size-10 rounded-lg bg-main text-intermediate-content border-line border">
      <i class="text-2xl ti ti-music" aria-hidden="true"></i>
    </span>
    <div class="grow">
      <x-wave src="${src}" class="flex gap-2 items-center group">
        <button type="button" play-pause class="text-content-dimmed flex items-center justify-center" aria-label="${escape(__('Play'))}">
          <i class="text-2xl ti ti-player-play-filled group-[[state=loading]]:hidden group-[[state=loaded]]:hidden group-[[state=playing]]:hidden"></i>
          <i class="text-2xl ti ti-player-pause-filled hidden group-[[state=playing]]:block"></i>
          <svg width="20px" height="20px" viewBox="0 0 50 50" class="hidden group-[[state=loading]]:block group-[[state=loaded]]:block" xmlns="http://www.w3.org/2000/svg">
            <path fill="currentColor" d="M25.251,6.461c-10.318,0-18.683,8.365-18.683,18.683h4.068c0-8.071,6.543-14.615,14.615-14.615V6.461z">
              <animateTransform attributeType="xml" attributeName="transform" type="rotate" from="0 25 25" to="360 25 25" dur="0.6s" repeatCount="indefinite"></animateTransform>
            </path>
          </svg>
        </button>
        <span process class="text-xs text-content-dimmed w-9 group-[[state=loading]]:hidden">00:00</span>
        <div class="h-10 grow" wave></div>
        <span duration class="text-xs text-content-dimmed w-9 group-[[state=loading]]:hidden">00:00</span>
      </x-wave>
    </div>
    <a href="${src}" target="_blank" rel="noreferrer" download class="flex size-10 items-center justify-center transition-[opacity,transform,color,background-color,border-color,box-shadow,visibility] text-content-dimmed hover:text-content" aria-label="${escape(__('Download'))}">
      <i class="text-2xl ti ti-download"></i>
    </a>
  </div>`;
}

function mediaHtml(type, url, data) {
  if (type === 'video') {
    return `<video src="${escape(url)}"${data.thumbnail_url ? ` poster="${escape(data.thumbnail_url)}"` : ''} controls playsinline preload="metadata" class="block h-auto w-full max-h-[32rem] rounded-xl border border-line-dimmed bg-line-dimmed"></video>`;
  }

  if (type === 'audio') {
    return wavePlayer(url);
  }

  // Sized by the image itself once its dimensions are known, as in the chat.
  const sized = Number(data.width) > 0 && Number(data.height) > 0;

  return `<div class="mx-auto overflow-hidden rounded-xl border border-line-dimmed bg-line-dimmed max-h-[32rem]"${sized ? ` style="aspect-ratio: ${Number(data.width)} / ${Number(data.height)}"` : ''}>
    <img src="${escape(url)}" alt="${escape(data.title)}" class="block w-full object-contain ${sized ? 'h-full' : 'h-auto max-h-[32rem]'}">
  </div>`;
}

/** A picture or a shot on its way, as the edit's media show one. */
function makingHtml() {
  return `<div class="flex h-40 flex-col items-center justify-center gap-2 rounded-xl border border-line-dimmed bg-line-dimmed text-content-dimmed">
    <i class="text-2xl ti ti-loader-2 animate-spin" aria-hidden="true"></i>
    <div class="text-sm">${escape(__('Being made…'))}</div>
  </div>`;
}

/** What stands in for a file that no longer loads: said quietly, never a broken image. */
export function assetUnavailableHtml(type = 'image') {
  const icon = { video: 'ti-video-off', audio: 'ti-music-off' }[type] || 'ti-photo-off';

  return `<div class="flex h-40 flex-col items-center justify-center gap-2 rounded-xl border border-line-dimmed bg-line-dimmed text-content-dimmed">
    <i class="text-3xl ti ${icon}" aria-hidden="true"></i>
    <div class="text-sm">${escape(__('Item unavailable'))}</div>
  </div>`;
}

/** Swaps the media of the cards under `root` for a quiet card when its file fails to load. */
export function watchAssetMedia(root) {
  const unavailable = (media) => {
    const frame = media.closest('.avata-presentation-asset__media');

    if (frame) {
      frame.innerHTML = assetUnavailableHtml(frame.closest('[data-asset-type]')?.dataset.assetType);
    }
  };

  root.querySelectorAll('.avata-presentation-asset__media :is(img, video)').forEach((media) => {
    media.addEventListener('error', () => unavailable(media), { once: true });
  });

  // The wave player says nothing when its file fails: a probe does.
  root.querySelectorAll('.avata-presentation-asset__media x-wave').forEach((wave) => {
    const probe = new Audio();
    probe.preload = 'metadata';
    probe.addEventListener('error', () => unavailable(wave), { once: true });
    probe.src = wave.getAttribute('src');
  });
}

/**
 * The card's markup. `editable` turns the title and caption into fields (the
 * caller listens to them through `[data-field]`); `footer` is markup put at
 * the bottom of the card, such as the public page's comment button.
 */
export function assetCardHtml(data = {}, { editable = false, footer = '', appLinks = false } = {}) {
  // Held back by the server (EditorAssetAccess): this reader may not see the item.
  if (data.asset_id === 'restricted') {
    return `<article class="avata-presentation-asset avata-presentation-asset--restricted box flex items-center gap-2 p-2 pe-4 text-content-dimmed" data-asset-type="restricted">
      <span class="flex size-10 shrink-0 items-center justify-center">
        <i class="text-2xl ti ti-lock" aria-hidden="true"></i>
      </span>
      <div class="text-sm">${escape(__('Item not shared with you'))}</div>
    </article>`;
  }

  const type = data.asset_type || 'asset';
  const url = data.preview_url || data.thumbnail_url || data.download_url || '';
  // Still being made from the page (e06): the place it will take, as in the edit's media.
  const making = ['image', 'video'].includes(type) && !url && Boolean(data.library_item_id);
  const isMedia = making || (['image', 'video', 'audio'].includes(type) && data.presentation_mode !== 'attachment' && url);
  // A link to another page (e19): named by the page itself, opened in the editor — in the app only.
  const page = type === 'document' && Boolean(data.library_item_id);
  const field = (name) => (editable && !(page && name === 'title') ? ` contenteditable="true" data-field="${name}"` : ` data-field="${name}"`);
  const title = escape(data.title || __('Asset'));
  const caption = escape(data.caption);
  const action = (href, icon, label) => `<a href="${escape(href)}"${href.startsWith('app/') ? '' : ' target="_blank" rel="noreferrer"'} class="flex size-8 shrink-0 items-center justify-center rounded-lg transition-colors hover:bg-intermediate hover:text-intermediate-content" title="${escape(label)}" aria-label="${escape(label)}">
        <i class="text-xl ti ${icon}"></i>
      </a>`;
  // In the page, the media's own gestures in a « … » menu, as on the chat's media card:
  // the Studio's Edit and Remix (e10), Animate into video (e07), Replace, and back to its Studio.
  const studio = data.library_item_id && { image: 'app/imagine/', video: 'app/video/' }[type];
  const ready = Boolean(url && data.library_item_id);
  const gestures = editable && !page ? [
    ready && type === 'image' && ['edit', 'ti-photo-ai', __('Edit')],
    // Points and remarks on the render, sent to the Studio as a retouch (e26).
    ready && ['image', 'video'].includes(type) && ['annotate', 'ti-pencil-pin', __('Annotate')],
    ready && ['image', 'video'].includes(type) && ['remix', 'ti-blend-mode', __('Remix')],
    ready && type === 'image' && ['animate', 'ti-video-plus', p__('button', 'Animate into video')],
    ready && ['audio', 'video'].includes(type) && ['isolate', 'ti-wave-sine', __('Isolate the voice')],
    ['replace', 'ti-replace', __('Replace')],
  ].filter(Boolean) : [];
  const menu = gestures.length ? `<div class="relative shrink-0" data-asset-menu>
      <button type="button" data-asset-menu-toggle class="flex size-8 items-center justify-center rounded-lg transition-colors hover:bg-intermediate hover:text-intermediate-content" title="${escape(__('More'))}" aria-label="${escape(__('More'))}">
        <i class="text-xl ti ti-dots"></i>
      </button>
      <ul class="menu" data-asset-menu-list>
        ${gestures.map(([key, icon, label]) => `<li><button type="button" class="menu-item w-full" data-asset-action="${key}"><i class="ti ${icon}"></i><span>${escape(label)}</span></button></li>`).join('')}
        ${studio ? `<li><a href="${escape(studio + data.library_item_id)}" class="menu-item w-full"><i class="ti ti-sparkles"></i><span>${escape(__('Open in the Studio'))}</span></a></li>` : ''}
      </ul>
    </div>` : '';
  // Its versions, one after the other (e10): the others stay in the Library.
  const versions = Array.isArray(data.versions) ? data.versions : [];
  const at = versions.indexOf(data.library_item_id);
  const step = (key, icon, label, disabled) => `<button type="button" data-asset-action="${key}" class="flex size-7 items-center justify-center rounded-lg transition-colors hover:bg-intermediate hover:text-intermediate-content disabled:opacity-40" title="${escape(label)}" aria-label="${escape(label)}"${disabled ? ' disabled' : ''}><i class="ti ${icon}"></i></button>`;
  const switcher = editable && versions.length > 1 && at >= 0
    ? `<div class="flex shrink-0 items-center text-xs tabular-nums text-content-dimmed">
        ${step('version-previous', 'ti-chevron-left', __('Previous version'), at === 0)}
        <span>${at + 1}/${versions.length}</span>
        ${step('version-next', 'ti-chevron-right', __('Next version'), at === versions.length - 1)}
      </div>`
    : '';
  const pageHref = page && appLinks ? `app/editor/${data.library_item_id}` : '';
  const open = switcher + menu + (url || pageHref ? action(url || pageHref, 'ti-arrow-up-right', __('Open')) : '');

  if (!isMedia) {
    return `<article class="avata-presentation-asset avata-presentation-asset--${escape(type)} avata-presentation-asset--attachment box flex items-center gap-2 p-2 pe-4" data-asset-type="${escape(type)}">
      <span class="flex size-10 shrink-0 items-center justify-center text-content-dimmed">
        <i class="text-2xl ti ${assetIcon(type)}" aria-hidden="true"></i>
      </span>
      <div class="flex min-w-0 grow flex-col gap-0.5">
        <div class="avata-presentation-asset__title text-sm font-bold break-words"${field('title')}>${title}</div>
        <div class="text-xs text-content-dimmed">${escape(assetTypeLabel(type))}</div>
        ${editable || caption ? `<div class="avata-presentation-asset__caption text-xs text-content-dimmed" data-placeholder="${escape(__('Add a caption'))}"${field('caption')}>${caption}</div>` : ''}
      </div>
      ${open}
      ${footer}
    </article>`;
  }

  return `<article class="avata-presentation-asset avata-presentation-asset--${escape(type)} avata-presentation-asset--media box w-full overflow-hidden p-0" data-asset-type="${escape(type)}">
    <div class="flex h-12 items-center gap-2 border-b border-line-dimmed px-4">
      <i class="shrink-0 text-lg ti ${assetIcon(type)} text-content-dimmed" aria-hidden="true"></i>
      <div class="avata-presentation-asset__title min-w-0 grow truncate text-sm font-bold"${field('title')}>${title}</div>
      ${open}
    </div>
    <div class="avata-presentation-asset__media p-4">${making ? makingHtml() : mediaHtml(type, url, data)}</div>
    ${editable || caption ? `<div class="avata-presentation-asset__caption border-t border-line-dimmed px-4 py-3 text-sm text-content-dimmed whitespace-pre-line" data-placeholder="${escape(__('Add a caption'))}"${field('caption')}>${caption}</div>` : ''}
    ${footer ? `<div class="border-t border-line-dimmed px-4 py-3">${footer}</div>` : ''}
  </article>`;
}
