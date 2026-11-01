'use strict';

import { pins } from '../base/pin';
import { lastUsed } from './last-used';
import { __ } from '../base/translate.js';

/**
 * Le sélecteur de modèles, à la logique Magnific : une recherche, trois
 * filtres (fournisseur, fonctions, idéal pour), « À la une » par rang, puis
 * tous les modèles groupés par marque et repliables.
 *
 * Rien n'est déduit du nom d'un modèle : tout vient de `config.product` du
 * registre (family, features, badges, rank, workflows). L'ancien filtrage
 * par usage devient le filtre « Idéal pour ».
 *
 * Les fonctions pures servent au Visual Studio (React) ; les Studios Image,
 * Vidéo et Musique ont la modale « models » de V5.
 */

const FEATURED_LIMIT = 6;

/** Libellés français des fonctions du registre ; le jeton humanisé sinon. */
const FEATURE_LABELS = {
    'text-to-image': 'Text to image',
    'text-to-video': 'Text to video',
    'image-to-video': 'Image to video',
    'image-to-image': 'Image to image',
    'video-to-video': 'Video to video',
    'image-edit': 'Image editing',
    'instruction-edit': 'Instruction-based editing',
    'edit-video': 'Video editing',
    'mask': 'Brush mask',
    'references': 'References',
    'reference-image': 'Image reference',
    'reference-video': 'Video reference',
    'reference-to-video': 'Reference to video',
    'multi-reference': 'Multiple references',
    'style-reference': 'Style reference',
    'image-reference': 'Image reference',
    'video-reference': 'Video reference',
    'start-end-frame': 'Start and end images',
    'elements': 'Elements',
    'multi-image': 'Multiple images',
    'multi-output': 'Multiple outputs',
    'audio': 'Audio',
    'video-audio-lipsync': 'Lip sync',
    'lip-sync': 'Lip sync',
    'audio-driven': 'Audio-driven',
    'audio-for-video': 'Audio for video',
    'video-sound-effects': 'Sound effects',
    'sound-effects': 'Sound effects',
    'music-generation': 'Music',
    'vocals': 'Vocals',
    'lyrics': 'Lyrics',
    'instrumental': 'Instrumental',
    '4k': '4K',
    'image-upscale': 'Upscaling',
    'video-upscale': 'Video upscaling',
    'enhance': 'Enhancement',
    'face-enhancement': 'Face enhancer',
    'skin-enhance': 'Skin enhancement',
    'retouching': 'Retouching',
    'background-removal': 'Background removal',
    'object-removal': 'Object removal',
    'fast': 'Fast',
    'pro-quality': 'Pro quality',
    'pro-mode': 'Pro mode',
    'design-system': 'Brand guidelines',
    'palette': 'Palette',
    'typography': 'Typography',
    'svg': 'SVG',
    'text-to-vector': 'Vector',
    'tiling': 'Repeatable pattern',
    'transparent-output': 'Transparent background',
    'product-photography': 'Product photo',
    'fashion': 'Fashion',
    'virtual-tryon': 'Virtual try-on',
    'video-swap': 'Replace in video',
    'motion-control': 'Motion control',
    'scene-generation': 'Scene generation',
    'commercial-safe': 'Commercial use',
    'lora': 'LoRA',
    'moodboard': 'Moodboard',
    'batch': 'Batch',
    'loop': 'Loop',
    'promptless': 'No prompt',
    'utility': 'Utility',
    'strength': 'Adjustable strength',
    'image-guidance': 'Image guidance',
};

/** Premier mot d'une famille → marque affichée. */
const BRANDS = {
    kling: 'Kling',
    flux: 'FLUX',
    imagen: 'Google',
    veo: 'Google',
    nano: 'Google',
    google: 'Google',
    gpt: 'OpenAI',
    openai: 'OpenAI',
    seedream: 'Seedream',
    seedance: 'Seedance',
    recraft: 'Recraft',
    ideogram: 'Ideogram',
    minimax: 'Minimax',
    wan: 'Wan',
    hunyuan: 'Hunyuan',
    pika: 'Pika',
    pixverse: 'PixVerse',
    krea: 'Krea',
    topaz: 'Topaz',
    reve: 'Reve',
    aurasr: 'AuraSR',
    luma: 'Luma',
    runway: 'Runway',
    veed: 'VEED',
    musetalk: 'MuseTalk',
    sync: 'Sync',
};

export function featureLabel(token) {
    if (FEATURE_LABELS[token]) {
        return __(FEATURE_LABELS[token]);
    }

    const text = String(token || '').replace(/[-_]+/g, ' ').trim();
    return text.charAt(0).toUpperCase() + text.slice(1);
}

