'use strict';

import '../../css/studio-cinema.css';
import { takeStudioPrompt } from './studio-handoff.js';
import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';
import { pins } from '../base/pin';
import { onBrainstormApply } from './brainstorm';
import { reviseNotice } from './model-picker';
import { generationFeedbackBindings } from './generation-feedback';
import { PRODUCT_EVENTS, trackGenerationOutcome, trackProductEvent } from './product-events';
import { studioStylesBindings } from './studio-styles';
import { cinemaBindings } from './studio-cinema';
import { libraryWorkFolderLinkBindings } from './library-work-folder-link';
import { lastUsed } from './last-used';
import { isInFlight, isSuccess } from './item-state';
import { toolTemplates } from './templates';
import { promptTools } from './prompt-tools';
import { modelParamBindings, releaseReferencePreviewUrl } from './model-params';
import { studioBatchBindings } from './studio-batch';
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
    workflowAdapters as visibleWorkflowAdapters,
    workflowCount as visibleWorkflowCount,
    workflowLabel as visibleWorkflowLabel,
} from './model-workflows';

/** VideoApi rejects a request carrying more library frames than this. */
const MAX_LIBRARY_FRAMES = 16;

export function videoView() {
    Alpine.data('video', (model, services = [], video = null, templates = {}) => ({
        // V5: templates shelf/tab, community feed, Enhance and Surprise me.
        // Spread first so the studio's own definitions below win where both
        // exist (canSubmit, which folds the template rules in).
        ...toolTemplates,
        ...promptTools,

        /** The prompt tools write for video, not stills. */
        promptTool: 'video',

        ...modelParamBindings(),
        ...studioBatchBindings(),
        ...generationFeedbackBindings('video'),
        ...studioStylesBindings(),
        ...cinemaBindings(api, templates.color_palettes || []),
        ...libraryWorkFolderLinkBindings(),

        adapters: [],
        adapter: null,
        query: '',
        workflow: null,

        /** The params surfaced as composer chips, in display order (V5). */
        quickKeys: ['resolution', 'aspect_ratio', 'duration'],

        // Getters: labels are translated when shown, once the catalogue has loaded.
        workflowTabs: [
            { key: 'video.create', get label() { return __('Create'); }, icon: 'ti-video-plus', get description() { return __('Create a video from a prompt, an image or frames.'); } },
            { key: 'video.reference', get label() { return __('Reference'); }, icon: 'ti-photo-search', get description() { return __('Guide style, subject or continuity with references.'); } },
            { key: 'video.edit', get label() { return __('Edit'); }, icon: 'ti-cut', get description() { return __('Transform an existing video with a targeted instruction.'); } },
            { key: 'video.motion', get label() { return __('Motion'); }, icon: 'ti-route', get description() { return __('Control the camera, motion or path.'); } },
            { key: 'video.upscale', get label() { return __('Upscale'); }, icon: 'ti-maximize', get description() { return __('Increase sharpness, resolution or quality.'); } },
            { key: 'video.lipsync', get label() { return __('Lip sync'); }, icon: 'ti-microphone', get description() { return __('Sync a voice, narration or clear singing to a face.'); } },
            { key: 'video.swap', get label() { return __('Swap'); }, icon: 'ti-replace', get description() { return __('Replace a face or an element in a video.'); } },
            { key: 'video.sound-effects', get label() { return __('Sound'); }, icon: 'ti-wave-sine', get description() { return __('Generate or add sound design to the video.'); } },
            { key: 'all', get label() { return __('All'); }, icon: 'ti-layout-grid', get description() { return __('See all available video workflows.'); } },
        ],

        isProcessing: false,
        isDeleting: false,
        preview: null,

        prompt: null,
        negativePrompt: null,

        /**
         * The frames, in the order the provider will receive them.
         *
         * One ordered list rather than two, because frame order is not
         * cosmetic: on the eleven two-frame models it decides which image is the
         * start and which is the end, and the models exposing `@image1 … @imageN`
         * are addressed by index from the prompt. Two parallel lists made that
         * order accidental — library picks were always assembled first.
         *
         * Entries are `{ source: 'file', file }` or `{ source: 'library',
         * resource }`. A library pick still travels as an id: VideoApi reads the
         * stored file itself, so nothing is downloaded client-side.
         */
        frameItems: [],

        media: {},
        sourceVideo: null,
        sourceAudio: null,

        libraryPicker: {
            // 'images' (frames) or 'videos' (the video an edit or upscale works on).
            kind: 'images',
            slotKey: null,
            label: '',
            multiple: true,
            remaining: 1,
            items: [],
            selected: [],
            loading: false,
            loaded: false,
        },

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
                trackProductEvent(PRODUCT_EVENTS.MODULE_OPENED, '', 'video');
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
                presetType: 'video-generation',
                itemType: 'videos',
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

            this.$watch('adapter', () => this.reset());

            if (video) {
                this.select(video);
            }

            // Image → vidéo sans détour : le Studio Image ouvre
            // `/app/video?image=<id>`. Le paramètre est consommé une fois,
            // pour qu'un rafraîchissement ne rattache pas l'image en boucle.
            const handoffUrl = new URL(window.location.href);
            const handoffImageId = handoffUrl.searchParams.get('image');
            if (handoffImageId) {
                handoffUrl.searchParams.delete('image');
                window.history.replaceState({}, '', handoffUrl);
                this.attachHandoffImage(handoffImageId);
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
                ? lastUsed.getLastUsed(`video.model.${workflow}`)
                : null;

            if (savedWorkflowModel) {
                let adapter = this.findAdapter(savedWorkflowModel);
                if (adapter && this.adapterMatchesWorkflow(adapter, workflow)) {
                    return adapter.model.key;
                }
            }

            // Check for saved model 
            const savedModel = lastUsed.getLastUsed('video.model');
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

            const savedWorkflow = this.normalizeWorkflow(lastUsed.getLastUsed('video.workflow'));
            if (savedWorkflow) {
                return savedWorkflow;
            }

            const savedModel = lastUsed.getLastUsed('video.model');
            const savedAdapter = savedModel ? this.findAdapter(savedModel) : null;
            const savedModelWorkflow = this.findWorkflowForAdapter(savedAdapter);

            return savedModelWorkflow || this.defaultWorkflow();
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
                this.syncSourceVideoCompatibility();
                this.syncSourceAudioCompatibility();
            }
        },

        /** V5 name used by templates.js: point the studio at a model. */
        applyModel(key) {
            this.selectModel(key);
        },

        /**
         * Record the model (and the tool it served) as last used, when
         * something is generated with it, never on a mere look (V5).
         */
        rememberModel() {
            if (!this.adapter) {
                return;
            }

            lastUsed.setLastUsed(this.adapter.model.key, 'video.model');

            if (this.workflow) {
                lastUsed.setLastUsed(this.workflow, 'video.workflow');
                lastUsed.setLastUsed(this.adapter.model.key, `video.model.${this.workflow}`);
            }
        },

        /** What the shared template code counts against a requirement. */
        inputCount() {
            return this.frameCount();
        },

        /**
         * Which reference tag names the selected model accepts (V5).
         *
         * Mirrors FalAi\VideoService::normalizeReferenceTags -- if the two
         * disagree, the composer styles a tag the backend will not honour, or
         * leaves a working one looking like plain text.
         */
        tagNames() {
            const frames = this.activeFramesConfig();

            if (!frames?.reference_tag) {
                return [];
            }

            const mode = frames.reference_mode;
            const also = !!frames.elements_also;
            const names = [];

            if (mode === 'image_urls' || frames.reference_tag === 'Image' || also) {
                names.push('image');
            }

            if (mode === 'elements' || frames.reference_tag === 'Element' || also) {
                names.push('element');

                // In elements mode @image1 is accepted too, and rewritten to
                // @Element1 on the way out.
                if (mode === 'elements' && !names.includes('image')) {
                    names.push('image');
                }
            }

            return names;
        },

        /** The `@image1` tag pattern as a regex source for <x-composer-input>. */
        tagPattern() {
            const names = this.tagNames();

            return names.length
                ? `[@#](?:${names.join('|')})\\d+`
                : '';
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

            const savedModel = workflow !== 'all'
                ? lastUsed.getLastUsed(`video.model.${workflow}`)
                : lastUsed.getLastUsed('video.model');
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
                this.syncSourceVideoCompatibility();
                this.syncSourceAudioCompatibility();
            } else {
                this.syncSourceVideoCompatibility();
                this.syncSourceAudioCompatibility();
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
            return visibleWorkflowCount(this.adapters, key, 'video');
        },

        workflowAdapters() {
            return visibleWorkflowAdapters(this.adapters, this.workflow || this.defaultWorkflow(), 'video');
        },

        adapterWorkflows(adapter) {
            return workflowAdapterWorkflows(adapter, 'video');
        },

        adapterMatchesWorkflow(adapter, workflow = this.workflow) {
            return workflowAdapterMatches(adapter, workflow, 'video');
        },

        findWorkflowForAdapter(adapter) {
            return workflowForAdapter(adapter, this.workflowTabs, 'video');
        },

        workflowLabel(workflow = this.workflow) {
            return visibleWorkflowLabel(workflow, this.workflowTabs);
        },

        isWorkflowVariant(adapter = this.adapter, workflow = this.workflow) {
            return workflowVariant(adapter, workflow, this.workflowTabs, 'video');
        },

        adapterDisplayName(adapter = this.adapter, workflow = this.workflow) {
            return workflowAdapterDisplayName(adapter, workflow, this.workflowTabs, 'video');
        },

        activeModelConfig(adapter = this.adapter, workflow = this.workflow) {
            return workflowActiveModelConfig(adapter, workflow, 'video');
        },

        activeFramesConfig() {
            return this.activeModelConfig()?.frames || null;
        },

        activeMediaInputs() {
            const config = this.activeModelConfig() || {};
            let inputs = config.media_inputs || [];

            // Deux zones pour une seule entrée du fournisseur : sur Kling O3, la
            // zone frames route déjà vers l'endpoint références sur ce champ, et
            // une entrée média visait le même. Les deux chemins restent valides
            // côté serveur ; l'écran n'en montre qu'un, celui qui sait aussi
            // piocher dans la bibliothèque.
            const referenceField = config.frames?.reference_mode;
            if (referenceField) {
                inputs = inputs.filter(input => input.field !== referenceField);
            }

            if (!this.sourceVideo && !this.sourceAudio) {
                return inputs;
            }

            return inputs.filter(input => !this.sourceVideoMatchesInput(input) && !this.sourceAudioMatchesInput(input));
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

        /** Frames from both sources: uploads and library picks. */
        frameCount() {
            return this.frameItems.length;
        },

        /** The uploaded files, in list order — what leaves as `frames[]`. */
        frameFiles() {
            return this.frameItems
                .filter(item => item.source === 'file')
                .map(item => item.file);
        },

        /**
         * The references zone, normalised for snippets/model-references.twig.
         *
         * Frames come first, then every non-mask media input, so the zone shows
         * everything the model will look at with a thumbnail and a counter.
         *
         * Uploaded and library frames share one ordered `frameItems` list.
         * `frame_library_item_positions[]` carries that exact order to VideoApi;
         * the library-first assembly is kept only as a fallback for older
         * clients that do not send positions.
         */
        referenceSlots() {
            const config = this.activeModelConfig() || {};
            const slots = [];
            const framesConfig = config.frames;

            if (framesConfig) {
                const limit = framesConfig.limit || 1;
                const items = [];

                this.frameItems.forEach((entry, index) => {
                    items.push(entry.source === 'library'
                        ? {
                            key: `frames:library:${entry.resource.id}`,
                            name: entry.resource.title,
                            url: entry.resource.output_file?.url || null,
                            source: 'library',
                            resource: entry.resource,
                            position: index,
                        }
                        : {
                            key: `frames:file:${index}:${entry.file.name}`,
                            name: entry.file.name,
                            file: entry.file,
                            source: 'file',
                            position: index,
                        });
                });

                // Ce que chaque frame est, déclaré par la carte : « Image de
                // départ », « Image de fin ». L'ordre décidait déjà du départ et
                // de la fin, mais rien ne le disait.
                const positions = Array.isArray(framesConfig.labels) ? framesConfig.labels : [];

                items.forEach((item, index) => {
                    item.positionLabel = positions[index]?.short || null;
                    item.positionTitle = positions[index]?.label || null;
                });

                slots.push({
                    key: 'frames',
                    ...this.referenceMeta({
                        key: 'frames',
                        label: framesConfig.label || __('Keyframes'),
                        short_label: framesConfig.short_label || null,
                    }),
                    limit,
                    accept: (framesConfig.mime || ['image/jpeg', 'image/png', 'image/webp']).join(','),
                    multiple: limit > 1,
                    required: !!framesConfig.required,
                    canAdd: items.length < limit,
                    // Provider-agnostic: VideoApi turns the library item into a
                    // real upload whoever the provider is.
                    supportsLibrary: items.length < limit,
                    // Order decides start vs end frame, and indexes the @image
                    // placeholders a prompt can address. Only worth a control
                    // where more than one frame fits.
                    orderable: limit > 1,
                    referenceTag: framesConfig.reference_tag || null,
                    // La tuile d'ajout annonce la frame qu'elle attend : on
                    // ajoute « une image de fin », pas « une image » de plus.
                    nextLabel: positions[items.length]?.short || null,
                    nextTitle: positions[items.length]?.label || null,
                    positions,
                    items,
                });
            }

            for (const input of this.activeMediaInputs()) {
                const limit = input.limit || 1;
                const items = this.mediaInputFiles(input).map((file, index) => ({
                    key: `media:${input.key}:file:${index}:${file.name}`,
                    name: file.name,
                    file,
                    source: 'file',
                }));

                slots.push({
                    key: `media:${input.key}`,
                    ...this.referenceMeta(input),
                    inputKey: input.key,
                    limit,
                    accept: this.mediaAccept(input),
                    multiple: limit > 1,
                    required: !!input.required,
                    canAdd: items.length + (this.sourceVideoMatchesInput(input) ? 1 : 0) < limit,
                    // The video an edit or an upscale works on can come from the
                    // Library: it leaves by id as the source video (27/10). Other
                    // media leave as media_<key>[], with no id-based route.
                    supportsLibrary: this.takesLibraryVideo(input) && !this.sourceVideo && items.length < limit,
                    orderable: false,
                    referenceTag: null,
                    items,
                });
            }

            return slots;
        },

        /** The frames slot, for the views that still address frames directly. */
        framesSlot() {
            return this.referenceSlots().find(slot => slot.key === 'frames') || null;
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

            if (slot.key === 'frames') {
                this.frameItems = [
                    ...this.frameItems,
                    ...accepted.map(file => ({ source: 'file', file })),
                ];
                return;
            }

            const inputKey = slot.inputKey;
            this.media = {
                ...this.media,
                [inputKey]: [...(this.media[inputKey] || []), ...accepted],
            };
        },

        removeReferenceItem(slot, item) {
            if (slot.key === 'frames') {
                if (item.source === 'file') {
                    releaseReferencePreviewUrl(item.file);
                }

                this.frameItems = this.frameItems.filter(entry => (
                    item.source === 'library'
                        ? entry.resource?.id !== item.resource?.id
                        : entry.file !== item.file
                ));
                return;
            }

            releaseReferencePreviewUrl(item.file);

            this.media = {
                ...this.media,
                [slot.inputKey]: (this.media[slot.inputKey] || []).filter(file => file !== item.file),
            };
        },

        /**
         * Move a frame one slot earlier or later.
         *
         * Operates on the single ordered list, so a library pick and an upload
         * can be interleaved freely; `submit()` then tells the API where each
         * library frame sits.
         */
        moveReferenceItem(slot, item, direction) {
            if (slot.key !== 'frames') {
                return;
            }

            const from = this.frameItems.findIndex(entry => (
                item.source === 'library'
                    ? entry.resource?.id === item.resource?.id
                    : entry.file === item.file
            ));

            const to = from + direction;
            if (from < 0 || to < 0 || to >= this.frameItems.length) {
                return;
            }

            const next = [...this.frameItems];
            [next[from], next[to]] = [next[to], next[from]];
            this.frameItems = next;
        },

        /** A video input fed by a Library video: the source of an edit, an upscale... */
        takesLibraryVideo(input) {
            const workflows = ['video.edit', 'video.upscale', 'video.lipsync', 'video.swap', 'video.sound-effects'];
            return this.isSourceVideoInput(input) && workflows.includes(this.workflow);
        },

        openReferenceLibrary(slot) {
            const kind = slot.key === 'frames' ? 'images' : 'videos';
            if (this.libraryPicker.kind !== kind) {
                this.libraryPicker.kind = kind;
                this.libraryPicker.items = [];
                this.libraryPicker.loaded = false;
            }

            this.libraryPicker.slotKey = slot.key;
            this.libraryPicker.label = slot.label;
            this.libraryPicker.multiple = slot.limit > 1;
            // VideoApi accepts at most sixteen library frames per request.
            this.libraryPicker.remaining = Math.min(
                MAX_LIBRARY_FRAMES,
                Math.max(0, slot.limit - slot.items.length)
            );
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

            api.get(`/library/${this.libraryPicker.kind || 'images'}`, params)
                .then(response => response.json())
                .then(list => {
                    const data = list.data || [];
                    const seen = new Set(this.libraryPicker.items.map(item => item.id));

                    for (const item of data) {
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

            if (this.libraryPicker.kind === 'videos') {
                this.sourceVideo = { ...this.createSourceVideo(selected[0]), origin: 'library' };
                this.libraryPicker.selected = [];
                window.modal.close();
                return;
            }

            const known = new Set(
                this.frameItems
                    .filter(entry => entry.source === 'library')
                    .map(entry => entry.resource.id)
            );
            const added = selected.filter(resource => !known.has(resource.id));

            this.frameItems = [
                ...this.frameItems,
                ...added.map(resource => ({ source: 'library', resource })),
            ];
            this.libraryPicker.selected = [];

            window.modal.close();
        },

        /**
         * Une image générée devient l'image de départ de la vidéo (exigence 13).
         *
         * Même contrat qu'un choix dans le sélecteur de bibliothèque : la frame
         * voyage par id, VideoApi vérifie les droits et lit le fichier stocké —
         * rien n'est téléchargé ni réimporté. Si le modèle courant n'accepte
         * aucune frame, on bascule vers le premier modèle accordé qui en accepte,
         * en le disant, plutôt que de perdre l'image en silence.
         *
         * La frame est posée au tick suivant : le watcher `adapter` déclenche
         * `reset()` après une bascule de modèle et viderait une frame posée
         * dans le même tour.
         */
        attachHandoffImage(id) {
            trackProductEvent(PRODUCT_EVENTS.RESULT_REUSED, 'animate', 'video');

            return api.get(`/library/images/${id}`)
                .then(response => response.json())
                .then(resource => {
                    if (!resource?.id || !resource.output_file?.url) {
                        throw new Error('Image indisponible');
                    }

                    let switched = null;
                    if (!this.activeFramesConfig()) {
                        const adapter = [...this.workflowAdapters(), ...this.adapters].find(candidate => (
                            candidate.model.granted
                            && this.activeModelConfig(candidate, this.findWorkflowForAdapter(candidate) || this.workflow)?.frames
                        ));

                        if (!adapter) {
                            toast.show(__('No video model in your plan accepts a start image.'), 'ti ti-lock');
                            return;
                        }

                        this.selectModel(adapter.model.key);
                        switched = this.adapterDisplayName(adapter);
                    }

                    this.$nextTick(() => {
                        this.frameItems = [
                            { source: 'library', resource },
                            ...this.frameItems.filter(entry => entry.resource?.id !== resource.id),
                        ];

                        toast.show(
                            switched
                                ? __(':model selected: it accepts a start image. “:title” is in place.', { ':model': switched, ':title': resource.title })
                                : __('“:title” is the video’s start image.', { ':title': resource.title }),
                            'ti ti-video-plus'
                        );
                        this.$refs?.prompt?.focus();
                    });
                })
                .catch(() => {
                    toast.show(__('This image can’t be found or is no longer accessible.'), 'ti ti-alert-square-rounded');
                });
        },

        /**
         * Drop every attachment, releasing the thumbnail URLs they pinned.
         *
         * A cached object URL keeps its blob alive until revoked, so emptying
         * the lists without this leaks one blob per file for the rest of the
         * page session. Library frames hold no blob — they are ids.
         */
        clearAttachments() {
            for (const file of this.frameFiles()) {
                releaseReferencePreviewUrl(file);
            }

            for (const files of Object.values(this.media)) {
                for (const file of files) {
                    releaseReferencePreviewUrl(file);
                }
            }

            this.frameItems = [];
            this.media = {};
            this.attachmentsExpanded = false;
        },

        canSubmit() {
            if (this.isProcessing) {
                return false;
            }

            // A locked template carries its own instructions.
            const requiresPrompt = this.activeModelConfig()?.prompt !== false && !this.isTemplateLocked();

            return (!requiresPrompt || !!this.prompt || !!this.params.multi_prompt)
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

            if (config.frames?.required && this.frameCount() === 0) {
                missing.push(config.frames.label || 'Frames');
            }

            if (
                this.workflow === 'video.reference'
                && this.isWorkflowVariant()
                && !this.hasAnyReferenceInput()
            ) {
                missing.push(__('at least one reference'));
            }

            for (const input of (config.media_inputs || [])) {
                if (!input.required) {
                    continue;
                }

                if (
                    this.sourceVideoMatchesInput(input)
                    || this.sourceAudioMatchesInput(input)
                    || this.mediaInputFiles(input).length > 0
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
            const config = this.activeModelConfig();

            if (config?.prompt !== false && !this.isTemplateLocked() && !this.prompt && !this.params.multi_prompt) {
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

        /** The composer placeholder: a locked template's, else the tag hint (V5). */
        promptPlaceholder() {
            if (this.isTemplateLocked()) {
                return this.allowsExtraPrompt()
                    ? __('Ready — add a note if you want to change something')
                    : __('Ready — this template has everything it needs');
            }

            const frames = this.activeFramesConfig();

            if (!frames?.reference_tag) {
                return __('Type a prompt here...');
            }

            if (frames.elements_also) {
                return __('Use @image1 or @element1 to reference the added images');
            }

            return frames.reference_tag === 'Element'
                ? __('Use @element1 to reference the added images')
                : __('Use @image1 to reference the added images');
        },

        hasAnyReferenceInput() {
            if (this.frameCount() > 0 || this.mediaTotalCount() > 0) {
                return true;
            }

            const elements = this.params?.elements;
            if (Array.isArray(elements)) {
                return elements.some(element => element && Object.values(element).some(value => {
                    if (Array.isArray(value)) {
                        return value.some(Boolean);
                    }

                    return Boolean(value);
                }));
            }

            return false;
        },

        submit($el) {
            if (this.isProcessing) {
                return;
            }

            this.isProcessing = true;
            this.$nextTick(() => this.preview = null);

            let data = {
                ...this.params,
                // Le style choisi complète l'invite à l'envoi, sans toucher au texte saisi.
                prompt: this.cinemaPrompt(this.styledPrompt(this.prompt)),
                negative_prompt: this.negativePrompt,
                model: this.adapter.model.key || null,
            };

            if (this.sourceVideo?.id) {
                data.source_video_id = this.sourceVideo.id;
                data.source_video_target = this.sourceVideoTarget();
            }

            if (this.sourceAudio?.id) {
                data.source_audio_id = this.sourceAudio.id;
                data.source_audio_target = this.sourceAudioTarget();
            }

            if (this.selectedTemplate) {
                data.preset = this.selectedTemplate.id;

                if (this.selectedTemplate.is_locked) {
                    // A locked template's prompt, model and pinned params live
                    // on the server (PresetRequestComposer); ours would be
                    // discarded, so they are not sent.
                    delete data.model;
                    // Le texte libre accepté par le modèle emporte aussi les
                    // réglages cinéma ; sinon rien de l'utilisateur ne passe.
                    data.prompt = this.allowsExtraPrompt() ? (this.cinemaPrompt(this.prompt) || '') : '';

                    (this.selectedTemplate.pinned_params || [])
                        .forEach(key => delete data[key]);
                }
            }

            const framesConfig = this.activeFramesConfig();

            if (framesConfig?.mode && this.frameCount() > 0) {
                data.frame_type = framesConfig.mode;
            }

            let body = new FormData();
            for (let key in data) {
                if (data[key] === undefined || data[key] === null) {
                    continue;
                }

                body.append(key, this.serializeParamValue(data[key]));
            }

            // Library frames travel as ids — VideoApi reads the stored file and
            // hands the provider a real upload, so nothing is downloaded
            // client-side. Their positions say where they sit in the final list,
            // so the order shown in the references zone is the order generated.
            this.frameItems.forEach((entry, index) => {
                if (entry.source !== 'library') {
                    return;
                }

                body.append('frame_library_item_ids[]', entry.resource.id);
                body.append('frame_library_item_positions[]', index);
            });

            for (let frame of this.frameFiles()) {
                body.append('frames[]', frame);
            }

            for (let key in this.media) {
                for (let file of this.media[key]) {
                    body.append(`media_${key}[]`, file);
                }
            }

            if (!this.isTemplateLocked()) {
                this.rememberModel();
            }

            trackProductEvent(
                PRODUCT_EVENTS.GENERATION_STARTED,
                this.adapter?.model?.key || '',
                'video',
            );

            this.postBatch(`/ai/videos`, body)
                .then(([video, ...extras]) => {
                    // The page stays put and the box keeps its prompt and
                    // references, ready for another model or a tweak (27/10).
                    this.showBatch([video, ...extras]);
                    this.isProcessing = false;
                })
                .catch(error => {
                    trackProductEvent(PRODUCT_EVENTS.GENERATION_FAILED, 'unknown', 'video');

                    this.isProcessing = false;
                    this.preview = null;

                    // Hosted in another page, the address stays that page's.
                    if (templates.embedded) {
                        return;
                    }

                    let url = new URL(window.location.href);
                    url.pathname = '/app/video/';
                    window.history.pushState({}, '', url);
                });
        },

        select(video) {
            // An open tab covers the content column (V5).
            this.closeTab();

            this.preview = video;
            this.form = false;
            this.loadGenerationFeedback(video);

            let url = new URL(window.location.href);
            url.pathname = '/app/video/' + video.id;
            window.history.pushState({}, '', url);

            this.checkProgress();
        },

        /**
         * Follow the open generation until it settles (V5), and count its
         * outcome once, when it leaves the in-flight states.
         */
        checkProgress() {
            if (!isInFlight(this.preview?.state)) {
                return;
            }

            const id = this.preview.id;

            // Quietly, and stop on failure: after private mode is turned off
            // a private video answers 404.
            api.get(`/library/videos/${id}`, {}, { errorHandler: false })
                .then(response => response.json())
                .then(video => {
                    if (this.preview?.id !== id) {
                        return;
                    }

                    this.preview = video;

                    if (isInFlight(video.state)) {
                        setTimeout(() => this.checkProgress(), 5000);
                        return;
                    }

                    trackGenerationOutcome(video, 'video');
                })
                .catch(() => {});
        },

        remove(video) {
            this.isDeleting = true;

            api.delete(`/library/videos/${video.id}`)
                .then(() => {
                    this.preview = null;
                    this.form = true;

                    window.modal.close();

                    toast.show(__('Video deleted.'), 'ti ti-trash');
                    this.isDeleting = false;

                    let url = new URL(window.location.href);
                    url.pathname = '/app/video/';
                    window.history.pushState({}, '', url);

                    this.$store.recents?.remove(video.id);
                })
                .catch(error => this.isDeleting = false);
        },

        save(video) {
            api.post(`/library/videos/${video.id}`, {
                title: video.title,
            }).then((resp) => {
                this.$store.recents?.upsert(resp.data);
            });
        },

        addFrame($event) {
            const files = Array.from($event.target.files);
            const frameConfig = this.activeFramesConfig();

            if (!frameConfig) {
                $event.target.value = null;
                return;
            }

            const limit = frameConfig.limit || 1;

            this.frameItems = [
                ...this.frameItems,
                ...files
                    .slice(0, Math.max(0, limit - this.frameCount()))
                    .map(file => ({ source: 'file', file })),
            ];

            $event.target.value = null;
            // No longer opens the options modal: the references zone shows the
            // thumbnails on the prompt bar, so the forced detour is gone.
        },

        serializeParamValue(value) {
            return typeof value === 'object' ? JSON.stringify(value) : value;
        },




        mediaInputFiles(input) {
            return this.media[input.key] || [];
        },

        mediaTotalCount() {
            return Object.values(this.media).reduce((total, files) => total + files.length, 0)
                + (this.sourceVideo ? 1 : 0)
                + (this.sourceAudio ? 1 : 0);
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

        isSourceVideoInput(input) {
            const accept = input?.mime || input?.accept || [];
            const types = Array.isArray(accept) ? accept : [accept];
            const key = String(input?.key || input?.field || input?.label || '').toLowerCase();

            return types.some(type => String(type).startsWith('video/') || type === 'image/gif')
                || ['video', 'video_url'].includes(key)
                || key.includes('video');
        },

        isSourceAudioInput(input) {
            const accept = input?.mime || input?.accept || [];
            const types = Array.isArray(accept) ? accept : [accept];
            const key = String(input?.key || input?.field || input?.label || '').toLowerCase();

            return types.some(type => String(type).startsWith('audio/'))
                || ['audio', 'audio_url'].includes(key)
                || key.includes('audio');
        },

        sourceVideoTarget(adapter = this.adapter, workflow = this.workflow) {
            const config = this.activeModelConfig(adapter, workflow);
            const input = (config?.media_inputs || []).find(item => this.isSourceVideoInput(item));
            const key = input?.key || input?.field || 'video';

            return `media:${key}`;
        },

        sourceVideoMatchesInput(input) {
            if (!this.sourceVideo || !input || !this.isSourceVideoInput(input)) {
                return false;
            }

            const key = input.key || input.field || 'video';
            const target = this.sourceVideoTarget();

            return target === key || target === `media:${key}`;
        },

        sourceAudioTarget(adapter = this.adapter, workflow = this.workflow) {
            const config = this.activeModelConfig(adapter, workflow);
            const input = (config?.media_inputs || []).find(item => this.isSourceAudioInput(item));
            const key = input?.key || input?.field || 'audio';

            return `media:${key}`;
        },

        sourceAudioMatchesInput(input) {
            if (!this.sourceAudio || !input || !this.isSourceAudioInput(input)) {
                return false;
            }

            const key = input.key || input.field || 'audio';
            const target = this.sourceAudioTarget();

            return target === key || target === `media:${key}`;
        },

        syncSourceVideoCompatibility() {
            if (!this.sourceVideo) {
                return;
            }

            if (!['video.edit', 'video.upscale', 'video.lipsync', 'video.swap', 'video.sound-effects'].includes(this.workflow)) {
                this.sourceVideo = null;
                return;
            }

            const supportsSource = (this.activeModelConfig()?.media_inputs || [])
                .some(input => this.sourceVideoMatchesInput(input));

            if (!supportsSource) {
                this.sourceVideo = null;
            }
        },

        syncSourceAudioCompatibility() {
            if (!this.sourceAudio) {
                return;
            }

            if (this.workflow !== 'video.lipsync') {
                this.sourceAudio = null;
                return;
            }

            const supportsSource = (this.activeModelConfig()?.media_inputs || [])
                .some(input => this.sourceAudioMatchesInput(input));

            if (!supportsSource) {
                this.sourceAudio = null;
            }
        },

        removeSourceVideo() {
            this.sourceVideo = null;
        },

        removeSourceAudio() {
            this.sourceAudio = null;
        },

        createSourceVideo(video) {
            return {
                id: video.id,
                url: video.output_file?.url || null,
                poster: video.cover_image?.url || null,
                title: video.title || video.params?.prompt || __('Source video'),
                origin: 'generated',
            };
        },

        grantedWorkflowAdapters(workflow) {
            return visibleWorkflowAdapters(this.adapters, workflow, 'video')
                .filter(adapter => adapter?.model?.granted && this.adapterMatchesWorkflow(adapter, workflow));
        },

        hasGrantedVideoEditModel() {
            return this.grantedWorkflowAdapters('video.edit').length > 0;
        },

        hasGrantedVideoUpscaleModel() {
            return this.grantedWorkflowAdapters('video.upscale').length > 0;
        },

        preferredWorkflowAdapter(workflow, priorityKeys = []) {
            const granted = this.grantedWorkflowAdapters(workflow);

            if (this.preview?.model) {
                const previewAdapter = this.findAdapter(this.preview.model);
                if (previewAdapter?.model?.granted && this.adapterMatchesWorkflow(previewAdapter, workflow)) {
                    return previewAdapter;
                }
            }

            const savedKey = lastUsed.getLastUsed(`video.model.${workflow}`);
            const savedAdapter = savedKey ? this.findAdapter(savedKey) : null;
            if (savedAdapter?.model?.granted && this.adapterMatchesWorkflow(savedAdapter, workflow)) {
                return savedAdapter;
            }

            for (const key of priorityKeys) {
                const adapter = this.findAdapter(key);
                if (adapter?.model?.granted && this.adapterMatchesWorkflow(adapter, workflow)) {
                    return adapter;
                }
            }

            return granted[0] || null;
        },

        sourceVideoFromPreview() {
            if (!this.preview || !isSuccess(this.preview.state) || !this.preview.output_file?.url) {
                toast.show(__('This video isn’t ready to reuse yet.'), 'ti ti-alert-square-rounded');
                return null;
            }

            return this.createSourceVideo(this.preview);
        },

        isImageFile(file) {
            return file?.type?.startsWith('image/');
        },

        /** Revenir à la grille des créations sans toucher au formulaire. */
        actionNew() {
            this.prompt = null;
            this.negativePrompt = null;
            this.params = {};
            this.clearAttachments();
            this.sourceVideo = null;
            this.sourceAudio = null;

            this.promptExpanded = false;
            this.form = true;

            let url = new URL(window.location.href);
            url.pathname = '/app/video/';
            window.history.pushState({}, '', url);

            this.$nextTick(() => {
                this.$refs.prompt?.focus();
            });
        },

        /**
         * Restores the whole recipe -- prompt, model, params and the frames --
         * so the user can adjust and run it again (V5 Remix).
         */
        actionRemix() {
            trackProductEvent(PRODUCT_EVENTS.RESULT_REUSED, 'revise', 'video');

            // La phrase « Cinematic: … » redevient des réglages : envoyée telle
            // quelle, elle partirait deux fois.
            this.prompt = this.cinemaRestoreFromPrompt(this.preview.params?.prompt || '') || null;
            this.negativePrompt = this.preview.params?.negative_prompt || null;
            this.clearAttachments();
            this.sourceVideo = null;
            this.sourceAudio = null;

            // V5: input_files carries the original frames with their names;
            // older records only stored bare URLs under params.frames. Only
            // images come back as frames -- a source video or voice is not one.
            const preview = this.preview;
            const sources = (this.preview.input_files || []).length
                ? []
                : (this.preview.params.frames || []).map(url => ({ url }));

            // Each picture back in its zone: the model's own ones, then frames (27/10).
            if ((preview.input_files || []).length) {
                this.$nextTick(() => this.restoreInputFiles(preview).then(frames => {
                    this.frameItems = frames.map(file => ({ source: 'file', file }));
                }));
            }

            let framePromises = sources.map((frame, index) => {
                return new Promise((resolve) => {
                    this.fileFromUrl(frame.url, frame.meta?.name || frame.url, (file) => {
                        resolve({ file, index });
                    });
                });
            });

            Promise.all(framePromises).then(results => {
                // Sort by original index and extract just the files
                this.frameItems = results
                    .filter(result => this.isImageFile(result.file))
                    .sort((a, b) => a.index - b.index)
                    .map(result => ({ source: 'file', file: result.file }));
            });

            let params = { ...this.preview.params };
            delete params.prompt;
            delete params.negative_prompt;
            delete params.frames;
            // A remix is a new creation, not one more of the old batch.
            delete params.batch;
            Object.keys(params)
                .filter(key => key.startsWith('media_'))
                .forEach(key => delete params[key]);
            Object.keys(params)
                .filter(key => key.startsWith('source_video_'))
                .forEach(key => delete params[key]);
            Object.keys(params)
                .filter(key => key.startsWith('source_audio_'))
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

            if (!templates.embedded) {
                let url = new URL(window.location.href);
                url.pathname = '/app/video/';
                window.history.pushState({}, '', url);
            }

            this.$nextTick(() => {
                this.$refs.prompt?.focus();
            });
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

        actionEdit() {
            const source = this.sourceVideoFromPreview();
            if (!source) {
                return;
            }

            const adapter = this.preferredWorkflowAdapter('video.edit', [
                'fal-ai/kling-video/o1/image-to-video',
                'fal-ai/kling-video/o1/standard/image-to-video',
            ]);

            if (!adapter) {
                toast.show(__('No video editing model is available in your plan.'), 'ti ti-lock');
                return;
            }

            this.workflow = 'video.edit';
            lastUsed.setLastUsed('video.edit', 'video.workflow');
            this.selectModel(adapter.model.key, { keepWorkflow: true });

            this.prompt = null;
            this.negativePrompt = null;
            this.clearAttachments();
            this.sourceVideo = source;
            this.sourceAudio = null;
            this.form = true;

            if (!templates.embedded) {
                let url = new URL(window.location.href);
                url.pathname = '/app/video/';
                window.history.pushState({}, '', url);
            }

            this.$nextTick(() => {
                this.$refs.prompt?.focus();
            });
        },

        actionUpscale() {
            const source = this.sourceVideoFromPreview();
            if (!source) {
                return;
            }

            const adapter = this.preferredWorkflowAdapter('video.upscale', [
                'fal-ai/topaz/upscale/video',
            ]);

            if (!adapter) {
                toast.show(__('No video enhancement model is available in your plan.'), 'ti ti-lock');
                return;
            }

            this.workflow = 'video.upscale';
            lastUsed.setLastUsed('video.upscale', 'video.workflow');
            this.selectModel(adapter.model.key, { keepWorkflow: true });

            this.prompt = null;
            this.negativePrompt = null;
            this.clearAttachments();
            this.sourceVideo = source;
            this.sourceAudio = null;
            this.form = true;

            let url = new URL(window.location.href);
            url.pathname = '/app/video/';
            window.history.pushState({}, '', url);

            this.$nextTick(() => {
                this.$refs.prompt?.focus();
            });
        },

        fileFromUrl(url, filename, callback) {
            fetch(url)
                .then(response => response.blob())
                .then(blob => new File([blob], filename, { type: blob.type }))
                .then(callback);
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
            trackProductEvent(PRODUCT_EVENTS.MODEL_SELECTED, adapter.model.key, 'video');

            this.selectModel(adapter.model.key, {
                keepWorkflow: this.adapterMatchesWorkflow(adapter, this.workflow),
            })
            window.modal.close();
        },

        enter(e) {
            if (e.key === 'Enter' && !e.shiftKey && this.canSubmit()) {
                e.preventDefault();
                this.submit();
            }
        },
    }));
}
