'use strict';

import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';
import { composeStyledPrompt } from './studio-prompt.js';

/**
 * Les styles du Studio, partagés par Image et Vidéo.
 *
 * Un style est un complément de rendu (« lumière dorée sur la lagune… »)
 * ajouté à l'invite au moment de générer, avec une vignette et un nom court
 * affiché en #mot-clé. Trois origines : fournis par Avatawork, créés par
 * l'utilisateur (privés), partagés avec l'équipe. Même logique que PromptKit,
 * mais depuis le panneau de création, en un clic.
 *
 * Les bindings sont étalés dans les données Alpine des Studios (pastille
 * Style du composer, modale « styles ») ; le Studio appelle
 * styledPrompt(prompt) à l'envoi.
 */

/** Les styles proposés dans le menu de la pastille Style du composer. */
const QUICK_LIMIT = 6;

export { composeStyledPrompt };

function normalizeTitle(value) {
    return (value || '')
        .trim()
        .toLowerCase()
        .replace(/^#+/, '')
        .replace(/\s+/g, '-')
        .replace(/[^\p{L}\p{N}_-]/gu, '');
}

function emptyForm() {
    return {
        open: false,
        title: '',
        template: '',
        scope: 'user',
        file: null,
        preview: null,
        busy: false,
    };
}

export function studioStylesBindings() {
    return {
        styles: {
            loaded: false,
            loading: false,
            enabled: true,
            canCreate: true,
            canShare: true,
            system: [],
            mine: [],
            workspace: [],
        },
        style: null,
        stylesFilter: 'all',
        stylesQuery: '',
        styleForm: emptyForm(),

        async fetchStyles(force = false) {
            if (this.styles.loading || (this.styles.loaded && !force)) {
                return;
            }

            this.styles.loading = true;

            try {
                const response = await api.get('/styles');
                const payload = await response.json();

                this.styles.enabled = payload.enabled !== false;
                this.styles.canCreate = !!payload.can_create;
                this.styles.canShare = !!payload.can_share;
                this.styles.system = payload.system || [];
                this.styles.mine = payload.mine || [];
                this.styles.workspace = payload.workspace || [];
                this.styles.loaded = true;
            } catch (error) {
                this.styles.enabled = false;
            } finally {
                this.styles.loading = false;
            }
        },

        stylesEnabled() {
            return this.styles.enabled;
        },

        /** Les miens d'abord, puis l'équipe, puis Avatawork. */
        allStyles() {
            return [...this.styles.mine, ...this.styles.workspace, ...this.styles.system];
        },

        /** Le menu de la pastille : le style actif en tête, puis les premiers. */
        quickStyles() {
            const list = this.allStyles();
            const active = this.style ? list.find(s => s.id === this.style.id) || this.style : null;
            const rest = list.filter(s => !active || s.id !== active.id);

            return (active ? [active, ...rest] : rest).slice(0, QUICK_LIMIT);
        },

        filteredStyles() {
            const query = normalizeTitle(this.stylesQuery);
            const bucket = {
                all: this.allStyles(),
                system: this.styles.system,
                mine: this.styles.mine,
                workspace: this.styles.workspace,
            }[this.stylesFilter] || this.allStyles();

            if (!query) {
                return bucket;
            }

            return bucket.filter(s => normalizeTitle(s.title).includes(query)
                || (s.description || '').toLowerCase().includes(query));
        },

        styleLabel(style) {
            return `#${style?.title || ''}`;
        },

        /** Sans vignette, une tuile de couleur plutôt qu'un carré vide. */
        styleTileStyle(style) {
            const color = style?.color || '#6b7280';

            return `background: linear-gradient(135deg, ${color}, color-mix(in oklab, ${color} 55%, black))`;
        },

        isStyleActive(style) {
            return !!this.style && this.style.id === style?.id;
        },

        applyStyle(style) {
            this.style = style;
        },

        toggleStyle(style) {
            this.style = this.isStyleActive(style) ? null : style;
        },

        clearStyle() {
            this.style = null;
        },

        styledPrompt(prompt) {
            return composeStyledPrompt(prompt, this.style);
        },

        /** name : la modale des styles, préfixée quand le Studio vit dans le chat. */
        openStyles(name = 'styles') {
            this.fetchStyles();
            window.modal?.open(name);
        },

        chooseStyle(style) {
            this.applyStyle(style);
            window.modal?.close();
        },

        canEditStyle(style) {
            if (!style || style.scope === 'system') {
                return false;
            }

            if (style.user?.id && style.user.id === this.$store.user?.id) {
                return true;
            }

            return style.scope === 'workspace'
                && style.workspace?.id === this.$store.workspace?.id
                && this.$store.workspace?.owner?.id === this.$store.user?.id;
        },

        async toggleStyleScope(style) {
            const scope = style.scope === 'workspace' ? 'user' : 'workspace';

            try {
                const response = await api.patch(`/styles/${style.id}`, { scope });
                const updated = await response.json();

                this.styles.mine = this.styles.mine.filter(s => s.id !== style.id);
                this.styles.workspace = this.styles.workspace.filter(s => s.id !== style.id);
                this.styles.mine.unshift(updated);

                if (this.isStyleActive(style)) {
                    this.style = updated;
                }

                toast.success(scope === 'workspace'
                    ? __('Style shared with the team.')
                    : __('Style is private again.'));
            } catch (error) {
                toast.error(__('Couldn’t change the style’s visibility.'));
            }
        },

        async deleteStyle(style) {
            try {
                await api.delete(`/styles/${style.id}`);

                this.styles.mine = this.styles.mine.filter(s => s.id !== style.id);
                this.styles.workspace = this.styles.workspace.filter(s => s.id !== style.id);

                if (this.isStyleActive(style)) {
                    this.style = null;
                }

                toast.success(__('Style deleted.'));
            } catch (error) {
                toast.error(__('Couldn’t delete the style.'));
            }
        },

        openStyleForm() {
            this.styleForm = { ...emptyForm(), open: true };
        },

        closeStyleForm() {
            if (this.styleForm.preview) {
                URL.revokeObjectURL(this.styleForm.preview);
            }

            this.styleForm = emptyForm();
        },

        pickStyleFile(event) {
            const file = event.target.files?.[0] || null;

            if (this.styleForm.preview) {
                URL.revokeObjectURL(this.styleForm.preview);
            }

            this.styleForm.file = file;
            this.styleForm.preview = file ? URL.createObjectURL(file) : null;
        },

        async submitStyle() {
            const form = this.styleForm;

            if (form.busy || !form.file || !form.title.trim() || !form.template.trim()) {
                return;
            }

            form.busy = true;

            const body = new FormData();
            body.append('title', form.title);
            body.append('template', form.template);
            body.append('scope', form.scope);
            body.append('file', form.file);

            try {
                const response = await api.post('/styles', body);
                const style = await response.json();

                this.styles.mine.unshift(style);
                this.closeStyleForm();
                this.chooseStyle(style);
                toast.success(__('Style :name created and applied.', { ':name': this.styleLabel(style) }));
            } catch (error) {
                form.busy = false;
            }
        },
    };
}