export function adapterProduct(adapter) {
    return adapter?.model?.config?.product || {};
}

export function adapterFeatures(adapter) {
    return adapterProduct(adapter).features || [];
}

/**
 * La marque, dérivée de la famille du registre (« Kling O1 » → Kling,
 * « FLUX.1 [pro] » → FLUX, « Nano Banana Pro » → Google). Une famille qui
 * n'est pas une marque — « Background Remover », « Virtual Try-On » — reste
 * un groupe à son nom complet plutôt qu'un premier mot sans sens.
 * ponytail: table locale ; un champ `brand` dans le registre la remplacera.
 */
export function adapterBrand(adapter) {
    const family = String(adapterProduct(adapter).family || '').trim();
    const provider = String(adapter?.model?.provider?.name || adapter?.model?.provider || adapter?.name || '').trim();
    const first = (family || provider).split(/[\s.]+/)[0]?.toLowerCase() || '';

    if (BRANDS[first]) {
        return BRANDS[first];
    }

    return family || provider || __('Other providers');
}

/** En retrait (exigence 8) : toujours utilisable, plus mis en avant. */
export function adapterRetired(adapter) {
    return Boolean(adapter?.model?.attributes?.deprecated);
}

export const RETIRED_GROUP = 'Retired';

export function adapterRank(adapter) {
    const rank = Number(adapterProduct(adapter).rank);
    return Number.isFinite(rank) ? rank : 100;
}

export function byRankThenName(left, right) {
    return Number(adapterRetired(left)) - Number(adapterRetired(right))
        || adapterRank(left) - adapterRank(right)
        || String(left.model?.name || '').localeCompare(String(right.model?.name || ''), 'fr');
}

/** Le modèle accepte au moins une entrée média : c'est le « Réfs » de Magnific. */
export function configAcceptsReferences(config) {
    return Boolean(config?.images || config?.frames || (config?.media_inputs || []).length > 0);
}

/** Les pastilles à droite d'une ligne : faits du registre, rien d'inventé. */
export function adapterChips(adapter, acceptsReferences) {
    const chips = [];
    const features = new Set(adapterFeatures(adapter));

    if (acceptsReferences) {
        chips.push(__('Refs'));
    }

    if (features.has('mask')) {
        chips.push(__('Mask'));
    }

    if (features.has('4k')) {
        chips.push('4K');
    }

    if (features.has('fast') || adapter.model?.attributes?.turbo) {
        chips.push(__('Fast'));
    }

    return chips;
}

/** Filtres de la barre : marque, fonction, usage ; `workflowsOf` dit les usages d'un modèle. */
export function matchesPickerFilters(adapter, filters, workflowsOf) {
    if (filters.brand && adapterBrand(adapter) !== filters.brand) {
        return false;
    }

    if (filters.feature && !adapterFeatures(adapter).includes(filters.feature)) {
        return false;
    }

    if (filters.bestFor && !(workflowsOf(adapter) || []).includes(filters.bestFor)) {
        return false;
    }

    return true;
}

export function pickerBrandOptions(adapters) {
    const brands = new Map();
    adapters.forEach(adapter => {
        const brand = adapterBrand(adapter);
        brands.set(brand, (brands.get(brand) || 0) + 1);
    });

    return [...brands.entries()]
        .sort((left, right) => left[0].localeCompare(right[0], 'fr'))
        .map(([key, count]) => ({ key, label: key, count }));
}

export function pickerFeatureOptions(adapters) {
    const counts = new Map();
    adapters.forEach(adapter => {
        adapterFeatures(adapter).forEach(token => counts.set(token, (counts.get(token) || 0) + 1));
    });

    return [...counts.entries()]
        .map(([key, count]) => ({ key, label: featureLabel(key), count }))
        .sort((left, right) => left.label.localeCompare(right.label, 'fr'));
}

/**
 * Les mieux classés du registre, ceux du forfait d'abord, une seule entrée
 * par famille : sans cela cinq variantes Ideogram occupaient toute la
 * sélection.
 */
export function featuredAdapters(adapters, limit = FEATURED_LIMIT) {
    const seen = new Set();

    return [...adapters]
        .filter(adapter => adapterRank(adapter) < 100 && !adapterRetired(adapter))
        .sort((left, right) => Number(Boolean(right.model?.granted)) - Number(Boolean(left.model?.granted)) || byRankThenName(left, right))
        .filter(adapter => {
            const family = adapterProduct(adapter).family || adapter.model?.key;
            if (seen.has(family)) {
                return false;
            }
            seen.add(family);
            return true;
        })
        .slice(0, limit);
}

