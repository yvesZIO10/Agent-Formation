'use strict';

import api from './api';
import { IMAGE_COUNT_KEYS, imageOutputCount } from './image-outputs';

/**
 * The price of the length (and quality) chosen, from the table the server sends for a video model
 * (StudioModels::bySettings, 01/10); a setting left unchosen reads the table's '' entry. Null when the
 * model has no table or the settings are not in it: the model's estimation is shown instead.
 */
export function chosenPrice(model, params = {}) {
    const table = model?.estimations;
    if (!table?.by?.length) return null;
    // A setting left unchosen is '' in the table: the provider's default, as the server prices it.
    const values = table.by.map((key) => params?.[key] ?? '');
    const price = table.prices?.[values.join('|')];
    return price === undefined ? null : Number(price);
}
import { toast } from '../base/toast';
import { __ } from '../base/translate';

/**
 * Product presentation layer for model parameters.
 *
 * Maps raw registry fields (config.params / config.json_params) to
 * user-friendly controls, labels, icons and groups. Values produced by the
 * controls keep the exact keys and shapes expected by the fal.ai services:
 * scalar params stay scalar, JSON params are stored as arrays/objects and
 * serialized with JSON.stringify at submit time (existing behavior).
 */

export const PARAM_GROUPS = [
    { key: 'output', label: 'Output', icon: 'ti-aspect-ratio' },
    { key: 'quantity', label: 'Quantity', icon: 'ti-stack-2' },
    { key: 'quality', label: 'Quality', icon: 'ti-sparkles' },
    { key: 'creativity', label: 'Creativity', icon: 'ti-bulb' },
    { key: 'audio', label: 'Audio', icon: 'ti-volume' },
    { key: 'references', label: 'References', icon: 'ti-photo-plus' },
    { key: 'colors', label: 'Colors', icon: 'ti-palette' },
    { key: 'storyboard', label: 'Storyboard', icon: 'ti-timeline' },
    { key: 'restoration', label: 'Restoration', icon: 'ti-wand' },
    { key: 'faces', label: 'Faces', icon: 'ti-user-scan' },
    { key: 'general', label: 'Model settings', icon: 'ti-adjustments-horizontal' },
    { key: 'reproducibility', label: 'Reproducibility', icon: 'ti-dice-5' },
    { key: 'safety', label: 'Safety', icon: 'ti-shield-check' },
];

const PARAM_UI = {
    size: { label: 'Size', icon: 'ti-maximize', group: 'output', control: 'size' },
    image_size: { label: 'Size', icon: 'ti-maximize', group: 'output', control: 'size' },
    aspect_ratio: { label: 'Aspect ratio', icon: 'ti-crop-portrait', group: 'output', control: 'ratio' },
    resolution: { label: 'Resolution', icon: 'ti-maximize', group: 'output' },
    output_format: { label: 'File format', icon: 'ti-file-export', group: 'output', advanced: true },
    custom_image_size: { label: 'Custom size', icon: 'ti-ruler-2', group: 'output', control: 'custom-size', advanced: true, help: 'Replaces the preset size with exact pixel dimensions.' },
    crop_to_fill: { label: 'Crop', icon: 'ti-crop', group: 'output', advanced: true },
    crop_to_bbox: { label: 'Crop to subject', icon: 'ti-crop', group: 'output', control: 'toggle', advanced: true },
    tiling_mode: { label: 'Tiling direction', icon: 'ti-texture', group: 'output', control: 'segmented' },
    H264_output: { label: 'H.264 compatibility', icon: 'ti-movie', group: 'output', control: 'toggle', advanced: true },

    num_images: { label: 'Image count', icon: 'ti-stack-2', group: 'quantity', control: 'stepper' },
    num_results: { label: 'Image count', icon: 'ti-stack-2', group: 'quantity', control: 'stepper' },
    num_samples: { label: 'Image count', icon: 'ti-stack-2', group: 'quantity', control: 'stepper' },
    max_images: { label: 'Max number of images', icon: 'ti-stack-2', group: 'quantity', control: 'stepper', advanced: true },
    duration: { label: 'Duration', icon: 'ti-clock', group: 'output' },
    music_length_ms: { label: 'Duration', icon: 'ti-clock', group: 'audio', control: 'segmented' },
    duration_seconds: { label: 'Duration', icon: 'ti-clock', group: 'audio', control: 'slider' },
    target_fps: { label: 'Target frame rate', icon: 'ti-movie', group: 'quality', control: 'stepper', advanced: true },

    quality: { label: 'Quality', icon: 'ti-grid-dots', group: 'quality' },
    object_removal_quality: { label: 'Quality', icon: 'ti-grid-dots', group: 'quality', control: 'segmented' },
    mask_expansion: { label: 'Selection padding', icon: 'ti-border-corners', group: 'quality', control: 'slider', advanced: true, minLabel: 'Tight', maxLabel: 'Wide' },
    rendering_speed: { label: 'Rendering', icon: 'ti-bolt', group: 'quality' },
    acceleration: { label: 'Acceleration', icon: 'ti-rocket', group: 'quality', advanced: true },
    topaz_model: { label: 'Enhancement model', icon: 'ti-cpu', group: 'quality', control: 'select' },
    upscale_factor: { label: 'Upscale factor', icon: 'ti-zoom-in-area', group: 'quality', control: 'slider', minLabel: '1×', maxLabel: '4×' },
    subject_detection: { label: 'Subject detection', icon: 'ti-focus-2', group: 'quality', advanced: true },

    creativity: { label: 'Creativity', icon: 'ti-bulb', group: 'creativity' },
    strength: { label: 'Strength', icon: 'ti-adjustments-horizontal', group: 'creativity', control: 'slider', advanced: true, minLabel: 'Subtle', maxLabel: 'Intense' },
    texture: { label: 'Texture', icon: 'ti-texture', group: 'creativity', control: 'slider', advanced: true },
    detail: { label: 'Detail recovery', icon: 'ti-wand', group: 'restoration', control: 'slider', advanced: true, minLabel: 'No effect', maxLabel: 'Maximum' },
    expansion_model: { label: 'Prompt expansion', icon: 'ti-text-plus', group: 'creativity', advanced: true },
    autoprompt: { label: 'Auto prompt', icon: 'ti-message-bolt', group: 'creativity', advanced: true },
    enhance_prompt: { label: 'Enhance prompt', icon: 'ti-message-bolt', group: 'creativity', control: 'segmented' },
    optimize_description: { label: 'Enhance scene', icon: 'ti-message-bolt', group: 'creativity', control: 'toggle' },
    prompt: { label: 'Guided prompt', icon: 'ti-message', group: 'creativity', advanced: true },

    sharpen: { label: 'Sharpening', icon: 'ti-triangle', group: 'restoration', control: 'slider', advanced: true, minLabel: 'No effect', maxLabel: 'Intense' },
    denoise: { label: 'Noise reduction', icon: 'ti-grain', group: 'restoration', control: 'slider', advanced: true, minLabel: 'No effect', maxLabel: 'Intense' },
    fix_compression: { label: 'Fix compression', icon: 'ti-file-zip', group: 'restoration', control: 'slider', advanced: true, minLabel: 'No effect', maxLabel: 'Intense' },
    compression: { label: 'Compression repair', icon: 'ti-file-zip', group: 'restoration', control: 'slider', advanced: true },
    noise: { label: 'Noise repair', icon: 'ti-grain', group: 'restoration', control: 'slider', advanced: true },
    halo: { label: 'Halo removal', icon: 'ti-shadow', group: 'restoration', control: 'slider', advanced: true },
    grain: { label: 'Grain', icon: 'ti-grain', group: 'restoration', control: 'slider', advanced: true },
    recover_detail: { label: 'Recover details', icon: 'ti-wand', group: 'restoration', control: 'slider', advanced: true },

    face_enhancement: { label: 'Face enhancement', icon: 'ti-user-scan', group: 'faces' },
    face_enhancement_strength: { label: 'Face strength', icon: 'ti-user-scan', group: 'faces', control: 'slider', advanced: true, minLabel: 'Subtle', maxLabel: 'Intense' },
    face_enhancement_creativity: { label: 'Face creativity', icon: 'ti-user-scan', group: 'faces', control: 'slider', advanced: true, minLabel: 'Faithful', maxLabel: 'Creative' },
    num_inference_steps: { label: 'Detail level', icon: 'ti-sparkles', group: 'quality', control: 'slider', advanced: true, minLabel: 'Fast', maxLabel: 'Detailed' },
    safety_tolerance: { label: 'Safety level', icon: 'ti-shield-check', group: 'safety', control: 'segmented', advanced: true },
    shot_size: { label: 'Output size', icon: 'ti-resize', group: 'output', control: 'json', advanced: true },
    category: { label: 'Garment type', icon: 'ti-shirt', group: 'general', control: 'segmented' },
    mode: { label: 'Mode', icon: 'ti-adjustments-horizontal', group: 'quality', control: 'segmented' },
    garment_photo_type: { label: 'Garment photo', icon: 'ti-shirt', group: 'references', control: 'segmented' },
    moderation_level: { label: 'Moderation', icon: 'ti-shield-check', group: 'safety', control: 'segmented', advanced: true },
    segmentation_free: { label: 'Preserve body', icon: 'ti-user-scan', group: 'faces', control: 'toggle', advanced: true },
    placement_type: { label: 'Product placement', icon: 'ti-package', group: 'general', control: 'select' },
    manual_placement_selection: { label: 'Product position', icon: 'ti-layout-align-middle', group: 'general', control: 'select' },
    fast: { label: 'Fast mode', icon: 'ti-bolt', group: 'quality', control: 'toggle', advanced: true },

    enable_safety_checker: { label: 'Safety checker', icon: 'ti-shield-check', group: 'safety', advanced: true },
    sync_mode: { label: 'Synchronous mode', icon: 'ti-refresh', group: 'general', advanced: true },
    seed: { label: 'Seed', icon: 'ti-dice-5', group: 'reproducibility', control: 'seed', advanced: true, help: 'Use the same seed to reproduce a result.' },
    // g02: required by the server on models that work on a real person's face or body.
    face_consent: { label: __('Consent of the person shown'), icon: 'ti-user-check', group: 'quality', control: 'toggle', help: __('This is my face or body, or I have the explicit written consent of the person shown to use their likeness this way.') },

    generate_audio: { label: 'Generate audio', icon: 'ti-volume', group: 'audio', control: 'toggle' },
    instrumental: { label: 'Instrumental', icon: 'ti-music', group: 'audio', control: 'toggle' },
    force_instrumental: { label: 'Instrumental', icon: 'ti-music', group: 'audio', control: 'toggle' },
    respect_sections_durations: { label: 'Respect sections', icon: 'ti-timeline', group: 'audio', control: 'toggle', advanced: true },
    prompt_influence: { label: 'Prompt weight', icon: 'ti-message-bolt', group: 'creativity', control: 'slider', advanced: true, minLabel: 'Loose', maxLabel: 'Literal' },
    loop: { label: 'Loop', icon: 'ti-repeat', group: 'audio', control: 'toggle' },
    original_sound_switch: { label: 'Keep the original audio', icon: 'ti-volume', group: 'audio', control: 'toggle' },
    sync_model: { label: 'Quality mode', icon: 'ti-badge-hd', group: 'quality', control: 'segmented' },
    guidance_scale: { label: 'Guidance strength', icon: 'ti-adjustments-horizontal', group: 'creativity', control: 'slider', advanced: true, minLabel: 'Loose', maxLabel: 'Faithful', help: 'Controls how closely the model follows the prompt and the references provided.' },
    loop_mode: { label: 'Loop video', icon: 'ti-repeat', group: 'audio', control: 'toggle', advanced: true },
    voice_id: { label: 'Voice', icon: 'ti-microphone', group: 'audio', control: 'hidden', advanced: true, hidden: true },
    voice_mode: { label: 'Voice', icon: 'ti-microphone', group: 'audio', control: 'voice', help: 'Choose how Avatawork prepares the voice for the generated audio.' },
    voice_source_id: { label: 'Voice sample source', icon: 'ti-microphone', group: 'audio', control: 'hidden', advanced: true, hidden: true },
    keep_audio: { label: 'Keep audio', icon: 'ti-volume', group: 'audio' },

    loras: { label: 'LoRA styles', icon: 'ti-brush', group: 'creativity', control: 'loras', advanced: true, help: 'Use hosted LoRA weight files with adjustable influence.' },
    styles: { label: 'Styles', icon: 'ti-palette', group: 'creativity', control: 'chips', advanced: true, help: 'Krea style IDs.' },
    moodboards: { label: 'Moodboards', icon: 'ti-layout-collage', group: 'creativity', control: 'chips', advanced: true, help: 'Krea moodboard IDs.' },
    multi_prompt: { label: 'Storyboard', icon: 'ti-timeline', group: 'storyboard', control: 'timeline', advanced: true, help: 'Describe each moment of the video at its own timestamp.' },
    elements: { label: 'Elements', icon: 'ti-users-group', group: 'references', control: 'elements', advanced: true, help: 'Recurring characters or objects the model should keep consistent.' },
    colors: { label: 'Preferred colors', icon: 'ti-palette', group: 'colors', control: 'color-list', advanced: true },
    background_color: { label: 'Background color', icon: 'ti-background', group: 'colors', control: 'color', advanced: true },
};

