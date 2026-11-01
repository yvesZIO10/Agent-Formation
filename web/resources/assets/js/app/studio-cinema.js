'use strict';

/**
 * Le mode cinéma du Studio Vidéo (exigence 6).
 *
 * Rien de technique : chaque choix est un détail visuel ajouté à l'invite
 * envoyée au modèle, exactement comme un style (studio-styles.js). Quatre
 * réglages de caméra (caméra, objectif, focale, ouverture) et quatre
 * préréglages par thème (plan, pellicule, look, lumière). « Standard » ne dit
 * rien au modèle ; seuls les écarts à la valeur par défaut s'écrivent.
 *
 * Le catalogue est volontairement court et lisible : une ligne par choix,
 * le libellé français et la phrase anglaise que suit le modèle.
 */

import {
    HARMONIES,
    MAX_COLOR_PALETTES,
    MAX_PALETTE_COLORS,
    extractPalette,
    harmonyColors,
    hexToHsv,
    hsvToHex,
    hsvToWheel,
    isHex,
    palettePrompt,
    paletteId,
    randomPalette,
    readableOn,
    sampleColor,
    wheelToHs,
} from './studio-palette.js';
import catalogue from '../../../../config/studio/cinema.json';
import { __ } from '../base/translate';

/**
 * Les vignettes des choix : img/cinema/<groupe>/<valeur>.webp (auto pour le
 * défaut de la lumière), générées une fois (Nano Banana Pro) puis servies par
 * Vite. Un choix sans vignette garde son icône.
 */
const IMAGES = import.meta.glob('../../img/cinema/*/*.webp', {
    eager: true,
    import: 'default',
    query: '?url',
});

// Le catalogue est partagé avec le serveur (config/studio/cinema.json), qui compose
// la même invite pour les Agents : une seule table, un seul résultat.
export const CINEMA_GROUPS = catalogue.groups;

CINEMA_GROUPS.forEach(group => group.options.forEach(o => {
    o.image = IMAGES[`../../img/cinema/${group.key}/${o.value || 'auto'}.webp`] || null;
}));

/**
 * Les onglets du panneau caméra (façon Higgsfield) : chaque onglet regroupe
 * les colonnes de réglages qui vont ensemble. Setup pour l'optique,
 * Mouvement pour la caméra et le cadre, Look pour la pellicule et la lumière.
 */
export const CINEMA_TABS = [
    { key: 'setup', get label() { return __('Setup'); }, icon: 'ti-settings', groups: ['lens', 'focal', 'aperture'] },
    { key: 'movement', get label() { return __('Camera'); }, icon: 'ti-arrows-move', groups: ['camera', 'shot'] },
    { key: 'look', get label() { return __('Look'); }, icon: 'ti-movie', groups: ['stock', 'look'] },
    // Palette et Lumière : une grille de vignettes, comme leurs modaux chez Higgsfield.
    { key: 'palette', get label() { return __('Palette'); }, icon: 'ti-color-swatch', groups: ['palette'], grid: true },
    { key: 'light', get label() { return __('Lighting'); }, icon: 'ti-bulb', groups: ['light'], grid: true },
];

const DEFAULTS = { camera: 'standard', lens: 'standard', focal: 'standard', aperture: 'standard', shot: '', stock: '', look: '', light: '', palette: '' };

/** Une palette de l'utilisateur se choisit sous la forme « custom:<id> ». */
const CUSTOM = 'custom:';

function option(group, value, choices = {}) {
    // Ses couleurs voyagent avec le choix (paletteName, paletteColors) : elles
    // ne sont pas dans le catalogue.
    if (group.key === 'palette' && String(value ?? '').startsWith(CUSTOM)) {
        const colors = choices.paletteColors || [];

        return { value, label: choices.paletteName || 'Palette', prompt: palettePrompt(colors), colors };
    }

    return group.options.find(o => o.value === (value ?? DEFAULTS[group.key])) || group.options[0];
}

/** Les phrases à ajouter, dans l'ordre des groupes, sans les « Standard ». */
export function cinemaFragments(choices = {}) {
    return CINEMA_GROUPS
        .map(group => option(group, choices[group.key], choices).prompt)
        .filter(Boolean);
}

