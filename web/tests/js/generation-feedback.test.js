import fs from 'node:fs';
import path from 'node:path';
import { describe, expect, it } from 'vitest';

const root = process.cwd();
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');

describe('generation result feedback', () => {
    it('is available from image and video results through one shared binding', () => {
        const imagine = read('resources/assets/js/app/imagine.js');
        const imagineTemplate = read('resources/views/templates/app/imagine.twig');
        const video = read('resources/assets/js/app/video.js');
        const videoTemplate = read('resources/views/templates/app/video.twig');
        const modal = read('resources/views/snippets/generation-feedback-modal.twig');
        const binding = read('resources/assets/js/app/generation-feedback.js');

        expect(imagine).toContain("generationFeedbackBindings('imagine')");
        expect(video).toContain("generationFeedbackBindings('video')");
        expect(binding).toContain('/generation-feedback/');
        expect(binding).toContain("surface,");
        expect(binding).not.toContain('prompt:');
        expect(binding).not.toContain('output_file');
        expect(binding).toContain('item = this.preview');
        // Both studios ask from the shared V5 action row, and mount the
        // shared modal it opens.
        const actions = read('resources/views/snippets/generation-actions.twig');

        expect(actions).toContain("openGenerationFeedback('useful')");
        expect(actions).toContain("openGenerationFeedback('problem')");
        expect(actions).toContain(':aria-pressed=');

        for (const template of [imagineTemplate, videoTemplate]) {
            expect(template).toContain('feedback: true');
            expect(template).toContain('snippets/generation-feedback-modal.twig');
        }

        expect(modal).toContain("? 'button-failure' : 'button-outline'");
    });

    it('keeps feedback inside the Visual Studio media overlay', () => {
        const preview = read('resources/assets/js/app/visual-studio/media-preview.jsx');

        expect(preview).toContain("surface: 'visual_studio'");
        expect(preview).toContain('Is this result helpful?');
        expect(preview).toContain('Optional comment');
        expect(preview).not.toContain('media.url,');
        expect(preview).not.toContain('resource.meta');
    });

    it('exposes a triage table with status and assignee controls', () => {
        const admin = read('resources/assets/js/admin/generation-feedback.js');
        const template = read('resources/views/templates/admin/feedback.twig');

        expect(admin).toContain('assignee_id');
        expect(admin).toContain("in_review: __('In progress')");
        expect(template).toContain("row.status");
        expect(template).toContain("row.assignee");
        expect(template).not.toContain('output_url');
    });
});
