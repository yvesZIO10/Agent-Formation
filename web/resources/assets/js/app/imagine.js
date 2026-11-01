'use strict';

import { copyGeneratedImage } from './copy-generated-image';
import { applyStudioAnnotations, takeStudioAnnotations, takeStudioPrompt } from './studio-handoff.js';
import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { studioBatchBindings } from './studio-batch';
import { __ } from '../base/translate';
import { pins } from '../base/pin';
import { onBrainstormApply } from './brainstorm';
import { generationFeedbackBindings } from './generation-feedback';
import { PRODUCT_EVENTS, trackGenerationOutcome, trackProductEvent } from './product-events';
import { studioStylesBindings } from './studio-styles';
import { libraryWorkFolderLinkBindings } from './library-work-folder-link';
import { reviseNotice } from './model-picker';
import { lastUsed } from './last-used';
import { isInFlight, isSuccess } from './item-state';
import { toolTemplates } from './templates';
import { promptTools } from './prompt-tools';
import {
    modelParamBindings,
    referencePreviewUrl,
    releaseReferencePreviewUrl,
} from './model-params';
import {
    activeModelConfig as workflowActiveModelConfig,
    applyAliasGrants,
    adapterDisplayName as workflowAdapterDisplayName,
    adapterMatchesWorkflow as workflowAdapterMatches,
    adapterWorkflows as workflowAdapterWorkflows,
    findWorkflowForAdapter as workflowForAdapter,
    isWorkflowVariant as workflowVariant,
    publicModelNameForKey,
    resolveAdapterAlias,
    supportsLibrarySource,
    workflowAdapters as visibleWorkflowAdapters,
    workflowCount as visibleWorkflowCount,
    workflowLabel as visibleWorkflowLabel,
} from './model-workflows';

/**
 * Alpha en deçà duquel un pixel du masque n'est pas une zone peinte.
 *
 * La gomme efface en `destination-out` : la frange d'anticrénelage du pinceau
 * n'est alors retirée qu'à moitié et retombe vers 50 sur 255. Comptée comme
 * peinte, elle gardait la sélection vivante après un effacement complet et
 * repartait tout blanc dans le masque envoyé — effacer ne changeait donc rien
 * à la génération. Le trait plein du pinceau monte à 184 : le seuil sépare
 * franchement les deux.
 */
export const MASK_ALPHA_THRESHOLD = 64;

/**
 * De combien la gomme déborde le pinceau, en pixels.
 *
 * À géométrie égale, effacer laisse toujours la frange du trait : la gomme
 * doit mordre un peu au-delà pour retirer ce qu'elle est censée retirer.
 */
export const ERASER_OVERSHOOT = 2;

/** Une zone est peinte dès qu'un pixel dépasse le seuil. */
export function maskHasPaintedArea(data) {
    for (let i = 3; i < data.length; i += 4) {
        if (data[i] > MASK_ALPHA_THRESHOLD) {
            return true;
        }
    }

    return false;
}

/**
 * Le masque envoyé au fournisseur : blanc là où l'on a peint, noir ailleurs.
 * Le même seuil qu'à l'écran, sinon ce que l'utilisateur voit et ce qui part
 * ne disent pas la même chose.
 */
export function writeBinaryMask(source, target) {
    for (let i = 0; i < source.length; i += 4) {
        const painted = source[i + 3] > MASK_ALPHA_THRESHOLD;

        target[i] = painted ? 255 : 0;
        target[i + 1] = painted ? 255 : 0;
        target[i + 2] = painted ? 255 : 0;
        target[i + 3] = 255;
    }

    return target;
}

