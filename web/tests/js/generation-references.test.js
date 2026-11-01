import { describe, expect, it, vi } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

// model-params.js reaches the shared api client and the toast element, which
// boot Alpine and register a custom element on import. Same treatment as the
// other module tests: stub them so the pure helpers can be exercised without a
// DOM.
vi.mock('alpinejs', () => ({ default: { data: vi.fn() } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));

import {
    essentialModelParams,
    isMaskReferenceInput,
    paramValueLabel,
    referenceRoleMeta,
} from '../../resources/assets/js/app/model-params.js';
import {
    activeModelConfig,
    supportsLibrarySource,
} from '../../resources/assets/js/app/model-workflows.js';

const root = path.resolve(__dirname, '../..');

function read(relative) {
    return fs.readFileSync(path.join(root, relative), 'utf8');
}

function registry() {
    return JSON.parse(read('config/registry/base.json'));
}

function model(key) {
    for (const service of registry().directory) {
        for (const card of service.models || []) {
            if (card.key === key) {
                return card;
            }
        }
    }

    return null;
}

function adapter(key) {
    const card = model(key);
    expect(card, `${key} is missing from the registry`).toBeTruthy();

    return { model: { ...card, granted: true } };
}

/**
 * Beta feedback: the model, the ratio and the image count were invisible until
 * the user guessed that "Paramètres" hid them.
 */
describe('essential parameters shown inline', () => {
    const ratio = { key: 'aspect_ratio', label: 'Format', options: [{ value: '1:1', label: '1:1' }, { value: '16:9', label: '16:9' }] };
    const count = { key: 'num_images', label: 'Images', type: 'integer', min: 1, max: 10, placeholder: '1' };
    const seed = { key: 'seed', label: 'Seed', type: 'integer' };

    it('picks the count, the format and the size, in reading order', () => {
        const fields = essentialModelParams([seed, ratio, count]);

        expect(fields.map(field => field.key)).toEqual(['num_images', 'aspect_ratio']);
    });

    it('leaves a free-form seed to the options modal', () => {
        expect(essentialModelParams([seed])).toEqual([]);
    });

    it('does not show the same label twice when a model exposes two aliases', () => {
        // fal cards expose num_images and num_results for the same idea; two
        // pills reading "Nombre d'images" would each drive a different key.
        const results = { key: 'num_results', label: 'Images', type: 'integer', min: 1, max: 4 };
        const fields = essentialModelParams([count, results]);

        expect(fields.map(field => field.key)).toEqual(['num_images']);
    });

    it('never collapses a common setting, however many a model exposes', () => {
        // The row used to stop at four, which fit the old one-line prompt bar
        // but pushed a fifth common setting into the modal. In the creation
        // panel it wraps, so every one of them stays under the eyes.
        const many = ['num_images', 'aspect_ratio', 'resolution', 'duration', 'quality'].map(key => ({
            key,
            label: key,
            options: [{ value: 'a', label: 'A' }, { value: 'b', label: 'B' }],
        }));

        expect(essentialModelParams(many).map(field => field.key))
            .toEqual(['num_images', 'aspect_ratio', 'resolution', 'duration', 'quality']);
    });
});

describe('what a pill shows', () => {
    const quality = {
        key: 'quality',
        label: 'Quality',
        options: [{ value: 'high', label: 'High' }, { value: 'low', label: 'Low' }],
    };

    it('shows the chosen option label, not the raw value', () => {
        expect(paramValueLabel(quality, 'high')).toBe('High');
    });

    it('returns null when nothing is chosen and the registry declares no default', () => {
        // The provider applies its own default, so the pill must show the field
        // name rather than invent a value the payload does not carry.
        expect(paramValueLabel(quality, undefined)).toBeNull();
    });

    it('falls back to the placeholder a stepper would actually start from', () => {
        const count = { key: 'num_images', type: 'integer', min: 1, max: 10, placeholder: '1' };

        expect(paramValueLabel(count, undefined)).toBe('1');
    });

    it('reads a boolean as On or Off', () => {
        const loop = { key: 'loop', type: 'boolean' };

        expect(paramValueLabel(loop, true)).toBe('On');
        expect(paramValueLabel(loop, false)).toBe('Off');
    });
});

/**
 * Beta feedback: users could not tell a style reference from a character one,
 * because a media input only carries a key, a label and a target field.
 */
describe('reference roles', () => {
    it('names a style reference', () => {
        expect(referenceRoleMeta({ key: 'style_image', field: 'style_image_url' }).role).toBe('style');
    });

    it('names a character reference', () => {
        expect(referenceRoleMeta({ key: 'character_image' }).role).toBe('character');
    });

    it('keeps the registry wording when there is one, and still supplies an icon', () => {
        const meta = referenceRoleMeta({ key: 'style_image', label: 'Moodboard' });

        expect(meta.label).toBe('Moodboard');
        expect(meta.icon).toBe('ti-sparkles');
    });

    it('falls back to a plain image rather than guessing', () => {
        expect(referenceRoleMeta({ key: 'whatever' }).role).toBe('image');
    });

    it('recognises a mask, which is painted and never uploaded as a reference', () => {
        expect(isMaskReferenceInput({ key: 'mask', field: 'mask_url' })).toBe(true);
        expect(isMaskReferenceInput({ key: 'image', field: 'image_url' })).toBe(false);
    });
});

/**
 * Beta feedback: "generating an image from references is creation, not
 * modification" — and selecting a model in Créer gave access to only part of
 * what it can do.
 */
describe('Créer keeps a model whole', () => {
    it('offers the references of a model that has them, without requiring one', () => {
        const config = activeModelConfig(adapter('fal-ai/nano-banana-pro'), 'image.create', 'image');

        expect(config.images).toBeTruthy();
        expect(config.images.required).toBe(false);
    });

    it('still requires the source image in Modifier', () => {
        const config = activeModelConfig(adapter('fal-ai/nano-banana-pro'), 'image.edit', 'image');

        expect(config.images.required).toBe(true);
    });

    it('keeps a media input that names no workflow at all', () => {
        const fake = {
            model: {
                config: {
                    media_inputs: [{ key: 'style_image', field: 'style_image_url' }],
                },
            },
        };

        const config = activeModelConfig(fake, 'image.create', 'image');

        expect(config.media_inputs.map(input => input.key)).toEqual(['style_image']);
    });

    it('leaves the mask out of Créer, since there is nothing to paint on yet', () => {
        const config = activeModelConfig(adapter('openai/gpt-image-2'), 'image.create', 'image');

        expect(config.media_inputs.some(input => input.key === 'mask')).toBe(false);
    });

    it('never makes a reference a precondition for creating', () => {
        const fake = {
            model: {
                config: {
                    media_inputs: [{ key: 'image', field: 'image_url', required: true }],
                },
            },
        };

        const config = activeModelConfig(fake, 'image.create', 'image');

        expect(config.media_inputs[0].required).toBe(false);
    });
});

describe('text-to-image cards that carry an edit endpoint accept references in Créer', () => {
    // Each of these declares images.endpoint, so attaching a reference routes the
    // request to the image-to-image sibling. Without image.create in
    // images.workflows the reference slot stayed behind the Modifier tab.
    const keys = [
        'openai/gpt-image-2',
        'ideogram/v4',
        'fal-ai/bytedance/seedream/v5/lite/text-to-image',
        'fal-ai/kling-image/v3/text-to-image',
    ];

    for (const key of keys) {
        it(`${key} exposes its references when creating`, () => {
            const card = model(key);

            expect(card.config.images.workflows).toContain('image.create');
            expect(card.config.images.endpoint, 'the endpoint switch is what makes this safe').toBeTruthy();

            const config = activeModelConfig(adapter(key), 'image.create', 'image');
            expect(config.images).toBeTruthy();
            expect(config.images.required).toBe(false);
        });
    }
});

/**
 * Only the fal.ai generator reads `source_image_url` back, so offering a library
 * pick anywhere else would look like it worked and drop the reference.
 */
describe('which image models can take a library item as source', () => {
    it('accepts a fal-backed card', () => {
        expect(supportsLibrarySource(adapter('fal-ai/nano-banana-pro'))).toBe(true);
    });

    it('refuses cards whose provider never reads the param', () => {
        for (const key of ['gpt-image-2', 'grok-imagine-image', 'sd-core', 'luma/photon-1']) {
            expect(supportsLibrarySource(adapter(key)), key).toBe(false);
        }
    });

    it('refuses a missing adapter instead of throwing', () => {
        expect(supportsLibrarySource(null)).toBe(false);
    });

    it('keeps the exact active reference slot selected in the library picker', () => {
        const source = read('resources/assets/js/app/imagine.js');

        expect(source).toContain('this.libraryPicker.slotKey');
        expect(source).toContain('createSourceImage(image, target = null)');
        expect(source).toContain('this.sourceImage.target === `media:${input.key || input.field}`');
        expect(source).toContain('const config = this.activeModelConfig(adapter) || {};');
    });

    it('keeps a separate library selection in every reference slot', () => {
        const source = read('resources/assets/js/app/imagine.js');

        expect(source).toContain('libraryReferences: {}');
        expect(source).toContain("const current = this.libraryReferences[target] || [];");
        expect(source).toContain("body.append('source_image_ids[]', reference.id)");
        expect(source).toContain("body.append('source_image_targets[]', target)");
        expect(source).not.toContain('&& !this.sourceImage');
    });

    it('routes listed library sources through their matching API upload fields', () => {
        const api = read('src/Presentation/RequestHandlers/Api/Ai/ImagesApi.php');

        expect(api).toContain('resolveLibraryReferenceImages');
        expect(api).toContain("return 'media_' . $matches[1]");
        expect(api).toContain("'source_image_targets'");
        expect(api).toContain("'source_image_ids'");
    });
});

/**
 * Beta feedback: "select a generated image directly, without downloading it".
 * VideoApi already accepted library frames by id; only the studio never sent
 * them. These pin the contract both sides now depend on.
 */
describe('library frames reach the video API', () => {
    it('is sent by id, never as a URL', () => {
        const source = read('resources/assets/js/app/video.js');

        expect(source).toContain("body.append('frame_library_item_ids[]', entry.resource.id)");
        expect(source).not.toContain('frame_urls');
    });

    it('stays under the sixteen the API accepts', () => {
        const source = read('resources/assets/js/app/video.js');
        const api = read('src/Presentation/RequestHandlers/Api/Ai/VideoApi.php');

        expect(source).toContain('const MAX_LIBRARY_FRAMES = 16');
        expect(api).toContain('count($ids) > 16');
    });
});

/**
 * Frame order is not cosmetic. Eleven registry models take exactly two frames,
 * where the order decides start vs end, and six expose `@image1 … @imageN`,
 * addressed by index from the prompt. Two parallel lists made that order
 * accidental — library picks were always assembled first, so an uploaded start
 * image could not precede a library end image.
 */
describe('frame order is the order the user sees', () => {
    const source = () => read('resources/assets/js/app/video.js');
    const api = () => read('src/Presentation/RequestHandlers/Api/Ai/VideoApi.php');

    it('keeps one ordered list rather than two parallel ones', () => {
        expect(source()).toContain('frameItems: []');
        expect(source()).not.toContain('frameLibraryItems');
        expect(source()).toContain('return this.frameItems.length;');
    });

    it('tells the API where each library frame sits', () => {
        expect(source()).toContain("body.append('frame_library_item_positions[]', index)");
        expect(api()).toContain('frame_library_item_positions');
    });

    it('offers reordering only where more than one frame fits', () => {
        expect(source()).toContain('orderable: limit > 1');
        expect(source()).toContain('moveReferenceItem(slot, item, direction)');
    });

    it('does not offer it on image references, which have no ordered role', () => {
        // Said in the data rather than in the template, so the control appears
        // exactly where position carries meaning.
        expect(read('resources/assets/js/app/imagine.js')).toContain('orderable: false');
        expect(read('resources/assets/js/app/imagine.js')).not.toContain('orderable: true');
    });

    it('keeps the previous assembly when a client sends no positions', () => {
        // Backwards compatible on purpose: an older client that only sends ids
        // must keep working.
        expect(api()).toContain('return array_merge($libraryFrames, $uploadedFrames);');
    });

    it('refuses positions that do not describe every library frame', () => {
        expect(api()).toContain('Frame positions must describe every library frame.');
        expect(api()).toContain('Frame positions must be unique and within the frame count.');
    });

    it('clears the single list wherever attachments are dropped', () => {
        const cleared = source().match(/this\.frameItems = \[\];/g) || [];

        expect(cleared.length).toBe(1);
        expect(source()).toContain('clearAttachments()');
    });
});

/**
 * The composer chips are Portia's `.menu` dropdowns: Auto, then the options.
 */
describe('one dropdown behaviour, not two', () => {
    const snippet = () => read('resources/views/snippets/composer-chips.twig');

    it('uses the V5 menu primitive', () => {
        expect(snippet()).toContain('class="overflow-y-auto w-max menu menu-tl peer');
        expect(snippet()).not.toContain('<select');
    });

    it('treats Auto as "no value sent"', () => {
        // An unset key is what makes the provider apply its own default.
        expect(snippet()).toContain('@click="delete params[f.key]; openParam = null"');
    });
});

describe('the studios explain themselves', () => {
    for (const studio of ['imagine', 'video']) {
        const source = () => read(`resources/assets/js/app/${studio}.js`);

        it(`${studio}: names the missing input instead of only disabling the button`, () => {
            expect(source()).toContain('missingRequiredInputs()');
            expect(source()).toContain('submitBlockers()');
        });

        it(`${studio}: derives the blockers from the same check that gates submit`, () => {
            // One source, so the button and the explanation cannot disagree.
            expect(source()).toContain('return this.missingRequiredInputs().length > 0;');
        });
    }

    it('says why the send button waits, from the same blockers (V5 tooltip)', () => {
        for (const studio of ['imagine', 'video']) {
            expect(read(`resources/assets/js/app/${studio}.js`), studio)
                .toContain("return this.canSubmit() ? '' : (this.submitBlockers()[0] || '');");
        }

        expect(read('resources/views/snippets/media-composer.twig')).toContain('x-tooltip="{{ shortfall }} || submitHint()"');
    });
});

/**
 * Portia's item view: a generation opens in the content column, followed
 * until it settles; the history lives in Recents and the Library tab.
 */
describe('the open generation', () => {
    it('is followed by id and stops once something else is open', () => {
        for (const file of ['resources/assets/js/app/imagine.js', 'resources/assets/js/app/video.js']) {
            const source = read(file);

            expect(source, file).toContain('checkProgress()');
            expect(source, file).toContain('if (this.preview?.id !== id) {');
        }
    });

    it('offers "Lier à un dossier" from the head bar, with the library modal', () => {
        expect(read('resources/views/snippets/head/work-folder-link.twig')).toContain('openWorkFolderLinkModal(item)');

        for (const studio of ['imagine', 'video']) {
            expect(read(`resources/views/snippets/head/${studio}.twig`), studio)
                .toContain('snippets/head/work-folder-link.twig');
            expect(read(`resources/views/templates/app/${studio}.twig`), studio)
                .toContain('snippets/library/work-folder-link-modal.twig');
            expect(read(`resources/assets/js/app/${studio}.js`), studio).toContain('libraryWorkFolderLinkBindings()');
        }
    });

    it('is linked to a folder by one implementation, shared with the library pages', () => {
        const list = read('resources/assets/js/app/list.js');

        expect(list).toContain('...libraryWorkFolderLinkBindings(),');
        expect(list).not.toContain('linkCurrentResourceToWorkFolder() {');
    });
});

/**
 * The brush already existed but was reachable from one route only, so on the
 * object-removal tool it looked absent.
 */
describe('the brush follows whichever image is being edited', () => {
    it('accepts an attached file as the paint surface, not only a library pick', () => {
        const source = read('resources/assets/js/app/imagine.js');

        expect(source).toContain('editSource()');
        expect(source).toContain('firstAttachedImageFile()');
    });

    it('offers a model switch instead of hiding the capability', () => {
        const source = read('resources/assets/js/app/imagine.js');
        const template = read('resources/views/templates/app/imagine.twig');

        expect(source).toContain('switchToMaskEditModel');
        expect(read('resources/views/snippets/media-composer.twig')).toContain('switchToMaskEditModel()');
        expect(template).toContain('brush: true');
    });

    it('opens as a view of the page, not as a layer over the window', () => {
        // Laid on the viewport, the editor passed under the application menu:
        // its title and close button were unreachable. The editor itself is
        // shared with a document's image box (snippets/image-mask-editor.twig).
        const template = read('resources/views/templates/app/imagine.twig')
            + read('resources/views/snippets/image-mask-editor.twig');

        expect(template).not.toContain('fixed inset-0 z-[60]');
        expect(template).toContain('x-show="!activeTab && !(targetEditOpen && editSource())"');
        expect(template).toContain('x-show="targetEditOpen && editSource()" data-mask-editor');
    });

    it('carries the image across the switch, which resets the attachments', () => {
        const source = read('resources/assets/js/app/imagine.js');

        expect(source).toContain('const carriedSource = this.sourceImage');
        expect(source).toContain('const carriedFile = carriedSource ? null : this.firstAttachedImageFile()');
    });

    it('the object-removal card now takes a painted mask, on its mask endpoint (exigence 7)', () => {
        // Painting the zone is the point of the tool; the mask variant of the
        // Fal endpoint removes whatever is white, with no description needed.
        const card = model('fal-ai/object-removal');
        const mask = (card.config.media_inputs || []).find(input => isMaskReferenceInput(input));

        expect(mask).toBeTruthy();
        expect(mask.endpoint).toBe('/fal-ai/object-removal/mask');
        expect(card.config.mask_replaces_prompt).toBe(true);
    });
});

describe('the studios render the shared reference and parameter primitives', () => {
    const studios = [
        'resources/views/templates/app/imagine.twig',
        'resources/views/templates/app/video.twig',
    ];

    for (const studio of studios) {
        it(`${path.basename(studio)} uses the shared snippets`, () => {
            const template = read(studio);

            expect(template).toContain('snippets/media-composer.twig');
            expect(template).toContain('snippets/studio-options-modal.twig');
            expect(template).toContain('snippets/media-library-picker-modal.twig');
            expect(template).toContain('snippets/tool-tab-panes.twig');
        });

        it(`${path.basename(studio)} caches its thumbnail object URLs`, () => {
            // Minting one per render leaked a URL on every keystroke in the
            // prompt, because the references zone re-renders with it.
            expect(read(studio)).not.toContain('URL.createObjectURL');
            expect(read('resources/views/snippets/composer-attachments.twig')).not.toContain('URL.createObjectURL');
        });
    }
});
