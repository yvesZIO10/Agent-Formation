import { readFile } from 'node:fs/promises';
import path from 'node:path';

import { beforeAll, describe, expect, it } from 'vitest';

const repositoryRoot = path.resolve(import.meta.dirname, '../..');

describe('editor chat parity with the main chat', () => {
    let chatTemplate;
    let editorTemplate;
    let editorComposer;
    let chatScript;
    let editorScript;

    beforeAll(async () => {
        [chatTemplate, editorTemplate, editorComposer, chatScript, editorScript] = await Promise.all([
            readFile(path.join(repositoryRoot, 'resources/views/templates/app/chat.twig'), 'utf8'),
            readFile(path.join(repositoryRoot, 'resources/views/templates/app/editor.twig'), 'utf8'),
            readFile(path.join(repositoryRoot, 'resources/views/snippets/chat/composer.twig'), 'utf8'),
            readFile(path.join(repositoryRoot, 'resources/assets/js/app/chat.js'), 'utf8'),
            readFile(path.join(repositoryRoot, 'resources/assets/js/app/editor.js'), 'utf8'),
        ]);
    });

    it('renders the one V5 composer, with the effort menu and translated effort labels', () => {
        const composer = '{% include "snippets/chat/composer.twig"';

        expect(chatTemplate).toContain(composer);
        expect(editorTemplate).toContain(composer);
        expect(editorComposer).toContain('<x-composer-input');
        // The effort moved into the model menu with the four-control composer (t06).
        expect(editorComposer).toContain('data-testid="{{ composer_testid }}-model-menu"');
        expect(editorComposer).toContain('data-testid="{{ composer_testid }}-effort-menu"');
        expect(editorTemplate).toContain("'none': __('Disabled')");
        expect(editorTemplate).toContain("'max': __('Max')");
    });

    it('keeps the shared composer enhancements in the embedded editor', () => {
        expect(editorComposer).toContain('{% include "snippets/chat/scroll-to-bottom.twig" %}');
        expect(editorComposer).toContain('{% include "snippets/chat/session-limit-banner.twig" %}');
        expect(editorComposer).toContain('{% include "snippets/chat/attachment-stack.twig"');
        // No model: V5's lock button in place of Send.
        expect(editorComposer).toContain('<i class="ti ti-lock-up"></i>');
        expect(editorComposer).toContain('has-[[contenteditable]:focus]:shadow-lg');
        expect(editorComposer).toContain(':accept="adapter.file_accept"');
        expect(editorComposer).toContain('addFiles($refs.file.files).finally(');
        expect(editorTemplate).toContain("composer_testid: 'editor-chat'");
    });

    it('binds scroll state to the embedded message pane instead of the page shell', () => {
        expect(editorTemplate).toContain('x-ref="messages"');
        expect(chatScript).toContain("this.contentElement = this.$refs.messages || document.getElementById('content');");
    });

    it('starts the embedded conversation without blocking editor startup', () => {
        const init = editorScript.slice(
            editorScript.indexOf('        async init() {'),
            editorScript.indexOf('        handleEditorLayoutChanged()'),
        );
        const openAiPopover = editorScript.slice(
            editorScript.indexOf('        async openAiPopover('),
            editorScript.indexOf('        closeAiPopover()'),
        );
        const loadConversation = editorScript.slice(
            editorScript.indexOf('        async loadConversation()'),
            editorScript.indexOf('        async loadReview()'),
        );

        expect(init).toContain('this.mountEditor();\n            void this.loadConversation();');
        expect(init).not.toContain('await this.loadConversation()');
        expect(init).not.toContain('this.loadReview()');
        expect(openAiPopover).toContain('Promise.all([this.editor.isReady, this.loadConversation()])');
        expect(loadConversation).toContain('this.conversation || this.conversationLoading');
        expect(loadConversation).toContain('this.conversationLoadFailed = true');
        expect(loadConversation).toContain('this.conversationLoading = null');
    });
});