const JSON_TYPES = ['json', 'array', 'object', 'list'];
const NUMERIC_TYPES = ['integer', 'number', 'float'];

/**
 * The parameters a user expects to see without opening anything, in the order
 * they read them: how many outputs, what shape, how big, how long, how good.
 *
 * Testers told us the model, the ratio and the image count were invisible until
 * they guessed that "Paramètres" hid them. This list is what the studios render
 * inline under the prompt; everything else stays in the options modal. It lives
 * here so the Image studio, the Video studio and the Visual Studio canvas agree
 * on which handful of controls earns that space.
 */
const ESSENTIAL_PARAM_ORDER = [
    'num_images',
    'num_results',
    'num_samples',
    'aspect_ratio',
    'size',
    'image_size',
    'resolution',
    'duration',
    'duration_seconds',
    'quality',
    'object_removal_quality',
];

/** Controls that stay readable once shrunk to a pill. */
const INLINE_CONTROLS = ['stepper', 'segmented', 'ratio', 'size', 'select', 'toggle'];

/**
 * Reference roles, keyed by what the registry calls the input.
 *
 * A `media_input` only carries a key, a label and a target field, so the role a
 * reference plays — style, character, mask, frame — has to be read back out of
 * that naming. Testers asked for an explicit "Style / Character / Add" zone, and
 * this is the single place that decides which tile a given input becomes.
 */
const REFERENCE_ROLE_UI = [
    { role: 'mask', icon: 'ti-mask', label: 'Mask', shortLabel: 'Mask', match: /mask/ },
    { role: 'style', icon: 'ti-sparkles', label: 'Style', shortLabel: 'Style', match: /style|moodboard|palette/ },
    { role: 'character', icon: 'ti-user', label: 'Character', shortLabel: 'Character', match: /character|face|person|subject|identity|avatar/ },
    { role: 'garment', icon: 'ti-shirt', label: 'Garment', shortLabel: 'Garment', match: /garment|cloth|outfit|shirt/ },
    { role: 'product', icon: 'ti-package', label: 'Product', shortLabel: 'Product', match: /product|packshot/ },
    { role: 'pattern', icon: 'ti-texture', label: 'Pattern', shortLabel: 'Pattern', match: /tile|pattern|texture/ },
    { role: 'audio', icon: 'ti-volume', label: 'Audio', shortLabel: 'Audio', match: /audio|voice|music|sound/ },
    { role: 'video', icon: 'ti-video', label: 'Video', shortLabel: 'Video', match: /video|clip|footage/ },
    { role: 'endFrame', icon: 'ti-photo-down', label: 'End frame', shortLabel: 'End', match: /end_?(image|frame)|tail/ },
    { role: 'startFrame', icon: 'ti-photo-up', label: 'Start frame', shortLabel: 'Start', match: /start_?(image|frame)|first_?frame/ },
    { role: 'frame', icon: 'ti-keyframes', label: 'Keyframes', shortLabel: 'Images', match: /frame/ },
];

const REFERENCE_ROLE_FALLBACK = {
    role: 'image',
    icon: 'ti-photo',
    label: 'Image',
    shortLabel: 'Image',
};

const SIZE_OPTION_META = {
    auto: { label: 'Auto', ratio: null },
    auto_2k: { label: 'Auto 2K', ratio: null },
    auto_3k: { label: 'Auto 3K', ratio: null },
    auto_4k: { label: 'Auto 4K', ratio: null },
    square: { label: 'Square', ratio: '1:1' },
    square_hd: { label: 'Square HD', ratio: '1:1' },
    portrait_4_3: { label: 'Portrait 3:4', ratio: '3:4' },
    portrait_16_9: { label: 'Portrait 9:16', ratio: '9:16' },
    landscape_4_3: { label: 'Landscape 4:3', ratio: '4:3' },
    landscape_16_9: { label: 'Landscape 16:9', ratio: '16:9' },
};

const ELEMENT_FIELD_UI = {
    frontal_image_url: {
        label: 'Main image',
        placeholder: 'Add the image of the main character or object',
    },
    reference_image_urls: {
        label: 'Reference images',
        placeholder: 'One image per line',
    },
    image_url: {
        label: 'Image',
        placeholder: 'Add a reference image',
    },
    image_urls: {
        label: 'Reference images',
        placeholder: 'One image per line',
    },
    text: {
        label: 'Description',
        placeholder: 'Describe this character or object',
    },
};

const ELEMENT_IMAGE_KEY_PATTERN = /(^|_)(image_url|image_urls)$/i;

