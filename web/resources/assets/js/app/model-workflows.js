'use strict';

export function productConfig(adapter) {
    return adapter?.model?.config?.product || {};
}

export function isStudioHiddenAdapter(adapter) {
    return Boolean(productConfig(adapter).hidden_in_studios);
}

export function visibleStudioAdapters(adapters = []) {
    return (adapters || []).filter(adapter => !isStudioHiddenAdapter(adapter));
}

export function applyAliasGrants(adapters = []) {
    const grantedCanonicalKeys = new Set();

    for (const adapter of adapters || []) {
        const product = productConfig(adapter);

        if (product.alias_of && adapter?.model?.granted) {
            grantedCanonicalKeys.add(product.alias_of);
        }
    }

    for (const adapter of adapters || []) {
        if (grantedCanonicalKeys.has(adapter?.model?.key)) {
            adapter.model = {
                ...adapter.model,
                granted: true,
            };
        }
    }

    return adapters || [];
}

export function resolveAdapterAlias(adapters = [], key = '') {
    const requestedKey = String(key || '').trim();
    if (!requestedKey) {
        return null;
    }

    const direct = (adapters || []).find(adapter => adapter?.model?.key === requestedKey) || null;
    const aliasOf = direct ? productConfig(direct).alias_of : '';

    if (!aliasOf) {
        return direct;
    }

    return (adapters || []).find(adapter => adapter?.model?.key === aliasOf) || direct;
}

/**
 * Whether an image model can take a library item as its source.
 *
 * Library references selected in the studio are submitted as ids plus their
 * target input. ImagesApi authorizes each item and turns its stored file into
 * the same upload field as a local reference. The older singular
 * `source_image_id` path remains available when reusing a generated result.
 *
 * `config.endpoint` is still only a temporary UI heuristic. It intentionally
 * keeps the picker on cards whose reference route is known until the registry
 * exposes an explicit, provider-agnostic capability (backlog P2).
 *
 * Video frames do not need this check: VideoApi reads the library file itself
 * and hands the provider a real upload, whoever the provider is.
 */
export function supportsLibrarySource(adapter) {
    return Boolean(adapter?.model?.config?.endpoint);
}

export function adapterWorkflows(adapter, kind = 'image') {
    const workflows = productConfig(adapter).workflows;

    if (Array.isArray(workflows) && workflows.length > 0) {
        return workflows;
    }

    return legacyAdapterWorkflows(adapter, kind);
}

export function legacyAdapterWorkflows(adapter, kind = 'image') {
    const config = adapter?.model?.config || {};

    if (kind === 'video') {
        const workflows = ['video.create'];

        if (config.frames || config.media_inputs?.length) {
            workflows.push('video.reference');
        }

        return workflows;
    }

    const workflows = [];

    if (config.prompt === false && config.images?.required) {
        workflows.push('image.upscale');
        return workflows;
    }

    workflows.push('image.create');

    if (config.images || config.media_inputs?.length) {
        workflows.push('image.edit');
    }

    return workflows;
}

export function adapterMatchesWorkflow(adapter, workflow = 'all', kind = 'image') {
    if (!adapter || isStudioHiddenAdapter(adapter)) {
        return false;
    }

    if (!workflow || workflow === 'all') {
        return true;
    }

    return adapterWorkflows(adapter, kind).includes(workflow);
}

export function workflowAdapters(adapters = [], workflow = 'all', kind = 'image') {
    const visible = visibleStudioAdapters(adapters);
    const filtered = visible.filter(adapter => adapterMatchesWorkflow(adapter, workflow, kind));
    return filtered.length ? filtered : visible;
}

export function workflowCount(adapters = [], workflow = 'all', kind = 'image') {
    return visibleStudioAdapters(adapters).filter(adapter => adapterMatchesWorkflow(adapter, workflow, kind)).length;
}

export function findWorkflowForAdapter(adapter, workflowTabs = [], kind = 'image') {
    if (!adapter || isStudioHiddenAdapter(adapter)) {
        return null;
    }

    const validTabs = new Set((workflowTabs || []).map(tab => tab.key));
    return adapterWorkflows(adapter, kind).find(workflow => validTabs.has(workflow)) || null;
}

export function workflowLabel(workflow = 'all', workflowTabs = []) {
    return (workflowTabs || []).find(tab => tab.key === workflow)?.label || '';
}

export function isWorkflowVariant(adapter, workflow = 'all', workflowTabs = [], kind = 'image') {
    if (!adapter || !workflow || workflow === 'all') {
        return false;
    }

    const validTabs = new Set((workflowTabs || []).map(tab => tab.key));
    const workflows = adapterWorkflows(adapter, kind).filter(item => validTabs.size === 0 || validTabs.has(item));
    return workflows.length > 1;
}

export function productDisplayName(adapter) {
    const product = productConfig(adapter);
    const family = String(product.family || '').trim();
    const variant = String(product.variant_label || '').trim();

    if (family && variant) {
        const rest = variantBeyondFamily(family, variant);
        return rest ? `${family} ${rest}` : family;
    }

    return adapter?.model?.name || '';
}

/**
 * Ce que la variante ajoute à sa famille, et rien de plus.
 *
 * Huit cartes se nommaient deux fois : « Recraft 4.1 Utility Utility Pro »,
 * « Veo 3.1 (Fast) Fast », « FLUX.1 [dev] Dev ». La famille et la variante sont
 * deux données justes prises séparément ; c'est leur mise bout à bout qui
 * bégayait. Seule la tête de la variante tombe, jamais un mot pris au milieu :
 * « Kling Image 3 » + « Depuis une image » garde son image finale.
 */