/**
 * La famille d'un modèle : « Kling 3.0 » pour Standard, Pro et 4K.
 *
 * C'est ce qui porte les niveaux qu'on demandait de pouvoir choisir. Une carte
 * sans famille reste seule sous sa marque.
 */
export function adapterFamily(adapter) {
    return String(adapterProduct(adapter).family || '').trim() || adapterBrand(adapter);
}

/**
 * Les modèles groupés par famille, la mieux classée d'abord.
 *
 * Groupés par marque, les trois niveaux de Kling 3.0 étaient dispersés parmi
 * les neuf entrées de Kling, et rien ne disait qu'ils étaient les niveaux d'un
 * même modèle. La marque reste le filtre « Fournisseur ».
 */
export function groupAdaptersByFamily(adapters) {
    const groups = new Map();

    adapters.forEach(adapter => {
        const family = adapterFamily(adapter);

        if (!groups.has(family)) {
            groups.set(family, { key: family, label: family, brand: adapterBrand(adapter), adapters: [] });
        }

        groups.get(family).adapters.push(adapter);
    });

    return [...groups.values()]
        .map(group => ({ ...group, adapters: [...group.adapters].sort(byRankThenName) }))
        .sort((left, right) => byRankThenName(left.adapters[0], right.adapters[0])
            || left.label.localeCompare(right.label, 'fr'));
}

export function groupAdaptersByBrand(adapters) {
    const groups = new Map();

    const retired = { key: '_retired', label: __(RETIRED_GROUP), adapters: [] };

    adapters.forEach(adapter => {
        if (adapterRetired(adapter)) {
            retired.adapters.push(adapter);
            return;
        }

        const brand = adapterBrand(adapter);
        if (!groups.has(brand)) {
            groups.set(brand, { key: brand, label: brand, adapters: [] });
        }
        groups.get(brand).adapters.push(adapter);
    });

    const sorted = [...groups.values()].sort((left, right) => left.label.localeCompare(right.label, 'fr'));

    // Les modèles en retrait ferment la liste, dans un seul groupe : là pour qui les cherche.
    return retired.adapters.length ? [...sorted, retired] : sorted;
}

/**
 * On reusing a creation: says whether its model is no longer offered, or
 * retired, so a Remix never changes tool in silence.
 */
export function reviseNotice(original, modelKey, chosenName) {
    if (!original) {
        return __('Created with :model, which is no longer available. Its settings carry over to :chosen.')
            .replace(':model', modelKey).replace(':chosen', chosenName);
    }

    if (adapterRetired(original)) {
        return __(':name is retired: you can still use it, but a newer model will often do better.')
            .replace(':name', original.model?.name || modelKey);
    }

    return null;
}

/**
 * Model selection shared by the chat composer and the preset wizard.
 *
 * Spread into an Alpine component that provides `adapters`, `adapter` and
 * `config.model`; an `assistant`, when present, scopes the remembered choice to
 * that assistant.
 *
 * This exists as a module rather than as two copies because both pickers must
 * remember the same choice — they write the same `chat.model` key, and a user
 * who picks a model in one expects the other to open on it. A comment could not
 * hold that agreement together.
 */