const VOICE_MODE_UI = {
    auto: {
        icon: 'ti-sparkles',
        description: 'Let Avatawork choose the safest voice setup.',
    },
    avatawork: {
        icon: 'ti-user-check',
        description: 'Use one of your saved Avatawork voices.',
    },
    record: {
        icon: 'ti-microphone',
        description: 'Record a short sample with your microphone.',
    },
    upload: {
        icon: 'ti-upload',
        description: 'Upload an audio sample from your device.',
    },
};

// Getters, so the label is translated when it is shown, not when the module loads.
export const VOICE_MODE_OPTIONS = [
    { value: 'auto', label: 'Auto', ...VOICE_MODE_UI.auto },
    { value: 'avatawork', get label() { return __('Use an Avatawork voice'); }, ...VOICE_MODE_UI.avatawork },
    { value: 'record', get label() { return __('Record a voice'); }, ...VOICE_MODE_UI.record },
    { value: 'upload', get label() { return __('Upload a voice sample'); }, ...VOICE_MODE_UI.upload },
];

export function getVoiceModeIcon(value) {
    return VOICE_MODE_UI[value]?.icon || 'ti-microphone';
}

export function getVoiceModeDescription(option) {
    const description = option?.description || VOICE_MODE_UI[option?.value]?.description;

    return description ? __(description) : '';
}

export function getVoiceModeLabel(option) {
    return option?.label || option?.value || '';
}

function inferControl(field) {
    const type = field.type || 'string';

    if (field.options?.length) {
        if (field.key === 'aspect_ratio') {
            return 'ratio';
        }

        return field.options.length > 6 ? 'select' : 'segmented';
    }

    if (type === 'boolean') {
        return 'toggle';
    }

    if (field.key === 'seed') {
        return 'seed';
    }

    if (NUMERIC_TYPES.includes(type)) {
        if (field.min === undefined || field.min === null || field.max === undefined || field.max === null) {
            return 'number';
        }

        const step = Number(field.step) || (field.type === 'integer' ? 1 : 1);
        const steps = (Number(field.max) - Number(field.min)) / step;

        return type === 'integer' && steps <= 12 ? 'stepper' : 'slider';
    }

    if (JSON_TYPES.includes(type)) {
        return 'json';
    }

    return 'text';
}

/**
 * Registry labels the interface knows how to translate (exigence 11). The
 * registry comes from the providers in English; these labels go through the
 * catalogue when shown, any other one is shown as is.
 */
const REGISTRY_LABELS = new Set([
    'Enhancement strength',
    'Lip sync strength',
    'Detail steps',
    'File format',
    'Output Format',
    'Safety tolerance',
    'Safety Checker',
    'Moderation',
    'Aspect ratio',
    'Aspect Ratio',
    'Resolution',
    'Duration',
    'Size',
    'Image Size',
    'Output size',
    'Custom Image Size',
    'Seed',
    'Quality',
    'Quality mode',
    'Quality tiles',
    'Rendering Speed',
    'Acceleration',
    'Creativity',
    'Mask',
    'Images',
    'Image Strength',
    'Multi Prompt',
    'Enhance Prompt',
    'Improve scene prompt',
    'Expansion Model',
    'Prompt influence',
    'Generate Audio',
    'Keep Audio',
    'Keep original audio',
    'Keep original',
    'Cut audio',
    'Cut off',
    'Fill with silence',
    'Bounce video',
    'Bounce',
    'Loop video',
    'Loop mode',
    'Loopable',
    'Elements',
    'Reference images',
    'Reference / start images',
    'Reference',
    'Style References',
    'Scene reference',
    'Source Image',
    'Source video',
    'Video source',
    'Target image',
    'Portrait image',
    'Product image',
    'Garment photo',
    'Garment type',
    'Model photo',
    'Swap target',
    'Motion Video',
    'Voice',
    'Voice source',
    'Voice or vocal audio',
    'Use Avatawork voice',
    'Upload voice sample',
    'Record voice',
    'With audio',
    'Video',
    'Sync mode',
    'Sync Mode',
    'Background',
    'Background Color',
    'Foreground',
    'Preferred Colors',
    'Placement',
    'Choose position',
    'Padding',
    'Selection padding',
    'Scale',
    'Upscale Factor',
    'Subject Detection',
    'Crop To Fill',
    'Crop to subject',
    'Tiling Mode',
    'Tile texture',
    'Respect sections',
    'Preserve body parsing',
    'Object',
    'Person',
    'Avoid',
    'Topaz Model',
    'Recover Detail',
    'Recovery Detail',
    'Fix Compression',
    'Denoise',
    'Noise',
    'Sharpen',
    'Face Enhancement',
    'Face Strength',
    'Face Creativity',
    'Text Refine',
    'Text Refine Strength',
    'Redefine',
    'Redefine Creativity',
    'Redefine Prompt',
    'Redefine Texture',
    'Fast mode',
    'Sampler',
    'Clip Guidance Preset',
    'Total Frames',
    'Frame type',
    'FPS',
    'Target FPS',
    'Number of images',
    'Max Images',
    'H.264 Output',
    'All',
    'Both',
    'None',
    'True',
    'False',
    'On',
    'Off',
    'Low',
    'Medium',
    'High',
    'Best',
    'Balanced',
    'Conservative',
    'Permissive',
    'Regular',
    'Large',
    'Raw',
    'Square',
    'Square HD',
    'Landscape 16:9',
    'Landscape 4:3',
    'Horizontal center',
    'Vertical center',
    'Upper left',
    'Upper center',
    'Upper right',
    'Left center',
    'Right center',
    'Bottom left',
    'Bottom center',
    'Bottom right',
    'Bottom',
    'One piece',
    'On model',
    'Flat lay',
    'Analog film',
    'Cinematic',
    'Digital art',
    'Fantasy art',
    'Line art',
    'Modeling compound',
    'Photographic',
    'Isometric',
    'Enhance',
    // 23/10, FLUX Video Upscale's creativity.
    'Faithful',
    'Creative',
]);

// "None" is already a catalogue entry read « Aucune »; the registry's option reads « Aucun ».
const REGISTRY_MSGIDS = { None: 'No option' };

/** A known registry label, translated; any other label as is. */
function registryLabel(label) {
    return REGISTRY_LABELS.has(label) ? __(REGISTRY_MSGIDS[label] ?? label) : label;
}

/** Libellé traduit d'une valeur du registre, ou la valeur telle quelle. */
export function optionLabel(option) {
    const label = typeof option === 'string' ? option : option?.label;
    return registryLabel(label) ?? '';
}

export function describeModelParam(field) {
    const ui = PARAM_UI[field.key] || {};
    const control = ui.control || inferControl(field);
    // Quand le registre nomme le réglage autrement que la clé (« Enhancement
    // strength » sur guidance_scale), l'aide et les bornes de la clé ne
    // parlent plus de ce réglage : on les tait.
    const known = REGISTRY_LABELS.has(field.label);
    const named = Boolean(known && ui.label && registryLabel(field.label) !== __(ui.label));
    const isJson = JSON_TYPES.includes(field.type || '');

    return {
        key: field.key,
        control,
        // Le libellé du registre prime s'il est connu : il dit ce que fait
        // le réglage pour ce modèle (« Enhancement strength » n'est pas un
        // guidage). Sinon le libellé par clé, sinon le brut.
        label: known ? registryLabel(field.label) : (ui.label ? __(ui.label) : (field.label || field.key)),
        icon: ui.icon || 'ti-adjustments-horizontal',
        group: ui.group || 'general',
        advanced: ui.advanced ?? (isJson || control === 'json'),
        hidden: ui.hidden || field.ui === 'hidden' || control === 'hidden',
        help: named || !ui.help ? null : __(ui.help),
        minLabel: named || !ui.minLabel ? null : __(ui.minLabel),
        maxLabel: named || !ui.maxLabel ? null : __(ui.maxLabel),
    };
}

/**
 * Split a model's fields into ordered essential groups plus a single
 * advanced bucket. Returns [{key, label, icon, advanced, fields}].
 */
export function groupModelParams(fields) {
    const described = (fields || [])
        .map(field => ({ field, meta: describeModelParam(field) }))
        .filter(item => !item.meta.hidden);
    const groups = [];

    for (const group of PARAM_GROUPS) {
        const matches = described.filter(item => !item.meta.advanced && item.meta.group === group.key);
        if (matches.length) {
            groups.push({ ...group, label: __(group.label), advanced: false, fields: matches.map(item => item.field) });
        }
    }

    const orphans = described.filter(item => !item.meta.advanced && !PARAM_GROUPS.some(group => group.key === item.meta.group));
    if (orphans.length) {
        groups.push({ key: 'general', label: __('Model settings'), icon: 'ti-adjustments-horizontal', advanced: false, fields: orphans.map(item => item.field) });
    }

    const advanced = described.filter(item => item.meta.advanced);
    if (advanced.length) {
        groups.push({ key: 'advanced', label: __('Advanced settings'), icon: 'ti-adjustments-horizontal', advanced: true, fields: advanced.map(item => item.field) });
    }

    return groups;
}

