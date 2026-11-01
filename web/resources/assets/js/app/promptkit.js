'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { __ } from '../base/translate';
import { getCategoryList } from './helpers';
import { promptVariables, variablesOf } from './promptkit-variables';

const defaultSettings = () => ({
    language: '',
    tone: '',
    document_title_template: '',
});

const DEFAULT_TEMPLATE_COLOR = '#111827';
const DEFAULT_TEMPLATE_ICON = 'sparkles';
const OUTPUT_TEMPLATE_EXTENSIONS = ['docx', 'xlsx', 'html', 'pptx'];
const PRESET_TEMPLATE_COLORS = [
    '#111827',
    '#1D4ED8',
    '#0F766E',
    '#7C3AED',
    '#BE123C',
    '#EA580C',
    '#65A30D',
    '#0891B2',
];

function normalizeColor(color) {
    return /^#[0-9a-f]{6}$/i.test(color || '')
        ? color
        : DEFAULT_TEMPLATE_COLOR;
}

function normalizeIcon(icon) {
    const value = String(icon || '')
        .trim()
        .replace(/^ti\s+ti-/, '')
        .replace(/^ti-/, '')
        .replace(/^ti\s+/, '')
        .trim();

    return value || DEFAULT_TEMPLATE_ICON;
}

function normalizeDataset(dataset) {
    return Array.isArray(dataset) ? dataset : [];
}

function deriveOutputTemplateTitle(filename = '') {
    const value = String(filename || '').trim();
    if (!value.includes('.')) {
        return value;
    }

    return value.replace(/\.[^.]+$/, '');
}

function readOutputTemplateFormat(filename = '') {
    return String(filename.split('.').pop() || '').toLowerCase();
}

function normalizeOutputTemplate(template = {}) {
    return {
        ...template,
        title: String(template.title || '').trim(),
        format: String(template.format || template.file?.extension || '').toLowerCase(),
        is_default: Boolean(template.is_default),
        file: template.file || null,
    };
}

function normalizeOutputTemplates(items = []) {
    return (Array.isArray(items) ? items : []).map((item) => normalizeOutputTemplate(item));
}

function normalizeSettings(settings = {}) {
    return {
        ...defaultSettings(),
        ...(settings || {}),
    };
}

