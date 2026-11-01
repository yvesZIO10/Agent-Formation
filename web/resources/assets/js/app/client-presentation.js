'use strict';

import Alpine from 'alpinejs';
import { EventSourceParserStream } from 'eventsource-parser/stream';
import '../../css/editor.css';
import '../../css/annotations.css';
import api from './api';
import { BlockEditor } from './block-editor';
import {
  uid,
  normalizeListStyle,
  firstString,
  markdownLikeTextToEditorBlocks,
  editorHtmlToMarkdownLikeText,
  nativeBlocksForAsset,
  assetBlockData,
  AssetNode,
  ASSET_BLOCK,
} from './editor-asset-block';
import { inlineAiStreamDelta, normalizeInlineAiOutput } from './editor-inline-ai';
import { toast } from '../base/toast';
import { __ } from '../base/translate';
import { giveStudioAnnotations } from './studio-handoff.js';

const AUTOSAVE_DELAY = 900;

function plainObject(value) {
  return value && typeof value === 'object' && !Array.isArray(value) ? value : {};
}

function hasMarkdownBlockMarkers(value) {
  return editorHtmlToMarkdownLikeText(value)
    .split(/\r?\n/)
    .some((line) => /^(#{1,3}|[-*+]|\d+[.)]|>)\s+\S/.test(line.trim()));
}

function expandMarkdownParagraphBlock(block = {}) {
  if (block.type !== 'paragraph' || !hasMarkdownBlockMarkers(block.data?.text)) {
    return [block];
  }

  const blocks = markdownLikeTextToEditorBlocks(editorHtmlToMarkdownLikeText(block.data.text), {
    headingOffset: 1,
  });

  return blocks.length > 0 ? blocks : [block];
}

function expandNativeAssetBlock(block = {}) {
  if (block.type !== 'avataworkAsset') {
    return [block];
  }

  const data = block.data || {};
  const snapshot = data.snapshot || {};
  const asset = {
    id: data.asset_id || '',
    type: data.asset_type || snapshot.media_type || 'asset',
    presentation_mode: data.presentation_mode || snapshot.presentation_mode || '',
    title: data.title || snapshot.title || '',
    description: data.caption || snapshot.description || '',
    source: data.source || '',
    metadata: snapshot.metadata || {},
    snapshot,
  };

  const nativeBlocks = nativeBlocksForAsset(asset);
  return nativeBlocks.length > 0 ? nativeBlocks : [block];
}

function cleanEditorValue(value = {}) {
  const blocks = Array.isArray(value.blocks) ? value.blocks : [];

  return {
    time: Number(value.time || Date.now()),
    blocks: blocks
      .map((block) => normalizeEditorBlock(block))
      .filter(Boolean)
      .flatMap((block) => expandNativeAssetBlock(block))
      .flatMap((block) => expandMarkdownParagraphBlock(block)),
    version: String(value.version || '2.0.0'),
  };
}

/** A template's grey line, kept on its empty paragraph or heading. */
function hintOf(data = {}) {
  return typeof data.hint === 'string' && data.hint.trim() ? { hint: data.hint } : {};
}

/** A paragraph with nothing written in it, a template's grey hint or not. */
function isEmptyLine(node) {
  return node.type.name === 'paragraph' && node.content.size === 0;
}

function normalizeEditorBlock(block = {}) {
  const data = block.data || {};
  const id = block.id || data?.block_id || uid(block.type || 'block');

  if (block.type === 'paragraph') {
    return {
      ...block,
      id,
      data: {
        text: firstString(data.text, data.content),
        ...hintOf(data),
      },
    };
  }

  if (block.type === 'header') {
    return {
      ...block,
      id,
      data: {
        text: firstString(data.text, data.content),
        level: Number(data.level || 2),
        ...hintOf(data),
      },
    };
  }

  if (block.type === 'quote') {
    return {
      ...block,
      id,
      data: {
        text: firstString(data.text, data.content),
        caption: firstString(data.caption),
        alignment: data.alignment || 'left',
      },
    };
  }

  if (block.type === 'checklist') {
    const items = normalizeListItems(data.items || [], 'checklist');
    if (items.length === 0) {
      return null;
    }

    return {
      ...block,
      type: 'list',
      id,
      data: {
        style: 'checklist',
        meta: {},
        items,
      },
    };
  }

  if (block.type === 'list') {
    const style = normalizeListStyle(data.style);
    const items = normalizeListItems(data.items || [], style);
    if (items.length === 0) {
      return null;
    }

    return {
      ...block,
      id,
      data: {
        style,
        meta: normalizeListMeta(data.meta, style),
        items,
      },
    };
  }

  return {
    ...block,
    id,
    data,
  };
}

function normalizeListItems(items = [], style = 'unordered') {
  if (!Array.isArray(items)) {
    return [];
  }

  return items.map((item) => {
    if (typeof item === 'string') {
      return {
        content: item,
        meta: normalizeListItemMeta({}, style),
        items: [],
      };
    }

    if (item && typeof item === 'object') {
      const meta = plainObject(item.meta);

      return {
        content: firstString(item.content, item.text),
        meta: normalizeListItemMeta({ ...item, meta }, style),
        items: normalizeListItems(item.items || [], style),
      };
    }

    return {
      content: String(item || ''),
      meta: normalizeListItemMeta({}, style),
      items: [],
    };
  }).filter((item) => item.content.trim() || item.items.length > 0);
}

function normalizeListMeta(meta = {}, style = 'unordered') {
  const normalized = plainObject(meta);

  if (style === 'ordered') {
    return {
      start: Number.isFinite(Number(normalized.start)) ? Math.max(1, Number(normalized.start)) : 1,
      counterType: typeof normalized.counterType === 'string' && normalized.counterType.trim()
        ? normalized.counterType.trim()
        : 'numeric',
    };
  }

  return { ...normalized };
}

function normalizeListItemMeta(item = {}, style = 'unordered') {
  const meta = plainObject(item.meta);
  const normalized = Object.keys(meta).length > 0 ? { ...meta } : {};

  if (style === 'checklist') {
    normalized.checked = Boolean(item.checked ?? meta.checked);
  }

  return normalized;
}

function dateFromTimestamp(timestamp) {
  if (!timestamp) {
    return '';
  }

  const date = new Date(Number(timestamp) * 1000);
  if (Number.isNaN(date.getTime())) {
    return '';
  }

  return date.toISOString().slice(0, 10);
}

function parseDownloadFilename(response, fallback = 'presentation-client') {
  const disposition = response.headers.get('Content-Disposition') || '';
  const utf8Match = disposition.match(/filename\*=UTF-8''([^;]+)/i);
  if (utf8Match?.[1]) {
    try {
      return decodeURIComponent(utf8Match[1]);
    } catch {
      return utf8Match[1];
    }
  }

  const asciiMatch = disposition.match(/filename="([^"]+)"/i);
  return asciiMatch?.[1] || fallback;
}

function downloadBlob(blob, filename) {
  const url = URL.createObjectURL(blob);
  const anchor = document.createElement('a');
  anchor.href = url;
  anchor.download = filename;
  document.body.append(anchor);
  anchor.click();
  anchor.remove();
  URL.revokeObjectURL(url);
}

export function clientPresentationView() {
  Alpine.data('clientPresentationView', (initialPresentation = {}) => ({
    presentation: initialPresentation,
    title: initialPresentation.title || '',
    assets: [],
    templates: [],
    comments: initialPresentation.comments || [],
    recipients: initialPresentation.recipients || [],
    assetQuery: '',
    assetsLoading: false,
    templatesLoading: false,
    isLoading: false,
    isSaving: false,
    isPublishing: false,
    isSending: false,
    isApplyingTemplate: false,
    commentDraft: '',
    editingCommentId: null,
    editingCommentDraft: '',
    pendingComment: null,
    isDeletingComment: false,
    saveLabel: __('Saved'),
    saveTimer: null,
    // Changes not written yet.
    dirty: false,
    historyTick: 0,
    // The block the caret was last in: where an asset from the picker goes.
    caretBlock: null,
    keydownHandler: null,
    editor: null,
    // "/ Ask AI": the request, its draft shown in place, the block it goes in.
    aiWriter: { open: false, prompt: '', status: 'idle', markdown: '', blockId: null, top: 0, left: 0 },
    aiWriterAbort: null,
    aiWriterElement: null,
    share: {
      contact_id: '',
      name: '',
      email: '',
      expires_at: '',
      password_enabled: false,
      password: '',
      branding_title: '',
      branding_note: '',
    },

    get canUndo() {
      // Read so the head bar looks again after every edit.
      void this.historyTick;
      return this.can('edit') && Boolean(this.editor?.canUndo());
    },

    get canRedo() {
      void this.historyTick;
      return this.can('edit') && Boolean(this.editor?.canRedo());
    },

    can(capability) {
      return this.presentation?.access?.capabilities?.[capability] !== false;
    },

    init() {
      this.syncShareOptions();
      this.loadAssets();
      this.loadTemplates();
      this.$nextTick(() => this.initEditor());
      this.keydownHandler = (event) => this.handleKeydown(event);
      window.addEventListener('keydown', this.keydownHandler);
      window.addEventListener('pagehide', () => this.saveNow());
    },

    destroy() {
      clearTimeout(this.saveTimer);
      if (this.keydownHandler) {
        window.removeEventListener('keydown', this.keydownHandler);
      }
    },

    get filteredAssets() {
      const query = this.assetQuery.trim().toLowerCase();
      const presentableAssets = this.assets;

      if (!query) {
        return presentableAssets;
      }

      return presentableAssets.filter((asset) => [
        asset.title,
        asset.description,
        asset.type,
      ].some((value) => String(value || '').toLowerCase().includes(query)));
    },

    get contactsWithEmail() {
      return this.assets
        .filter((asset) => asset.source === 'client_contact' && asset.metadata?.email)
        .map((asset) => ({
          id: asset.metadata.contact_id,
          name: asset.title,
          email: asset.metadata.email,
        }));
    },

    get analytics() {
      return this.presentation.analytics || {};
    },

    get history() {
      return this.presentation.history?.published_versions || [];
    },

    historyVersionIsRestorable(version) {
      return Array.isArray(version?.content?.blocks);
    },

    get openComments() {
      return this.comments.filter((comment) => comment.status === 'open').length;
    },

    /**
     * The render a client placed points on (e26), from the presentation's block: a video opened at the
     * first point's second, so the pins sit on the frame the client saw.
     */
    annotatedMedia(comment) {
      if (!comment?.annotations?.length || !['image', 'video'].includes(comment.asset_type)) {
        return null;
      }
      const block = (this.presentation.content?.blocks || [])
        .find((candidate) => [candidate.id, candidate.data?.block_id].includes(comment.block_id));
      const data = block?.data || {};
      const url = data.preview_url || data.thumbnail_url || data.download_url || '';
      if (!url) {
        return null;
      }
      const at = comment.annotations[0]?.t;
      return comment.asset_type === 'video'
        ? { type: 'video', url: at != null ? `${url}#t=${at}` : url }
        : { type: 'image', url, libraryId: data.library_item_id || null };
    },

    /** The client's points on an image, to the Image studio: its retouch opens with them painted and said (e26). */
    retouchInStudio(comment) {
      const media = this.annotatedMedia(comment);
      if (media?.type !== 'image' || !media.libraryId) {
        return;
      }
      giveStudioAnnotations(media.libraryId, comment.annotations.map(({ x, y, text }) => ({ x, y, text })));
      window.location.href = `/app/imagine/${media.libraryId}`;
    },

    syncShareOptions() {
      const options = this.presentation.share_options || {};
      this.share.expires_at = dateFromTimestamp(this.presentation.expires_at);
      this.share.password_enabled = Boolean(options.password_enabled);
      this.share.password = '';
      this.share.branding_title = options.branding_title || '';
      this.share.branding_note = options.branding_note || '';
    },

    initEditor() {
      if (this.editor) {
        return;
      }

      const holder = this.$refs.editorHolder;
      if (!holder) {
        window.setTimeout(() => this.initEditor(), 0);
        return;
      }

      try {
        this.editor = new BlockEditor({
          holder,
          readOnly: !this.can('edit'),
          data: cleanEditorValue(this.presentation.content || {}),
          placeholder: __('Type / to insert a block'),
          customBlocks: { avataworkAsset: ASSET_BLOCK },
          extensions: [AssetNode],
          commands: this.presentationCommands(),
          // What the page sent to the client can show: text, headings,
          // lists, quotes and asset cards.
          without: ['codeBlock', 'horizontalRule', 'taskList', 'table', 'link', 'strike'],
          onChange: () => {
            if (this.can('edit')) {
              this.queueSave();
            }
          },
          onTransaction: ({ docChanged, selectionChanged }) => {
            if (docChanged) {
              this.historyTick += 1;
            }

            if ((docChanged || selectionChanged) && this.editor?.hasFocus()) {
              this.caretBlock = this.editor.currentBlockIndex();
            }
          },
        });
      } catch (error) {
        console.error(error);
        this.saveLabel = __('Loading error');
      }
    },

    /** Swap the whole content, as one step that undo takes back. */
    replaceEditorContent(value) {
      if (!this.editor) {
        return;
      }

      this.editor.replaceBlocks(
        0,
        this.editor.blocks.getBlocksCount() - 1,
        cleanEditorValue(value || {}).blocks
      );
    },

    undo() {
      if (this.can('edit')) {
        this.editor?.undo();
      }
    },

    redo() {
      if (this.can('edit')) {
        this.editor?.redo();
      }
    },

    handleKeydown(event) {
      if (!this.$el?.contains(event.target) || event.altKey || !(event.ctrlKey || event.metaKey)) {
        return;
      }

      if (this.isEditableTarget(event.target)) {
        return;
      }

      const key = String(event.key || '').toLowerCase();
      if (key === 'z' && event.shiftKey) {
        event.preventDefault();
        this.redo();
      } else if (key === 'z') {
        event.preventDefault();
        this.undo();
      } else if (key === 'y') {
        event.preventDefault();
        this.redo();
      }
    },

    isEditableTarget(target) {
      return Boolean(target?.closest?.('input, textarea, select, [contenteditable="true"]'));
    },

    async loadPresentation() {
      this.isLoading = true;
      try {
        const response = await api.get(`/presentations/${this.presentation.id}`);
        this.setPresentation(response.data);
      } finally {
        this.isLoading = false;
      }
    },

    async loadAssets() {
      this.assetsLoading = true;
      try {
        const response = await api.get(`/presentations/${this.presentation.id}/assets`);
        this.assets = response.data.data || [];
      } finally {
        this.assetsLoading = false;
      }
    },

    async loadTemplates() {
      this.templatesLoading = true;
      try {
        const response = await api.get('/presentations/templates');
        this.templates = response.data.data || [];
      } finally {
        this.templatesLoading = false;
      }
    },

    setPresentation(data) {
      this.presentation = data;
      this.title = data.title || this.title;
      this.comments = data.comments || [];
      this.recipients = data.recipients || [];
      this.syncShareOptions();
    },

    dragAsset(event, asset) {
      event.dataTransfer.effectAllowed = 'copy';
      event.dataTransfer.setData('application/json', JSON.stringify(asset));
    },

    dropAsset(event) {
      const raw = event.dataTransfer.getData('application/json');
      if (!raw) {
        return;
      }

      try {
        this.insertAsset(JSON.parse(raw));
      } catch {
        // Ignore invalid drag payloads.
      }
    },

    insertAsset(asset) {
      if (!this.editor || !this.can('edit')) {
        return;
      }

      const nativeBlocks = nativeBlocksForAsset(asset);
      const blocks = nativeBlocks.length > 0 ? nativeBlocks : [{ type: 'avataworkAsset', data: assetBlockData(asset) }];
      const count = this.editor.blocks.getBlocksCount();
      const current = this.caretBlock === null ? null : this.editor.blockAt(this.caretBlock);

      // On an empty line (the "/" line, a template's "drop it here"), the
      // asset takes its place; under the block the person was in otherwise.
      if (current && isEmptyLine(current.node)) {
        this.editor.replaceBlocks(this.caretBlock, this.caretBlock, blocks, { focus: true });
        return;
      }

      this.editor.insertBlocks(
        this.caretBlock === null ? count : Math.min(this.caretBlock + 1, count),
        blocks,
        { focus: true }
      );
    },

    /** The "/" menu's own entries: what the folder holds, and the AI. */
    presentationCommands() {
      return [{
        id: 'asset',
        icon: 'ti-photo',
        label: __('Folder asset'),
        contexts: ['slash'],
        emptyLabel: __('No assets available.'),
        run: () => this.assets.map((asset) => ({
          icon: this.assetIcon(asset),
          label: asset.title,
          run: () => this.insertAsset(asset),
        })),
      }, {
        id: 'ask_ai',
        icon: 'ti-sparkles',
        label: __('Ask AI'),
        contexts: ['slash'],
        run: ({ blockIndex, rect }) => this.openAiWriter(blockIndex, rect),
      }];
    },

    openAiWriter(blockIndex, rect) {
      this.closeAiWriter();
      this.aiWriter = {
        open: true,
        prompt: '',
        status: 'idle',
        markdown: '',
        blockId: this.editor.blockId(blockIndex),
        top: 0,
        left: 0,
      };
      this.placeAiWriter(rect);
      // After the editor's own focus, which Tiptap gives on the next frame.
      this.$nextTick(() => window.requestAnimationFrame(() => this.$refs.aiWriterPrompt?.focus()));
    },

    /** Under the line (then under the draft), in the text's own frame so it scrolls with it. */
    placeAiWriter(rect) {
      const frame = this.$refs.editorHolder?.parentElement?.getBoundingClientRect();
      if (!rect || !frame) {
        return;
      }

      this.aiWriter.top = Math.round(rect.bottom - frame.top + 8);
      this.aiWriter.left = Math.round(Math.max(0, Math.min(rect.left - frame.left, frame.width - 432)));
    },

    aiWriterTarget() {
      const index = this.editor?.blockIndexById(this.aiWriter.blockId) ?? -1;
      return index >= 0 ? this.editor.blockAt(index) : null;
    },

    renderAiWriterDraft() {
      const block = this.aiWriterTarget();
      const blocks = markdownLikeTextToEditorBlocks(this.aiWriter.markdown);

      if (!block || blocks.length === 0) {
        this.editor?.setOverlay('ai-draft', null);
        return;
      }

      // The draft stands where the text will go: in place of an empty line,
      // under the block otherwise. One element for the whole stream: the
      // editor keeps the widget it already shows under the same key.
      const empty = isEmptyLine(block.node);
      const element = this.aiWriterElement
        || (this.aiWriterElement = Object.assign(document.createElement('div'), { className: 'avata-editor-ai-draft is-block' }));
      element.replaceChildren(this.editor.renderBlocks(blocks));
      this.editor.setOverlay('ai-draft', [
        ...(empty ? [{ node: block.pos, class: 'avata-editor-ai-replaced' }] : []),
        { widget: empty ? block.pos : block.pos + block.node.nodeSize, dom: element, side: empty ? -1 : 1, key: 'ai-writer' },
      ]);
      this.$nextTick(() => this.placeAiWriter(element.getBoundingClientRect()));
    },

    async runAiWriter() {
      const instruction = this.aiWriter.prompt.trim();
      const block = this.aiWriterTarget();

      if (!instruction || !block || this.aiWriter.status === 'generating') {
        return;
      }

      this.aiWriterAbort?.abort();
      this.aiWriterAbort = new AbortController();
      this.aiWriter.status = 'generating';
      this.aiWriter.markdown = '';
      this.editor.setOverlay('ai-draft', null);
      let raw = '';

      try {
        const response = await api.post(`/presentations/${this.presentation.id}/inline-ai`, {
          instruction,
          block_markdown: editorHtmlToMarkdownLikeText(this.editor.toBlock(block.node)?.data?.text || ''),
        }, { signal: this.aiWriterAbort.signal });
        const reader = response.body
          .pipeThrough(new TextDecoderStream())
          .pipeThrough(new EventSourceParserStream())
          .getReader();

        while (true) {
          const { value, done } = await reader.read();
          if (done) {
            break;
          }

          if (value.event === 'error') {
            throw new Error(value.data || __('Generation failed.'));
          }

          const delta = inlineAiStreamDelta(value.event, value.data);
          if (delta) {
            raw += delta;
            this.aiWriter.markdown = normalizeInlineAiOutput(raw);
            this.renderAiWriterDraft();
          }
        }

        this.aiWriter.status = this.aiWriter.markdown.trim() ? 'done' : 'error';
      } catch (error) {
        if (error?.name !== 'AbortError') {
          console.error(error);
          this.aiWriter.status = 'error';
        }
      }
    },

    /** The draft into the presentation, as one step undo takes back. */
    insertAiWriterDraft() {
      const block = this.aiWriterTarget();
      const blocks = markdownLikeTextToEditorBlocks(this.aiWriter.markdown);
      this.editor.setOverlay('ai-draft', null);

      if (block && blocks.length > 0) {
        if (isEmptyLine(block.node)) {
          this.editor.replaceBlocks(block.index, block.index, blocks, { focus: true });
        } else {
          this.editor.insertBlocks(block.index + 1, blocks, { focus: true });
        }
      }

      this.aiWriter.open = false;
      this.aiWriter.status = 'idle';
    },

    closeAiWriter() {
      this.aiWriterAbort?.abort();
      this.aiWriterAbort = null;
      this.editor?.setOverlay('ai-draft', null);

      if (this.aiWriter.open) {
        this.aiWriter.open = false;
        this.aiWriter.status = 'idle';
        this.editor?.tiptap.commands.focus();
      }
    },

    /**
     * The page the client will see, in a new tab, with what is written now:
     * nothing is published or sent. The tab opens on the click, before the
     * save, or the browser would take it for a pop-up.
     */
    async previewAsClient() {
      const tab = window.open('', '_blank');

      try {
        await this.saveNow();
      } catch {
        // The head bar says the save failed; the preview shows the last saved text.
      }

      if (tab) {
        tab.location.href = `/app/presentations/${this.presentation.id}?preview=1`;
      }
    },

    /** Nothing written yet but the title: the page offers a way to start. */
    get isBlank() {
      void this.historyTick;

      return Boolean(this.editor)
        && this.editor.blocks.getBlocksCount() <= 3
        && this.editor.saveSync().blocks.length <= 1;
    },

    async insertAssetFromPicker(asset) {
      await this.insertAsset(asset);
      this.$refs.presentationBlockMenu?.removeAttribute('data-open');
    },

    async applyTemplateFromPicker(templateKey) {
      await this.applyTemplate(templateKey);
      this.$refs.presentationBlockMenu?.removeAttribute('data-open');
    },

    async applyTemplate(templateKey) {
      if (!this.can('edit')) {
        return;
      }

      this.isApplyingTemplate = true;
      try {
        const response = await api.post(`/presentations/${this.presentation.id}/template`, {
          template: templateKey,
        });
        this.setPresentation(response.data);
        this.replaceEditorContent(response.data.content);
        toast.success(__('Template applied.'));
      } finally {
        this.isApplyingTemplate = false;
      }
    },

    /** Rename from the head bar (head.twig `rename_fn`); saved with the content. */
    renamePresentation(item, title) {
      if (!this.can('edit')) {
        return;
      }

      this.title = title;
      this.presentation.title = title;
      this.queueSave();
    },

    queueSave() {
      if (!this.can('edit')) {
        return;
      }

      this.dirty = true;
      this.saveLabel = __('Pending changes');
      clearTimeout(this.saveTimer);
      this.saveTimer = setTimeout(() => this.saveNow(), AUTOSAVE_DELAY);
    },

    // Only what changed here is written: saving an untouched page (on leaving
    // it, before a preview or an export) would put an older text back over a
    // newer one, from another tab or a template.
    async saveNow() {
      if (!this.can('edit') || !this.editor || this.isSaving || !this.dirty) {
        return;
      }

      clearTimeout(this.saveTimer);
      this.dirty = false;
      this.isSaving = true;
      this.saveLabel = __('Saving...');
      try {
        await this.editor.isReady;
        const content = await this.editor.save();
        const response = await api.patch(`/presentations/${this.presentation.id}`, {
          title: this.title,
          content: cleanEditorValue(content),
        });
        this.setPresentation(response.data);
        this.saveLabel = __('Saved');
      } catch (error) {
        this.dirty = true;
        this.saveLabel = __('Saving failed');
        throw error;
      } finally {
        this.isSaving = false;
        // Written while this save was on its way: the next one takes it.
        if (this.dirty && this.saveLabel !== __('Saving failed')) {
          this.queueSave();
        }
      }
    },

    sharePayload() {
      return {
        expires_at: this.share.expires_at ? `${this.share.expires_at} 23:59:59` : null,
        password_enabled: this.share.password_enabled,
        password: this.share.password_enabled ? this.share.password : '',
        branding_title: this.share.branding_title,
        branding_note: this.share.branding_note,
      };
    },

    shareRecipientPayload() {
      const contactId = this.$refs.shareContactInput?.value ?? this.share.contact_id;
      const name = this.$refs.shareNameInput?.value ?? this.share.name;
      const email = this.$refs.shareEmailInput?.value ?? this.share.email;

      this.share.contact_id = contactId;
      this.share.name = name;
      this.share.email = email;

      return {
        contact_id: contactId,
        name,
        email,
      };
    },

    hasExistingSharePassword() {
      return Boolean(this.presentation.share_options?.password_enabled);
    },

    validateShareOptions() {
      if (
        this.share.password_enabled
        && !this.hasExistingSharePassword()
        && !String(this.share.password || '').trim()
      ) {
        toast.error(__('Enter a password to protect the presentation.'));
        return false;
      }

      return true;
    },

    shareModalErrorHandler(response, message) {
      toast.error(message || __('Something went wrong.'));
    },

    async saveShareOptions({ showToast = true } = {}) {
      if (!this.can('publish') || !this.validateShareOptions()) {
        return null;
      }

      const response = await api.patch(
        `/presentations/${this.presentation.id}/share-options`,
        this.sharePayload(),
        { errorHandler: (response, message) => this.shareModalErrorHandler(response, message) }
      );
      this.setPresentation(response.data);

      if (showToast) {
        toast.show(__('Sharing options saved.'), 'ti ti-settings');
      }

      return response;
    },

    async publish() {
      if (!this.can('publish') || !this.validateShareOptions()) {
        return null;
      }

      await this.saveNow();
      this.isPublishing = true;
      try {
        const response = await api.post(
          `/presentations/${this.presentation.id}/publish`,
          this.sharePayload(),
          { errorHandler: (response, message) => this.shareModalErrorHandler(response, message) }
        );
        this.setPresentation(response.data);
        toast.success(__('Public link generated.'));
        return response;
      } finally {
        this.isPublishing = false;
      }
    },

    async openSharePanel() {
      if (!this.can('publish')) {
        return;
      }

      if (!this.presentation.public_url) {
        const published = await this.publish();
        if (!published) {
          return;
        }
      }
      window.modal.open('client-presentation-share-modal');
    },

    async disablePublicLink() {
      if (!this.can('publish') || !this.presentation.public_url) {
        return;
      }

      const response = await api.patch(`/presentations/${this.presentation.id}`, {
        status: 'disabled',
      });

      this.setPresentation(response.data);
      toast.show(__('Link disabled.'), 'ti ti-link-off');
    },

    async sendShare() {
      if (!this.can('publish')) {
        return;
      }

      this.isSending = true;
      try {
        const saved = await this.saveShareOptions({ showToast: false });
        if (!saved) {
          return;
        }

        const response = await api.post(
          `/presentations/${this.presentation.id}/send`,
          this.shareRecipientPayload(),
          { errorHandler: (response, message) => this.shareModalErrorHandler(response, message) }
        );
        this.setPresentation(response.data);
        toast.success(__('Presentation sent.'));
        window.modal.close();
      } finally {
        this.isSending = false;
      }
    },

    async requestReview() {
      if (!this.can('publish')) {
        return;
      }

      try {
        const response = await api.post(
          `/presentations/${this.presentation.id}/review-request`,
          {},
          {
            errorHandler: (response, message) => {
              toast.error(message || __('Add a recipient to request approval.'));
              if (response.status === 422) {
                this.openSharePanel();
              }
            },
          }
        );
        this.setPresentation(response.data);
        toast.success(__('Approval request sent.'));
      } catch (error) {
        // The API error handler already displayed the actionable message.
      }
    },

    async setReviewStatus(status) {
      if (!this.can('edit')) {
        return;
      }

      const response = await api.patch(`/presentations/${this.presentation.id}`, {
        review_status: status,
      });
      this.setPresentation(response.data);
      toast.show(__('Approval status updated.'), 'ti ti-check');
    },

    async restoreHistoryVersion(version) {
      if (!this.can('edit') || !this.historyVersionIsRestorable(version)) {
        toast.show(__('This version doesn’t have any restorable content yet.'), 'ti ti-alert-square-rounded');
        return;
      }

      this.replaceEditorContent(version.content);
      this.title = version.title || this.title;
      this.queueSave();
      toast.show(__('Version loaded in the editor.'), 'ti ti-history');
    },

    async updateCommentStatus(comment, status) {
      if (!comment?.capabilities?.moderate) {
        return;
      }

      const response = await api.patch(`/presentations/${this.presentation.id}/comments/${comment.id}`, {
        status,
      });
      this.setPresentation(response.data);
    },

    async addComment() {
      const message = String(this.commentDraft || '').trim();
      if (!this.can('comment') || !message) {
        return;
      }

      const response = await api.post(`/presentations/${this.presentation.id}/comments`, { message });
      this.comments.push(response.data);
      this.commentDraft = '';
      toast.success(__('Comment added.'));
    },

    startEditingComment(comment) {
      if (!comment?.capabilities?.edit) {
        return;
      }

      this.editingCommentId = comment.id;
      this.editingCommentDraft = comment.message || '';
    },

    cancelEditingComment() {
      this.editingCommentId = null;
      this.editingCommentDraft = '';
    },

    async saveComment(comment) {
      const message = String(this.editingCommentDraft || '').trim();
      if (!comment?.capabilities?.edit || !message) {
        return;
      }

      const response = await api.patch(`/presentations/${this.presentation.id}/comments/${comment.id}`, { message });
      this.setPresentation(response.data);
      this.cancelEditingComment();
    },

    async deleteComment(comment) {
      if (!comment?.capabilities?.delete) {
        return;
      }

      this.isDeletingComment = true;
      try {
        await api.delete(`/presentations/${this.presentation.id}/comments/${comment.id}`);
        this.comments = this.comments.filter((candidate) => candidate.id !== comment.id);
        this.pendingComment = null;
        window.modal.close();
      } finally {
        this.isDeletingComment = false;
      }
    },

    absolutePublicUrl() {
      if (!this.presentation.public_url) {
        return '';
      }

      return new URL(this.presentation.public_url, window.location.origin).toString();
    },

    async copyPublicLink() {
      const url = this.absolutePublicUrl();
      if (!url) {
        toast.error(__('No public link to copy.'));
        return;
      }

      if (!navigator.clipboard?.writeText) {
        toast.error(__('Copying links isn’t available in this browser.'));
        return;
      }

      try {
        await navigator.clipboard.writeText(url);
        toast.show(__('Link copied.'), 'ti ti-copy');
      } catch (error) {
        toast.error(__('Couldn’t copy the link.'));
      }
    },

    async exportPresentation(format) {
      const normalizedFormat = String(format || '').toLowerCase();
      if (!['html', 'pdf'].includes(normalizedFormat)) {
        return;
      }

      await this.saveNow();

      const response = await api.get(
        `/presentations/${this.presentation.id}/export/${normalizedFormat}`,
        {}
      );
      const blob = await response.blob();
      const filename = parseDownloadFilename(response, `${this.title || 'presentation-client'}.${normalizedFormat}`);
      downloadBlob(blob, filename);
    },

    statusLabel() {
      return {
        draft: __('Draft'),
        published: __('Published'),
        disabled: __('Link disabled'),
      }[this.presentation.status] || this.presentation.status;
    },

    reviewStatusLabel() {
      return {
        open: __('Open for comments'),
        requested: __('Approval requested'),
        approved: __('Approved'),
        changes_requested: __('Changes requested'),
      }[this.presentation.review_status] || this.presentation.review_status;
    },

    assetIcon(asset) {
      return {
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
      }[asset.type] || 'ti-package';
    },

    assetTypeLabel(asset) {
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
      }[asset.type] || asset.type || __('Asset');
    },
  }));
}
