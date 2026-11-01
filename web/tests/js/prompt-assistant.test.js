import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

const root = path.resolve(__dirname, '../..');
const read = relative => fs.readFileSync(path.join(root, relative), 'utf8');

/**
 * Exigence 4 — l'assistant de consigne. Le panneau existait déjà ; ce qui
 * manquait, ce sont ses deux compléments : tirer une consigne d'une image
 * existante, et convertir une consigne dans un format structuré.
 *
 * Le widget est global : le contrat d'événement ne se réécrit pas, il
 * s'étend. Un déclencheur qui ne passe ni `ask` ni `attach` ouvre le panneau
 * exactement comme avant.
 */
describe('the assistant contract stays additive', () => {
    const trigger = read('resources/views/snippets/chat/brainstorm-trigger.twig');
    const panel = read('resources/assets/js/app/brainstorm.js');

    it('keeps the event and its existing fields', () => {
        expect(trigger).toContain("new CustomEvent('brainstorm-open'");
        expect(trigger).toContain("'target':");
        expect(trigger).toContain("'label':");
        expect(trigger).toContain('{ seed: (');
    });

    it('adds the opening request and the media only when a caller passes them', () => {
        expect(trigger).toContain('{% if brainstorm_ask is defined and brainstorm_ask %}');
        expect(trigger).toContain('{% if brainstorm_attach is defined and brainstorm_attach %}');
    });

    it('encodes the request as text and leaves the media an expression', () => {
        // The request is a sentence; the media reads what is on screen.
        expect(trigger).toContain("{ ask: {{ brainstorm_ask|json_encode|e('html_attr') }} }");
        expect(trigger).toContain('{ attach: ({{ brainstorm_attach }}) || [] }');
    });

    it('waits for the conversation before handing any of them over', () => {
        // The panel used to bail on a missing seed, which would have dropped a
        // request or an attachment arriving without one.
        expect(panel).toContain('if (!this.conversation || !this.hasOpening())');
        expect(panel).toContain("detail: { quote: this.seed || '', ask: this.ask || '', attach: this.attach }");
    });
});

describe('what the studios offer', () => {
    // The image's own actions live in its head bar "…" menu (V5), and the
    // prompt editor is a head bar button the three studios share.
    const imagine = read('resources/views/snippets/head/imagine.twig');
    const video = read('resources/views/snippets/head/video.twig');
    const composer = read('resources/views/snippets/head/prompt-editor.twig');

    it('derives a prompt from an existing image, and the same in JSON', () => {
        expect(imagine).toContain("brainstorm_ask: __('Describe this image and write the prompt");
        expect(imagine).toContain("brainstorm_ask: __('Describe this image as structured JSON:");
        // The assistant has to see the image, so it travels with the request.
        expect(imagine).toContain('brainstorm_attach: "[{ url: item.output_file.url');
    });

    it('names the fields the structured description has to carry', () => {
        // « Image to JSON » without saying what to describe gives a different
        // shape every time, which is unusable as a prompt.
        expect(imagine).toContain('subject, framing, lighting, colors, style and mood');
    });

    it('does not convert a written prompt: it is images that become JSON', () => {
        for (const [name, template] of [['imagine', imagine], ['video', video]]) {
            expect(template, name).not.toContain('Convertis cette consigne en JSON');
        }
    });

    it('leaves the prompt editor exactly as it was', () => {
        expect(composer).toContain("brainstorm_label: __('Prompt editor");
        expect(composer).toContain("brainstorm_icon: 'ti-message-plus'");
    });
});
