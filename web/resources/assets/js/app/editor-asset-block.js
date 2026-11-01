'use strict';

import { Node } from '@tiptap/core';
import { __ } from '../base/translate';
import { assetCardHtml, watchAssetMedia } from './asset-card';

/**
 * The media block shared by the document editor and the Presenter: one card,
 * one Tiptap node, one shape of stored data. It holds an item of the Library
 * (image, video, sound) or of a work folder, with its title and caption.
 *
 * Also here: what turns an asset's text into native blocks (a document or a
 * transcription inserted as its content), shared by the two editors.
 */

export const LEGACY_TEXTUAL_ASSET_TYPES = new Set([
  'document',
  'note',
  'artifact',
  'task',
  'transcription',
  'code_document',
]);

export const MEDIA_ASSET_TYPES = new Set(['image', 'video', 'audio']);

export const LIST_STYLES = new Set(['ordered', 'unordered', 'checklist']);

export function uid(prefix = 'block') {
  return `${prefix}-${Math.random().toString(16).slice(2)}-${Date.now().toString(16)}`;
}

export function normalizeListStyle(style) {
  const value = String(style || '').trim();

  return LIST_STYLES.has(value) ? value : 'unordered';
}

export function firstString(...values) {
  const value = values.find((candidate) => candidate !== undefined && candidate !== null);
  return String(value === undefined || value === null ? '' : value);
}

export function firstNonEmptyString(...values) {
  const value = values.find((candidate) => (
    candidate !== undefined
    && candidate !== null
    && String(candidate).trim() !== ''
  ));

  return firstString(value);
}

export function escapeHtml(value) {
  const div = document.createElement('div');
  div.textContent = String(value || '');
  return div.innerHTML;
}

export function formatInlineText(value) {
  return escapeHtml(value)
    .replace(/\*\*([^*]+)\*\*/g, '<b>$1</b>')
    .replace(/__([^_]+)__/g, '<b>$1</b>')
    .replace(/(^|[^*])\*([^*]+)\*/g, '$1<i>$2</i>');
}

export function paragraphBlock(text) {
  return {
    type: 'paragraph',
    data: {
      text: formatInlineText(text).replace(/\n/g, '<br>'),
    },
  };
}

export function headerBlock(text, level = 2) {
  return {
    type: 'header',
    data: {
      text: formatInlineText(text),
      level: Math.min(3, Math.max(1, Number(level || 2))),
    },
  };
}

export function listBlock(items, style = 'unordered') {
  return {
    type: 'list',
    data: {
      style: normalizeListStyle(style),
      meta: {},
      items: items.map((item) => ({
        content: formatInlineText(item),
        meta: {},
        items: [],
      })),
    },
  };
}

export function quoteBlock(text) {
  return {
    type: 'quote',
    data: {
      text: formatInlineText(text).replace(/\n/g, '<br>'),
      caption: '',
      alignment: 'left',
    },
  };
}