export function imagineView() {
    Alpine.data('imagine', (model, services = [], image = null, templates = {}) => ({
        // V5: templates shelf/tab, community feed, Enhance and Surprise me.
        // Spread first so the studio's own definitions below win where both
        // exist (canSubmit, which folds the template rules in).
        ...toolTemplates,
        ...promptTools,
        ...modelParamBindings(),
        ...studioBatchBindings(),
        ...generationFeedbackBindings('imagine'),
        ...studioStylesBindings(),
        ...libraryWorkFolderLinkBindings(),

        adapters: [],
        adapter: null,
        query: '',
        workflow: null,

        /** The params surfaced as composer chips, in display order (V5). */
        quickKeys: ['num_images', 'num_results', 'num_samples', 'size', 'resolution', 'aspect_ratio', 'background', 'quality', 'style_preset'],
        // Getters: labels are translated when shown, once the catalogue has loaded.
        workflowTabs: [
            { key: 'image.create', get label() { return __('Create'); }, icon: 'ti-photo-spark', get description() { return __('Create an image from a prompt.'); } },
            { key: 'image.edit', get label() { return __('Edit'); }, icon: 'ti-wand', get description() { return __('Edit a source image with an instruction.'); } },
            { key: 'image.remove-background', get label() { return __('Backdrop'); }, icon: 'ti-background', get description() { return __('Remove or replace the background.'); } },
            { key: 'image.remove-object', get label() { return __('Object'); }, icon: 'ti-eraser', get description() { return __('Erase a specific element from the image.'); } },
            { key: 'image.product-shot', get label() { return __('Product'); }, icon: 'ti-package', get description() { return __('Create product visuals ready to present.'); } },
            { key: 'image.face-enhance', get label() { return __('Face'); }, icon: 'ti-face-id', get description() { return __('Enhance faces and portraits.'); } },
            { key: 'image.virtual-tryon', get label() { return __('Try-on'); }, icon: 'ti-shirt', get description() { return __('Try on clothes or looks on an image.'); } },
            { key: 'image.pattern', get label() { return __('Pattern'); }, icon: 'ti-texture', get description() { return __('Create repeatable patterns.'); } },
            { key: 'image.vector', get label() { return __('Vectorize'); }, icon: 'ti-vector', get description() { return __('Produce a vector visual.'); } },
            { key: 'image.upscale', get label() { return __('Upscale'); }, icon: 'ti-maximize', get description() { return __('Improve sharpness or detail.'); } },
            { key: 'all', get label() { return __('All'); }, icon: 'ti-layout-grid', get description() { return __('See all available image workflows.'); } },
        ],

        isProcessing: false,
        isDeleting: false,
        preview: null,

        prompt: null,
        negativePrompt: null,
        images: [],
        media: {},
        sourceImage: null,
        libraryReferences: {},

        // Picking an already-generated image as a reference, without the
        // download-and-re-upload round trip testers were doing.
        libraryPicker: {
            slotKey: null,
            label: '',
            multiple: false,
            remaining: 1,
            items: [],
            selected: [],
            loading: false,
            loaded: false,
        },

        targetEditOpen: false,
        targetEditTool: 'brush',
        targetEditBrushSize: 56,
        targetEditDrawing: false,
        targetEditLastPoint: null,
        targetEditHasSelection: false,
        targetEditHistory: [],
        targetEditHistoryIndex: -1,
        targetEditPendingOpen: false,

        params: {},
        original: {},

        // Whether the prompt under a finished generation is showing in full,
        // and whether it is long enough to be worth a toggle at all (V5).
        promptExpanded: false,
        promptOverflows: false,

        // Whether the composer's pile of references is opened out (V5).
        attachmentsExpanded: false,

        form: true,

        init() {
            // Avatawork: a prompt handed over by the head bar's studio menu,
            // applied once the rest of init() has set the composer up.
            // Embarqué dans le chat (mode Studio) : le prompt en attente est pour la page du Studio.
            const handedPrompt = templates.embedded ? null : takeStudioPrompt();

            if (handedPrompt) {
                this.$nextTick(() => this.prompt = handedPrompt);
            }

            // Le mode Studio du chat n'ouvre pas le module : il ne se compte pas comme tel.
            if (!templates.embedded) {
                trackProductEvent(PRODUCT_EVENTS.MODULE_OPENED, '', 'imagine');
            }

            // The floating brainstorm panel hands its answer back by event, so
            // this works whether the panel sits inside our Alpine scope or not.
            onBrainstormApply('prompt', (content) => {
                this.prompt = content;
                this.$nextTick(() => this.$refs.prompt?.focus());
            });

            this.initTemplates({
                shelf: templates.shelf || [],
                count: templates.count || 0,
                presetType: 'image-generation',
                itemType: 'images',
                communityAvailable: templates.community_available || false,
                communityEnabled: templates.community_enabled || false,
                labels: templates.labels || {},
                embedded: !!templates.embedded,
            });

            services.forEach(service => {
                service.models.forEach(model => {
                    let adapter = this.buildAdapter(service, model);
                    this.adapters.push(adapter)
                });
            });

            applyAliasGrants(this.adapters);
            this.sortAdapters();
            this.workflow = this.findInitialWorkflow();
            this.selectModel(this.findModel());

            this.$watch('preview', (value) => {
                if (value) {
                    if (!templates.embedded) this.$store.recents?.upsert(value);
                }

                this.promptExpanded = false;
                this.$nextTick(() => this.measurePrompt());
            });

            // A narrower column clamps at a different point (V5).
            this.onResize = () => {
                clearTimeout(this.resizeTimer);
                this.resizeTimer = setTimeout(() => this.measurePrompt(), 150);
            };

            window.addEventListener('resize', this.onResize);
            document.fonts?.ready.then(() => this.measurePrompt());

            this.$watch('adapter', () => {
                // Another model drops the images it can't take (r16): say so, not silently.
                const had = this.images.length + Object.values(this.media).reduce((n, files) => n + files.length, 0);
                this.reset();
                if (had > 0) globalThis.toast?.error(__('The added images were removed: add them again for this model.'));
            });
            this.$watch('sourceImage', (value) => {
                if (value && this.targetEditPendingOpen) {
                    this.$nextTick(() => this.openTargetEdit());
                }
            });

            if (image) {
                this.select(image);
                // Opened from a client's points on this image (e26): its retouch, the points painted and said.
                const notes = templates.embedded ? null : takeStudioAnnotations(image.id);
                if (notes?.length) {
                    this.$nextTick(() => {
                        this.actionEdit();
                        if (this.workflow === 'image.edit') this.$nextTick(() => applyStudioAnnotations(this, notes, 'image'));
                    });
                }
            }
        },

        findModel() {
            // Parse query parameters and find the parameter 'model'
            let url = new URL(window.location.href);
            let m = url.searchParams.get('model');

            if (m) {
                let adapter = this.findAdapter(m);

                if (adapter) {
                    return adapter.model.key;
                }
            }

            const workflow = this.workflow || this.defaultWorkflow();
            const savedWorkflowModel = workflow && workflow !== 'all'
                ? lastUsed.getLastUsed(`imagine.model.${workflow}`)
                : null;

            if (savedWorkflowModel) {
                let adapter = this.findAdapter(savedWorkflowModel);
                if (adapter && this.adapterMatchesWorkflow(adapter, workflow)) {
                    return adapter.model.key;
                }
            }

            // Check for saved model 
            const savedModel = lastUsed.getLastUsed('imagine.model');
            if (savedModel) {
                let adapter = this.findAdapter(savedModel);
                if (adapter) {
                    return adapter.model.key;
                }
            }

            return this.workflowAdapters()[0]?.model?.key || model;
        },

        findInitialWorkflow() {
            let url = new URL(window.location.href);
            let queryModel = url.searchParams.get('model');
            let queryAdapter = queryModel ? this.findAdapter(queryModel) : null;
            let queryWorkflow = this.findWorkflowForAdapter(queryAdapter);

            if (queryWorkflow) {
                return queryWorkflow;
            }

            const savedWorkflow = this.normalizeWorkflow(lastUsed.getLastUsed('imagine.workflow'));
            if (savedWorkflow) {
                return savedWorkflow;
            }

            const savedModel = lastUsed.getLastUsed('imagine.model');
            const savedAdapter = savedModel ? this.findAdapter(savedModel) : null;
            const savedModelWorkflow = this.findWorkflowForAdapter(savedAdapter);

            return savedModelWorkflow || this.defaultWorkflow();
        },

        enter(e) {
            if (e.key === 'Enter' && !e.shiftKey && this.canSubmit()) {
                e.preventDefault();
                this.submit();
            }
        },

        sortAdapters() {
            // Sort adapters by granted first, then by pinned status and order
            this.adapters.sort((a, b) => {
                const grantedA = a.model.granted || false;
                const grantedB = b.model.granted || false;

                // First sort by granted status (granted models first)
                if (grantedA !== grantedB) {
                    return grantedB - grantedA; // Sort granted models first (true values come before false)
                }

                // En retrait : après tous les autres du même forfait.
                const retiredA = Boolean(a.model.attributes?.deprecated);
                const retiredB = Boolean(b.model.attributes?.deprecated);

                if (retiredA !== retiredB) {
                    return retiredA - retiredB;
                }

                // If granted status is the same, sort by pinned status
                const pinnedA = a.pinned || false;
                const pinnedB = b.pinned || false;

                if (pinnedA !== pinnedB) {
                    return pinnedB - pinnedA; // Sort pinned models first
                }

                // If both are pinned, sort by pin order (most recently pinned first)
                if (pinnedA && pinnedB) {
                    const orderA = pins.getPinOrder(a.model.key, 'model');
                    const orderB = pins.getPinOrder(b.model.key, 'model');
                    return orderA - orderB; // Lower index (earlier pinned) comes first
                }

                const rankA = Number(a.model.config?.product?.rank ?? 999);
                const rankB = Number(b.model.config?.product?.rank ?? 999);
                if (rankA !== rankB) {
                    return rankA - rankB;
                }

                return String(a.model.name || '').localeCompare(String(b.model.name || ''));
            });
        },

        findAdapter(key) {
            return resolveAdapterAlias(this.adapters, key);
        },

        previewModelName(preview = this.preview) {
            return publicModelNameForKey(this.adapters, preview?.model || '');
        },

        buildAdapter(service, model) {
            let adapter = { ...service };
            adapter.model = model;
            delete adapter.models;

            let t = [];
            if (model.modalities?.input?.includes('image')) {
                t.push('image/jpeg', 'image/png', 'image/webp', 'image/gif');
            }

            adapter.file_types = t;
            adapter.pinned = pins.isPinned(model.key, 'model');
            return adapter;
        },

        togglePin(object) {
            pins.toggle(object.model.key, 'model');
            object.pinned = !object.pinned;
            this.sortAdapters();
        },

        selectModel(key, options = {}) {
            const adapter = this.findAdapter(key);
            if (adapter) {
                if (!options.keepWorkflow) {
                    const workflow = this.findWorkflowForAdapter(adapter);
                    if (workflow) {
                        this.workflow = workflow;
                    }
                }

                this.adapter = adapter
                this.reset();
            }
        },

        /**
         * Record the model (and the tool it served) as last used. Called when
         * something is generated with it, never on a mere look (V5): browsing
         * the grid is only an intention.
         */
        rememberModel() {
            if (!this.adapter) {
                return;
            }

            lastUsed.setLastUsed(this.adapter.model.key, 'imagine.model');

            if (this.workflow) {
                lastUsed.setLastUsed(this.workflow, 'imagine.workflow');
                lastUsed.setLastUsed(this.adapter.model.key, `imagine.model.${this.workflow}`);
            }
        },

        /** V5 name used by templates.js: point the studio at a model. */
        applyModel(key) {
            this.selectModel(key);
        },

        /** What the shared template code counts against a requirement. */
        inputCount() {
            return this.imageInputCount();
        },

        selectWorkflow(key) {
            const workflow = this.normalizeWorkflow(key);
            if (!workflow) {
                return;
            }

            const previousWorkflow = this.workflow;
            this.workflow = workflow;

            // Before the model-resolution branches below, all of which return
            // early: the acknowledgement is about the click, not about which
            // model the choice settles on.
            this.acknowledgeWorkflowChange(workflow, previousWorkflow);

            if (workflow !== 'image.edit') {
                this.sourceImage = null;
                this.resetTargetEditMask();
                this.closeTargetEdit();
                this.targetEditPendingOpen = false;
            }

            const savedModel = workflow !== 'all'
                ? lastUsed.getLastUsed(`imagine.model.${workflow}`)
                : lastUsed.getLastUsed('imagine.model');
            const savedAdapter = savedModel ? this.findAdapter(savedModel) : null;

            if (savedAdapter && this.adapterMatchesWorkflow(savedAdapter, workflow)) {
                this.selectModel(savedModel, { keepWorkflow: true });
                return;
            }

            if (!this.adapterMatchesWorkflow(this.adapter, workflow)) {
                const next = this.workflowAdapters()[0];
                if (next) {
                    this.selectModel(next.model.key, { keepWorkflow: true });
                }
                return;
            }

            if (workflow !== previousWorkflow) {
                this.reset();
            }
        },

        /**
         * Make a workflow choice visibly do something.
         *
         * Testers reported that picking an option changed nothing on screen, so
         * they had to guess that "Paramètres" held the settings that came with
         * it. The inline pills and the references zone now redraw for the chosen
         * workflow; moving the caret into the prompt is what says the app
         * registered the click and is ready for the next step.
         */
        acknowledgeWorkflowChange(workflow, previousWorkflow) {
            if (workflow === previousWorkflow) {
                return;
            }

            this.$nextTick(() => this.$refs.prompt?.focus());
        },

        normalizeWorkflow(key) {
            return this.workflowTabs.some(tab => tab.key === key) ? key : null;
        },

        defaultWorkflow() {
            return this.workflowTabs.find(tab => tab.key !== 'all' && this.workflowCount(tab.key) > 0)?.key || 'all';
        },

        visibleWorkflowTabs() {
            return this.workflowTabs.filter(tab => tab.key === 'all' || this.workflowCount(tab.key) > 0);
        },

        workflowCount(key) {
            return visibleWorkflowCount(this.adapters, key, 'image');
        },

        workflowAdapters() {
            return visibleWorkflowAdapters(this.adapters, this.workflow || this.defaultWorkflow(), 'image');
        },

        adapterWorkflows(adapter) {
            return workflowAdapterWorkflows(adapter, 'image');
        },

        adapterMatchesWorkflow(adapter, workflow = this.workflow) {
            return workflowAdapterMatches(adapter, workflow, 'image');
        },

        findWorkflowForAdapter(adapter) {
            return workflowForAdapter(adapter, this.workflowTabs, 'image');
        },

        workflowLabel(workflow = this.workflow) {
            return visibleWorkflowLabel(workflow, this.workflowTabs);
        },

        isWorkflowVariant(adapter = this.adapter, workflow = this.workflow) {
            return workflowVariant(adapter, workflow, this.workflowTabs, 'image');
        },

        adapterDisplayName(adapter = this.adapter, workflow = this.workflow) {
            return workflowAdapterDisplayName(adapter, workflow, this.workflowTabs, 'image');
        },

        activeModelConfig(adapter = this.adapter, workflow = this.workflow) {
            return workflowActiveModelConfig(adapter, workflow, 'image');
        },

        activeImagesConfig() {
            return this.activeModelConfig()?.images || null;
        },

        activeMediaInputs() {
            const inputs = this.activeModelConfig()?.media_inputs || [];
            if (!this.sourceImage) {
                return inputs;
            }

            return inputs.filter(input => !this.isMaskMediaInput(input));
        },

        /**
         * The references zone, normalised for snippets/model-references.twig.
         *
         * Testers could not find how to attach a reference, and could not see
         * what had been attached. Both the `images` block and every non-mask
         * media input become a named slot here, with its thumbnails, so the zone
         * says what the model will look at. The payload is untouched: files
         * still leave as `images[]` / `media_<key>[]`; library picks leave as
         * paired `source_image_ids[]` / `source_image_targets[]` values.
         */
        referenceSlots() {
            const config = this.activeModelConfig() || {};
            const slots = [];
            const imagesConfig = config.images;

            if (imagesConfig) {
                const limit = imagesConfig.limit || 1;
                const items = this.libraryReferenceItems('images');

                if (this.sourceImageUsesImages()) {
                    items.push({
                        key: 'images:source',
                        name: this.sourceImage.title,
                        url: this.sourceImage.url,
                        source: 'library',
                    });
                }

                this.images.forEach((file, index) => {
                    items.push({
                        key: `images:file:${index}:${file.name}`,
                        name: file.name,
                        file,
                        source: 'file',
                    });
                });

                slots.push({
                    key: 'images',
                    ...this.referenceMeta({
                        key: 'images',
                        label: this.workflow === 'image.create'
                            ? __('Reference')
                            : (imagesConfig.label || __('Source image')),
                        short_label: this.workflow === 'image.create' ? __('Reference') : 'Source',
                    }),
                    limit,
                    accept: (imagesConfig.mime || ['image/jpeg', 'image/png', 'image/webp']).join(','),
                    multiple: limit > 1,
                    required: !!imagesConfig.required,
                    canAdd: items.length < limit,
                    supportsLibrary: items.length < limit
                        && supportsLibrarySource(this.adapter),
                    // Aucun modele image du registre ne donne un sens a la
                    // position d'une reference, contrairement aux frames video.
                    orderable: false,
                    referenceTag: null,
                    items,
                });
            }

            for (const input of this.activeMediaInputs()) {
                if (this.isMaskMediaInput(input)) {
                    continue;
                }

                const limit = input.limit || 1;
                const slotKey = `media:${input.key}`;
                const items = this.libraryReferenceItems(slotKey);

                if (this.sourceImageMatchesInput(input)) {
                    items.push({
                        key: `media:${input.key}:source`,
                        name: this.sourceImage.title,
                        url: this.sourceImage.url,
                        source: 'library',
                    });
                }

                this.mediaInputFiles(input).forEach((file, index) => {
                    items.push({
                        key: `media:${input.key}:file:${index}:${file.name}`,
                        name: file.name,
                        file,
                        source: 'file',
                    });
                });

                slots.push({
                    key: slotKey,
                    ...this.referenceMeta(input),
                    inputKey: input.key,
                    limit,
                    accept: this.mediaAccept(input),
                    multiple: limit > 1,
                    required: !!input.required,
                    canAdd: items.length < limit,
                    supportsLibrary: items.length < limit
                        && this.isSourceImageMediaInput(input)
                        && supportsLibrarySource(this.adapter),
                    orderable: false,
                    referenceTag: null,
                    items,
                });
            }

            return slots;
        },

        /**
         * Files dropped on the references zone.
         *
         * Routed to the first slot that still has room and accepts the type, so
         * dragging an image straight from the desktop lands where it belongs
         * instead of opening a dialog first.
         */
        dropOnReferences($event) {
            const files = Array.from($event.dataTransfer?.files || []);
            if (!files.length) {
                return;
            }

            for (const slot of this.referenceSlots()) {
                if (!slot.canAdd) {
                    continue;
                }

                const accepted = files.filter(file => this.fileMatchesAccept(file, slot.accept));
                if (!accepted.length) {
                    continue;
                }

                this.attachReferenceFiles(slot, accepted);
                return;
            }

            toast.show(
                __('No reference slot can take this file with the selected model.'),
                'ti ti-alert-square-rounded'
            );
        },

        referenceTotal() {
            return this.referenceSlots().reduce((total, slot) => total + slot.items.length, 0);
        },

        referenceLimit() {
            return this.referenceSlots().reduce((total, slot) => total + slot.limit, 0);
        },

        addReferenceFiles(slot, $event) {
            const files = Array.from($event.target?.files || []);
            $event.target.value = null;

            this.attachReferenceFiles(slot, files);
        },

        attachReferenceFiles(slot, files) {
            if (!files.length) {
                return;
            }

            const remaining = Math.max(0, slot.limit - slot.items.length);
            const accepted = files.slice(0, remaining);

            if (!accepted.length) {
                toast.show(
                    (slot.limit > 1
                        ? __('This reference accepts up to :count files.')
                        : __('This reference accepts up to :count file.')).replace(':count', slot.limit),
                    'ti ti-alert-square-rounded'
                );
                return;
            }

            if (slot.key === 'images') {
                this.images = [...this.images, ...accepted];
                return;
            }

            const inputKey = slot.inputKey;
            this.media = {
                ...this.media,
                [inputKey]: [...(this.media[inputKey] || []), ...accepted],
            };
        },

        removeReferenceItem(slot, item) {
            if (item.source === 'library-reference') {
                this.removeLibraryReference(slot.key, item);
                return;
            }

            if (item.source === 'library') {
                this.removeSourceImage();
                return;
            }

            releaseReferencePreviewUrl(item.file);

            if (slot.key === 'images') {
                this.images = this.images.filter(file => file !== item.file);
                return;
            }

            this.media = {
                ...this.media,
                [slot.inputKey]: (this.media[slot.inputKey] || []).filter(file => file !== item.file),
            };
        },

        openReferenceLibrary(slot) {
            this.libraryPicker.slotKey = slot.key;
            this.libraryPicker.label = slot.label;
            this.libraryPicker.remaining = Math.max(0, slot.limit - slot.items.length);
            this.libraryPicker.multiple = this.libraryPicker.remaining > 1;
            this.libraryPicker.selected = [];

            window.modal.open('reference-library');

            if (!this.libraryPicker.loaded) {
                this.fetchReferenceLibrary();
            }
        },

        fetchReferenceLibrary(more = false) {
            if (this.libraryPicker.loading) {
                return;
            }

            const params = { limit: 24 };
            const items = this.libraryPicker.items;

            if (more && items.length > 0) {
                params.starting_after = items[items.length - 1].id;
            }

            this.libraryPicker.loading = true;

            api.get('/library/images', params)
                .then(response => response.json())
                .then(list => {
                    const data = list.data || [];
                    const seen = new Set(this.libraryPicker.items.map(item => item.id));

                    for (const item of data) {
                        // Only a finished generation carries a file the provider
                        // can read back.
                        if (!item?.id || seen.has(item.id) || !isSuccess(item.state) || !item.output_file?.url) {
                            continue;
                        }

                        seen.add(item.id);
                        this.libraryPicker.items.push(item);
                    }

                    if (data.length < params.limit) {
                        this.libraryPicker.loaded = true;
                    }
                })
                .finally(() => {
                    this.libraryPicker.loading = false;
                });
        },

        isReferenceLibrarySelected(resource) {
            return this.libraryPicker.selected.some(item => item.id === resource.id);
        },

        toggleReferenceLibraryItem(resource) {
            if (this.isReferenceLibrarySelected(resource)) {
                this.libraryPicker.selected = this.libraryPicker.selected
                    .filter(item => item.id !== resource.id);
                return;
            }

            if (!this.libraryPicker.multiple) {
                this.libraryPicker.selected = [resource];
                return;
            }

            if (this.libraryPicker.selected.length >= this.libraryPicker.remaining) {
                toast.show(
                    (this.libraryPicker.remaining > 1
                        ? __('You can choose up to :count images.')
                        : __('You can choose up to :count image.')).replace(':count', this.libraryPicker.remaining),
                    'ti ti-alert-square-rounded'
                );
                return;
            }

            this.libraryPicker.selected = [...this.libraryPicker.selected, resource];
        },

        confirmReferenceLibrary() {
            const selected = this.libraryPicker.selected;
            if (selected.length === 0) {
                return;
            }

            const target = this.libraryPicker.slotKey;
            const current = this.libraryReferences[target] || [];
            const seen = new Set(current.map(reference => reference.id));
            const added = selected
                .filter(resource => !seen.has(resource.id))
                .map(resource => this.createSourceImage(resource, target));

            this.libraryReferences = {
                ...this.libraryReferences,
                [target]: [...current, ...added].slice(0, current.length + this.libraryPicker.remaining),
            };
            this.libraryPicker.selected = [];

            window.modal.close();
        },

        reset() {
            for (let key in this.params) {
                if (this.original[key] === undefined) {
                    delete this.params[key];
                    continue;
                }

                this.params[key] = this.original[key];
            }

            this.clearAttachments();
            this.refreshQuickParams();
        },

        /**
         * Drop every attachment, releasing the thumbnail URLs they pinned.
         *
         * A cached object URL keeps its blob alive until revoked, so emptying
         * the lists without this leaks one blob per file for the rest of the
         * page session.
         */
        clearAttachments() {
            for (const file of this.images) {
                releaseReferencePreviewUrl(file);
            }

            for (const files of Object.values(this.media)) {
                for (const file of files) {
                    releaseReferencePreviewUrl(file);
                }
            }

            this.images = [];
            this.media = {};
            this.libraryReferences = {};
            this.attachmentsExpanded = false;
        },

        /**
         * L'invite reste possible en complément du pinceau, jamais en
         * remplacement : sur un outil qui le déclare, une zone peinte suffit.
         */
        promptRequired() {
            const config = this.activeModelConfig() || {};
            if (config.prompt === false) {
                return false;
            }

            return !(config.mask_replaces_prompt && this.targetEditHasSelection);
        },

        canSubmit() {
            if (this.isProcessing) {
                return false;
            }

            // A locked template carries its own instructions.
            const requiresPrompt = this.promptRequired() && !this.isTemplateLocked();

            return (!requiresPrompt || !!this.prompt)
                && !!this.adapter?.model?.granted
                && !this.hasMissingRequiredInputs()
                && this.inputsMissing(this.inputCount()) === 0;
        },

        /**
         * The required inputs the model is still waiting for, by name.
         *
         * Named rather than counted, because this list is what tells the user
         * which reference is missing instead of leaving them with a disabled
         * button and no explanation.
         */
        missingRequiredInputs() {
            const config = this.activeModelConfig();
            const missing = [];

            if (config.images?.required && this.imageInputCount() === 0) {
                missing.push(config.images.label || 'Image');
            }

            for (const input of (config.media_inputs || [])) {
                if (!input.required) {
                    continue;
                }

                if (
                    this.mediaInputFiles(input).length > 0
                    || this.libraryReferenceItems(`media:${input.key || input.field}`).length > 0
                    || this.targetEditMaskMatchesInput(input)
                    || this.sourceImageMatchesInput(input)
                ) {
                    continue;
                }

                missing.push(this.referenceMeta(input).label);
            }

            return missing;
        },

        hasMissingRequiredInputs() {
            return this.missingRequiredInputs().length > 0;
        },

        /**
         * Why the generation cannot start yet, in the user's words.
         *
         * Same conditions `canSubmit()` applies — one source, so the button and
         * the explanation can never disagree.
         */
        submitBlockers() {
            const blockers = [];

            if (this.promptRequired() && !this.isTemplateLocked() && !this.prompt) {
                blockers.push(__('Write a prompt'));
            }

            for (const label of this.missingRequiredInputs()) {
                blockers.push(__('Add: :label', { ':label': label }));
            }

            const templateHint = this.templateInputsHint(this.inputsMissing(this.inputCount()));
            if (templateHint) {
                blockers.push(templateHint);
            }

            return blockers;
        },

        /** Why the send button is not available yet: the first blocker (V5 tooltip). */
        submitHint() {
            return this.canSubmit() ? '' : (this.submitBlockers()[0] || '');
        },

        promptPlaceholder() {
            if (this.isTemplateLocked()) {
                return this.allowsExtraPrompt()
                    ? (this.labels.locked_extra || '')
                    : (this.labels.locked || '');
            }

            return this.sourceImage
                ? __('Describe the change to make to this image')
                : __('Type a prompt here...');
        },

        async submit() {
            if (this.isProcessing) {
                return;
            }

            const generatedMask = await this.targetEditMaskFile();

            this.isProcessing = true;
            this.preview = null;

            let data = {
                ...this.params,
                // Le style choisi complète l'invite à l'envoi, sans toucher au texte saisi.
                prompt: this.styledPrompt(this.prompt),
                negative_prompt: this.negativePrompt,
                model: this.adapter.model.key || null,
            };

            if (this.sourceImage?.id) {
                data.source_image_id = this.sourceImage.id;
                if (this.sourceImage.fileId) data.source_image_file_id = this.sourceImage.fileId;
                data.source_image_target = this.sourceImageTarget();
            }

            if (this.selectedTemplate) {
                data.preset = this.selectedTemplate.id;

                if (this.selectedTemplate.is_locked) {
                    // A locked template's prompt, model and pinned params live
                    // on the server (PresetRequestComposer); ours would be
                    // discarded, so they are not sent.
                    delete data.model;
                    data.prompt = this.allowsExtraPrompt() ? (this.prompt || '') : '';

                    (this.selectedTemplate.pinned_params || [])
                        .forEach(key => delete data[key]);
                }
            }

            let body = new FormData();
            for (let key in data) {
                if (data[key] === undefined || data[key] === null) {
                    continue;
                }

                body.append(key, this.serializeParamValue(data[key]));
            }

            for (const [target, references] of Object.entries(this.libraryReferences)) {
                for (const reference of references) {
                    body.append('source_image_ids[]', reference.id);
                    body.append('source_image_targets[]', target);
                }
            }

            for (let image of this.images) {
                body.append('images[]', image);
            }

            const media = { ...this.media };
            if (generatedMask) {
                const input = this.maskMediaInput();
                const key = input?.key || input?.field || 'mask';
                media[key] = [generatedMask];
            }

            for (let key in media) {
                for (let file of media[key]) {
                    body.append(`media_${key}[]`, file);
                }
            }

            if (!this.isTemplateLocked()) {
                this.rememberModel();
            }

            trackProductEvent(
                PRODUCT_EVENTS.GENERATION_STARTED,
                this.adapter?.model?.key || '',
                'imagine',
            );

            this.postBatch(`/ai/images`, body)
                .then(([image, ...extras]) => {
                    this.closeTargetEdit();
                    this.resetTargetEditMask();
                    // The page stays put and the box keeps its prompt and
                    // references, ready for another model or a tweak (27/10).
                    this.showBatch([image, ...extras]);
                })
                .catch(error => {
                    trackProductEvent(PRODUCT_EVENTS.GENERATION_FAILED, 'unknown', 'imagine');

                    // Hosted in another page, the address stays that page's.
                    if (templates.embedded) {
                        return;
                    }

                    let url = new URL(window.location.href);
                    url.pathname = '/app/imagine/';
                    window.history.pushState({}, '', url);
                }).finally(() => {
                    this.isProcessing = false;
                });
        },

        select(image) {
            // An open tab covers the content column (V5).
            this.closeTab();

            this.preview = image;
            this.form = false;
            this.loadGenerationFeedback(image);

            let url = new URL(window.location.href);
            url.pathname = '/app/imagine/' + image.id;
            window.history.pushState({}, '', url);

            this.checkProgress();
        },

        /**
         * Follow the open generation until it settles (V5), and count its
         * outcome once, when it leaves the in-flight states. Stops as soon as
         * something else is open.
         */
        checkProgress() {
            if (!isInFlight(this.preview?.state)) {
                return;
            }

            const id = this.preview.id;

            // Quietly, and stop on failure: after private mode is turned off
            // a private image answers 404.
            api.get(`/library/images/${id}`, {}, { errorHandler: false })
                .then(response => response.json())
                .then(image => {
                    if (this.preview?.id !== id) {
                        return;
                    }

                    this.preview = image;

                    if (isInFlight(image.state)) {
                        setTimeout(() => this.checkProgress(), 5000);
                        return;
                    }

                    trackGenerationOutcome(image, 'imagine');
                })
                .catch(() => {});
        },

        remove(image) {
            this.isDeleting = true;

            api.delete(`/library/images/${image.id}`)
                .then(() => {
                    this.preview = null;
                    this.form = true;

                    window.modal.close();

                    toast.show(__('Image deleted.'), 'ti ti-trash');
                    this.isDeleting = false;

                    let url = new URL(window.location.href);
                    url.pathname = '/app/imagine/';
                    window.history.pushState({}, '', url);

                    this.$store.recents?.remove(image.id);
                })
                .catch(error => this.isDeleting = false);
        },

        copyImgToClipboard(image) {
            return copyGeneratedImage(image?.output_file);
        },


        save(resource) {
            if (!resource?.id) {
                return;
            }

            api.post(`/library/images/${resource.id}`, {
                title: resource.title,
            }).then((resp) => {
                // Update the item in the history list
                this.updateHistory(resp.data);
            });
        },

        addImage($event) {
            const files = Array.from($event.target.files);
            const imageConfig = this.activeImagesConfig();

            if (!imageConfig) {
                $event.target.value = null;
                return;
            }

            const limit = imageConfig.limit || 1;
            const remaining = Math.max(0, limit - this.imageInputCount());

            this.images = [
                ...this.images,
                ...files.slice(0, remaining)
            ];

            $event.target.value = null;
            // No longer opens the options modal: the references zone shows the
            // thumbnails on the prompt bar, so the forced detour that taught
            // testers "the settings are hidden somewhere" is gone.
        },

        removeImage(image) {
            this.images = this.images.filter(f => f !== image);
        },

        removeSourceImage() {
            this.sourceImage = null;
            this.resetTargetEditMask();
            this.closeTargetEdit();
            this.targetEditPendingOpen = false;
        },

        createSourceImage(image, target = null) {
            return {
                id: image.id,
                fileId: image.output_file?.id || null,
                url: image.output_file?.url || null,
                width: image.output_file?.width || null,
                height: image.output_file?.height || null,
                title: image.title || image.params?.prompt || __('Source image'),
                origin: 'generated',
                target,
            };
        },

        libraryReferenceItems(target) {
            return (this.libraryReferences[target] || []).map((reference, index) => ({
                ...reference,
                key: `${target}:library:${reference.id}:${index}`,
                name: reference.title,
                source: 'library-reference',
            }));
        },

        removeLibraryReference(target, item) {
            const remaining = (this.libraryReferences[target] || [])
                .filter(reference => reference.id !== item.id);
            const references = { ...this.libraryReferences };

            if (remaining.length > 0) {
                references[target] = remaining;
            } else {
                delete references[target];
            }

            this.libraryReferences = references;
        },

        sourceImageTarget(adapter = this.adapter) {
            if (!this.sourceImage) {
                return 'images';
            }

            const config = this.activeModelConfig(adapter) || {};

            if (this.sourceImage.target === 'images' && config.images) {
                return 'images';
            }

            const targetInput = (config.media_inputs || []).find(input => (
                this.sourceImage.target === `media:${input.key || input.field}`
            ));
            if (targetInput) {
                return this.sourceImage.target;
            }

            if (config.images) {
                return 'images';
            }

            const input = (config.media_inputs || []).find(input => this.isSourceImageMediaInput(input));
            if (!input) {
                return 'images';
            }

            return `media:${input.key || input.field}`;
        },

        isSourceImageMediaInput(input) {
            const key = String(input?.key || '').toLowerCase();
            const field = String(input?.field || '').toLowerCase();
            const label = String(input?.label || '').toLowerCase();
            const haystack = `${key} ${field} ${label}`;

            return haystack.includes('image')
                && !haystack.includes('mask')
                && !haystack.includes('style')
                && !haystack.includes('moodboard');
        },

        isMaskMediaInput(input) {
            const key = String(input?.key || '').toLowerCase();
            const field = String(input?.field || '').toLowerCase();
            const label = String(input?.label || '').toLowerCase();
            return `${key} ${field} ${label}`.includes('mask');
        },

        /**
         * Le masque de l'outil en cours d'abord (Objet déclare le sien sous
         * image.remove-object), celui de Modifier sinon. Chercher seulement
         * sous Modifier faisait croire qu'Object Removal n'en avait pas, et
         * le bouton Sélectionner basculait vers GPT Image 2.
         */
        maskMediaInput(adapter = this.adapter) {
            for (const workflow of [this.workflow, 'image.edit']) {
                const config = this.activeModelConfig(adapter, workflow) || {};
                const input = (config.media_inputs || []).find(candidate => this.isMaskMediaInput(candidate));
                if (input) {
                    return input;
                }
            }

            return null;
        },

        supportsTargetedEdit(adapter = this.adapter) {
            return !!this.maskMediaInput(adapter);
        },

        /**
         * The image the brush paints on.
         *
         * Two routes lead here. "Modifier" on a result sets `sourceImage`; or the
         * user attaches an image to the model's own image input, which is how the
         * Objet (suppression) workflow works. Only the first route was wired, so
         * on the object-removal tool — the one place people go to erase
         * something — the brush was simply absent, and removal could only be
         * driven by describing the object in words.
         */
        editSource() {
            const librarySource = this.sourceImage
                || this.libraryReferenceItems('images')[0]
                || Object.values(this.libraryReferences).flat()[0]
                || null;

            if (librarySource?.url) {
                return {
                    url: librarySource.url,
                    width: librarySource.width,
                    height: librarySource.height,
                    title: librarySource.title,
                    origin: 'library',
                };
            }

            const file = this.firstAttachedImageFile();
            if (!file) {
                return null;
            }

            return {
                url: referencePreviewUrl(file),
                width: null,
                height: null,
                title: file.name,
                origin: 'file',
            };
        },

        firstAttachedImageFile() {
            if (this.images.length > 0) {
                return this.images[0];
            }

            for (const input of this.activeMediaInputs()) {
                if (this.isMaskMediaInput(input) || !this.isSourceImageMediaInput(input)) {
                    continue;
                }

                const files = this.mediaInputFiles(input);
                if (files.length > 0) {
                    return files[0];
                }
            }

            return null;
        },

        /**
         * Move to a model that accepts a painted mask, keeping the image.
         *
         * `fal-ai/object-removal` takes an image and a written instruction, and
         * declares no mask input — so painting is genuinely impossible there, and
         * hiding the brush without a word is what made testers conclude the
         * feature did not exist. Say what is happening and switch, rather than
         * pretend the capability is missing from the product.
         */
        switchToMaskEditModel() {
            const adapter = this.workflowAdaptersFor('image.edit')
                .find(candidate => candidate.model.granted && this.supportsTargetedEdit(candidate));

            if (!adapter) {
                toast.show(
                    __('No model in your plan supports brush selection.'),
                    'ti ti-lock'
                );
                return;
            }

            // selectModel() clears the attachments, so carry the image across.
            const carriedSource = this.sourceImage;
            const carriedFile = carriedSource ? null : this.firstAttachedImageFile();

            this.workflow = 'image.edit';
            lastUsed.setLastUsed('image.edit', 'imagine.workflow');
            this.selectModel(adapter.model.key, { keepWorkflow: true });

            this.$nextTick(() => {
                if (carriedSource) {
                    this.sourceImage = carriedSource;
                } else if (carriedFile) {
                    const slot = this.referenceSlots()
                        .find(candidate => candidate.role === 'image' && candidate.canAdd);

                    if (slot) {
                        this.attachReferenceFiles(slot, [carriedFile]);
                    }
                }

                toast.show(
                    __(':model supports brush selection. Paint the area to remove, then describe the edit.', { ':model': this.adapterDisplayName(adapter) }),
                    'ti ti-brush'
                );

                if (this.editSource()) {
                    this.$nextTick(() => this.openTargetEdit());
                }
            });
        },

        hasGrantedMaskEditModel() {
            return this.workflowAdaptersFor('image.edit')
                .some(adapter => adapter.model.granted && this.supportsTargetedEdit(adapter));
        },

        sourceImageUsesImages() {
            return this.sourceImage && this.sourceImageTarget() === 'images';
        },

        sourceImageMatchesInput(input) {
            return this.sourceImage
                && this.sourceImageTarget() === `media:${input.key || input.field}`;
        },

        targetEditMaskMatchesInput(input) {
            return this.targetEditHasSelection
                && this.supportsTargetedEdit()
                && this.isMaskMediaInput(input);
        },

        imageInputCount() {
            return this.images.length
                + this.libraryReferenceItems('images').length
                + (this.sourceImageUsesImages() ? 1 : 0);
        },

        serializeParamValue(value) {
            return typeof value === 'object' ? JSON.stringify(value) : value;
        },




        mediaInputFiles(input) {
            return this.media[input.key] || [];
        },

        mediaTotalCount() {
            const uploaded = Object.values(this.media).reduce((total, files) => total + files.length, 0);
            return uploaded + (this.targetEditHasSelection && this.supportsTargetedEdit() ? 1 : 0);
        },

        mediaAccept(input) {
            const accept = input.mime || input.accept || ['image/jpeg', 'image/png', 'image/webp'];
            return Array.isArray(accept) ? accept.join(',') : accept;
        },

        addMedia($event, input) {
            const files = Array.from($event.target.files);
            const limit = input.limit || 1;
            const current = this.media[input.key] || [];

            this.media = {
                ...this.media,
                [input.key]: [
                    ...current,
                    ...files.slice(0, limit - current.length)
                ]
            };

            $event.target.value = null;
        },

        removeMedia(input, file) {
            this.media = {
                ...this.media,
                [input.key]: (this.media[input.key] || []).filter(f => f !== file)
            };
        },

        isImageFile(file) {
            return file?.type?.startsWith('image/');
        },

        updateHistory(image) {
            this.$store.recents?.upsert(image);
        },

        actionNew() {
            this.prompt = null;
            this.negativePrompt = null;
            this.params = {};
            this.clearAttachments();
            this.sourceImage = null;
            this.resetTargetEditMask();
            this.closeTargetEdit();
            this.targetEditPendingOpen = false;

            this.promptExpanded = false;
            this.form = true;

            let url = new URL(window.location.href);
            url.pathname = '/app/imagine/';
            window.history.pushState({}, '', url);

            this.$nextTick(() => {
                this.$refs.prompt?.focus();
            });
        },

        /**
         * Restores the whole recipe -- prompt, model, params and the reference
         * images -- so the user can adjust and run it again (V5 Remix).
         */
        actionRemix() {
            trackProductEvent(PRODUCT_EVENTS.RESULT_REUSED, 'revise', 'imagine');

            this.prompt = this.preview.params?.prompt || null;
            this.negativePrompt = this.preview.params?.negative_prompt || null;
            this.clearAttachments();
            this.sourceImage = null;
            this.resetTargetEditMask();
            this.closeTargetEdit();
            this.targetEditPendingOpen = false;

            let params = { ...this.preview.params };
            delete params.prompt;
            delete params.negative_prompt;
            delete params.images;
            // A remix is a new creation, not one more of the old batch.
            delete params.batch;
            Object.keys(params)
                .filter(key => key.startsWith('media_'))
                .forEach(key => delete params[key]);

            this.selectModel(this.preview.model);

            const notice = reviseNotice(this.findAdapter(this.preview.model), this.preview.model, this.adapterDisplayName());
            if (notice) {
                toast.show(notice, 'ti ti-info-square-rounded');
            }
            this.form = true;

            this.$nextTick(() => {
                this.params = params;
            });

            this.restoreReferenceImages(this.preview);

            if (!templates.embedded) {
                let url = new URL(window.location.href);
                url.pathname = '/app/imagine/';
                window.history.pushState({}, '', url);
            }

            this.$nextTick(() => {
                this.$refs.prompt?.focus();
            });
        },

        /**
         * V5: the reference images a generation was made from come back with
         * its recipe, refetched and re-attached as uploads -- after the model
         * switch above has reset the attachments, and never past the limit.
         */
        restoreReferenceImages(resource) {
            this.restoreInputFiles(resource).then(images => {
                const config = this.activeImagesConfig();
                if (!config || !images.length) {
                    return;
                }

                const remaining = Math.max(0, (config.limit || 1) - this.imageInputCount());
                this.images = [...this.images, ...images.slice(0, remaining)];
            });
        },

        canEditWithPrompt() {
            return this.hasGrantedEditModel();
        },

        actionEditWithPrompt() {
            this.actionEdit();
        },

        actionEdit() {
            trackProductEvent(PRODUCT_EVENTS.RESULT_REUSED, 'edit', 'imagine');

            if (!this.preview?.output_file?.url) {
                toast.show(__('This image isn’t ready to edit yet.'), 'ti ti-alert-square-rounded');
                return;
            }

            const adapter = this.editAdapterForPreview();
            if (!adapter) {
                toast.show(__('No image editing model is available in your plan.'), 'ti ti-lock');
                return;
            }

            this.workflow = 'image.edit';
            lastUsed.setLastUsed('image.edit', 'imagine.workflow');
            this.selectModel(adapter.model.key, { keepWorkflow: true });

            this.prompt = null;
            this.negativePrompt = null;
            this.clearAttachments();
            this.sourceImage = this.createSourceImage(this.preview);
            this.form = true;
            this.resetTargetEditMask();
            this.closeTargetEdit();
            this.targetEditPendingOpen = false;

            if (!templates.embedded) {
                let url = new URL(window.location.href);
                url.pathname = '/app/imagine/';
                window.history.pushState({}, '', url);
            }
        },

        editAdapterForPreview() {
            const current = this.preview?.model ? this.findAdapter(this.preview.model) : null;
            if (
                current?.model?.granted
                && this.adapterMatchesWorkflow(current, 'image.edit')
                && (this.supportsTargetedEdit(current) || !this.hasGrantedMaskEditModel())
            ) {
                return current;
            }

            const maskAdapters = this.workflowAdaptersFor('image.edit')
                .filter(adapter => adapter.model.granted && this.supportsTargetedEdit(adapter));
            const gptImage = maskAdapters.find(adapter => adapter.model.key === 'openai/gpt-image-2');
            if (gptImage) {
                return gptImage;
            }

            if (maskAdapters.length > 0) {
                return maskAdapters[0];
            }

            const saved = lastUsed.getLastUsed('imagine.model.image.edit');
            const savedAdapter = saved ? this.findAdapter(saved) : null;
            if (savedAdapter?.model?.granted && this.adapterMatchesWorkflow(savedAdapter, 'image.edit')) {
                return savedAdapter;
            }

            return this.workflowAdaptersFor('image.edit').find(adapter => adapter.model.granted) || null;
        },

        workflowAdaptersFor(workflow) {
            return visibleWorkflowAdapters(this.adapters, workflow, 'image');
        },

        hasGrantedEditModel() {
            return this.workflowAdaptersFor('image.edit').some(adapter => adapter.model.granted);
        },

        openTargetEdit() {
            if (!this.editSource()?.url) {
                return;
            }

            this.targetEditPendingOpen = false;
            this.targetEditOpen = true;
            this.$nextTick(() => {
                this.syncTargetEditCanvas();
                this.$refs.prompt?.focus();
            });
        },

        closeTargetEdit() {
            this.targetEditOpen = false;
            this.targetEditDrawing = false;
            this.targetEditLastPoint = null;
            this.targetEditPendingOpen = false;
        },

        sourceImageAspectStyle() {
            const source = this.editSource();
            const width = Number(source?.width || 0);
            const height = Number(source?.height || 0);

            if (width > 0 && height > 0) {
                const ratio = width / height;
                // The composer stays under the image: leave it the room.
            return `aspect-ratio: ${width} / ${height}; max-width: min(100%, calc(55vh * ${ratio}));`;
            }

            return 'aspect-ratio: 1 / 1;';
        },

        setTargetEditTool(tool) {
            this.targetEditTool = tool === 'eraser' ? 'eraser' : 'brush';
        },

        syncTargetEditCanvas() {
            const canvas = this.$refs.targetEditMaskCanvas;
            const image = this.$refs.targetEditSourceImage;
            if (!canvas || !image) {
                return;
            }

            const source = this.editSource();
            const width = Number(source?.width || image.naturalWidth || 0);
            const height = Number(source?.height || image.naturalHeight || 0);
            if (width <= 0 || height <= 0) {
                return;
            }

            if (canvas.width === width && canvas.height === height) {
                return;
            }

            const previous = canvas.width && canvas.height
                ? this.canvasToImage(canvas)
                : null;

            canvas.width = width;
            canvas.height = height;

            if (previous) {
                const ctx = canvas.getContext('2d');
                const img = new Image();
                img.onload = () => {
                    ctx.clearRect(0, 0, width, height);
                    ctx.drawImage(img, 0, 0, width, height);
                    this.updateTargetEditSelectionState();
                };
                img.src = previous;
            } else {
                this.ensureTargetEditHistory();
            }
        },

        beginTargetEditStroke(event) {
            if (!this.supportsTargetedEdit()) {
                return;
            }

            this.syncTargetEditCanvas();
            const canvas = this.$refs.targetEditMaskCanvas;
            if (!canvas) {
                return;
            }

            canvas.setPointerCapture?.(event.pointerId);
            this.targetEditDrawing = true;
            this.targetEditLastPoint = this.targetEditPoint(event);
            this.drawTargetEditStroke(this.targetEditLastPoint, this.targetEditLastPoint);
        },

        moveTargetEditStroke(event) {
            if (!this.targetEditDrawing || !this.supportsTargetedEdit()) {
                return;
            }

            const point = this.targetEditPoint(event);
            this.drawTargetEditStroke(this.targetEditLastPoint || point, point);
            this.targetEditLastPoint = point;
        },

        endTargetEditStroke() {
            if (!this.targetEditDrawing) {
                return;
            }

            this.targetEditDrawing = false;
            this.targetEditLastPoint = null;
            this.updateTargetEditSelectionState();
            this.pushTargetEditHistory();
        },

        targetEditPoint(event) {
            const canvas = this.$refs.targetEditMaskCanvas;
            const rect = canvas.getBoundingClientRect();

            return {
                x: ((event.clientX - rect.left) / rect.width) * canvas.width,
                y: ((event.clientY - rect.top) / rect.height) * canvas.height,
            };
        },

        drawTargetEditStroke(from, to) {
            const canvas = this.$refs.targetEditMaskCanvas;
            if (!canvas || !from || !to) {
                return;
            }

            const ctx = canvas.getContext('2d');
            ctx.save();
            ctx.lineCap = 'round';
            ctx.lineJoin = 'round';
            const erasing = this.targetEditTool === 'eraser';
            const size = Number(this.targetEditBrushSize || 56) + (erasing ? ERASER_OVERSHOOT : 0);

            ctx.lineWidth = size;
            const radius = size / 2;

            if (erasing) {
                ctx.globalCompositeOperation = 'destination-out';
                ctx.strokeStyle = 'rgba(0,0,0,1)';
                ctx.fillStyle = 'rgba(0,0,0,1)';
            } else {
                ctx.globalCompositeOperation = 'source-over';
                ctx.strokeStyle = 'rgba(59, 130, 246, 0.72)';
                ctx.fillStyle = 'rgba(59, 130, 246, 0.72)';
            }

            ctx.beginPath();
            ctx.moveTo(from.x, from.y);
            ctx.lineTo(to.x, to.y);
            ctx.stroke();

            ctx.beginPath();
            ctx.arc(to.x, to.y, radius, 0, Math.PI * 2);
            ctx.fill();

            ctx.restore();
        },

        ensureTargetEditHistory() {
            if (this.targetEditHistoryIndex >= 0) {
                return;
            }

            this.pushTargetEditHistory();
        },

        pushTargetEditHistory() {
            const canvas = this.$refs.targetEditMaskCanvas;
            if (!canvas) {
                return;
            }

            const snapshot = this.canvasToImage(canvas);
            if (this.targetEditHistory[this.targetEditHistoryIndex] === snapshot) {
                return;
            }

            this.targetEditHistory = this.targetEditHistory.slice(0, this.targetEditHistoryIndex + 1);
            this.targetEditHistory.push(snapshot);

            if (this.targetEditHistory.length > 24) {
                this.targetEditHistory.shift();
            }

            this.targetEditHistoryIndex = this.targetEditHistory.length - 1;
        },

        restoreTargetEditHistory(index) {
            const canvas = this.$refs.targetEditMaskCanvas;
            const snapshot = this.targetEditHistory[index];
            if (!canvas || !snapshot) {
                return;
            }

            const ctx = canvas.getContext('2d');
            const image = new Image();
            image.onload = () => {
                ctx.clearRect(0, 0, canvas.width, canvas.height);
                ctx.drawImage(image, 0, 0, canvas.width, canvas.height);
                this.targetEditHistoryIndex = index;
                this.updateTargetEditSelectionState();
            };
            image.src = snapshot;
        },

        undoTargetEditMask() {
            if (this.targetEditHistoryIndex <= 0) {
                return;
            }

            this.restoreTargetEditHistory(this.targetEditHistoryIndex - 1);
        },

        redoTargetEditMask() {
            if (this.targetEditHistoryIndex >= this.targetEditHistory.length - 1) {
                return;
            }

            this.restoreTargetEditHistory(this.targetEditHistoryIndex + 1);
        },

        clearTargetEditMask() {
            const canvas = this.$refs.targetEditMaskCanvas;
            if (!canvas) {
                return;
            }

            canvas.getContext('2d').clearRect(0, 0, canvas.width, canvas.height);
            this.targetEditHasSelection = false;
            this.pushTargetEditHistory();
        },

        resetTargetEditMask() {
            this.targetEditHasSelection = false;
            this.targetEditDrawing = false;
            this.targetEditLastPoint = null;
            this.targetEditHistory = [];
            this.targetEditHistoryIndex = -1;

            const canvas = this.$refs?.targetEditMaskCanvas;
            if (canvas) {
                canvas.getContext('2d').clearRect(0, 0, canvas.width, canvas.height);
            }
        },

        updateTargetEditSelectionState() {
            const canvas = this.$refs.targetEditMaskCanvas;
            if (!canvas || !canvas.width || !canvas.height) {
                this.targetEditHasSelection = false;
                return;
            }

            const data = canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height).data;

            this.targetEditHasSelection = maskHasPaintedArea(data);
        },

        canvasToImage(canvas) {
            return canvas.toDataURL('image/png');
        },

        async targetEditMaskFile() {
            if (!this.editSource() || !this.targetEditHasSelection || !this.supportsTargetedEdit()) {
                return null;
            }

            const canvas = this.$refs.targetEditMaskCanvas;
            if (!canvas || !canvas.width || !canvas.height) {
                return null;
            }

            const maskCanvas = document.createElement('canvas');
            maskCanvas.width = canvas.width;
            maskCanvas.height = canvas.height;

            const sourceCtx = canvas.getContext('2d');
            const maskCtx = maskCanvas.getContext('2d');
            const source = sourceCtx.getImageData(0, 0, canvas.width, canvas.height);
            const target = maskCtx.createImageData(canvas.width, canvas.height);

            writeBinaryMask(source.data, target.data);

            maskCtx.putImageData(target, 0, 0);

            const blob = await new Promise(resolve => maskCanvas.toBlob(resolve, 'image/png'));
            if (!blob) {
                return null;
            }

            return new File([blob], 'selection-mask.png', { type: 'image/png' });
        },

        // Whether the clamped prompt is actually hiding anything (V5).
        measurePrompt() {
            if (this.promptExpanded) {
                return;
            }

            const el = this.$refs.promptText;
            this.promptOverflows = !!el && el.scrollHeight > el.clientHeight + 1;
        },

        destroy() {
            window.removeEventListener('resize', this.onResize);
            clearTimeout(this.resizeTimer);
        },

        // Helper function to safely get nested property values
        getNestedValue(obj, path) {
            if (!obj || !path) return null;

            // Handle optional chaining syntax (?.)
            const cleanPath = path.replace(/\?\./g, '.');
            const keys = cleanPath.split('.');

            let current = obj;
            for (let key of keys) {
                if (current === null || current === undefined) {
                    return null;
                }
                current = current[key];
            }

            return current;
        },

        search(query, object) {
            query = query.trim().toLowerCase();

            if (!query) {
                return true;
            }

            let fields = [];
            fields = ['name', 'model.name', 'model.description'];

            for (let field of fields) {
                const value = this.getNestedValue(object, field);
                if (value && typeof value === 'string' && value.toLowerCase().includes(query)) {
                    return true;
                }
            }

            return false;
        },

        chooseAdapter(adapter) {
            trackProductEvent(PRODUCT_EVENTS.MODEL_SELECTED, adapter.model.key, 'imagine');

            this.selectModel(adapter.model.key, {
                keepWorkflow: this.adapterMatchesWorkflow(adapter, this.workflow),
            })
            window.modal.close();
        },
    }));
}