function variantBeyondFamily(family, variant) {
    const normalise = mot => mot.toLowerCase().replace(/[^a-z0-9.]/gi, '');
    const deja = new Set(
        String(family).toLowerCase().split(/[^a-z0-9.]+/i).filter(Boolean)
    );

    const mots = variant.split(/\s+/);
    let debut = 0;

    while (debut < mots.length && deja.has(normalise(mots[debut]))) {
        debut += 1;
    }

    return mots.slice(debut).join(' ').trim();
}

export function publicModelName(adapter) {
    return productDisplayName(adapter) || cleanModelKeyLabel(adapter?.model?.key || adapter?.model?.name || '');
}

export function publicModelNameForKey(adapters = [], key = '') {
    const value = String(key || '').trim();
    if (!value) {
        return '';
    }

    const adapter = resolveAdapterAlias(adapters, value);
    if (adapter) {
        return publicModelName(adapter);
    }

    return cleanModelKeyLabel(value);
}

export function cleanModelKeyLabel(value = '') {
    const raw = String(value || '').trim();
    if (!raw) {
        return '';
    }

    const last = raw.split('/').filter(Boolean).pop() || raw;
    return last
        .replace(/[_-]+/g, ' ')
        .replace(/\s+/g, ' ')
        .trim()
        .replace(/\b(gpt|ai|hq|hd|sd|v\d+|o\d+|tts)\b/gi, match => match.toUpperCase())
        .replace(/\b\w/g, match => match.toUpperCase());
}

export function adapterDisplayName(adapter, workflow = 'all', workflowTabs = [], kind = 'image') {
    return publicModelName(adapter);
}

export function activeModelConfig(adapter, workflow = 'all', kind = 'image') {
    const config = adapter?.model?.config || {};
    const activeWorkflow = workflow && workflow !== 'all' ? workflow : null;
    const next = {
        ...config,
        params: filterWorkflowItems(config.params || [], activeWorkflow),
        json_params: filterWorkflowItems(config.json_params || [], activeWorkflow),
        media_inputs: filterWorkflowItems(config.media_inputs || [], activeWorkflow),
    };

    if (config.images) {
        next.images = filterWorkflowItem(config.images, activeWorkflow) ? { ...config.images } : null;
    }

    if (config.frames) {
        next.frames = filterWorkflowItem(config.frames, activeWorkflow) ? { ...config.frames } : null;
    }

    if (kind === 'image') {
        if (activeWorkflow === 'image.create') {
            // Generating from references is creation, not modification. This
            // used to null out `images` and drop every media input that did not
            // name image.create explicitly, which hid a model's reference slots
            // behind the Modifier tab and made a selected model look like it had
            // lost half its capabilities. Keep them, optional: a reference is an
            // extra the user may bring, never a precondition for creating.
            if (next.images) {
                next.images = { ...next.images, required: false };
            }

            // A mask is painted onto a source image, so it has no meaning until
            // there is something to edit.
            next.media_inputs = next.media_inputs
                .filter(input => !isMaskInput(input))
                .map(input => (input.required ? { ...input, required: false } : input));
        }

        if (activeWorkflow === 'image.edit' || activeWorkflow === 'image.pattern') {
            if (next.images) {
                next.images = { ...next.images, required: true };
            }
        }
    }

    if (kind === 'video') {
        // Recette fournisseur : les frames initiale/finale de Kling O1 Standard
        // acceptent 5 ou 10 s, contrairement aux durées du parcours Référence.
        if (activeWorkflow === 'video.create'
            && (next.frames?.endpoint || next.endpoint) === '/fal-ai/kling-video/o1/standard/image-to-video') {
            next.params = next.params.map(param => param.key === 'duration'
                ? { ...param, options: (param.options || []).filter(option => ['5', '10'].includes(String(option.value))) }
                : param);
        }
        // Rien ici ne réduit ce qu'un modèle sait faire selon l'onglet. Deux
        // cartes Seedance plafonnaient leurs références à deux en « Créer »
        // alors que la même clé et le même endpoint en acceptent neuf sous
        // « Référence » : le modèle semblait perdre la moitié de ses
        // capacités selon l'endroit d'où on le regardait.
        if (activeWorkflow === 'video.create' && next.frames) {
            const requiredInputs = productConfig(adapter).required_inputs || [];
            const requiresFrame = requiredInputs.some(input => [
                'image',
                'frame',
                'frames',
                'start_image',
                'reference_images',
            ].includes(input));

            next.frames = { ...next.frames, required: requiresFrame, mode: 'auto' };
        }

        if (activeWorkflow === 'video.reference' && next.frames) {
            next.frames = { ...next.frames, required: true, mode: 'reference' };
        }
    }

    return next;
}

/**
 * A media input that carries a painted mask rather than an uploaded asset.
 *
 * Mirrors `isMaskReferenceInput` in model-params.js; kept local so this module
 * stays importable by the studios without pulling the presentation layer in.
 */
function isMaskInput(input) {
    const haystack = [input?.key, input?.field, input?.label]
        .filter(Boolean)
        .join(' ')
        .toLowerCase();

    return haystack.includes('mask');
}

function filterWorkflowItems(items = [], workflow = null) {
    return (items || []).filter(item => filterWorkflowItem(item, workflow));
}

function filterWorkflowItem(item, workflow = null) {
    if (!workflow) {
        return true;
    }

    const workflows = item?.workflows;
    return !Array.isArray(workflows) || workflows.length === 0 || workflows.includes(workflow);
}