/**
 * The handful of fields a studio shows inline, under the prompt.
 *
 * Ordered by ESSENTIAL_PARAM_ORDER rather than by registry order, so switching
 * models never reshuffles the row under the user's cursor. Fields whose control
 * does not survive being shrunk to a pill are left to the options modal.
 *
 * No cap by default: a common setting is never collapsed. The row lived on one
 * line of the old prompt bar, where a fifth pill did not fit; in the creation
 * panel it wraps, so nothing has to be pushed out of sight.
 */
export function essentialModelParams(fields, limit = Number.POSITIVE_INFINITY) {
    const described = (fields || [])
        .map(field => ({ field, meta: describeModelParam(field) }))
        .filter(item => !item.meta.hidden)
        .filter(item => INLINE_CONTROLS.includes(item.meta.control))
        .filter(item => ESSENTIAL_PARAM_ORDER.includes(item.field.key));

    described.sort((a, b) => (
        ESSENTIAL_PARAM_ORDER.indexOf(a.field.key) - ESSENTIAL_PARAM_ORDER.indexOf(b.field.key)
    ));

    // One model can expose num_images and num_results, or size and image_size.
    // The pills would then say the same thing twice, so keep the first.
    const seenLabels = new Set();
    const unique = [];

    for (const item of described) {
        const label = item.meta.label;
        if (seenLabels.has(label)) {
            continue;
        }

        seenLabels.add(label);
        unique.push(item.field);
    }

    return unique.slice(0, Math.max(0, limit));
}

/**
 * The choices a field offers, labels resolved: the V5 option buttons of the
 * options modal and the entries of a composer chip's menu read this.
 *
 * A small bounded integer (an image count) has no `options` in the registry;
 * it becomes one button per value, which is how V5 presents a short
 * choice. Anything wider stays a typed field.
 */
export function paramOptions(field) {
    const meta = describeModelParam(field);
    let options = field?.options || [];

    if (!options.length && meta.control === 'stepper') {
        const min = Number(field.min);
        const max = Number(field.max);
        const step = Number(field.step) || 1;

        if (Number.isFinite(min) && Number.isFinite(max) && (max - min) / step <= 12) {
            options = [];
            for (let value = min; value <= max; value += step) {
                options.push({ value, label: String(value) });
            }
        }
    }

    return options.map(option => ({
        value: option.value,
        label: ['size', 'ratio'].includes(meta.control)
            ? (sizeOptionMeta(option.value).label || optionLabel(option))
            : optionLabel(option),
    }));
}

/**
 * The composer chips: three fields at most that read as a short menu, as in
 * V5. `keys` is the studio's own list in display order (V5's quickKeys);
 * without one, the essential order. The rest stays behind the settings button.
 */
export function quickModelParams(fields, keys = null, limit = 3) {
    const candidates = keys
        ? keys.map(key => (fields || []).find(field => field.key === key)).filter(Boolean)
        : essentialModelParams(fields);

    return candidates
        .filter(field => paramOptions(field).length > 0)
        .slice(0, limit);
}

/**
 * What a pill shows for the value currently held in `params`.
 *
 * Returns null when nothing is chosen and the registry declares no default —
 * the provider will apply its own, and a pill must not invent a value the
 * payload does not carry. Callers show the field label in that case.
 */
export function paramValueLabel(field, value) {
    const meta = describeModelParam(field);
    const current = value === undefined || value === null || value === ''
        ? (field?.default ?? field?.placeholder)
        : value;

    if (current === undefined || current === null || current === '') {
        return null;
    }

    if (meta.control === 'toggle' || field?.type === 'boolean') {
        const truthy = current === true || current === 1 || current === '1' || current === 'true';
        // In the page's language (r23).
        return truthy ? __('On') : __('Off');
    }

    const option = (field?.options || []).find(item => item.value == current);

    if (meta.control === 'size' || meta.control === 'ratio') {
        const sizeLabel = sizeOptionMeta(option?.value ?? current).label;
        if (sizeLabel) {
            return sizeLabel;
        }
    }

    // The chip reads the chosen option as the menu does (« Élevé », not « High »).
    return String(option?.label ? optionLabel(option) : current);
}

/**
 * Role, icon and labels for one registry media input (or `images` block).
 *
 * `input` accepts anything carrying key/field/label; pass `{ key: 'frames' }`
 * for a studio-level slot that has no registry entry of its own.
 */
export function referenceRoleMeta(input) {
    const haystack = [
        input?.key,
        input?.field,
        input?.role,
        input?.label,
        input?.short_label,
    ]
        .filter(Boolean)
        .join(' ')
        .toLowerCase();

    const match = REFERENCE_ROLE_UI.find(entry => entry.match.test(haystack));
    const base = match
        ? { role: match.role, icon: match.icon, label: match.label, shortLabel: match.shortLabel }
        : { ...REFERENCE_ROLE_FALLBACK };

    return {
        ...base,
        // The registry wins on wording when it bothered to provide one; the
        // role mapping only fills the gaps and always supplies the icon.
        label: __(input?.label || base.label),
        shortLabel: input?.short_label || __(base.shortLabel),
    };
}

/** A mask is painted, not uploaded — it never belongs in the references zone. */
export function isMaskReferenceInput(input) {
    return referenceRoleMeta(input).role === 'mask';
}

/**
 * Object URLs for the reference thumbnails, created once per file.
 *
 * Calling URL.createObjectURL straight from a template expression mints a new
 * URL on every re-render, and the references zone re-renders on every keystroke
 * in the prompt. A WeakMap keyed by the File keeps one URL per file for as long
 * as the file is referenced, and lets it go when the file does.
 */
const referenceObjectUrls = new WeakMap();

export function referencePreviewUrl(file) {
    if (!(file instanceof Blob)) {
        return null;
    }

    if (!referenceObjectUrls.has(file)) {
        referenceObjectUrls.set(file, URL.createObjectURL(file));
    }

    return referenceObjectUrls.get(file);
}

export function releaseReferencePreviewUrl(file) {
    if (!(file instanceof Blob) || !referenceObjectUrls.has(file)) {
        return;
    }

    URL.revokeObjectURL(referenceObjectUrls.get(file));
    referenceObjectUrls.delete(file);
}

export function randomSeed(field = {}) {
    const min = Number.isFinite(Number(field.min)) ? Number(field.min) : 0;
    const max = Number.isFinite(Number(field.max)) ? Number(field.max) : 2147483647;

    return Math.floor(Math.random() * (max - min + 1)) + min;
}

export function parseJsonParam(value, fallback) {
    if (value === undefined || value === null || value === '') {
        return fallback;
    }

    if (typeof value === 'object') {
        return value;
    }

    try {
        const parsed = JSON.parse(value);
        return parsed === null ? fallback : parsed;
    } catch (error) {
        return fallback;
    }
}

/**
 * Un nom lisible pour un format ou une taille, quel que soit le modèle.
 *
 * Les testeurs voyaient « Carré HD » sur GPT Image 2 et « 16:9 » brut sur
 * Nano Banana Pro pour la même chose. Tout passe par ici : les presets
 * nommés du registre, les ratios bruts (« 16:9 » → « Paysage 16:9 ») et les
 * tailles en pixels (« 1024x1536 » → « Portrait 1024×1536 »).
 */
export function sizeOptionMeta(value) {
    const raw = String(value ?? '').trim();
    const preset = SIZE_OPTION_META[raw.toLowerCase()];
    if (preset) {
        return { ...preset, label: __(preset.label) };
    }

    const ratio = raw.match(/^(\d+(?:\.\d+)?):(\d+(?:\.\d+)?)$/);
    if (ratio) {
        return { label: `${orientationLabel(Number(ratio[1]), Number(ratio[2]))} ${raw}`, ratio: raw };
    }

    const pixels = raw.match(/^(\d+)\s*[x×]\s*(\d+)$/i);
    if (pixels) {
        return { label: `${orientationLabel(Number(pixels[1]), Number(pixels[2]))} ${pixels[1]}×${pixels[2]}`, ratio: null };
    }

    return { label: null, ratio: null };
}

function orientationLabel(width, height) {
    if (!width || !height || width === height) {
        return __('Square');
    }

    if (width / height >= 2) {
        return __('Cinema');
    }

    return width > height ? __('Landscape') : __('Portrait');
}

export function ratioPreviewStyle(ratio) {
    const parts = String(ratio || '').split(':').map(Number);
    if (parts.length !== 2 || !parts[0] || !parts[1]) {
        return null;
    }

    const max = 20;
    const scale = max / Math.max(parts[0], parts[1]);

    return {
        width: `${Math.max(6, Math.round(parts[0] * scale))}px`,
        height: `${Math.max(6, Math.round(parts[1] * scale))}px`,
    };
}