export const modelPicker = {
    /**
     * A model the page's own subject nominates — the preset's recommendation.
     * Set it before findModel() runs; pages without one leave it null.
     */
    recommendation: null,

    /**
     * The model this page should open on: an explicit `?model=` first, then the
     * subject's recommendation, then the last one the user chose, then the
     * assistant's or the configured default.
     */
    findModel() {
        let url = new URL(window.location.href);
        let m = url.searchParams.get('model');

        if (m) {
            let adapter = this.findAdapter(m);

            if (adapter) {
                return adapter.model.key;
            }
        }

        // Above last-used, because last-used here is whatever the user picked
        // in some unrelated chat, and the preset's author knows what their
        // prompt needs. Below `?model=`, which is this visit's own intent.
        if (this.recommendation) {
            let adapter = this.findAdapter(this.recommendation);

            // A recommendation the workspace cannot use is not an error to
            // report — it just does not apply, so the chain carries on.
            if (adapter && adapter.model.granted) {
                return adapter.model.key;
            }
        }

        const savedModel = lastUsed.getLastUsed(this.modelNamespace());
        if (savedModel) {
            let adapter = this.findAdapter(savedModel);
            if (adapter) {
                return adapter.model.key;
            }
        }

        return this.assistant?.model || this.config.model;
    },

    modelNamespace() {
        let namespace = 'chat.model';

        if (this.assistant) {
            namespace += '.' + this.assistant.id;
        }

        return namespace;
    },

    findAdapter(key) {
        for (let i = 0; i < this.adapters.length; i++) {
            const adapter = this.adapters[i];

            if (adapter.model.key == key) {
                return adapter;
            }
        }

        return null;
    },

    isModelGranted(key) {
        const adapter = this.findAdapter(key);

        if (adapter) {
            return adapter.model.granted;
        }

        return false;
    },

    /**
     * Point the picker at a model, without remembering it. Returns the adapter
     * that ended up selected, which is not always the one asked for.
     *
     * Selecting is not remembering. Most calls here are the page deciding what
     * to open on -- a template's recommendation, a reopened conversation's
     * model -- and even a deliberate pick from the grid is only an intention
     * until something is sent with it. Nothing here writes last-used; see
     * rememberModel.
     */
    applyModel(key) {
        const adapter = this.findAdapter(key);
        if (!adapter) {
            return null;
        }

        if (!adapter.model.granted) {
            // Model is not accessible, find first granted model
            const grantedAdapter = this.adapters.find(adapter => adapter.model.granted);

            return grantedAdapter
                ? this.applyModel(grantedAdapter.model.key)
                : null;
        }

        this.adapter = adapter;
        // As Claude does: a model that takes an effort opens on the recommended one.
        this.reasoning = this.recommendedEffort(adapter.model)
            ?? adapter.model.capabilities?.reasoning?.mode === 'intrinsic';

        return adapter;
    },

    /**
     * The effort stops the chat's slider offers for a model, slowest last:
     * false (no thinking) when the model can answer without, then its efforts.
     * A switch-only model gets [false, true]; one that cannot be tuned, none.
     */
    effortStops(model) {
        const reasoning = model?.capabilities?.reasoning;
        const options = reasoning?.effort?.options || [];

        if (reasoning?.mode === 'optional') {
            return [false, true];
        }

        if (['adaptive', 'extended'].includes(reasoning?.mode)) {
            return [false, ...options];
        }

        return reasoning?.mode === 'intrinsic' && options.length > 1 ? options : [];
    },

    /** Medium when the model has it, else its middle effort; null without a slider. */
    recommendedEffort(model) {
        const stops = this.effortStops(model).filter(stop => stop !== false);

        if (stops.length === 0) {
            return null;
        }

        return stops.includes('medium') ? 'medium' : stops[Math.floor((stops.length - 1) / 2)];
    },

    /**
     * Record the selected model as this user's last-used. Call it where the
     * model is actually put to work -- handed to the server to generate
     * something -- and nowhere else. Merely opening a page, reopening a
     * conversation or browsing the model grid is not use, and a last-used that
     * moved on any of those would stop describing what the user actually
     * chats with.
     */
    rememberModel() {
        if (this.adapter) {
            lastUsed.setLastUsed(this.adapter.model.key, this.modelNamespace());
        }
    },

    /**
     * Pin toggling for the model grid. The chat component defines its own,
     * which also handles assistants and wins over this one — the spread goes
     * first in the object literal.
     */
    togglePin(object) {
        pins.toggle(object.model.key, 'model');
        object.pinned = !object.pinned;
        this.sortAdapters();
    },

    /** Matches the model grid's search box against an adapter. */
    searchAdapter(query, adapter) {
        query = (query || '').trim().toLowerCase();

        if (!query) {
            return true;
        }

        const fields = [
            'name',
            'model.name',
            'model.provider?.name',
            'model.description',
        ];

        for (let field of fields) {
            const value = this.getNestedValue(adapter, field);
            if (value && typeof value === 'string' && value.toLowerCase().includes(query)) {
                return true;
            }
        }

        return false;
    },

    getNestedValue(obj, path) {
        if (!obj || !path) return null;

        // Handle optional chaining syntax (?.)
        const cleanPath = path.replace(/\?\./g, '.');
        const keys = cleanPath.split('.');

        let current = obj;
        for (let key of keys) {
            if (current === null || current === undefined) return null;
            current = current[key];
        }

        return current;
    },

    /** Granted first, then pinned (in pin order), then registry order. */
    sortAdapters() {
        this.adapters.sort((a, b) => {
            const grantedA = a.model.granted || false;
            const grantedB = b.model.granted || false;

            if (grantedA !== grantedB) {
                return grantedB - grantedA;
            }

            const pinnedA = a.pinned || false;
            const pinnedB = b.pinned || false;

            if (pinnedA !== pinnedB) {
                return pinnedB - pinnedA;
            }

            if (pinnedA && pinnedB) {
                const orderA = pins.getPinOrder(a.model.key, 'model');
                const orderB = pins.getPinOrder(b.model.key, 'model');
                return orderA - orderB;
            }

            return 0;
        });
    },
};