export function promptKitView() {
    Alpine.data('promptkitTemplates', () => ({
        groups: {
            system: [],
            mine: [],
            workspace: [],
        },
        params: {},
        total: 0,
        all: 0,
        isLoading: false,
        isFiltered: false,
        state: 'initial',
        currentResource: null,
        isDeleting: false,

        init() {
            this.fetchTemplates();

            let timer = null;
            window.addEventListener('lc.filtered', (event) => {
                clearTimeout(timer);
                timer = setTimeout(() => {
                    this.params = event.detail || {};
                    this.fetchTemplates();
                }, 200);
            });
        },

        async fetchTemplates() {
            this.isLoading = true;
            this.state = 'initial';
            this.isFiltered = !!(this.params.query || this.params.category);

            const params = {};
            if (this.params.query) {
                params.query = this.params.query;
            }

            if (this.params.category) {
                params.category = this.params.category;
            }

            if (this.params.sort) {
                params.sort = this.params.sort;
            }

            try {
                const response = await api.get('/promptkit/templates', params);
                const payload = await response.json();

                this.groups = {
                    system: this.normalizeTemplates(payload.system, false),
                    mine: this.normalizeTemplates(payload.mine, true),
                    workspace: this.normalizeTemplates(payload.workspace),
                };

                this.total = this.groups.system.length
                    + this.groups.mine.length
                    + this.groups.workspace.length;
                this.all = this.total;
                this.state = this.total > 0 ? 'loaded' : 'empty';
            } catch (error) {
                this.groups = { system: [], mine: [], workspace: [] };
                this.total = 0;
                this.all = 0;
                this.state = 'error';
            } finally {
                this.isLoading = false;
            }
        },

        canManage(template) {
            if (template?.can_manage !== undefined) {
                return Boolean(template.can_manage);
            }

            if (!template || template.scope === 'system') {
                return false;
            }

            if (template.user?.id === this.$store.user?.id) {
                return true;
            }

            return template.scope === 'workspace'
                && template.workspace?.id === this.$store.workspace?.id
                && this.$store.workspace?.owner?.id === this.$store.user?.id;
        },

        normalizeTemplates(items, canManage = null) {
            return (Array.isArray(items) ? items : [])
                .filter((template) => this.isDisplayableTemplate(template))
                .map((template) => ({
                    ...template,
                    ...(canManage === null ? {} : { can_manage: canManage }),
                }));
        },

        isDisplayableTemplate(template) {
            if (!template || !template.id) {
                return false;
            }

            return String(template.title || '').trim() !== '';
        },

        templates() {
            const items = [
                ...this.groups.system,
                ...this.groups.mine,
                ...this.groups.workspace,
            ];

            if (!this.params.sort) {
                return items;
            }

            const [field, dir = 'asc'] = this.params.sort.split(':');
            if (field !== 'title') {
                return items;
            }

            return items.sort((first, second) => {
                const left = (first.title || '').toLocaleLowerCase();
                const right = (second.title || '').toLocaleLowerCase();

                return dir === 'desc'
                    ? right.localeCompare(left)
                    : left.localeCompare(right);
            });
        },

        scopeLabel(template) {
            if (template.scope === 'workspace') {
                return __('Workspace');
            }

            if (template.scope === 'user') {
                return __('Private');
            }

            return __('System');
        },

        async removeTemplate() {
            if (!this.currentResource || this.isDeleting) {
                return;
            }

            this.isDeleting = true;

            try {
                await api.delete(`/promptkit/templates/${this.currentResource.id}`);

                ['mine', 'workspace', 'system'].forEach((group) => {
                    this.groups[group] = this.groups[group].filter(
                        (item) => item.id !== this.currentResource.id
                    );
                });

                this.total = this.groups.system.length
                    + this.groups.mine.length
                    + this.groups.workspace.length;
                this.all = this.total;
                this.state = this.total > 0 ? 'loaded' : 'empty';

                toast.success(__('PromptKit template has been deleted successfully.'));
                this.currentResource = null;
                window.modal.close();
            } finally {
                this.isDeleting = false;
            }
        },
    }));

    Alpine.data(
        'promptkitTemplate',
        (
            initialTemplate = null,
            availableModels = [],
            workspaceTemplatesEnabled = false,
            unavailableRecommendedModel = null,
            outputTemplateSystemFields = [],
        ) => ({
            ...promptVariables,

            currentTemplate: initialTemplate,
            availableModels,
            workspaceTemplatesEnabled,
            unavailableRecommendedModel,
            outputTemplateSystemFields,
            presetColors: PRESET_TEMPLATE_COLORS,
            categories: [],
            categoriesFetched: false,
            isProcessing: false,
            isPromptAssistProcessing: false,
            hasPromptAssistDraft: false,
            isDeleting: false,
            isOutputTemplateUploading: false,
            currentOutputTemplateActionId: null,
            pendingOutputTemplate: null,
            messages: {
                promptAssistEmptyIdea: __('Describe the idea first, then click the AI button.'),
                promptAssistSuccess: __('Your PromptKit template is ready. Review it and adjust the fields if needed.'),
                promptAssistInvalid: __('The AI helper returned an empty prompt. Try describing the idea more clearly.'),
            },
            resources: [],
            resourceIndex: 0,
            currentResource: null,
            form: {
                title: '',
                description: '',
                template: '',
                status: 1,
                scope: 'user',
                category: '',
                color: '#111827',
                image: DEFAULT_TEMPLATE_ICON,
                default_model: '',
                settings: defaultSettings(),
            },

            init() {
                if (this.currentTemplate) {
                    this.currentTemplate.dataset = normalizeDataset(this.currentTemplate.dataset);
                    this.currentTemplate.output_templates = normalizeOutputTemplates(
                        this.currentTemplate.output_templates
                    );
                }

                this.loadCategories();

                if (this.currentTemplate) {
                    this.syncForm();
                }
            },

            syncForm() {
                this.form = {
                    title: this.currentTemplate.title || '',
                    description: this.currentTemplate.description || '',
                    template: this.currentTemplate.template || '',
                    status: Number(this.currentTemplate.status ?? 1),
                    scope: this.currentTemplate.scope || 'user',
                    category: this.currentTemplate.category?.id || '',
                    color: normalizeColor(this.currentTemplate.color),
                    image: normalizeIcon(this.currentTemplate.image),
                    default_model: this.currentTemplate.default_model || '',
                    settings: normalizeSettings(this.currentTemplate.settings),
                };

                if (
                    this.form.default_model
                    && !this.availableModels.includes(this.form.default_model)
                ) {
                    this.unavailableRecommendedModel = this.form.default_model;
                    this.form.default_model = '';
                }
            },

            outputTemplates() {
                return normalizeOutputTemplates(this.currentTemplate?.output_templates);
            },

            get templateVariables() {
                return variablesOf(this.outputTemplates(), this.outputTemplateSystemFields);
            },

            // What a template file asks for, against what this PromptKit
            // template can actually supply: its own fields plus the ones every
            // export carries.
            expectedOutputFields(template) {
                const inventory = template?.inventory;
                if (!inventory) {
                    return [];
                }

                const inputFields = this.currentTemplate?.input_fields || [];
                const known = new Set([
                    ...inputFields.map((field) => field.name),
                    ...(this.outputTemplateSystemFields || []),
                ]);

                const expected = (inventory.fields || []).map((name) => ({
                    name,
                    covered: known.has(name),
                }));

                Object.entries(inventory.collections || {}).forEach(([collection, columns]) => {
                    const table = inputFields.find(
                        (field) => field.name === collection && field.input === 'table'
                    );
                    const available = (table?.columns || []).map((column) => column.name);

                    (columns || []).forEach((column) => {
                        expected.push({
                            name: `${collection}.${column}`,
                            covered: Boolean(table) && available.includes(column),
                        });
                    });
                });

                return expected;
            },

            uncoveredOutputFields(template) {
                return this.expectedOutputFields(template).filter((field) => !field.covered);
            },

            // A repeated section needs a table field of the same name to feed
            // it; a conditional one only needs its field to exist.
            expectedOutputSections(template) {
                const inputFields = this.currentTemplate?.input_fields || [];
                const system = this.outputTemplateSystemFields || [];

                return (template?.inventory?.blocks || []).map((block) => {
                    const field = inputFields.find((item) => item.name === block.name);

                    return {
                        label: `${block.directive}:${block.name}`,
                        covered: block.directive === 'each'
                            ? Boolean(field) && field.input === 'table'
                            : Boolean(field) || system.includes(block.name),
                    };
                });
            },

            async refreshOutputTemplates() {
                if (!this.currentTemplate?.id) {
                    return;
                }

                const response = await api.get(
                    `/promptkit/templates/${this.currentTemplate.id}/output-templates`
                );

                this.currentTemplate.output_templates = normalizeOutputTemplates(
                    response.data?.data
                );
            },

            async loadCategories() {
                try {
                    this.categories = await getCategoryList('promptkit') || [];
                } catch (error) {
                    this.categories = [];
                } finally {
                    this.categoriesFetched = true;
                }
            },

            buildPayload() {
                return {
                    title: this.form.title,
                    description: this.form.description || null,
                    template: this.form.template,
                    status: this.form.status ? 1 : 0,
                    scope: this.form.scope,
                    category: this.form.category || null,
                    color: normalizeColor(this.form.color),
                    image: normalizeIcon(this.form.image),
                    default_model: this.form.default_model || null,
                    settings: {
                        ...normalizeSettings(this.form.settings),
                    },
                };
            },

            selectColor(color) {
                this.form.color = normalizeColor(color);
            },

            validateColor() {
                this.form.color = normalizeColor(this.form.color);
            },

            async assistPrompt(payload = null, options = {}) {
                if (this.isPromptAssistProcessing) {
                    return;
                }

                const requestPayload = payload || {
                    idea: String(this.form.template || '').trim(),
                };

                // The AI writes the fields the output templates will be filled from.
                requestPayload.guided_context = {
                    ...(requestPayload.guided_context || {}),
                    ...this.variablesContext(),
                };

                if (String(requestPayload.idea || '').trim().length < 5) {
                    toast.error(this.messages.promptAssistEmptyIdea);
                    return;
                }

                this.isPromptAssistProcessing = true;

                try {
                    const response = await api.post(
                        '/promptkit/templates/compose-prompt',
                        requestPayload
                    );

                    const prompt = String(response?.data?.prompt || '').trim();

                    if (!prompt) {
                        toast.error(this.messages.promptAssistInvalid);
                        return;
                    }

                    this.form.template = prompt;
                    const suggestedTitle = String(response?.data?.suggested_title || '').trim();
                    const suggestedDescription = String(response?.data?.suggested_description || '').trim();

                    if (!String(this.form.title || '').trim() && suggestedTitle) {
                        this.form.title = suggestedTitle;
                    }

                    if (!String(this.form.description || '').trim() && suggestedDescription) {
                        this.form.description = suggestedDescription;
                    }

                    this.hasPromptAssistDraft = true;
                    toast.success(this.messages.promptAssistSuccess);

                    this.$nextTick(() => {
                        const field = this.$refs.template;
                        if (!field) {
                            return;
                        }

                        field.focus();
                        const end = field.value.length;
                        field.setSelectionRange(end, end);
                    });
                } catch (error) {
                    // The API helper already displays a toast on failure.
                } finally {
                    this.isPromptAssistProcessing = false;
                }
            },

            async submit() {
                if (this.isProcessing) {
                    return;
                }

                this.isProcessing = true;
                const previousTemplate = this.currentTemplate
                    ? {
                        ...this.currentTemplate,
                        dataset: normalizeDataset(this.currentTemplate.dataset),
                        output_templates: normalizeOutputTemplates(this.currentTemplate.output_templates),
                    }
                    : null;

                try {
                    if (this.currentTemplate) {
                        const response = await api.patch(
                            `/promptkit/templates/${this.currentTemplate.id}`,
                            this.buildPayload()
                        );
                        this.currentTemplate = {
                            ...(response.data || {}),
                            dataset: normalizeDataset(
                                response.data?.dataset ?? previousTemplate?.dataset
                            ),
                            output_templates: normalizeOutputTemplates(
                                response.data?.output_templates
                                    ?? previousTemplate?.output_templates
                            ),
                        };
                        this.syncForm();
                        toast.success(__('PromptKit template has been updated successfully.'));
                    } else {
                        const response = await api.post(
                            '/promptkit/templates',
                            this.buildPayload()
                        );
                        this.currentTemplate = {
                            ...(response.data || {}),
                            dataset: normalizeDataset(response.data?.dataset),
                            output_templates: normalizeOutputTemplates(response.data?.output_templates),
                        };
                        this.syncForm();

                        const url = new URL(window.location.href);
                        url.pathname = `/app/presets/${this.currentTemplate.id}/edit`;
                        url.search = '';
                        window.history.pushState({}, '', url);

                        toast.success(__('PromptKit template has been created successfully!'));
                    }

                    if (this.resources.length > 0) {
                        this.processNextPendingResource();
                    }
                } catch (error) {
                    // The API helper already displays a toast on failure.
                } finally {
                    this.isProcessing = false;
                }
            },

            pushFiles(files) {
                for (let i = 0; i < files.length; i++) {
                    const file = files[i];
                    if (
                        !this.resources.some(
                            (resource) => resource.type === 'file' && resource.name === file.name
                        )
                    ) {
                        this.resources.push({
                            type: 'file',
                            blob: file,
                            name: file.name,
                            extension: file.name.split('.').pop(),
                            size: file.size,
                            status: 'pending',
                            error: null,
                            id: this.resourceIndex++,
                        });
                    }
                }

                this.processNextPendingResource();
            },

            processNextPendingResource() {
                if (!this.currentTemplate) {
                    return;
                }

                const pendingFile = this.resources.find(
                    (resource) => resource.type === 'file' && resource.status === 'pending'
                );
                const uploadingFile = this.resources.some(
                    (resource) => resource.type === 'file' && resource.status === 'uploading'
                );

                if (pendingFile && !uploadingFile) {
                    this.uploadResource(pendingFile);
                    return;
                }

                if (!pendingFile && !uploadingFile) {
                    const pendingPage = this.resources.find(
                        (resource) => resource.type === 'page' && resource.status === 'pending'
                    );
                    const uploadingPage = this.resources.some(
                        (resource) => resource.type === 'page' && resource.status === 'uploading'
                    );

                    if (pendingPage && !uploadingPage) {
                        this.uploadResource(pendingPage);
                    }
                }
            },

            async uploadResource(resource) {
                resource.status = 'uploading';

                try {
                    let response;
                    if (resource.type === 'file') {
                        const data = new FormData();
                        data.append('file', resource.blob);
                        response = await api.post(
                            `/promptkit/templates/${this.currentTemplate.id}/files`,
                            data
                        );
                    } else {
                        response = await api.post(
                            `/promptkit/templates/${this.currentTemplate.id}/pages`,
                            { url: resource.url }
                        );
                    }

                    this.currentTemplate.dataset = this.currentTemplate.dataset || [];
                    this.currentTemplate.dataset.push(response.data);
                    this.currentTemplate.dataset = normalizeDataset(this.currentTemplate.dataset);
                    this.removeQueuedResource(resource);
                } catch (error) {
                    resource.status = 'error';
                    resource.error = error.message;
                } finally {
                    this.processNextPendingResource();
                }
            },

            removeQueuedResource(resource) {
                this.resources = this.resources.filter((item) => item !== resource);
            },

            async uploadOutputTemplateFiles(files) {
                if (!this.currentTemplate?.id || this.isOutputTemplateUploading) {
                    return;
                }

                const items = Array.from(files || []);
                if (items.length === 0) {
                    return;
                }

                this.isOutputTemplateUploading = true;
                const failures = [];
                let outputTemplates = this.outputTemplates();

                try {
                    for (const file of items) {
                        const format = readOutputTemplateFormat(file.name);
                        if (!OUTPUT_TEMPLATE_EXTENSIONS.includes(format)) {
                            failures.push(file.name);
                            continue;
                        }

                        const data = new FormData();
                        data.append('file', file);
                        data.append('title', deriveOutputTemplateTitle(file.name));
                        data.append('is_default', outputTemplates.length === 0 ? '1' : '0');

                        try {
                            await api.post(
                                `/promptkit/templates/${this.currentTemplate.id}/output-templates`,
                                data
                            );

                            if (outputTemplates.length === 0) {
                                outputTemplates = [{ id: '__default__' }];
                            }
                        } catch (error) {
                            failures.push(file.name);
                        }
                    }

                    await this.refreshOutputTemplates();

                    if (failures.length > 0) {
                        toast.error(
                            __('Unable to upload: :files')
                                .replace(':files', failures.join(', '))
                        );
                    } else {
                        toast.success(__('PromptKit output templates have been added successfully.'));
                    }
                } finally {
                    this.isOutputTemplateUploading = false;
                }
            },

            async setPersistedOutputTemplateDefault(template) {
                if (!this.currentTemplate?.id || !template?.id || this.currentOutputTemplateActionId) {
                    return;
                }

                this.currentOutputTemplateActionId = template.id;

                try {
                    await api.put(
                        `/promptkit/templates/${this.currentTemplate.id}/output-templates/${template.id}/default`
                    );
                    await this.refreshOutputTemplates();
                    toast.success(__('The default PromptKit output template has been updated successfully.'));
                } finally {
                    this.currentOutputTemplateActionId = null;
                }
            },

            async removePersistedOutputTemplate(template) {
                if (!this.currentTemplate?.id || !template?.id || this.currentOutputTemplateActionId) {
                    return;
                }

                this.currentOutputTemplateActionId = template.id;

                try {
                    await api.delete(
                        `/promptkit/templates/${this.currentTemplate.id}/output-templates/${template.id}`
                    );
                    await this.refreshOutputTemplates();
                    this.pendingOutputTemplate = null;
                    window.modal.close();
                    toast.success(__('PromptKit output template has been deleted successfully.'));
                } finally {
                    this.currentOutputTemplateActionId = null;
                }
            },

            addPage(url) {
                if (!url) {
                    return;
                }

                if (!this.resources.some((resource) => resource.type === 'page' && resource.url === url)) {
                    this.resources.push({
                        type: 'page',
                        url,
                        status: 'pending',
                        error: null,
                        id: this.resourceIndex++,
                    });
                }

                this.$refs.url.value = '';
                window.modal.close();
                this.processNextPendingResource();
            },

            async deleteResource() {
                if (!this.currentResource) {
                    return;
                }

                this.isDeleting = true;

                try {
                    await api.delete(
                        `/promptkit/templates/${this.currentTemplate.id}/data-units/${this.currentResource.id}`
                    );

                    this.currentTemplate.dataset = (this.currentTemplate.dataset || []).filter(
                        (unit) => unit.id !== this.currentResource.id
                    );

                    toast.success(__('Knowledge source has been deleted successfully.'));
                    this.currentResource = null;
                    window.modal.close();
                } catch (error) {
                    // The API helper already displays a toast on failure.
                } finally {
                    this.isDeleting = false;
                }
            },

            async removeTemplate() {
                if (!this.currentTemplate || this.isDeleting) {
                    return;
                }

                this.isDeleting = true;

                try {
                    await api.delete(`/promptkit/templates/${this.currentTemplate.id}`);
                    toast.defer(__('PromptKit template has been deleted successfully.'));
                    window.location.href = '/app/presets';
                } catch (error) {
                    // The API helper already displays a toast on failure.
                } finally {
                    this.isDeleting = false;
                }
            },

        })
    );

}