export function rangeProgress(field = {}, value = null) {
    const min = Number.isFinite(Number(field.min)) ? Number(field.min) : 0;
    const max = Number.isFinite(Number(field.max)) ? Number(field.max) : 100;
    const numeric = Number.isFinite(Number(value)) ? Number(value) : min;
    const span = max - min;

    if (!span) {
        return '0%';
    }

    const percent = Math.max(0, Math.min(100, ((numeric - min) / span) * 100));
    return `${percent}%`;
}

export function elementFieldLabel(key) {
    if (ELEMENT_FIELD_UI[key]?.label) {
        return __(ELEMENT_FIELD_UI[key].label);
    }

    const label = String(key || '')
        .replace(/_urls?$/i, '')
        .replace(/_/g, ' ')
        .trim();

    if (!label) {
        return 'Reference';
    }

    return label.replace(/\b\w/g, letter => letter.toUpperCase());
}

export function elementFieldPlaceholder(key, isList = false) {
    if (ELEMENT_FIELD_UI[key]?.placeholder) {
        return __(ELEMENT_FIELD_UI[key].placeholder);
    }

    if (isList || /_urls$/i.test(String(key || ''))) {
        return 'One item per line';
    }

    if (/_url$/i.test(String(key || ''))) {
        return 'Add a media reference';
    }

    return elementFieldLabel(key);
}

export function isElementMediaField(key) {
    return ELEMENT_IMAGE_KEY_PATTERN.test(String(key || ''));
}

export function isElementMediaListField(key, value = null) {
    return Array.isArray(value) || /_urls$/i.test(String(key || ''));
}

export function elementMediaUrls(value) {
    if (Array.isArray(value)) {
        return value.filter(Boolean);
    }

    return value ? [value] : [];
}

export function uploadedImageUrl(resource) {
    return resource?.output_file?.url
        || resource?.outputFile?.url
        || resource?.file?.url
        || resource?.url
        || '';
}

export async function uploadImageToLibrary(file, title = null) {
    if (!file || !String(file.type || '').startsWith('image/')) {
        throw new Error('Please choose an image file.');
    }

    const body = new FormData();
    body.append('file', file);
    body.append('title', String(title || file.name || 'Uploaded image').replace(/\.[^.]+$/, '').trim() || 'Uploaded image');

    const response = await api.post('/library/images', body, { errorHandler: false });
    const resource = response.data || await response.json();
    const url = uploadedImageUrl(resource);

    if (!url) {
        throw new Error('The uploaded image has no output file.');
    }

    return { resource, url };
}

export function isAudioSampleFile(file) {
    const extension = String(file?.name || '').split('.').pop().toLowerCase();
    return !!file
        && (String(file.type || '').startsWith('audio/')
            || ['mp3', 'wav', 'm4a', 'aac', 'ogg'].includes(extension));
}

export function supportedAudioRecordingMimeType() {
    const candidates = [
        'audio/webm;codecs=opus',
        'audio/webm',
        'audio/mp4;codecs=mp4a.40.2',
        'audio/mp4',
    ];

    if (!window.MediaRecorder?.isTypeSupported) {
        return '';
    }

    return candidates.find(type => window.MediaRecorder.isTypeSupported(type)) || '';
}

export function audioRecordingExtension(mimeType) {
    return String(mimeType || '').includes('mp4') ? 'm4a' : 'webm';
}

export function formatRecordingTime(seconds) {
    const value = Math.max(0, Number(seconds) || 0);
    const minutes = Math.floor(value / 60);
    const remainingSeconds = value % 60;

    return `${minutes.toString().padStart(2, '0')}:${remainingSeconds.toString().padStart(2, '0')}`;
}

export async function prepareKlingVoiceSample(mode, payload = {}) {
    const body = new FormData();
    body.append('mode', mode);

    if (payload.voiceId) {
        body.append('voice_id', payload.voiceId);
    }

    if (payload.file) {
        body.append('file', payload.file, payload.file.name || 'voice_sample.wav');
    }

    if (payload.label) {
        body.append('label', payload.label);
    }

    // g01: cloning a person's voice needs their consent, checked again by the server.
    if (payload.consent) {
        body.append('consent', '1');
    }

    const response = await api.post('/ai/falai/kling-voices', body, { errorHandler: false });
    return response.data || await response.json();
}

export async function audioBlobToWavFile(blob, filename = 'voice_sample.wav') {
    const AudioContextClass = window.AudioContext || window.webkitAudioContext;
    if (!AudioContextClass) {
        return new File([blob], filename.replace(/\.wav$/i, '.ogg'), { type: blob.type || 'audio/ogg' });
    }

    const audioContext = new AudioContextClass();
    const arrayBuffer = await blob.arrayBuffer();
    const buffer = await audioContext.decodeAudioData(arrayBuffer);
    const numberOfChannels = buffer.numberOfChannels;
    const sampleRate = buffer.sampleRate;
    const length = buffer.length * numberOfChannels * 2;
    const arrayBufferOut = new ArrayBuffer(44 + length);
    const view = new DataView(arrayBufferOut);
    const writeString = (target, offset, string) => {
        for (let i = 0; i < string.length; i++) {
            target.setUint8(offset + i, string.charCodeAt(i));
        }
    };

    writeString(view, 0, 'RIFF');
    view.setUint32(4, 36 + length, true);
    writeString(view, 8, 'WAVE');
    writeString(view, 12, 'fmt ');
    view.setUint32(16, 16, true);
    view.setUint16(20, 1, true);
    view.setUint16(22, numberOfChannels, true);
    view.setUint32(24, sampleRate, true);
    view.setUint32(28, sampleRate * numberOfChannels * 2, true);
    view.setUint16(32, numberOfChannels * 2, true);
    view.setUint16(34, 16, true);
    writeString(view, 36, 'data');
    view.setUint32(40, length, true);

    const channelData = [];
    for (let channel = 0; channel < numberOfChannels; channel++) {
        channelData[channel] = buffer.getChannelData(channel);
    }

    let position = 44;
    for (let i = 0; i < buffer.length; i++) {
        for (let channel = 0; channel < numberOfChannels; channel++) {
            const sample = Math.max(-1, Math.min(1, channelData[channel][i]));
            view.setInt16(position, sample < 0 ? sample * 0x8000 : sample * 0x7fff, true);
            position += 2;
        }
    }

    return new File([new Blob([view], { type: 'audio/wav' })], filename, { type: 'audio/wav' });
}

export function rgbToHex(color) {
    if (!color || typeof color !== 'object') {
        return '#ffffff';
    }

    const channel = value => Math.max(0, Math.min(255, Math.round(Number(value) || 0))).toString(16).padStart(2, '0');
    return `#${channel(color.r)}${channel(color.g)}${channel(color.b)}`;
}

export function hexToRgb(hex) {
    const value = String(hex || '').replace('#', '');
    if (value.length !== 6) {
        return { r: 255, g: 255, b: 255 };
    }

    return {
        r: parseInt(value.slice(0, 2), 16),
        g: parseInt(value.slice(2, 4), 16),
        b: parseInt(value.slice(4, 6), 16),
    };
}

/**
 * Infer the per-item template of a JSON list builder from the field's
 * placeholder example (e.g. Kling O1 elements vs Kling O3 elements).
 */
export function jsonItemTemplate(field, fallback = {}) {
    const example = parseJsonParam(field?.placeholder, null);
    const sample = Array.isArray(example) ? example[0] : example;

    if (!sample || typeof sample !== 'object') {
        return { ...fallback };
    }

    const template = {};
    for (const key of Object.keys(sample)) {
        template[key] = Array.isArray(sample[key]) ? [] : (typeof sample[key] === 'number' ? 0 : '');
    }

    return template;
}

/**
 * Shared Alpine bindings for the Image and Video studios. Spread into the
 * component data object; methods operate on `this.params`.
 */
