import { readFile } from 'node:fs/promises';
import path from 'node:path';

import { beforeAll, describe, expect, it } from 'vitest';

const repositoryRoot = path.resolve(import.meta.dirname, '../..');

describe('Portia changelog parity', () => {
    let registry;
    let chatTemplate;
	let sessionLimitTemplate;
    let navSectionScript;
    let navigationTemplate;
    let billingSettingsTemplate;
    let plansTemplate;
    let videoTemplate;
    let videoScript;

    beforeAll(async () => {
        [
            registry,
            chatTemplate,
            sessionLimitTemplate,
            navSectionScript,
            navigationTemplate,
            billingSettingsTemplate,
            plansTemplate,
            videoTemplate,
            videoScript,
        ] = await Promise.all([
            readFile(path.join(repositoryRoot, 'config/registry/base.json'), 'utf8').then(JSON.parse),
            readFile(path.join(repositoryRoot, 'resources/views/snippets/chat/composer.twig'), 'utf8'),
			readFile(path.join(repositoryRoot, 'resources/views/snippets/chat/session-limit-banner.twig'), 'utf8'),
            readFile(path.join(repositoryRoot, 'resources/assets/js/base/nav-section.js'), 'utf8'),
            readFile(path.join(repositoryRoot, 'resources/views/snippets/navigation.twig'), 'utf8'),
            readFile(path.join(repositoryRoot, 'resources/views/templates/admin/settings/billing.twig'), 'utf8'),
            readFile(path.join(repositoryRoot, 'resources/views/templates/app/billing/plans.twig'), 'utf8'),
            readFile(path.join(repositoryRoot, 'resources/views/templates/app/video.twig'), 'utf8'),
            readFile(path.join(repositoryRoot, 'resources/assets/js/app/video.js'), 'utf8'),
        ]);
    });

    it('exposes the unified Seedream 5.0 Lite image model', () => {
        const falai = registry.directory.find(service => service.key === 'falai');
        const matches = falai.models.filter(model => model.key === 'fal-ai/bytedance/seedream/v5/lite');

        expect(matches).toHaveLength(1);
        expect(matches[0]).toMatchObject({
            name: 'Seedream 5.0 Lite',
            attributes: { turbo: true },
            config: {
                // Version 5 serves Seedream from fal's /bytedance namespace.
                endpoint: '/bytedance/seedream/v5/lite/text-to-image',
                images: {
                    endpoint: '/bytedance/seedream/v5/lite/edit',
                    limit: 10,
                },
            },
        });
    });

    it('does not advertise the removed Grok Imagine Image Pro model', () => {
        const xai = registry.directory.find(service => service.key === 'xai');

        expect(xai.models.some(model => model.key === 'grok-imagine-image-pro')).toBe(false);
        expect(xai.models.some(model => model.key === 'grok-imagine-image')).toBe(true);
    });

    it('renders the session limit and reset notice above the chat composer', () => {
        expect(chatTemplate).toContain('{% include "snippets/chat/session-limit-banner.twig" %}');
        expect(sessionLimitTemplate).toContain("option.billing.usage_mode|default('unpaced') == 'session'");
        expect(sessionLimitTemplate).toContain('data-testid="chat-session-limit-banner"');
        expect(sessionLimitTemplate).toContain('$store.workspace.usage_session.used_percent >= 100');
        expect(sessionLimitTemplate).toContain('$store.workspace.usage_session.resets_at');
        expect(sessionLimitTemplate).toContain("modal.open('usage-credits')");
    });

    it('applies the billing usage mode to every Avatawork cost surface', async () => {
        // Coder and Writer are gone with V5. The single-item tools show their
        // cost in the V5 Details panel, so their details partial is what
        // carries the usage-mode switch now.
        const featureTemplates = [
            // The Chat's cost is in V5's Details now, like the other tools.
            'snippets/details/chat.twig',
            'snippets/details/classifier.twig',
            'snippets/details/composer.twig',
            'templates/app/editor.twig',
            // Imagine, Video and Music share Portia's composer.
            'snippets/media-composer.twig',
            'snippets/details/imagine.twig',
            'templates/app/sources.twig',
            'snippets/details/transcriber.twig',
            'snippets/details/video.twig',
            'snippets/details/voice-isolator.twig',
            'snippets/details/voiceover.twig',
        ];
        const templates = await Promise.all(featureTemplates.map(file => readFile(
            path.join(repositoryRoot, 'resources/views', file),
            'utf8'
        )));

        for (const [index, template] of templates.entries()) {
            expect(template, featureTemplates[index]).toContain(
                "option.billing.usage_mode|default('unpaced')"
            );
        }

        const [admin, packs, visualTemplate, visualStudio, visualStudioCss] = await Promise.all([
            readFile(path.join(repositoryRoot, 'resources/views/templates/admin/settings/billing.twig'), 'utf8'),
            readFile(path.join(repositoryRoot, 'resources/views/templates/app/billing/packs.twig'), 'utf8'),
            readFile(path.join(repositoryRoot, 'resources/views/templates/app/visual-studio.twig'), 'utf8'),
            readFile(path.join(repositoryRoot, 'resources/assets/js/app/visual-studio.jsx'), 'utf8'),
            readFile(path.join(repositoryRoot, 'resources/assets/js/app/visual-studio.css'), 'utf8'),
        ]);

        expect(admin).toContain('name="billing[usage_mode]" value="unpaced"');
        expect(admin).toContain('name="billing[usage_mode]" value="session"');
        expect(admin).toContain('name="billing[session_hours]" min="1" max="24"');
        expect(packs).toContain('<x-money :data-value="(pack.credit_count /');
        expect(visualTemplate).toContain('usageMode: {{ option.billing.usage_mode');
        expect(visualStudio).toContain("data-usage-mode={config.usageMode === 'session'");
        // Quatre surfaces de coût portent le marqueur depuis que l'inspecteur
        // a remplacé le bloc de crédit du modèle natif, qui était la cinquième.
        expect(visualStudio.match(/avs-usage-cost/g)).toHaveLength(4);
        expect(visualStudioCss).toContain(".avs[data-usage-mode='session'] .avs-usage-cost");
    });

    it('persists navigation section collapse state across sessions', () => {
        expect(navSectionScript).toContain("const STORAGE_KEY = 'nav_sections'");
        expect(navSectionScript).toContain('localStorage.setItem(STORAGE_KEY');
        // One loop renders both the app and the admin sections in version 5.
        expect(navigationTemplate).toContain("x-data=\"navSection('{{ view_namespace }}', '{{ state_key }}')\"");
        expect(navigationTemplate).toContain("localStorage.getItem('nav_sections')");
    });

    it('uses the configurable detailed pricing table link', () => {
        expect(billingSettingsTemplate).toContain('name="billing[pricing_page_url]"');
        expect(plansTemplate).toContain("option.billing.pricing_page_url|default('')|trim");
        expect(plansTemplate).toContain('href="{{ option.billing.pricing_page_url|trim }}"');
        expect(plansTemplate).toContain('rel="noopener noreferrer"');
    });

    it('exposes fal.ai reference tags in the video workflow', () => {
        const falai = registry.directory.find(service => service.key === 'falai');
        const models = new Map(falai.models.map(model => [model.key, model]));

        expect(models.get('bytedance/seedance-2.0/text-to-video').config.frames).toMatchObject({
            reference_mode: 'image_urls',
            reference_tag: 'Image',
            reference_auto: true,
        });
        expect(models.get('fal-ai/kling-video/v3/pro').config.frames).toMatchObject({
            reference_mode: 'elements',
            reference_tag: 'Element',
            reference_auto: true,
        });
        expect(models.get('fal-ai/kling-video/o3/pro').config.frames).toMatchObject({
            reference_mode: 'image_urls',
            reference_tag: 'Image',
            elements_also: true,
        });
        // The composer placeholder names the tag the model accepts (video.js).
        expect(videoScript).toContain('frames.reference_tag');
        expect(videoScript).toContain('@element1');
        expect(videoTemplate).toContain("pattern: 'tagPattern()'");
    });
});
