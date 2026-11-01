/**
 * Ce qu'une action fera, en clair.
 *
 * Les arguments d'un outil sont des structures : destinataires, objet, corps,
 * chemin. Les jeter en JSON demandait à la personne de lire du technique pour
 * autoriser un geste métier. On les aplatit en lignes « intitulé : valeur »,
 * en gardant le chemin quand il y en a un.
 *
 * Ce rendu vit ici parce que deux écrans montrent le même objet : le panneau
 * de la conversation et le suivi des demandes. Ils divergeaient.
 */
import { __ } from '../base/translate';

// Un fichier que l'Agent produit : là où il range ses livrables, ou redirigé par le shell.
const PRODUCED_FILE = /(?:outputs\/|\/workspace\/|>\s*|save\(\s*['"])([^\s'"()]+\.[A-Za-z0-9]{2,5})\b/g;

const fileName = path => String(path || '').split(/[\\/]/).pop();

/**
 * Ce qu'un outil natif de l'Agent fait, dit en une phrase (25/09).
 *
 * Autoriser « bash » devant un bloc de Python demandait de lire du code pour
 * un geste simple. La phrase vient de l'outil et de ses arguments ; le code
 * reste lisible dans le détail. Null quand l'outil n'est pas reconnu.
 */
export function plainAction(name, args = {}) {
    const path = fileName(args.file_path || args.path);
    switch (name) {
        case 'bash': {
            const command = String(args.command || '');
            // Une lecture (cat, ls…) sans redirection n'écrit rien, même sous /workspace/ (recette 26/09).
            const reads = /^\s*(?:ls|find|cat|head|tail|wc|tree|pwd)\b/.test(command);
            if (reads && !/(?:^|[^2&])>\s*[^&\s]/.test(command)) return __('Look through its working files');
            const produced = [...command.matchAll(PRODUCED_FILE)].map(match => fileName(match[1])).at(-1);
            if (produced) return __('Create the file “:name”').replace(':name', produced);
            if (/\b(?:pip3?|npm|apt(?:-get)?|brew)\s+install\b/.test(command)) return __('Install the tools it needs');
            if (/^\s*(?:ls|find|cat|head|tail|wc|tree|pwd)\b/.test(command)) return __('Look through its working files');
            return __('Run a step in its workspace');
        }
        case 'write': return path ? __('Write the file “:name”').replace(':name', path) : __('Write a file');
        case 'edit': return path ? __('Edit the file “:name”').replace(':name', path) : __('Edit a file');
        case 'read': return path ? __('Read the file “:name”').replace(':name', path) : __('Read one of its files');
        case 'glob':
        case 'grep': return __('Search its working files');
        case 'web_fetch': {
            let host = '';
            try { host = new URL(args.url).hostname.replace(/^www\./, ''); } catch { /* adresse illisible */ }
            return host ? __('Read the page :site').replace(':site', host) : __('Read a web page');
        }
        case 'web_search': return args.query ? __('Search the web for “:query”').replace(':query', args.query) : __('Search the web');
        default: return null;
    }
}

// Les réglages d'une génération se lisent dans la langue de la personne, pas par leur clé
// (« model », « params · aspect ratio », « title » s'affichaient, recette 26/09).
const KEY_LABELS = {
    model: () => __('Model'), prompt: () => __('Description'), title: () => __('Title'), text: () => __('Text'),
    aspect_ratio: () => __('Format'), duration: () => __('Duration'), resolution: () => __('Resolution'),
    negative_prompt: () => __('To avoid'), style: () => __('Style'), preset: () => __('Preset'),
    frames: () => __('Starting images'), images: () => __('Reference images'), take_ids: () => __('Clips'),
    music_length_ms: () => __('Duration'), instrumental: () => __('Instrumental'), size: () => __('Format'),
};
// Une valeur se lit comme on la dit : 30 s plutôt que 30000 ms, oui plutôt que true.
const readableValue = (key, value) => {
    if (typeof value === 'boolean') return value ? __('Yes') : __('No');
    if (String(key).endsWith('_ms') && Number.isFinite(Number(value))) return __(':count s').replace(':count', Math.round(Number(value) / 1000));
    if (key === 'duration' && /^\d+(\.\d+)?$/.test(String(value))) return __(':count s').replace(':count', value);
    // « portrait_16_9 » se dit 9:16 ; « square_hd », 1:1.
    const shape = String(value).match(/^(portrait|landscape)_(\d+)_(\d+)$/);
    if (shape) return shape[1] === 'portrait' ? `${shape[3]}:${shape[2]}` : `${shape[2]}:${shape[3]}`;
    if (/^square(_hd)?$/.test(String(value))) return '1:1';
    return String(value);
};
// Des identifiants de prises : leur nombre dit ce qu'il faut, pas leurs numéros.
const COUNTED_KEYS = new Set(['frames', 'images', 'take_ids', 'start_image_id']);

export function readableKey(key) {
    return KEY_LABELS[key]?.() || String(key).replaceAll('_', ' ');
}

// Ce qui sert à la machine et ne dit rien à la personne qui autorise.
const TECHNICAL_KEYS = new Set(['key', 'parent_key', 'voice_id', 'brief_override', 'media', 'output_format', 'rendering_speed', 'enable_safety_checker', 'sync_mode', 'num_images', 'seed']);
// Un conteneur dont le nom n'apporte rien : ses champs se lisent directement.
const TRANSPARENT_KEYS = new Set(['blueprint', 'params', 'cinema']);
const SOURCE_KEYS = { source_index: 'target', file_source_index: 'file' };

/**
 * Ce que la personne peut changer avant d'autoriser (27/09) : les textes, nombres et oui/non
 * de la demande, pas le modèle, les images ni les prises (listes et identifiants). Une durée
 * en millisecondes se modifie en secondes.
 */
const NOT_EDITABLE = new Set(['model', 'style', 'preset', 'cinema', 'size', 'output_format', 'rendering_speed']);
export function editableFields(args = {}) {
    const rows = [];
    const walk = (value, path) => {
        for (const [key, entry] of Object.entries(value || {})) {
            if (TECHNICAL_KEYS.has(key) || COUNTED_KEYS.has(key) || NOT_EDITABLE.has(key) || entry === null || Array.isArray(entry)) continue;
            if (typeof entry === 'object') { walk(entry, [...path, key]); continue; }
            const scale = key.endsWith('_ms') && typeof entry === 'number' ? 1000 : 1;
            rows.push({
                id: [...path, key].join('.'), path: [...path, key], label: readableKey(key), scale,
                type: typeof entry === 'boolean' ? 'boolean' : typeof entry === 'number' ? 'number' : String(entry).length > 60 ? 'long' : 'text',
                value: typeof entry === 'number' ? entry / scale : entry,
            });
        }
    };
    walk(args, []);
    return rows;
}

/** Les champs modifiés, remis dans la forme de la demande (le serveur ne garde que les champs existants). */
export function editsFrom(fields = []) {
    const edits = {};
    for (const field of fields) {
        let node = edits;
        field.path.slice(0, -1).forEach(key => { node = (node[key] ||= {}); });
        node[field.path.at(-1)] = field.type === 'number' ? Number(field.value) * field.scale : field.value;
    }
    return edits;
}

export function operationFields(operation) {
    const rows = [];
    const context = operation.context || {};

    const walk = (value, path, key = null) => {
        if (key !== null && TECHNICAL_KEYS.has(key)) {
            return;
        }

        // « source index 0 » devient le nom de ce qui sera modifié, quand le
        // serveur l'a joint au contexte de l'accord.
        if (path === readableKey(key ?? '') && key in SOURCE_KEYS) {
            const label = context[`${key}_label`];
            if (label) {
                rows.push({ key: __(SOURCE_KEYS[key]), value: String(label) });
                return;
            }
        }

        if (value === null || value === undefined || value === '') {
            return;
        }

        if (key !== null && COUNTED_KEYS.has(key)) {
            const count = Array.isArray(value) ? value.length : 1;
            if (count) rows.push({ key: path, value: String(count) });
            return;
        }

        if (Array.isArray(value)) {
            if (value.every(entry => entry === null || typeof entry !== 'object')) {
                rows.push({ key: path, value: value.filter(entry => entry !== null).join(', ') });
                return;
            }

            value.forEach((entry, index) => walk(entry, `${path} ${index + 1}`));
            return;
        }

        if (typeof value === 'object') {
            Object.entries(value).forEach(([key, entry]) => {
                if (!path && TRANSPARENT_KEYS.has(key)) {
                    walk(entry, '', key);
                    return;
                }
                walk(entry, path ? `${path} · ${readableKey(key)}` : readableKey(key), key);
            });
            return;
        }

        rows.push({ key: path, value: readableValue(key, value) });
    };

    walk(operation.arguments || {}, '');

    return rows.map((row, index) => ({ ...row, id: `${row.key}-${index}` }));
}