export function modelParamBindings() {
    return {
        // The V5 contract (imagine.js / video.js): plain arrays rebuilt by
        // refreshQuickParams() rather than function calls in an x-for, whose
        // items would be rebuilt on every reactive read.
        paramsList: [],
        quickParamsList: [],

        // The chips a studio offers, in order (V5 quickKeys); null = essentials.
        quickKeys: null,

        // Key of the chip whose menu is open. Held here rather than in a
        // nested x-data, which would outlive its loop scope (V5).
        openParam: null,

        voiceControl: {
            consent: false,
            voices: null,
            loadingVoices: false,
            preparing: false,
            status: 'idle',
            error: null,
            avataworkVoiceId: '',
            recording: false,
            recorder: null,
            chunks: [],
            recordedFile: null,
            recordedUrl: null,
            recordingStartedAt: null,
            recordingMimeType: '',
            recordingPaused: false,
            recordingTime: '00:00',
            recordingSeconds: 0,
            recordingLevel: 0,
            recordingTimer: null,
            recordingStream: null,
            audioContext: null,
            analyser: null,
            animationFrame: null,
        },

        /** The whole batch (studio-batch.js): each run priced in its own format. */
        generationEstimate() {
            const runs = typeof this.batchRuns === 'function' ? this.batchRuns() : [{}];

            return runs.reduce((sum, run) => sum + this.runEstimate({ ...this.params, ...run }), 0);
        },

        /** One run. The model's own image count is not offered: a batch is the count (studio-batch.js). */
        runEstimate(params) {
            return Number(chosenPrice(this.adapter?.model, params) ?? this.adapter?.model?.estimation ?? 0) * imageOutputCount(this.modelConfig());
        },

        /**
         * Remix: each picture a generation was made from goes back to the zone
         * it came in (input_files[].meta.slot, 27/10). The model's own zones are
         * filled here; the rest (main references, frames) is the studio's.
         */
        async restoreInputFiles(resource) {
            const files = (resource?.input_files || []).filter(file => file?.url);
            const restored = await Promise.all(files.map(file => fetch(file.url)
                .then(response => response.blob())
                .then(blob => ({
                    slot: file.meta?.slot || '',
                    file: new File([blob], file.meta?.name || 'reference.png', { type: blob.type }),
                }))
                .catch(() => null)));
            const zones = new Set((this.activeMediaInputs?.() || []).map(input => input.key));
            const rest = [];

            for (const entry of restored) {
                if (!entry?.file.type.startsWith('image/')) continue;

                const key = entry.slot.startsWith('media_') ? entry.slot.slice(6) : null;
                if (key && zones.has(key)) {
                    this.media = { ...this.media, [key]: [...(this.media[key] || []), entry.file] };
                    continue;
                }

                rest.push(entry.file);
            }

            return rest;
        },

        modelConfig() {
            return typeof this.activeModelConfig === 'function'
                ? this.activeModelConfig()
                : (this.adapter?.model?.config || {});
        },

        visibleModelParams() {
            const config = this.modelConfig();

            return [...(config.params || []), ...(config.json_params || [])]
                .filter(field => this.shouldShowModelParam(field));
        },

        /**
         * Rebuild the chip row and the options modal list for the current
         * model. The modal lists every visible field, the common ones first
         * and the expert ones last; the chips are the first three common
         * fields that read as a short menu.
         */
        refreshQuickParams() {
            const fields = this.visibleModelParams();

            this.paramsList = groupModelParams(fields).flatMap(group => group.fields);
            this.quickParamsList = quickModelParams(fields, this.quickKeys);
            this.openParam = null;
        },

        paramOptions(field) {
            return paramOptions(field);
        },

        /** Whether anything behind the settings button moved (V5 red dot). */
        optionsTouched() {
            return JSON.stringify(this.original) !== JSON.stringify(this.params)
                || !!this.cinema?.on;
        },

        paramName(field) {
            return describeModelParam(field).label;
        },

        paramIcon(key) {
            return describeModelParam({ key }).icon;
        },

        /**
         * The chosen option's label, or the field's own name while it is unset:
         * unset means the provider decides (V5).
         */
        paramLabel(field) {
            if (this.isFormatField?.(field) && this.chosenFormats().length > 1) {
                return this.formatsLabel(field);
            }

            const value = this.params?.[field.key];

            if (value === undefined || value === null || value === '') {
                return this.paramName(field);
            }

            return paramValueLabel(field, value) ?? this.paramName(field);
        },

        referenceMeta(input) {
            return referenceRoleMeta(input);
        },

        // Whether the composer's "+" menu (computer / library, per zone) is open.
        referenceMenuOpen: false,

        /**
         * Every way to add a reference right now: one per zone that still
         * has room, plus its library twin where the model can read one.
         * Each zone's file field lives in the composer (reference-input-*).
         */
        referenceActions() {
            const actions = [];

            for (const slot of this.referenceSlots()) {
                if (!slot.canAdd) {
                    continue;
                }

                actions.push({ key: `${slot.key}:file`, slot, source: 'file', icon: slot.icon || 'ti-upload', label: slot.nextTitle || slot.label });

                if (slot.supportsLibrary) {
                    actions.push({ key: `${slot.key}:library`, slot, source: 'library', icon: 'ti-books', label: slot.nextTitle || slot.label });
                }
            }

            return actions;
        },

        /**
         * The composer's "+": straight to the file dialog when there is one
         * answer (V5), a menu when there is a choice to make, the options
         * modal once every zone is full.
         */
        addReference() {
            const actions = this.referenceActions();

            if (actions.length === 0) {
                window.modal.open('options');
                return;
            }

            if (actions.length === 1) {
                this.runReferenceAction(actions[0]);
                return;
            }

            this.referenceMenuOpen = !this.referenceMenuOpen;
        },

        runReferenceAction(action) {
            this.referenceMenuOpen = false;

            if (action.source === 'library') {
                this.openReferenceLibrary(action.slot);
                return;
            }

            this.pickReferenceFromComputer(action.slot);
        },

        pickReferenceFromComputer(slot) {
            // By id attribute: a zone key carries a colon (`media:audio`),
            // which an id selector does not digest.
            document.querySelector(`[id="reference-input-${slot.key}"]`)?.click();
        },

        /** Every attached reference, flattened for the composer's pile. */
        referenceItems() {
            return this.referenceSlots().flatMap(slot => slot.items.map((item, index) => ({ slot, item, index })));
        },

        /** What a reference is for: its position, its @tag, or its role. */
        referenceItemLabel(entry) {
            return entry.item.positionLabel
                || (entry.slot.referenceTag ? `@${entry.slot.referenceTag}${entry.index + 1}` : entry.slot.shortLabel);
        },

        previewReference(entry) {
            window.preview?.open(entry.item.file || {
                src: this.referenceItemUrl(entry.item),
                title: entry.item.name || entry.slot.label,
                type: this.referenceItemIsVideo(entry.item) ? 'video' : 'image',
            });
        },

        referencePreview(file) {
            return referencePreviewUrl(file);
        },

        /**
         * Whether a dropped file matches a slot's accept list.
         *
         * The file input enforces this for the browse dialog; a drop has to be
         * checked here, or a .mov landed on an image reference would be sent and
         * rejected by the provider instead of by us.
         */
        fileMatchesAccept(file, accept) {
            const patterns = String(accept || '')
                .split(',')
                .map(value => value.trim().toLowerCase())
                .filter(Boolean);

            if (patterns.length === 0) {
                return true;
            }

            const type = String(file?.type || '').toLowerCase();
            const name = String(file?.name || '').toLowerCase();

            return patterns.some((pattern) => {
                if (pattern.startsWith('.')) {
                    return name.endsWith(pattern);
                }

                if (pattern.endsWith('/*')) {
                    return type.startsWith(pattern.slice(0, -1));
                }

                return type === pattern;
            });
        },

        /**
         * Thumbnail source for one reference item, whichever way it arrived:
         * an uploaded File, or a library resource picked by id.
         */
        referenceItemUrl(item) {
            if (item?.url) {
                return item.url;
            }

            return referencePreviewUrl(item?.file);
        },

        /** 23/10: a video reference drawn in an <img> showed a broken image. */
        referenceItemIsVideo(item) {
            return String(item?.file?.type || '').startsWith('video/')
                || item?.kind === 'video'
                || /\.(mp4|mov|webm|m4v)(\?|$)/i.test(String(item?.url || ''));
        },

        shouldShowModelParam(field) {
            const meta = describeModelParam(field);
            if (meta.hidden) {
                return false;
            }

            // The studio's « Number of times » replaces it (studio-batch.js).
            if (this.batchOffered && IMAGE_COUNT_KEYS.includes(field.key)) {
                return false;
            }

            // A param a locked template pinned is not the user's to change
            // (templates.js, V5). Its value stays on the server.
            if (typeof this.isParamPinned === 'function' && this.isParamPinned(field.key)) {
                return false;
            }

            if (field.key === 'voice_mode') {
                return this.isGenerateAudioEnabled();
            }

            return true;
        },

        isGenerateAudioEnabled() {
            const value = this.params?.generate_audio;
            return value === true || value === 1 || value === '1' || value === 'true';
        },

        paramMeta(field) {
            return describeModelParam(field);
        },

        optionLabel(option) {
            return optionLabel(option);
        },

        voiceOptions(field) {
            return field.options?.length ? field.options : VOICE_MODE_OPTIONS;
        },

        voiceModeIcon(option) {
            return option?.icon || getVoiceModeIcon(option?.value);
        },

        voiceModeDescription(option) {
            return getVoiceModeDescription(option);
        },

        voiceModeLabel(option) {
            return getVoiceModeLabel(option);
        },

        /** A chip or option button is lit: one of the formats chosen, or the value held. */
        isParamOptionActive(field, value) {
            if (this.isFormatField?.(field)) {
                return this.chosenFormats().some(item => item == value);
            }

            // A default the server sends anyway (send_default) is the one in force until another is chosen.
            const current = this.params[field.key] ?? (field.send_default ? field.default : undefined);
            return current !== undefined && current == value;
        },

        /** A chip's menu entry: formats add up, any other setting is replaced. */
        pickParamOption(field, value) {
            if (this.isFormatField?.(field)) {
                this.toggleFormat(field, value);
                return;
            }

            this.params[field.key] = value;
        },

        toggleEnumParam(field, value) {
            if (this.isFormatField?.(field)) {
                this.toggleFormat(field, value);
                return;
            }

            if (this.params[field.key] == value) {
                delete this.params[field.key];
            } else {
                this.params[field.key] = value;
            }

            if (field.key === 'generate_audio') {
                if (!this.isGenerateAudioEnabled()) {
                    this.resetVoiceControl();
                }

                // voice_mode only shows while audio is on.
                this.refreshQuickParams();
            }
        },

        toggleBooleanParam(field) {
            this.params[field.key] = !this.params[field.key];

            if (field.key === 'generate_audio') {
                if (!this.isGenerateAudioEnabled()) {
                    this.resetVoiceControl();
                }

                // voice_mode only shows while audio is on.
                this.refreshQuickParams();
            }
        },

        selectedVoiceMode() {
            return this.params.voice_mode || 'auto';
        },

        setVoiceMode(mode) {
            this.params.voice_mode = mode;
            delete this.params.voice_source_id;
            this.voiceControl.status = mode === 'auto' ? 'idle' : 'pending';
            this.voiceControl.error = null;

            if (mode === 'auto') {
                this.resetVoiceControl(false);
                return;
            }

            if (mode === 'avatawork') {
                this.loadAvataworkVoices();
            }
        },

        resetVoiceControl(clearMode = true) {
            if (clearMode) {
                delete this.params.voice_mode;
            }

            delete this.params.voice_source_id;
            this.voiceControl.status = 'idle';
            this.voiceControl.error = null;
            this.voiceControl.avataworkVoiceId = '';
            this.cleanupVoiceRecording();
            this.voiceControl.recordedFile = null;
            if (this.voiceControl.recordedUrl) {
                URL.revokeObjectURL(this.voiceControl.recordedUrl);
            }
            this.voiceControl.recordedUrl = null;
        },

        async loadAvataworkVoices() {
            if (this.voiceControl.voices || this.voiceControl.loadingVoices) {
                return;
            }

            this.voiceControl.loadingVoices = true;
            try {
                const response = await api.get('/voices', { limit: 100 });
                this.voiceControl.voices = response.data?.data || [];
            } catch (error) {
                this.voiceControl.voices = [];
                this.voiceControl.error = error.message || 'Unable to load voices.';
            } finally {
                this.voiceControl.loadingVoices = false;
            }
        },

        async prepareAvataworkVoice(voiceId) {
            this.voiceControl.avataworkVoiceId = voiceId || '';
            delete this.params.voice_source_id;

            if (!voiceId) {
                this.voiceControl.status = 'pending';
                return;
            }

            await this.prepareVoiceSample('avatawork', { voiceId });
        },

        async prepareVoiceUpload($event, mode) {
            const file = $event.target.files?.[0] || null;
            $event.target.value = null;
            if (!file) {
                return;
            }

            if (!isAudioSampleFile(file)) {
                toast.error('Please choose an audio file.');
                return;
            }

            await this.prepareVoiceSample(mode, { file, label: file.name?.replace(/\.[^.]+$/, '') || null });
        },

        async prepareRecordedVoice() {
            if (!this.voiceControl.recordedFile) {
                toast.error('Record a voice sample first.');
                return;
            }

            if (this.voiceControl.recordingSeconds < 5) {
                toast.error('Record at least 5 seconds for Kling voice control.');
                return;
            }

            await this.prepareVoiceSample('record', {
                file: this.voiceControl.recordedFile,
                label: __('Recorded voice'),
            });
        },

        async prepareVoiceSample(mode, payload = {}) {
            if ((mode === 'record' || mode === 'upload') && !this.voiceControl.consent) {
                toast.error(__('Confirm that this voice is yours, or that you have the person’s written consent, before cloning it.'));
                return;
            }
            payload = { ...payload, consent: mode === 'record' || mode === 'upload' };
            this.voiceControl.preparing = true;
            this.voiceControl.status = 'preparing';
            this.voiceControl.error = null;

            try {
                const prepared = await prepareKlingVoiceSample(mode, payload);
                this.params.voice_mode = mode;
                this.params.voice_source_id = prepared.id;
                this.voiceControl.status = 'ready';
            } catch (error) {
                delete this.params.voice_source_id;
                this.voiceControl.status = 'error';
                this.voiceControl.error = error.message || __('Couldn’t prepare the voice.');
                toast.error(this.voiceControl.error);
            } finally {
                this.voiceControl.preparing = false;
            }
        },

        voiceStatusLabel() {
            if (this.voiceControl.status === 'preparing') {
                return __('Preparing voice');
            }
            if (this.voiceControl.status === 'ready') {
                return __('Voice ready');
            }
            if (this.voiceControl.status === 'error') {
                return __('Couldn’t prepare the voice');
            }

            return null;
        },

        voiceStatusIcon() {
            if (this.voiceControl.status === 'preparing') {
                return 'ti-loader-2 animate-spin';
            }
            if (this.voiceControl.status === 'ready') {
                return 'ti-circle-check';
            }
            if (this.voiceControl.status === 'error') {
                return 'ti-alert-square-rounded';
            }

            return 'ti-microphone';
        },

        microphoneUnavailableMessage() {
            if (!window.isSecureContext) {
                return 'Microphone recording requires HTTPS or localhost.';
            }

            if (!navigator.mediaDevices?.getUserMedia || !window.MediaRecorder) {
                return 'Audio recording is not supported in this browser.';
            }

            return null;
        },

        tickVoiceRecording() {
            if (this.voiceControl.recordingPaused) {
                return;
            }

            this.voiceControl.recordingSeconds += 1;
            this.voiceControl.recordingTime = formatRecordingTime(this.voiceControl.recordingSeconds);

            if (this.voiceControl.recordingSeconds >= 30) {
                toast.show('Recording stopped at the 30 second voice sample limit.', 'ti ti-microphone');
                this.stopVoiceRecording();
            }
        },

        setupVoiceLevelMeter(stream) {
            const AudioContextClass = window.AudioContext || window.webkitAudioContext;
            if (!AudioContextClass) {
                return;
            }

            if (!this.voiceControl.audioContext) {
                this.voiceControl.audioContext = new AudioContextClass();
            }

            if (this.voiceControl.audioContext.state === 'suspended') {
                this.voiceControl.audioContext.resume();
            }

            const source = this.voiceControl.audioContext.createMediaStreamSource(stream);
            this.voiceControl.analyser = this.voiceControl.audioContext.createAnalyser();
            this.voiceControl.analyser.fftSize = 32;
            source.connect(this.voiceControl.analyser);

            const data = new Uint8Array(this.voiceControl.analyser.frequencyBinCount);
            const loop = () => {
                if (!this.voiceControl.recording || !this.voiceControl.analyser) {
                    return;
                }

                this.voiceControl.analyser.getByteFrequencyData(data);
                const average = data.slice(0, 10).reduce((sum, value) => sum + value, 0) / 10;
                this.voiceControl.recordingLevel = this.voiceControl.recordingPaused ? 0 : Math.min(1, average / 180);
                this.voiceControl.animationFrame = requestAnimationFrame(loop);
            };

            loop();
        },

        cleanupVoiceRecording() {
            this.voiceControl.recording = false;
            this.voiceControl.recordingPaused = false;
            this.voiceControl.recordingLevel = 0;

            if (this.voiceControl.recordingTimer) {
                clearInterval(this.voiceControl.recordingTimer);
                this.voiceControl.recordingTimer = null;
            }

            if (this.voiceControl.animationFrame) {
                cancelAnimationFrame(this.voiceControl.animationFrame);
                this.voiceControl.animationFrame = null;
            }

            if (this.voiceControl.recordingStream) {
                this.voiceControl.recordingStream.getTracks().forEach(track => track.stop());
                this.voiceControl.recordingStream = null;
            }

            if (this.voiceControl.audioContext) {
                this.voiceControl.audioContext.close().catch(() => {});
                this.voiceControl.audioContext = null;
                this.voiceControl.analyser = null;
            }
        },

        discardRecordedVoice() {
            this.voiceControl.recordedFile = null;
            if (this.voiceControl.recordedUrl) {
                URL.revokeObjectURL(this.voiceControl.recordedUrl);
            }
            this.voiceControl.recordedUrl = null;
            this.voiceControl.recordingTime = '00:00';
            this.voiceControl.recordingSeconds = 0;
            this.voiceControl.status = this.selectedVoiceMode() === 'record' ? 'pending' : this.voiceControl.status;
            delete this.params.voice_source_id;
        },

        startVoiceRecording() {
            const message = this.microphoneUnavailableMessage();
            if (message) {
                toast.error(message);
                return;
            }

            navigator.mediaDevices.getUserMedia({ audio: true })
                .then(stream => {
                    const mimeType = supportedAudioRecordingMimeType();
                    if (!mimeType) {
                        stream.getTracks().forEach(track => track.stop());
                        toast.error('Audio recording is not supported in this browser.');
                        return;
                    }

                    let recorder;
                    try {
                        recorder = new MediaRecorder(stream, {
                            mimeType,
                            audioBitsPerSecond: 32000,
                        });
                    } catch (error) {
                        stream.getTracks().forEach(track => track.stop());
                        toast.error('Could not start audio recording.');
                        return;
                    }

                    this.discardRecordedVoice();
                    this.voiceControl.recorder = recorder;
                    this.voiceControl.recordingStream = stream;
                    this.voiceControl.recordingMimeType = mimeType;
                    this.voiceControl.chunks = [];
                    this.voiceControl.recording = true;
                    this.voiceControl.recordingPaused = false;
                    this.voiceControl.recordingStartedAt = Date.now();
                    this.voiceControl.recordingSeconds = 0;
                    this.voiceControl.recordingTime = '00:00';
                    this.voiceControl.recordingTimer = setInterval(() => this.tickVoiceRecording(), 1000);
                    this.setupVoiceLevelMeter(stream);

                    recorder.ondataavailable = event => {
                        if (event.data?.size) {
                            this.voiceControl.chunks.push(event.data);
                        }
                    };

                    recorder.onstop = async () => {
                        this.cleanupVoiceRecording();

                        try {
                            const type = String(this.voiceControl.recordingMimeType || mimeType).split(';')[0] || 'audio/webm';
                            const blob = new Blob(this.voiceControl.chunks, { type });
                            const extension = audioRecordingExtension(type);
                            const file = new File([blob], `voice-sample-${Date.now()}.${extension}`, { type });
                            this.voiceControl.recordedFile = file;
                            if (this.voiceControl.recordedUrl) {
                                URL.revokeObjectURL(this.voiceControl.recordedUrl);
                            }
                            this.voiceControl.recordedUrl = URL.createObjectURL(file);
                            this.voiceControl.status = 'pending';
                        } catch (error) {
                            this.voiceControl.error = 'Unable to process the recording.';
                            this.voiceControl.status = 'error';
                            toast.error(this.voiceControl.error);
                        }
                    };

                    recorder.start();
                })
                .catch(() => {
                    toast.error('Could not access the microphone.');
                });
        },

        stopVoiceRecording() {
            if (this.voiceControl.recorder && this.voiceControl.recording) {
                this.voiceControl.recorder.stop();
                this.cleanupVoiceRecording();
            }
        },

        pauseVoiceRecording() {
            if (this.voiceControl.recorder?.state === 'recording') {
                this.voiceControl.recorder.pause();
                this.voiceControl.recordingPaused = true;
            }
        },

        resumeVoiceRecording() {
            if (this.voiceControl.recorder?.state === 'paused') {
                this.voiceControl.recorder.resume();
                this.voiceControl.recordingPaused = false;
            }
        },

        randomizeSeed(field) {
            this.params[field.key] = randomSeed(field);
        },

        jsonItems(key, fallback = []) {
            return parseJsonParam(this.params[key], fallback);
        },

        setJsonParam(key, value) {
            const empty = value === null
                || (Array.isArray(value) && value.length === 0)
                || (typeof value === 'object' && !Array.isArray(value) && Object.keys(value).length === 0);

            if (empty) {
                delete this.params[key];
            } else {
                this.params[key] = value;
            }
        },

        addJsonItem(field, item = null) {
            const list = this.jsonItems(field.key);
            list.push(item ?? jsonItemTemplate(field));
            this.setJsonParam(field.key, list);
        },

        removeJsonItem(field, index) {
            const list = this.jsonItems(field.key);
            list.splice(index, 1);
            this.setJsonParam(field.key, list);
        },

        updateJsonItem(field, index, key, value) {
            const list = this.jsonItems(field.key);
            if (!list[index]) {
                return;
            }

            list[index] = { ...list[index], [key]: value };
            this.setJsonParam(field.key, list);
        },

        updateJsonItemNumber(field, index, key, value) {
            this.updateJsonItem(field, index, key, value === '' ? '' : Number(value));
        },

        updateJsonItemList(field, index, key, value) {
            const items = String(value || '')
                .split(/\n|,/)
                .map(part => part.trim())
                .filter(Boolean);

            this.updateJsonItem(field, index, key, items);
        },

        joinJsonItemList(field, index, key) {
            const list = this.jsonItems(field.key);
            const value = list[index]?.[key];
            return Array.isArray(value) ? value.join('\n') : (value || '');
        },

        elementUploadKey(field, index, key) {
            return `${field.key}:${index}:${key}`;
        },

        elementUploadId(field, index, key) {
            return `element-media-${this.elementUploadKey(field, index, key).replace(/[^a-z0-9_-]/gi, '-')}`;
        },

        elementUploads: {},

        isElementMediaField(key) {
            return isElementMediaField(key);
        },

        isElementMediaListField(key, value = null) {
            return isElementMediaListField(key, value);
        },

        elementMediaUrls(field, index, key) {
            const list = this.jsonItems(field.key);
            return elementMediaUrls(list[index]?.[key]);
        },

        isElementMediaUploading(field, index, key) {
            return !!this.elementUploads[this.elementUploadKey(field, index, key)];
        },

        elementMediaButtonLabel(field, index, key) {
            const current = this.elementMediaUrls(field, index, key);
            if (this.isElementMediaListField(key)) {
                return current.length ? 'Add more' : 'Add images';
            }

            return current.length ? 'Replace' : 'Add image';
        },

        async uploadElementMedia($event, field, index, key) {
            const files = Array.from($event.target.files || []);
            $event.target.value = null;

            if (!files.length) {
                return;
            }

            const uploadKey = this.elementUploadKey(field, index, key);
            this.elementUploads = { ...this.elementUploads, [uploadKey]: true };

            try {
                const uploaded = [];
                for (const file of files) {
                    const { url } = await uploadImageToLibrary(file, elementFieldLabel(key));
                    uploaded.push(url);
                }

                const list = this.jsonItems(field.key);
                const current = list[index]?.[key];
                const nextValue = this.isElementMediaListField(key, current)
                    ? [...elementMediaUrls(current), ...uploaded]
                    : (uploaded[0] || current || '');

                this.updateJsonItem(field, index, key, nextValue);
            } catch (error) {
                toast.error(error.message || 'Unable to upload image.');
            } finally {
                const uploads = { ...this.elementUploads };
                delete uploads[uploadKey];
                this.elementUploads = uploads;
            }
        },

        removeElementMedia(field, index, key, mediaIndex = 0) {
            const list = this.jsonItems(field.key);
            const current = list[index]?.[key];

            if (this.isElementMediaListField(key, current)) {
                this.updateJsonItem(field, index, key, elementMediaUrls(current).filter((_, i) => i !== mediaIndex));
                return;
            }

            this.updateJsonItem(field, index, key, '');
        },

        elementFieldLabel(key) {
            return elementFieldLabel(key);
        },

        elementFieldPlaceholder(key, isList = false) {
            return elementFieldPlaceholder(key, isList);
        },

        addChip(field, value) {
            const chip = String(value || '').trim();
            if (!chip) {
                return;
            }

            const list = this.jsonItems(field.key);
            if (!list.includes(chip)) {
                list.push(chip);
                this.setJsonParam(field.key, list);
            }
        },

        removeChip(field, value) {
            this.setJsonParam(field.key, this.jsonItems(field.key).filter(item => item !== value));
        },

        addLora(field) {
            const list = this.jsonItems(field.key);
            list.push({ path: '', scale: 0.8 });
            this.setJsonParam(field.key, list);
        },

        addTimelineSegment(field) {
            const list = this.jsonItems(field.key);
            const last = list[list.length - 1];
            list.push({ timestamp: last ? Number(last.timestamp || 0) + 2 : 0, prompt: '' });
            this.setJsonParam(field.key, list);
        },

        addColor(field) {
            const list = this.jsonItems(field.key);
            list.push({ r: 255, g: 255, b: 255 });
            this.setJsonParam(field.key, list);
        },

        colorHex(field, index = null) {
            if (index === null) {
                return rgbToHex(parseJsonParam(this.params[field.key], null));
            }

            return rgbToHex(this.jsonItems(field.key)[index]);
        },

        setColor(field, hex, index = null) {
            if (index === null) {
                this.setJsonParam(field.key, hexToRgb(hex));
                return;
            }

            const list = this.jsonItems(field.key);
            list[index] = hexToRgb(hex);
            this.setJsonParam(field.key, list);
        },

        customSizeValue(field, dimension) {
            const value = parseJsonParam(this.params[field.key], null);
            return value?.[dimension] ?? '';
        },

        setCustomSize(field, dimension, raw) {
            const current = parseJsonParam(this.params[field.key], {}) || {};
            const value = raw === '' ? undefined : Number(raw);

            const next = { ...current };
            if (value === undefined || Number.isNaN(value)) {
                delete next[dimension];
            } else {
                next[dimension] = value;
            }

            this.setJsonParam(field.key, Object.keys(next).length ? next : null);
        },
    };
}