/** L'invite envoyée : la consigne, puis « Cinematic: … » si un choix a été fait. */
export function composeCinemaPrompt(prompt, choices, enabled = true) {
    const base = (prompt || '').trim();
    const fragments = enabled ? cinemaFragments(choices) : [];

    if (fragments.length === 0) {
        return base || null;
    }

    const suffix = `Cinematic: ${fragments.join(', ')}.`;

    return base ? `${base.replace(/[.\s]+$/, '')}. ${suffix}` : suffix;
}

/**
 * L'inverse de composeCinemaPrompt : sépare la consigne de la phrase
 * « Cinematic: … » et retrouve les choix qui l'ont écrite. Les fragments
 * suivent l'ordre du catalogue, séparés par « , » : on les consomme un à un,
 * le plus long d'abord (« extreme close-up » avant « close-up »). Si la
 * phrase ne se relit pas entièrement, ce n'est pas la nôtre : null.
 *
 * @returns {{base: string, choices: Object}|null}
 */
export function parseCinemaPrompt(prompt) {
    const match = /(?:^|\.\s+)Cinematic: ([\s\S]*)\.$/.exec(String(prompt || '').trim());
    if (!match) {
        return null;
    }

    let rest = match[1];
    const choices = {};
    const take = fragment => {
        if (rest === fragment || rest.startsWith(fragment + ', ')) {
            rest = rest.slice(fragment.length).replace(/^, /, '');
            return true;
        }
        return false;
    };

    for (const group of CINEMA_GROUPS) {
        if (group.key === 'palette') {
            const custom = /^colour palette limited to ((?:#[0-9A-F]{6}(?:, )?)+)/i.exec(rest);
            if (custom) {
                const colors = custom[1].split(', ').map(c => c.trim()).filter(Boolean);
                if (take(palettePrompt(colors))) {
                    Object.assign(choices, { palette: CUSTOM, paletteColors: colors });
                    continue;
                }
            }
        }

        const found = group.options
            .slice(1)
            .filter(o => o.prompt)
            .sort((a, b) => b.prompt.length - a.prompt.length)
            .find(o => take(o.prompt));

        if (found) {
            choices[group.key] = found.value;
        }
    }

    if (rest !== '' || Object.keys(choices).length === 0) {
        return null;
    }

    return { base: String(prompt).trim().slice(0, match.index).trim(), choices };
}

/** « Standard · 50 mm · f/4 » : les réglages de caméra, lisibles d'un coup d'œil. */
export function cinemaSummary(choices = {}) {
    return CINEMA_GROUPS
        .filter(group => group.summary)
        .map(group => option(group, choices[group.key]).label)
        .join(' · ');
}

/**
 * L'image que l'éditeur de palette échantillonne, réduite à 320 px : hors
 * d'Alpine, pour que des milliers de pixels ne deviennent pas réactifs.
 */
let sampler = null;

const clamp01 = n => Math.min(1, Math.max(0, n));

/** La position d'un pointeur dans un élément, en fractions de sa taille. */
function pointIn(event, el) {
    const r = el.getBoundingClientRect();

    return { x: clamp01((event.clientX - r.left) / r.width), y: clamp01((event.clientY - r.top) / r.height) };
}

/**
 * @param {{get: Function, put: Function}|null} api Pour relire et enregistrer les palettes du compte.
 * @param {Array} palettes Les palettes du compte, reçues avec la page.
 */
export function cinemaBindings(api = null, palettes = []) {
    return {
        cinema: { on: false, ...DEFAULTS },
        cinemaDrag: null,
        cinemaDragged: false,

        /** Les palettes de l'utilisateur (préférences du compte). */
        cinemaPalettes: [...palettes],

        /** L'éditeur ouvert (« Nouvelle palette » ou une palette à modifier), sinon null. */
        paletteEditor: null,
        paletteHarmonies: HARMONIES,

        cinemaGroups() {
            return CINEMA_GROUPS;
        },

        /** Les quatre colonnes du détail : caméra, objectif, focale, ouverture. */
        cinemaCameraGroups() {
            return CINEMA_GROUPS.filter(g => g.summary || g.key === 'lens');
        },

        /** Les préréglages par thème : plan, pellicule, look, lumière. */
        cinemaPresetGroups() {
            return CINEMA_GROUPS.filter(g => !g.summary && g.key !== 'lens');
        },

        /** Les onglets du panneau caméra : Setup, Mouvement, Look. */
        cinemaTabs() {
            return CINEMA_TABS;
        },

        /** Palette et Lumière se choisissent en grille, pas en tambour. */
        cinemaTabGrid(tab) {
            return !!CINEMA_TABS.find(t => t.key === tab)?.grid;
        },

        /** Les colonnes de réglages d'un onglet du panneau. */
        cinemaTabGroups(tab) {
            const keys = (CINEMA_TABS.find(t => t.key === tab) || CINEMA_TABS[0]).groups;

            return CINEMA_GROUPS.filter(g => keys.includes(g.key));
        },

        /** Un onglet porte-t-il un écart au défaut (pastille verte) ? */
        cinemaTabTouched(tab) {
            return this.cinemaTabGroups(tab).some(g => (this.cinema[g.key] ?? DEFAULTS[g.key]) !== DEFAULTS[g.key]);
        },

        /** Choisie ou non : la pastille active d'une colonne. */
        cinemaIsActive(group, value) {
            return (this.cinema[group.key] ?? DEFAULTS[group.key]) === value;
        },

        cinemaSelect(group, value) {
            this.cinema[group.key] = value;

            if (group.key === 'palette' && String(value).startsWith(CUSTOM)) {
                const palette = this.cinemaPalettes.find(p => CUSTOM + p.id === value);
                this.cinema.paletteName = palette?.name || 'Palette';
                this.cinema.paletteColors = [...(palette?.colors || [])];
            }
        },

        /** Le cran du tambour d'une colonne : l'indice du choix actif. */
        cinemaIndex(group) {
            return group.options.indexOf(option(group, this.cinema[group.key]));
        },

        /** Début d'un glissement sur le tambour : on note d'où part le doigt. */
        cinemaDragStart(group, event) {
            this.cinemaDrag = { key: group.key, y: event.clientY, dy: 0, id: event.pointerId };
            this.cinemaDragged = false;
        },

        /**
         * Le tambour suit le doigt. Passé 4 px, le pointeur est capturé (le
         * geste continue hors de la colonne) et le clic final est avalé.
         */
        cinemaDragMove(group, event) {
            const drag = this.cinemaDrag;

            if (!drag || drag.key !== group.key) {
                return;
            }

            drag.dy = event.clientY - drag.y;

            if (Math.abs(drag.dy) > 4 && !this.cinemaDragged) {
                this.cinemaDragged = true;
                event.currentTarget?.setPointerCapture?.(drag.id);
            }
        },

        /** Le décalage en px de la piste pendant un glissement, sinon null. */
        cinemaDragOffset(group) {
            return this.cinemaDrag?.key === group.key && this.cinemaDragged ? this.cinemaDrag.dy : null;
        },

        /** Au relâchement, le tambour se cale sur le cran le plus proche. */
        cinemaDragEnd(group, slot) {
            const drag = this.cinemaDrag;
            this.cinemaDrag = null;

            if (!drag || drag.key !== group.key || !slot) {
                return;
            }

            const last = group.options.length - 1;
            const target = Math.min(last, Math.max(0, this.cinemaIndex(group) - Math.round(drag.dy / slot)));

            this.cinema[group.key] = group.options[target].value;
        },

        /** Monter ou descendre d'un cran dans une colonne ; s'arrête aux bords. */
        cinemaStep(group, delta) {
            const next = group.options[this.cinemaIndex(group) + delta];

            if (next) {
                this.cinema[group.key] = next.value;
            }
        },

        /** Les réglages retenus, dans l'ordre du panneau : la liste de la boîte de saisie. */
        cinemaChoices() {
            return CINEMA_GROUPS
                .filter(group => (this.cinema[group.key] ?? DEFAULTS[group.key]) !== DEFAULTS[group.key])
                .map(group => ({ group, option: option(group, this.cinema[group.key], this.cinema) }));
        },

        cinemaTouched() {
            return Object.keys(DEFAULTS).some(key => (this.cinema[key] ?? DEFAULTS[key]) !== DEFAULTS[key]);
        },

        cinemaSummary() {
            return cinemaSummary(this.cinema);
        },

        /** Combien de préréglages par thème sont choisis, pour la pastille. */
        cinemaPresetCount() {
            return CINEMA_GROUPS.filter(g => !g.summary && this.cinema[g.key]).length;
        },

        cinemaReset() {
            Object.assign(this.cinema, DEFAULTS);
        },

        /**
         * Le mode n'a de sens que si l'invite atteint le modèle : pas pour un
         * modèle qui n'en prend pas (lip sync, upscale…), ni pour un modèle
         * verrouillé qui refuse le texte libre.
         */
        cinemaAvailable() {
            if (this.activeModelConfig?.()?.prompt === false) {
                return false;
            }

            return !this.isTemplateLocked?.() || !!this.allowsExtraPrompt?.();
        },

        cinemaPrompt(prompt) {
            return composeCinemaPrompt(prompt, this.cinema, this.cinema.on && this.cinemaAvailable());
        },

        /**
         * Remix : rend la consigne sans la phrase cinéma et remet les réglages
         * qui l'avaient écrite, pour qu'elle ne parte pas deux fois. Un prompt
         * sans phrase cinéma revient tel quel.
         */
        cinemaRestoreFromPrompt(prompt) {
            const parsed = parseCinemaPrompt(prompt);
            if (!parsed) {
                return prompt;
            }

            const { paletteColors, ...choices } = parsed.choices;
            Object.assign(this.cinema, DEFAULTS, choices, { on: true });

            if (paletteColors) {
                // La palette de l'utilisateur si elle existe encore, sinon ses
                // couleurs seules : l'invite reste la même.
                const same = this.cinemaPalettes.find(p => p.colors.join() === paletteColors.join());
                this.cinema.palette = CUSTOM + (same?.id || 'remix');
                this.cinema.paletteName = same?.name || 'Palette';
                this.cinema.paletteColors = paletteColors;
            }

            return parsed.base;
        },

        // ---- Palettes de l'utilisateur

        /** La grille : Auto, puis les palettes de l'utilisateur, puis le catalogue. */
        cinemaGridOptions(group) {
            if (group.key !== 'palette') {
                return group.options;
            }

            const mine = this.cinemaPalettes.map(p => ({ value: CUSTOM + p.id, label: p.name, colors: p.colors, custom: p }));

            return [group.options[0], ...mine, ...group.options.slice(1)];
        },

        /** Le nombre de palettes atteint le plafond du serveur. */
        cinemaPalettesFull() {
            return this.cinemaPalettes.length >= MAX_COLOR_PALETTES;
        },

        /**
         * Enregistre une modification de la liste. Le serveur remplace la liste
         * entière : on la relit juste avant, pour ne pas écraser une palette
         * créée depuis un autre onglet ou appareil. `errorHandler: false` : une
         * erreur s'affiche dans l'éditeur au lieu de fermer le modal.
         *
         * @param {(list: Array) => Array} change
         */
        async cinemaSavePalettes(change) {
            const quiet = { errorHandler: false };
            const current = await api.get('/account', {}, quiet)
                .then(response => response.json())
                .then(user => user?.preferences?.color_palettes || []);

            const response = await api.put('/account', { preferences: { color_palettes: change(current) } }, quiet);
            const user = await response.json();

            this.cinemaPalettes = user?.preferences?.color_palettes || [];

            return this.cinemaPalettes;
        },

        /** Le message d'une erreur d'enregistrement : celui du serveur s'il en donne un. */
        cinemaPaletteErrorMessage(error, fallback) {
            if (error?.limit) {
                return __('You already have :count palettes: delete one to create another.', { ':count': MAX_COLOR_PALETTES });
            }

            return (error?.response && error.message) || fallback;
        },

        // ---- Éditeur de palette

        cinemaPaletteNew() {
            this.cinemaPaletteOpen({ id: null, name: '', colors: [], mode: 'image' });
        },

        cinemaPaletteEdit(palette) {
            this.cinemaPaletteOpen({ id: palette.id, name: palette.name, colors: [...palette.colors], mode: 'wheel' });
        },

        cinemaPaletteOpen({ id, name, colors, mode }) {
            this.cinemaPaletteReleaseImage();
            this.paletteEditor = { id, name, colors, points: [], active: 0, mode, harmony: 'custom', image: null, saving: false, error: null };
        },

        cinemaPaletteClose() {
            this.cinemaPaletteReleaseImage();
            this.paletteEditor = null;
        },

        cinemaPaletteReleaseImage() {
            if (this.paletteEditor?.image) {
                URL.revokeObjectURL(this.paletteEditor.image);
            }

            sampler = null;
        },

        /** « Depuis une image » : l'image choisie donne ses 5 couleurs dominantes. */
        async cinemaPaletteImage(file) {
            const editor = this.paletteEditor;
            if (!editor || !file?.type?.startsWith('image/')) {
                return;
            }

            const url = URL.createObjectURL(file);
            const image = new Image();
            image.src = url;

            try {
                await image.decode();
            } catch {
                URL.revokeObjectURL(url);
                editor.error = __('This image can’t be read.');
                return;
            }

            const scale = Math.min(1, 320 / Math.max(image.naturalWidth, image.naturalHeight));
            const canvas = document.createElement('canvas');
            canvas.width = Math.max(1, Math.round(image.naturalWidth * scale));
            canvas.height = Math.max(1, Math.round(image.naturalHeight * scale));
            const context = canvas.getContext('2d', { willReadFrequently: true });
            context.drawImage(image, 0, 0, canvas.width, canvas.height);

            this.cinemaPaletteReleaseImage();
            sampler = { data: context.getImageData(0, 0, canvas.width, canvas.height).data, w: canvas.width, h: canvas.height };
            editor.image = url;
            editor.error = null;
            this.cinemaPaletteExtract();
        },

        cinemaPaletteExtract() {
            const editor = this.paletteEditor;
            if (!editor || !sampler) {
                return;
            }

            const found = extractPalette(sampler.data, sampler.w, sampler.h, 5);
            editor.colors = found.map(c => c.hex);
            editor.points = found.map(({ x, y }) => ({ x, y }));
            editor.active = 0;
            editor.harmony = 'custom';
        },

        cinemaPaletteClearImage() {
            this.cinemaPaletteReleaseImage();

            if (this.paletteEditor) {
                this.paletteEditor.image = null;
                this.paletteEditor.points = [];
            }
        },

        /**
         * Déplacer une pipette (sur l'image) ou une poignée (sur la roue).
         * Un appui sur la surface elle-même y amène la couleur active.
         */
        cinemaPaletteDrag(event, surface, index) {
            const editor = this.paletteEditor;
            if (!editor || !surface) {
                return;
            }

            if (editor.colors.length === 0) {
                editor.colors.push('#808080');
                index = 0;
            }

            editor.active = index;
            const apply = e => {
                const point = pointIn(e, surface);
                editor.mode === 'image' ? this.cinemaPalettePick(index, point) : this.cinemaWheelMove(index, point);
            };
            const stop = () => {
                window.removeEventListener('pointermove', apply);
                window.removeEventListener('pointerup', stop);
                window.removeEventListener('pointercancel', stop);
            };

            apply(event);
            window.addEventListener('pointermove', apply);
            window.addEventListener('pointerup', stop);
            window.addEventListener('pointercancel', stop);
        },

        cinemaPalettePick(index, point) {
            if (!sampler) {
                return;
            }

            const editor = this.paletteEditor;
            editor.colors[index] = sampleColor(sampler.data, sampler.w, sampler.h, point.x, point.y);
            editor.points[index] = point;
            editor.harmony = 'custom';
        },

        /** La roue : en harmonie, bouger une poignée fait tourner tout l'ensemble. */
        cinemaWheelMove(index, point) {
            const editor = this.paletteEditor;
            const { h, s } = wheelToHs(point.x, point.y);
            const offsets = HARMONIES.find(item => item.key === editor.harmony)?.offsets;
            const values = editor.colors.map(hex => hexToHsv(hex).v || 1);

            if (offsets) {
                editor.colors = harmonyColors({ h: h - offsets[index], s, v: values[0] }, offsets, values);
            } else {
                editor.colors[index] = hsvToHex({ h, s, v: values[index] });
            }

            editor.points = [];
        },

        cinemaWheelHandles() {
            return (this.paletteEditor?.colors || []).map((hex, i) => ({ i, hex, ...hsvToWheel(hexToHsv(hex)) }));
        },

        /** Une harmonie recompose la palette autour de la couleur principale. */
        cinemaPaletteHarmony(key) {
            const editor = this.paletteEditor;
            const offsets = HARMONIES.find(item => item.key === key)?.offsets;
            editor.harmony = key;

            if (!offsets) {
                return;
            }

            const main = editor.colors[0] ? hexToHsv(editor.colors[0]) : { h: 20, s: 0.6, v: 0.8 };
            editor.colors = harmonyColors({ ...main, s: Math.max(main.s, 0.25), v: Math.max(main.v, 0.3) }, offsets);
            editor.points = [];
            editor.active = 0;
        },

        /** La luminosité de la couleur active (la roue ne donne que teinte et saturation). */
        cinemaPaletteValue(value) {
            const editor = this.paletteEditor;
            const hex = editor?.colors[editor.active];
            if (!hex) {
                return;
            }

            editor.colors[editor.active] = hsvToHex({ ...hexToHsv(hex), v: Number(value) / 100 });
            editor.points[editor.active] = null;
        },

        cinemaPaletteActiveValue() {
            const hex = this.paletteEditor?.colors[this.paletteEditor.active];

            return hex ? Math.round(hexToHsv(hex).v * 100) : 100;
        },

        cinemaPaletteAdd() {
            const editor = this.paletteEditor;
            if (!editor || editor.colors.length >= MAX_PALETTE_COLORS) {
                return;
            }

            const index = editor.colors.length;
            editor.harmony = 'custom';

            if (editor.mode === 'image' && sampler) {
                this.cinemaPalettePick(index, { x: Math.random(), y: Math.random() });
            } else {
                const main = editor.colors[0] ? hexToHsv(editor.colors[0]) : { h: Math.random() * 360, s: 0.6, v: 0.75 };
                editor.colors.push(hsvToHex({
                    h: main.h + (Math.random() - 0.5) * 80,
                    s: main.s,
                    v: Math.min(0.95, Math.max(0.2, main.v + (Math.random() - 0.5) * 0.5)),
                }));
            }

            editor.active = index;
        },

        cinemaPaletteRemove(index) {
            const editor = this.paletteEditor;
            editor.colors.splice(index, 1);
            editor.points.splice(index, 1);
            editor.active = Math.min(editor.active, Math.max(0, editor.colors.length - 1));
            editor.harmony = 'custom';
        },

        cinemaPaletteRandom() {
            const editor = this.paletteEditor;
            editor.colors = randomPalette(editor.harmony);
            editor.points = [];
            editor.active = 0;
        },

        /** Saisie d'un code hexadécimal sur une nuance ; ignorée tant qu'il est incomplet. */
        cinemaPaletteHex(index, value) {
            const hex = '#' + String(value || '').replace(/[^0-9a-f]/gi, '').slice(0, 6);
            if (!isHex(hex)) {
                return;
            }

            this.paletteEditor.colors[index] = hex.toUpperCase();
            this.paletteEditor.points[index] = null;
            this.paletteEditor.harmony = 'custom';
        },

        cinemaPaletteCopy(hex) {
            navigator.clipboard?.writeText(hex).catch(() => {});
        },

        cinemaReadableOn(hex) {
            return readableOn(hex);
        },

        async cinemaPaletteSave() {
            const editor = this.paletteEditor;
            if (!editor || editor.colors.length === 0 || editor.saving) {
                return;
            }

            editor.saving = true;
            editor.error = null;

            const entry = {
                id: editor.id || paletteId(),
                name: editor.name.trim() || `Palette ${this.cinemaPalettes.length + 1}`,
                colors: [...editor.colors],
            };

            // Une palette modifiée garde sa place ; une nouvelle (ou une
            // palette supprimée ailleurs entre-temps) passe en tête, dans la
            // limite du serveur -- au-delà, il effacerait la plus ancienne.
            const change = list => {
                if (list.some(p => p.id === entry.id)) {
                    return list.map(p => (p.id === entry.id ? entry : p));
                }

                if (list.length >= MAX_COLOR_PALETTES) {
                    throw Object.assign(new Error('limit'), { limit: true });
                }

                return [entry, ...list];
            };

            // Réussi seulement si le serveur a gardé la palette : il écarte
            // sans erreur ce qu'il juge mal formé.
            let kept = false;
            try {
                kept = (await this.cinemaSavePalettes(change)).some(p => p.id === entry.id);
            } catch (error) {
                editor.saving = false;
                editor.error = this.cinemaPaletteErrorMessage(error, __('The palette couldn’t be saved.'));
                return;
            }

            if (!kept) {
                editor.saving = false;
                editor.error = __('The palette couldn’t be saved.');
                return;
            }

            this.cinemaSelect(CINEMA_GROUPS.find(g => g.key === 'palette'), CUSTOM + entry.id);
            this.cinemaPaletteClose();
        },

        async cinemaPaletteDelete() {
            const editor = this.paletteEditor;
            if (!editor?.id || editor.saving) {
                return;
            }

            editor.saving = true;

            try {
                await this.cinemaSavePalettes(list => list.filter(p => p.id !== editor.id));
            } catch (error) {
                editor.saving = false;
                editor.error = this.cinemaPaletteErrorMessage(error, __('The palette couldn’t be deleted.'));
                return;
            }

            if (this.cinema.palette === CUSTOM + editor.id) {
                this.cinema.palette = '';
            }

            this.cinemaPaletteClose();
        },
    };
}