export function markdownLikeTextToEditorBlocks(text, options = {}) {
  const normalized = firstString(text).replace(/\r\n?/g, '\n').trim();
  if (!normalized) {
    return [];
  }

  const blocks = [];
  const paragraphLines = [];
  const quoteLines = [];
  let listItems = [];
  let listStyle = null;
  const headingOffset = Number(options.headingOffset || 0);

  const flushParagraph = () => {
    const value = paragraphLines.join('\n').trim();
    paragraphLines.length = 0;

    if (value) {
      blocks.push(paragraphBlock(value));
    }
  };

  const flushList = () => {
    if (listItems.length > 0) {
      blocks.push(listBlock(listItems, listStyle || 'unordered'));
    }

    listItems = [];
    listStyle = null;
  };

  const flushQuote = () => {
    const value = quoteLines.join('\n').trim();
    quoteLines.length = 0;

    if (value) {
      blocks.push(quoteBlock(value));
    }
  };

  normalized
    .split('\n')
    .forEach((line) => {
      const trimmed = line.trim();

      if (!trimmed) {
        flushParagraph();
        flushList();
        flushQuote();
        return;
      }

      const header = trimmed.match(/^(#{1,3})\s+(.+)$/);
      if (header) {
        flushParagraph();
        flushList();
        flushQuote();
        blocks.push(headerBlock(header[2], header[1].length + headingOffset));
        return;
      }

      const bullet = trimmed.match(/^[-*+]\s+(.+)$/);
      if (bullet) {
        flushParagraph();
        flushQuote();

        if (listStyle && listStyle !== 'unordered') {
          flushList();
        }

        listStyle = 'unordered';
        listItems.push(bullet[1]);
        return;
      }

      const ordered = trimmed.match(/^\d+[.)]\s+(.+)$/);
      if (ordered) {
        flushParagraph();
        flushQuote();

        if (listStyle && listStyle !== 'ordered') {
          flushList();
        }

        listStyle = 'ordered';
        listItems.push(ordered[1]);
        return;
      }

      const quote = trimmed.match(/^>\s?(.+)$/);
      if (quote) {
        flushParagraph();
        flushList();
        quoteLines.push(quote[1]);
        return;
      }

      flushList();
      flushQuote();
      paragraphLines.push(trimmed);
    });

  flushParagraph();
  flushList();
  flushQuote();

  return blocks;
}

export function editorHtmlToMarkdownLikeText(value) {
  const html = firstString(value);
  if (!html.includes('<')) {
    return html;
  }

  const wrapper = document.createElement('div');
  wrapper.innerHTML = html.replace(/<br\s*\/?>/gi, '\n');

  const serialize = (node) => {
    if (node.nodeType === 3) {
      return node.textContent || '';
    }

    if (node.nodeType !== 1) {
      return '';
    }

    const tag = node.tagName.toLowerCase();
    const children = Array.from(node.childNodes).map(serialize).join('');

    if (tag === 'br') {
      return '\n';
    }

    if (tag === 'strong' || tag === 'b') {
      return `**${children}**`;
    }

    if (tag === 'em' || tag === 'i') {
      return `*${children}*`;
    }

    if (/^h[1-3]$/.test(tag)) {
      return `${'#'.repeat(Number(tag.slice(1)))} ${children}\n\n`;
    }

    if (tag === 'p' || tag === 'div' || tag === 'section' || tag === 'article') {
      return `${children}\n\n`;
    }

    if (tag === 'blockquote') {
      return `${children.split('\n').filter(Boolean).map((line) => `> ${line}`).join('\n')}\n\n`;
    }

    if (tag === 'li') {
      return `- ${children}\n`;
    }

    if (tag === 'ul' || tag === 'ol') {
      return `${children}\n`;
    }

    return children;
  };

  return Array.from(wrapper.childNodes).map(serialize).join('').replace(/\n{3,}/g, '\n\n');
}

export function assetText(asset = {}) {
  const text = firstNonEmptyString(
    asset.metadata?.text,
    asset.metadata?.excerpt,
    asset.description
  ).trim();

  return text.includes('<') ? editorHtmlToMarkdownLikeText(text).trim() : text;
}

export function assetPresentationMode(asset = {}) {
  const type = asset.type || asset.asset_type || asset.snapshot?.media_type || '';
  const explicitMode = firstString(
    asset.presentation_mode,
    asset.snapshot?.presentation_mode,
    asset.metadata?.presentation_mode
  ).trim();

  if (['native_text', 'media', 'attachment'].includes(explicitMode)) {
    return explicitMode;
  }

  if (LEGACY_TEXTUAL_ASSET_TYPES.has(type)) {
    return 'native_text';
  }

  return MEDIA_ASSET_TYPES.has(type) ? 'media' : 'attachment';
}

export function nativeBlocksForAsset(asset = {}) {
  if (assetPresentationMode(asset) !== 'native_text') {
    return [];
  }

  const blocks = [];
  const title = firstString(asset.title).trim();
  const text = assetText(asset);

  if (title) {
    blocks.push(headerBlock(title, 2));
  }

  blocks.push(...markdownLikeTextToEditorBlocks(text, {
    headingOffset: title ? 1 : 0,
  }));

  if (blocks.length === 1 && firstString(asset.description).trim()) {
    blocks.push(paragraphBlock(asset.description));
  }

  return blocks;
}

export function assetBlockData(asset = {}) {
  const fileId = asset.file_id || asset.metadata?.file_id || '';
  const coverFileId = asset.cover_file_id || asset.metadata?.cover_file_id || '';
  const text = assetText(asset);
  const metadata = {
    ...(asset.metadata || {}),
    file_id: fileId,
    cover_file_id: coverFileId,
    text,
  };

  return {
    block_id: uid('asset'),
    asset_id: asset.id || '',
    asset_type: asset.type || 'asset',
    presentation_mode: assetPresentationMode(asset),
    layout: asset.type === 'image' ? 'image-feature' : 'card',
    title: asset.title || __('Asset'),
    caption: asset.description || '',
    thumbnail_url: asset.thumbnail_url || '',
    preview_url: asset.preview_url || '',
    file_id: fileId,
    cover_file_id: coverFileId,
    width: asset.width || asset.metadata?.width || null,
    height: asset.height || asset.metadata?.height || null,
    source: asset.source || '',
    snapshot: {
      title: asset.title || '',
      description: asset.description || '',
      file_id: fileId,
      cover_file_id: coverFileId,
      width: asset.width || asset.metadata?.width || null,
      height: asset.height || asset.metadata?.height || null,
      media_type: asset.type || 'asset',
      presentation_mode: assetPresentationMode(asset),
      metadata,
      text,
    },
  };
}

class AvataworkAssetBlock {
  constructor({ data, editable = true, onChange = null }) {
    this.editable = editable;
    this.onChange = onChange;
    this.data = {
      // What the card does not show (library_item_id…) stays with the block.
      ...(data || {}),
      block_id: data?.block_id || uid('asset'),
      asset_id: data?.asset_id || '',
      asset_type: data?.asset_type || 'asset',
      presentation_mode: assetPresentationMode(data || {}),
      layout: data?.layout || 'card',
      title: data?.title || __('Asset'),
      caption: data?.caption || '',
      thumbnail_url: data?.thumbnail_url || '',
      preview_url: data?.preview_url || '',
      file_id: data?.file_id || data?.snapshot?.file_id || data?.snapshot?.metadata?.file_id || '',
      cover_file_id: data?.cover_file_id || data?.snapshot?.cover_file_id || data?.snapshot?.metadata?.cover_file_id || '',
      width: data?.width || data?.snapshot?.width || data?.snapshot?.metadata?.width || null,
      height: data?.height || data?.snapshot?.height || data?.snapshot?.metadata?.height || null,
      source: data?.source || '',
      snapshot: data?.snapshot || {},
    };
  }

  render() {
    const template = document.createElement('template');
    template.innerHTML = assetCardHtml(this.data, { editable: this.editable, appLinks: true });
    const root = template.content.firstElementChild;
    root.dataset.presentationBlockId = this.data.block_id;
    // Dragged onto the video box, an image of the page becomes a frame (e07).
    if (this.data.library_item_id) {
      root.dataset.libraryItemId = this.data.library_item_id;
    }

    ['title', 'caption'].forEach((field) => {
      root.querySelector(`[data-field="${field}"]`)?.addEventListener('input', (event) => {
        this.data = { ...this.data, [field]: event.target.textContent || '' };
        this.onChange?.(this.data);
      });
    });

    // A file that no longer loads (deleted, moved, not shared): a quiet card,
    // never a broken image.
    watchAssetMedia(root);

    // The card's « … » menu (a V5 menu), closed by the next click anywhere.
    const list = root.querySelector('[data-asset-menu-list]');
    root.querySelector('[data-asset-menu-toggle]')?.addEventListener('click', (event) => {
      event.stopPropagation();
      const open = !list.hasAttribute('data-open');
      list.toggleAttribute('data-open', open);
      if (open) {
        document.addEventListener('click', () => list.removeAttribute('data-open'), { once: true });
      }
    });

    // Its gestures (Edit, Remix, Animate into video, Replace) are the page's to run.
    root.querySelectorAll('[data-asset-action]').forEach((button) => {
      button.addEventListener('click', () => {
        list?.removeAttribute('data-open');
        root.dispatchEvent(new CustomEvent('avata-asset-action', {
          bubbles: true,
          detail: { action: button.dataset.assetAction, data: this.data },
        }));
      });
    });

    this.root = root;
    return root;
  }

  /** The document changed under the card (an undo): show what it now says. */
  sync(data = {}) {
    this.data = { ...this.data, ...data };

    ['title', 'caption'].forEach((field) => {
      const element = this.root?.querySelector(`[data-field="${field}"]`);

      if (element && element.textContent !== String(this.data[field] || '')) {
        element.textContent = this.data[field] || '';
      }
    });
  }
}

/**
 * The asset card in the document: one block that holds the asset's data. Its
 * title and caption are edited in the card, and written back to the block.
 */
export const AssetNode = Node.create({
  name: 'avataworkAsset',
  group: 'block',
  atom: true,
  draggable: true,

  addAttributes() {
    return {
      data: {
        default: {},
        parseHTML: (element) => {
          try {
            return JSON.parse(element.getAttribute('data-asset') || '{}');
          } catch {
            return {};
          }
        },
        renderHTML: (attributes) => ({ 'data-asset': JSON.stringify(attributes.data || {}) }),
      },
    };
  },

  parseHTML() {
    return [{ tag: 'div[data-asset]' }];
  },

  renderHTML({ HTMLAttributes }) {
    return ['div', HTMLAttributes];
  },

  addNodeView() {
    return ({ node, getPos, editor }) => {
      const block = new AvataworkAssetBlock({
        data: node.attrs.data,
        editable: editor.isEditable,
        onChange: (data) => {
          const pos = getPos();

          if (typeof pos === 'number') {
            editor.view.dispatch(editor.state.tr.setNodeAttribute(pos, 'data', data));
          }
        },
      });
      const dom = block.render();

      return {
        dom,
        // Typing and clicking in the card's own fields is the card's business.
        stopEvent: (event) => Boolean(event.target?.closest?.('[data-field], a, button, video, x-wave')),
        ignoreMutation: () => true,
        update: (updated) => {
          // Another item, its file just made (e06) or another version (e10): the card is drawn again.
          const media = data => `${data?.preview_url || ''}|${data?.thumbnail_url || ''}|${(data?.versions || []).join()}`;
          if (
            updated.type !== node.type
            || (updated.attrs.data?.asset_id || '') !== block.data.asset_id
            || media(updated.attrs.data) !== media(block.data)
          ) {
            return false;
          }

          block.sync(updated.attrs.data);
          return true;
        },
      };
    };
  },
});

export const ASSET_BLOCK = {
  nodeName: AssetNode.name,
  toHtml: (block, id) => (
    `<div${id} data-asset="${escapeHtml(JSON.stringify(block.data || {})).replace(/"/g, '&quot;')}"></div>`
  ),
  fromNode: (node) => ({ ...node.attrs.data, block_id: node.attrs.data?.block_id || node.attrs.blockId }),
};

const STORED_TEXT = {
  block_id: 100, asset_id: 200, library_item_id: 64, asset_type: 40, presentation_mode: 20, layout: 40,
  title: 500, caption: 4000, file_id: 64, cover_file_id: 64, source: 60,
};

/** A link a card may load or open: the web, or a path of this application. */
export function safeAssetUrl(value) {
  const url = String(value || '').trim();

  return url.length <= 2048 && (/^https?:\/\//i.test(url) || /^\/(?!\/)/.test(url)) ? url : '';
}

/**
 * What a document keeps of a media block: the fields the card shows, nothing
 * else (the Presenter's snapshot stays in presentations). The server keeps the
 * same list (EditorBlockNormalizer), so what is sent comes back unchanged.
 * Null when there is nothing to show.
 */
export function assetStoredData(data = {}) {
  const stored = {};

  Object.entries(STORED_TEXT).forEach(([key, max]) => {
    const value = String(data?.[key] ?? '').slice(0, max);
    if (value !== '') {
      stored[key] = value;
    }
  });
  ['thumbnail_url', 'preview_url'].forEach((key) => {
    const url = safeAssetUrl(data?.[key]);
    if (url) {
      stored[key] = url;
    }
  });
  ['width', 'height'].forEach((key) => {
    const size = Number(data?.[key]);
    if (Number.isInteger(size) && size > 0) {
      stored[key] = size;
    }
  });
  // The items this block has shown (an edit, a voice isolated): ids only, at most twelve (e10).
  const versions = [...new Set((Array.isArray(data?.versions) ? data.versions : [])
    .map(String)
    .filter(id => /^[0-9a-f-]{36}$/i.test(id)))].slice(-12);
  if (versions.length > 1) {
    stored.versions = versions;
  }

  return stored.asset_id || stored.preview_url || stored.thumbnail_url ? stored : null;
}

/** The block in Markdown: an image shows, anything else is a link to its file. */
export function assetMarkdown(data = {}) {
  const title = String(data.title || '').replace(/[[\]]/g, '').trim() || __('Asset');
  const url = safeAssetUrl(data.preview_url || data.thumbnail_url);

  if (!url) {
    return title;
  }

  return data.asset_type === 'image' ? `![${title}](${url})` : `[${title}](${url})`;
}
