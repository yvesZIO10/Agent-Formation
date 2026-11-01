'use strict';

import '../../css/citation.css';
import Alpine from 'alpinejs';
import api from './api';
import * as state from './state.js';
import { EventSourceParserStream } from 'eventsource-parser/stream';
import { pins } from '../base/pin';
import { __ } from '../base/translate';
import { agentModeLabel, agentModes, PLAN_MODE } from './agent-modes.js';
import { workspaceKnowledgePresentation, microsoftConnectionReturnNotice } from './workspace-knowledge.js';
import { toast } from '../base/toast';
import { bindCitationCardPositioning } from './citations';
import { storeHandoff, takeHandoff } from './chat-handoff';
import { TOOLS, prettifyToolName } from './tool-labels';
import { friendlyError } from './missions.js';
import { libraryAttachmentsMethods, libraryAttachmentsState } from './library-attachments.js';
import { modelPicker } from './model-picker.js';
import { cinemaWheelView } from './cinema-wheel.js';
import { selectionText } from '../base/selection';
import { ItemState } from './item-state';
import {
    appendReasoningToFormData,
    conversationPath,
    createIdempotencyKey,
    isTemporaryConversation as conversationIsTemporary,
    mergeById,
    mergeConversationState,
    normalizeFinishPayload,
    pageCursor,
    recordedAudioFileSpec,
    selectMediaRecorderMimeType,
    upsertToolPart,
} from './chat-utils';

/**
 * Tools the user resolves rather than the server -- the turn parks on one of
 * these until a card is answered. Kept beside the mirror of it in PHP,
 * InteractiveToolInterface.
 */
const INTERACTIVE_TOOLS = ['ask_questions', 'pick_voice'];
/**
 * Connector tools (5.1), named by the server with this prefix (ToolKey in
 * PHP). Any of them can be waiting on the user's approval. mcp__ (two
 * underscores) named the tools of our former MCP module (removed, k06): past
 * conversations still show them, but none is waiting on anyone.
 */
const isConnectorTool = (name) => typeof name === 'string' && name.startsWith('mcp_') && !name.startsWith('mcp__');
/**
 * A Composio action left at « ask » waits on the same card (k07). Those
 * that run without asking always come back with a result, so a pending
 * composio__ call at the end of a turn is one waiting for the person.
 */
const isComposioTool = (name) => typeof name === 'string' && name.startsWith('composio__');
const isApprovalTool = (name) => isConnectorTool(name) || isComposioTool(name);
const isInteractiveTool = (name) => INTERACTIVE_TOOLS.includes(name) || isApprovalTool(name);

/** Streamed tool parts are `tool_call`, stored ones `tool`: both are tools. */
const isToolPart = part => part?.type === 'tool' || part?.type === 'tool_call';

const EXTENSION_MIME_MAP = {
    '.pdf': 'application/pdf',
    '.json': 'application/json',
    '.doc': 'application/msword',
    '.docx': 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    '.odt': 'application/vnd.oasis.opendocument.text',
    '.xml': 'application/xml',
    '.yml': 'application/x-yaml',
    '.yaml': 'application/x-yaml',
    '.csv': 'text/csv',
};

function getFileExtension(file) {
    const name = file.name || '';
    const parts = name.split('.');

    return parts.length > 1 ? parts.pop().toLowerCase() : '';
}

function isHeicFile(file) {
    const extension = getFileExtension(file);

    return ['heic', 'heif'].includes(extension)
        || file.type === 'image/heic'
        || file.type === 'image/heif';
}

function buildFileAccept(fileTypes) {
    const parts = [];

    if (fileTypes.some(type => type.startsWith('image/'))) {
        parts.push('image/*');
    }

    for (const type of fileTypes) {
        if (type.startsWith('image/')) {
            continue;
        }

        parts.push(type.startsWith('.') ? (EXTENSION_MIME_MAP[type] || type) : type);
    }

    return [...new Set(parts)].join(',');
}

function matchesMimeType(fileType, allowedType) {
    if (!allowedType) {
        return false;
    }

    return allowedType.endsWith('/*')
        ? fileType.startsWith(allowedType.slice(0, -1))
        : fileType === allowedType;
}

function isFileTypeAllowed(file, fileTypes) {
    if (!file || fileTypes.length === 0) {
        return false;
    }

    if (isHeicFile(file) && fileTypes.some(type => type.startsWith('image/'))) {
        return true;
    }

    const fileType = file.type || '';
    const extension = getFileExtension(file);

    for (const allowedType of fileTypes) {
        if (allowedType.startsWith('.')) {
            if (extension && `.${extension}` === allowedType.toLowerCase()) {
                return true;
            }

            continue;
        }

        if (fileType && matchesMimeType(fileType, allowedType)) {
            return true;
        }

        if (!fileType && allowedType.startsWith('image/')) {
            const imageMimeTypes = {
                jpeg: 'image/jpeg',
                jpg: 'image/jpeg',
                png: 'image/png',
                webp: 'image/webp',
                gif: 'image/gif',
            };

            if (imageMimeTypes[extension] === allowedType) {
                return true;
            }
        }
    }

    return false;
}

function needsImageNormalization(file) {
    return isHeicFile(file);
}

function normalizeImageFile(file) {
    return new Promise((resolve, reject) => {
        const image = new Image();
        const url = URL.createObjectURL(file);

        image.onload = () => {
            const canvas = document.createElement('canvas');
            canvas.width = image.naturalWidth;
            canvas.height = image.naturalHeight;
            canvas.getContext('2d').drawImage(image, 0, 0);
            URL.revokeObjectURL(url);

            canvas.toBlob((blob) => {
                if (!blob) {
                    reject(new Error('Failed to convert image'));
                    return;
                }

                const baseName = file.name.replace(/\.[^.]+$/, '') || 'image';
                resolve(new File(
                    [blob],
                    `${baseName}.jpg`,
                    { type: 'image/jpeg', lastModified: file.lastModified }
                ));
            }, 'image/jpeg', 0.92);
        };

        image.onerror = () => {
            URL.revokeObjectURL(url);
            reject(new Error('Failed to load image'));
        };

        image.src = url;
    });
}

function generateSummary(text) {
    text = text.trim();
    const match = text.match(/^(.+?[.!?])(?:\s|$)/s);
    if (match && match[1].length <= 100) {
        return match[1];
    }
    if (text.length <= 100) {
        return text;
    }
    let truncated = text.substring(0, 97);
    const lastSpace = truncated.lastIndexOf(' ');
    if (lastSpace > 80) {
        truncated = truncated.substring(0, lastSpace);
    }
    return truncated + '...';
}

function generateReasoningSummary(text) {
    text = String(text || '').trim();
    if (!text) return '';

    const emphasizedTitle = text.match(/^\s*(?:\*\*|__)(.+?)(?:\*\*|__)(?=\s|$)/s);
    if (emphasizedTitle) {
        return generateSummary(reasoningPlainText(emphasizedTitle[1]));
    }

    return generateSummary(reasoningPlainText(text));
}

function reasoningPlainText(markdown) {
    return String(markdown || '')
        .replace(/!\[([^\]]*)\]\([^)]*\)/g, '$1')
        .replace(/\[([^\]]+)\]\([^)]*\)/g, '$1')
        .replace(/^\s{0,3}(?:#{1,6}|>|[-+*]\s|\d+[.)]\s)\s*/gm, '')
        .replace(/```|\*\*|__|~~|`/g, '')
        .replace(/<[^>]*>/g, '')
        .replace(/\s+/g, ' ')
        .trim();
}

// Mirrors UploadPolicy::CHAT_MAX_BYTES / CHAT_MAX_TOTAL_BYTES: over these
// the server answers 413 with a non-JSON body the client cannot explain.
const CHAT_MAX_FILE_BYTES = 25 * 1024 * 1024;
const CHAT_MAX_TOTAL_BYTES = 50 * 1024 * 1024;

const CHAT_SESSION_CACHE_TTL = 5 * 60 * 1000;
let assistantSessionCache = null;

export function chat() {
    bindCitationCardPositioning();
    cinemaWheelView();

    Alpine.data('chat', (
        model,
        services = [],
        assistant = null,
        conversation = null,
        types = [],
        thinkingLabel = 'Thinking...',
        processingLabel = 'Processing...',
        options = {},
        currentUser = null,
    ) => ({
        // V5's model selection: findModel, applyModel, rememberModel, the
        // grid's search and sort. Spread first so this component's own
        // togglePin (models and assistants) wins.
        ...modelPicker,

        adapters: [],
        adapter: null,

        conversation: null,
        assistant: assistant,
        workFolderId: options.workFolderId || null,

        /**
         * Les Agents de l'administration ouverts à cet espace : le chat peut
         * les mobiliser, et la personne peut en choisir un elle-même.
         */
        agents: [],
        selectedAgentId: null,

        async loadAgents() {
            try { this.agents = (await api.get('/missions/catalogue')).data.agents || []; }
            catch { this.agents = []; }
            this.startAgentHints();
        },


        /**
         * Le texte indicatif d'un chat vide nomme les Agents, lettre à lettre,
         * comme l'accueil d'Atoms (25/09) : on apprend qui fait quoi, et la mention.
         */
        agentHint: '',
        startAgentHints() {
            const lines = this.agents.map(agent => {
                const about = String(agent.description || agent.usage || '').trim().replace(/\.$/, '');
                const line = '@' + agent.name + (about ? ' ' + about.charAt(0).toLocaleLowerCase() + about.slice(1) : '');
                return line.length > 72 ? line.slice(0, 71) + '…' : line;
            });
            if (!lines.length || this._hintTimer) return;
            const still = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
            let line = 0, shown = 0, erasing = false;
            const tick = () => {
                const text = lines[line];
                if (still) { this.agentHint = text; line = (line + 1) % lines.length; this._hintTimer = setTimeout(tick, 4000); return; }
                shown += erasing ? -1 : 1;
                this.agentHint = text.slice(0, shown);
                if (!erasing && shown >= text.length) { erasing = true; this._hintTimer = setTimeout(tick, 2200); return; }
                if (erasing && shown <= 0) { erasing = false; line = (line + 1) % lines.length; }
                this._hintTimer = setTimeout(tick, erasing ? 18 : 42);
            };
            tick();
        },

        selectedAgent() {
            return this.agents.find(agent => agent.id === this.selectedAgentId) || null;
        },

        /** Les réglages d'Agent se montrent dès qu'un Agent peut travailler ici. */
        showsAgentControls() {
            return this.agents.length > 0 && !Alpine.store('privateMode')?.active;
        },

        /** Les modes que l'Agent choisi, ou au moins un Agent, autorise. */
        allowedAgentModes() {
            const pool = this.selectedAgent() ? [this.selectedAgent()] : this.agents;
            const allowed = new Set(pool.flatMap(agent => agent.modes || []));
            return allowed.size === 0 ? null : allowed;
        },

        chooseAgent(id) {
            this.selectedAgentId = id;
            // Le mode choisi doit rester permis par l'Agent retenu.
            const allowed = this.allowedAgentModes();
            if (allowed && !allowed.has(this.agentModeId())) {
                this.agentPlanning = false;
                this.agentMode = this.selectedAgent()?.default_mode || [...allowed][0];
            }
        },

        /**
         * Ce que l'agent pourra faire sans redemander, pour la demande en cours
         * d'écriture. Vide tant que la personne n'a rien changé : c'est alors
         * l'assistant qui décide, et son réglage suit s'il est modifié ailleurs.
         */
        agentMode: null,

        /** Préparer un plan est une décision à part, comme chez Codex. */
        agentPlanning: false,

        agentModeId() {
            if (this.agentPlanning) {
                return PLAN_MODE;
            }

            const chosen = this.agentMode
                || (this.assistant || this.options?.assistant)?.agent?.authorization_mode
                || this.selectedAgent()?.default_mode
                || 'manual';

            return chosen === PLAN_MODE ? 'manual' : chosen;
        },

        toggleAgentPlanning() {
            this.agentPlanning = !this.agentPlanning;
        },

        agentModeLabel() {
            return agentModeLabel(this.agentModeId());
        },

        agentModeHelp() {
            return agentModes().find(mode => mode.id === this.agentModeId())?.help || '';
        },

        /** « @Rap » en fin de saisie propose les Agents, comme chez Atoms (25/09). */
        mentionMatches() {
            if (!this.showsAgentControls()) return [];
            const typed = /(?:^|\s)@([\p{L}\p{N}_-]*)$/u.exec(this.prompt || '');
            if (!typed) return [];
            const query = typed[1].toLocaleLowerCase();
            return this.agents.filter(agent => agent.name.toLocaleLowerCase().includes(query)).slice(0, 6);
        },

        /** La mention choisit l'Agent, comme le menu, et s'efface du texte. */
        pickMention(agent) {
            this.chooseAgent(agent.id);
            this.prompt = (this.prompt || '').replace(/@[\p{L}\p{N}_-]*$/u, '');
            this.$nextTick(() => this.$refs.prompt?.focus());
        },

        /** Le menu Agent du composeur (25/09) : les modes permis, à choisir plutôt qu'à faire défiler. */
        agentModeChoices() {
            const allowed = this.allowedAgentModes();
            return agentModes().filter(mode => !allowed || allowed.has(mode.id));
        },

        chooseAgentMode(id) {
            this.agentPlanning = false;
            this.agentMode = id;
        },

        /**
         * The notches of the mode wheel beside the chosen agent (01/10): what it may do without asking, then
         * « Plan first » when the agent allows it -- turned one notch at a time, as the Studios' Cinéma.
         */
        agentModeWheel() {
            return [...this.agentModeChoices(), ...(this.planningAllowed()
                ? [{ id: PLAN_MODE, label: __('Plan first'), help: __('It prepares a plan and changes nothing.') }] : [])];
        },

        agentModeIndex() {
            const id = this.agentPlanning ? PLAN_MODE : this.agentModeId();
            return Math.max(0, this.agentModeWheel().findIndex(mode => mode.id === id));
        },

        /**
         * An agent's description as the field's hint (01/10): its first clause only, at most one line -- the
         * whole of it ran over two lines of the field and under the text typed.
         */
        shortHint(text) {
            const first = String(text || '').split(/\s[:;—–]\s|\.\s/)[0].trim();
            return first.length > 64 ? `${first.slice(0, 63).trimEnd()}…` : first;
        },

        /** The value the wheel shows, and the one it sets: a mode, or planning first. */
        agentModeValue() {
            return this.agentPlanning ? PLAN_MODE : this.agentModeId();
        },

        setAgentModeValue(id) {
            if (id === PLAN_MODE) { this.agentPlanning = true; return; }
            this.chooseAgentMode(id);
        },

        /** Planifier n'apparaît que si un Agent l'autorise. */
        planningAllowed() {
            const allowed = this.allowedAgentModes();
            return !allowed || allowed.has(PLAN_MODE);
        },

        /**
         * Reprendre un plan déjà rendu : la demande revient dans le composeur,
         * sur le mode habituel de l'assistant, et la personne l'envoie. Rien ne
         * part sans elle.
         */
        /**
         * Approving a plan starts the work at once, by the Agent that planned it
         * (decision of 26/09): the approval is the message.
         */
        approvePlan(thread) {
            if (this.hasActiveGeneration || this.agentWorking) return;
            const agentId = thread?.mission?.agent_id;
            if (agentId && this.agents.some(agent => agent.id === agentId)) this.chooseAgent(agentId);
            this.agentPlanning = false;
            this.agentMode = null;
            this.planDeclined = false;
            this.prompt = __('Plan approved: carry it out as planned.');
            this.$nextTick(() => this.submit());
        },

        /** Declining a plan hands the floor back, with a composer that asks for the other idea. */
        planDeclined: false,

        declinePlan() {
            this.planDeclined = true;
            this.$nextTick(() => this.$refs.prompt?.focus());
        },

        /** Stopping an Agent is confirmed first, in a V5 modal. */
        stoppingThread: null,

        confirmStop(thread) {
            this.stoppingThread = thread;
            window.modal.open(this.modalName('agent-stop'));
        },

        async stopConfirmed() {
            const thread = this.stoppingThread;
            window.modal.close();
            this.stoppingThread = null;
            await thread?.stop();
        },

        acceptPlan(detail) {
            this.agentPlanning = false;
            this.agentMode = null;
            this.prompt = detail?.prompt
                ? `${detail.prompt}\n\n${__('Apply the plan above.')}`
                : __('Apply the plan above.');
            this.$refs.prompt?.focus();
        },

        // The conversation list lives in the shared Recents store (V5), which
        // the sidebar renders. `history` reads and writes it so the pinning,
        // sorting and merging below keep working on the same rows. Hosts that
        // are not the Chat page (editor, floating panel) keep a private list:
        // the store there belongs to another tool.
        localHistory: [],

        get recentsStore() {
            const store = this.$store?.recents;

            return !this.disableHistory && !this.embedded && !this.brainstorm
                && store && store.type === 'conversations'
                ? store
                : null;
        },

        get history() {
            return this.recentsStore ? this.recentsStore.items : this.localHistory;
        },

        set history(items) {
            if (this.recentsStore) {
                this.recentsStore.items = items;
            } else {
                this.localHistory = items;
            }
        },

        get historyLoaded() {
            return this.recentsStore ? this.recentsStore.loaded : true;
        },

        // V5's `config`: media cards read `apps`, the thread reads `tools`,
        // modelPicker.findModel() falls back on `model`.
        config: {
            model,
            apps: options.apps || null,
            tools: TOOLS,
            mediaTypes: options.mediaTypes || [],
            // The connector approval card reads names and icons here.
            connectorTools: options.connectorTools || {},
        },
        tools: TOOLS,
        skippedLabel: options.skippedLabel || __('Skipped'),
        pickedVoiceFallback: options.pickedVoiceFallback || __('Voice chosen'),

        // Le panneau droit, à plusieurs usages comme dans Codex : l'onglet
        // ouvert reste en mémoire quand on ferme, pour rouvrir au même endroit.
        panelTab: 'deliverables',
        panelDeliverables: [],
        /** Les travaux d'Agent de la conversation, pour l'onglet Tâches. */
        panelMissions: [],
        panelDeliverablesFor: null,
        panelAutomations: [],
        panelAutomationsLoaded: false,
        panelBusy: false,
        agentThreadSeen: {},
        historyCursor: null,
        historyLoading: false,
        historyRequest: null,
        loadingConversationId: null,

        assistants: null,
        assistantsCursor: null,
        assistantsLoading: false,
        assistantsLoadFailed: false,
        assistantsRequest: null,

        tree: [],
        map: null,

        files: [],
        maxFiles: 10,
        // Des images de la Bibliothèque jointes par identifiant (library-attachments.js).
        ...libraryAttachmentsState(),
        ...libraryAttachmentsMethods,

        // Le mode Studio : les pastilles du Studio Image ou Vidéo dans le composeur. Leurs
        // réglages partent avec le message ; l'outil du chat ou l'Agent les applique.
        studioMode: null,
        studioServices: {},
        studioLoading: false,

        async setStudioMode(kind) {
            if (!kind || kind === this.studioMode) {
                this.studioMode = null;
                return;
            }

            this.studioLoading = true;
            try {
                if (!this.studioServices[kind]) {
                    // Le composant du Studio n'est pas dans la page du chat : on le charge ici.
                    const [services] = await Promise.all([
                        api.get(`/studio-models/${kind}`).then(response => response.json()).then(list => list.data || []),
                        kind === 'video'
                            ? import('./video.js').then(({ videoView }) => videoView())
                            : import('./imagine.js').then(({ imagineView }) => imagineView()),
                    ]);
                    this.studioServices = { ...this.studioServices, [kind]: services };
                }
                this.studioMode = kind;
            } catch {
                toast.error(__('Studio mode couldn’t open.'));
            } finally {
                this.studioLoading = false;
            }
        },

        /** Les réglages de l'îlot Studio, dans la forme que le serveur relit (StudioBrief). */
        studioBrief() {
            const island = this.studioMode && this.$root.querySelector('[data-studio-island]');
            const studio = island ? Alpine.$data(island) : null;
            if (!studio?.adapter?.model?.key) {
                return null;
            }

            const params = {};
            for (const [key, value] of Object.entries(studio.params || {})) {
                if (value === null || value === undefined || value === '' || (typeof value === 'object' && !Array.isArray(value))) {
                    continue;
                }
                params[key] = value;
            }

            const { on, ...cinema } = studio.cinema || {};

            return {
                kind: this.studioMode,
                model: studio.adapter.model.key,
                params,
                style: studio.style?.title ? `#${studio.style.title}` : '',
                style_template: studio.style?.template || '',
                cinema: this.studioMode === 'video' && on ? cinema : {},
                negative_prompt: studio.negativePrompt || '',
            };
        },
        prompt: null,
        isProcessing: false,
        activeRun: null,
        runCounter: 0,
        parent: null,
        quote: null,
        contentElement: null,
        isDeleting: false,
        query: '',
        workFolders: [],
        workFoldersLoaded: false,
        workFoldersLoading: false,
        workFolderQuery: '',
        workFolder: null,
        workFolderLoading: false,
        memorySaveDraft: null,
        workFolderOutputSaving: false,

        connectorTools: options.connectorTools || {},
        connectorInterfaces: Boolean(options.connectorInterfaces),
        connectorLabels: options.connectorLabels || {},
        attachmentsExpanded: false,
        reasoning: false,

        /**
         * Height of what the layout already pins above the conversation, a
         * workspace notice for instance. The chat header sits under it rather
         * than on it, and lands at the very top when there is nothing.
         */
        pinnedBarOffset: 0,

        options: null,
        generationControllers: [],
        isStoppingGeneration: false,

        recording: null,
        isRecording: false,
        mediaRecorder: null,
        recordingTime: '00:00',
        recordingTimer: null,
        audioChunks: [],
        visualizerBars: Array.from({ length: 3 }, (_, i) => ({
            id: i,
            active: false,
            height: 20 // default height
        })),
        audioContext: null,
        decodingAudioContext: null,
        mediaStream: null,
        audioSource: null,
        analyser: null,
        dataArray: null,
        animationFrame: null,
        previewUrls: new Map(),

        thinkingLabel,
        processingLabel,
        currentUser,
        embedded: Boolean(options.embedded),
        workspaceKnowledge: {
            details: null,
            enabled: Boolean(options.workspaceKnowledgeEnabled),
            status: 'disabled',
            label: '',
            action: null,
            actionLabel: '',
            actionHint: '',
            actionUrl: options.workspaceKnowledgeLinkEndpoint || null,
        },
        workspaceKnowledgeTimer: null,
        workspaceKnowledgeController: null,
        workspaceKnowledgeDestroyed: false,
        // Hosted outside the Chat: post the message for real, then join the
        // conversation where the answer is written.
        handoff: Boolean(options.handoff),
        preserveCurrentUrl: Boolean(options.preserveCurrentUrl),
        disableHistory: Boolean(options.disableHistory),
        // Inside the floating brainstorm panel an answer goes to the host
        // module's field, so that surface swaps the editor's insert/replace
        // pair for a single « use this ». Declared here rather than probed with
        // `typeof` in the template: an identifier missing from the scope throws
        // a ReferenceError that Alpine logs on every single message.
        brainstorm: Boolean(options.brainstorm),
        conversationEndpoint: options.conversationEndpoint || '/ai/conversations',
        historyOpen: false,

        // window.modal.open() resolves a name against the whole document, so two
        // chat instances on one page — the Chat itself plus the floating side
        // panel — would both answer to "attachments" and the first in the DOM
        // would always win. Each instance therefore owns a namespace.
        modalPrefix: options.modalPrefix || '',

        get hasActiveGeneration() {
            return Boolean(this.activeRun)
                || this.isProcessing
                || this.generationControllers.length > 0
                || (this.conversation?.messages || []).some(message => message.isProcessing && !message.agent);
        },

        messageController(message) {
            const thread = Alpine.store('agentThreads')?.threads?.[message?.id];
            return thread && !thread.disposed && thread.conversationId === this.conversation?.id ? thread : null;
        },

        /**
         * Read from the store, not through the messages: when the chat's live
         * answer is swapped for its saved copy, the Agent's thread is unbound
         * for a render, and "no Agent working" flushed the queue while it
         * still worked (recette 26/09). The thread object survives the swap.
         */
        get activeAgentThreads() {
            const bound = (this.conversation?.messages || []).map(message => this.messageController(message));
            const stored = Object.values(Alpine.store('agentThreads')?.threads || {})
                .filter(thread => thread && !thread.disposed && thread.conversationId === this.conversation?.id);
            return [...new Set([...bound, ...stored])].filter(thread => thread?.isRunning() && thread.canSteer());
        },

        /**
         * Only active execution gets an Agent/queue destination in the composer.
         * A paused job still blocks automatic queue delivery until it resolves.
         */
        get agentWorking() {
            return this.activeAgentThreads.some(thread => ['queued', 'running', 'reconciliation'].includes(thread.executionStatus()));
        },

        /** The composer stop control belongs to the chat response, not a separate Agent job. */
        get composerShowsStop() {
            return this.hasActiveGeneration;
        },

        composerRoute: 'chat',
        sendingAgentMessage: false,

        queue: [],
        queuePaused: false,
        queueOpen: true,
        queueDrag: null,
        queueDispatching: false,

        /**
         * La file survit à un rechargement : elle est gardée dans ce navigateur,
         * conversation par conversation (une commodité locale, pas un envoi).
         */
        restoreQueue() {
            const id = this.conversation?.id;
            let stored = [];
            try { stored = id ? JSON.parse(localStorage.getItem('chat-queue:' + id) || '[]') : []; } catch { stored = []; }
            this.queue = Array.isArray(stored) ? stored.filter(item => item && typeof item.text === 'string')
                .map(item => ({ id: item.id || crypto.randomUUID(), text: item.text,
                    ...(item.chatKey ? { chatKey: item.chatKey } : {}),
                    ...(item.agentMissionId && item.commandKey ? {
                        agentMissionId: item.agentMissionId, commandKey: item.commandKey,
                        source: item.source === 'composer' ? 'composer' : 'queue',
                    } : {}),
                })) : [];
            // Revenue d'un rechargement, elle attend un geste : le suivi de l'Agent n'est
            // pas encore relu, et rien ne doit partir pendant qu'il travaille peut-être encore.
            this.queuePaused = this.queue.length > 0;
        },

        saveQueue() {
            const id = this.conversation?.id;
            if (!id) return;
            try {
                if (this.queue.length) localStorage.setItem('chat-queue:' + id, JSON.stringify(this.queue.map(
                    ({ id, text, chatKey, agentMissionId, commandKey, source }) => ({ id, text, chatKey, agentMissionId, commandKey, source }))));
                else localStorage.removeItem('chat-queue:' + id);
            } catch { /* navigation privée : la file reste dans la page */ }
        },

        /**
         * An Agent of this conversation last seen working and not yet seen done.
         * Thread objects come and go when the chat's answer is saved (the old
         * one is destroyed before the new one reads its mission), so the queue
         * trusts what the threads last reported instead (recette 26/09: it sent
         * a message meant for after the work while the Agent still worked).
         */
        get agentMissionUnsettled() {
            return Object.values(this.agentThreadSeen).some(seen => seen.running && seen.conversationId === this.conversation?.id);
        },

        /** Un message en file part seul quand plus rien ne travaille, dans l'ordre. */
        flushQueue() {
            if (this.queueDispatching || this.queuePaused || !this.queue.length || this.activeAgentThreads.length || this.agentMissionUnsettled || this.hasActiveGeneration || this.prompt?.trim()) return;
            // A precision whose HTTP answer was lost still belongs to its
            // original Agent. Never turn it into a fresh chat request on reload.
            if (this.queue[0].agentMissionId) { this.queuePaused = true; return; }
            // A click on "send now" may still be waiting for the server while
            // the Agent finishes. Never let the automatic flush send it too.
            if (this.queue[0].sending) return;
            const item = this.queue[0];
            item.chatKey ||= crypto.randomUUID();
            item.sending = true;
            this.queueDispatching = true;
            this.saveQueue();
            this.prompt = item.text;
            this.queuedChatItemId = item.id;
            this.$nextTick(async () => {
                try { await this.submit(); }
                finally {
                    item.sending = false;
                    this.queueDispatching = false;
                    this.queuedChatItemId = null;
                    if (this.queue.includes(item)) {
                        if (this.prompt === item.text) this.prompt = '';
                        this.queuePaused = true;
                    }
                    this.saveQueue();
                    this.flushQueue();
                }
            });
        },

        /** « Envoyer maintenant » : à l'Agent qui travaille, comme une précision ; sinon au chat. */
        async sendQueuedNow(item) {
            if (this.queueDispatching || item.sending || !this.queue.includes(item)) return;
            const thread = item.agentMissionId
                ? (this.conversation?.messages || []).map(message => this.messageController(message))
                    .find(candidate => candidate?.missionId === item.agentMissionId)
                : (this.agentWorking ? this.activeAgentThreads[0] : null);
            if (!thread) {
                if (item.agentMissionId) {
                    this.queuePaused = true;
                    toast.show(__('Where this detail went must be checked before sending again.'));
                    return;
                }
                this.queue = [item, ...this.queue.filter(row => row !== item)];
                this.queuePaused = false;
                this.flushQueue();
                return;
            }
            this.queueDispatching = true;
            item.sending = true;
            try {
                item.agentMissionId ||= thread.missionId;
                item.commandKey ||= crypto.randomUUID();
                this.saveQueue();
                if (await thread.command('message', { text: item.text }, { idempotencyKey: item.commandKey })) {
                    this.queue = this.queue.filter(row => row !== item);
                    toast.success(__('Sent to the Agent.'));
                } else if (thread.errorCode === 'create_new_mission_for_completed_work') {
                    // The Agent crossed the finish line during the request. A
                    // fresh chat turn is the only truthful destination now.
                    await thread.refresh();
                    item.sending = false;
                    delete item.agentMissionId;
                    delete item.commandKey;
                    if (item.source === 'composer') {
                        if (!this.prompt?.trim()) {
                            this.queue = this.queue.filter(row => row !== item);
                            this.prompt = item.text;
                            this.composerRoute = 'chat';
                            toast.show(__('The Agent has finished. Your message is kept: send it to the chat.'));
                        } else {
                            this.queuePaused = true;
                            toast.show(__('The Agent has finished. Your message stays in the chat’s queue.'));
                        }
                    } else {
                        this.queue = [item, ...this.queue.filter(row => row !== item)];
                        this.queuePaused = false;
                        toast.show(__('The Agent has finished. Your message will be sent in the chat.'));
                    }
                } else {
                    // The request may have reached the server even if its reply
                    // was lost. Keep the text and require a deliberate retry.
                    this.queuePaused = true;
                }
            } finally {
                item.sending = false;
                this.queueDispatching = false;
                this.saveQueue();
                this.flushQueue();
            }
        },

        /** Modifier un message en file : il revient dans le composeur. */
        editQueued(item) {
            if (item.commandKey || item.chatKey) return;
            this.queue = this.queue.filter(row => row !== item);
            this.prompt = item.text;
            this.$nextTick(() => this.$refs.prompt?.focus());
        },

        removeQueued(item) {
            if (item.commandKey || item.chatKey) return;
            this.queue = this.queue.filter(row => row !== item);
        },

        clearQueue() {
            // A sent precision may already be accepted despite a lost reply.
            // Keep its receipt key visible until the original destination resolves.
            this.queue = this.queue.filter(item => item.commandKey || item.chatKey);
        },

        moveQueued(from, to) {
            if (from === null || from === to) return;
            const [item] = this.queue.splice(from, 1);
            this.queue.splice(to, 0, item);
            this.queueDrag = null;
        },

        resumingMessageId: null,

        prepareMessageResume(message) {
            const thread = this.messageController(message);
            if (!thread?.canSteer()) return;
            this.resumingMessageId = message.id;
            this.prompt = thread.resumeInstruction();
            this.$nextTick(() => this.$refs.prompt?.focus());
        },

        messageRequests(message) {
            const thread = this.messageController(message);
            if (!thread) return message.requests || [];
            // Every pending question of the Agent goes in one card, as in Atoms' Goal mode (26/09).
            const questions = thread.pendingQuestions();
            return [
                ...(questions.length ? [{ id: 'questions:' + questions.map(operation => operation.id).join(','), type: 'questions', operations: questions }] : []),
                ...thread.pendingApprovals().map(operation => ({ id: operation.id, type: 'approval', operation })),
            ];
        },

        /**
         * An agent's questions in the shape of an ask_questions tool part, so
         * V5's questions card (cards/questions.twig) renders and pages them.
         * Nothing is preselected, and an answer of one's own is always possible.
         */
        agentQuestionPart(message, operations) {
            const thread = this.messageController(message);

            return {
                params: {
                    questions: operations.flatMap(operation => thread.askedIn(operation)).map(asked => ({
                        id: asked.key,
                        question: asked.question,
                        options: asked.options.map(label => ({ label })),
                        multiple: asked.multiple,
                        allow_other: true,
                    })),
                },
                result: null,
            };
        },

        async respondToMessage(message, request, response) {
            const thread = this.messageController(message);
            if (!thread?.canSteer() || thread.busy) return;
            if (request.type === 'questions') {
                // A skipped question still needs an answer, or the Agent keeps waiting.
                const reply = key => {
                    const answer = (response.answers || []).find(row => row.id === key) || {};
                    return { selected: answer.selected || [],
                        text: answer.other || ((answer.selected || []).length ? '' : __('No preference: use your judgment.')) };
                };
                for (const operation of request.operations) {
                    const [first, ...more] = thread.askedIn(operation).map(asked => reply(asked.key));
                    await thread.answer(operation, first.selected, first.text, more);
                }
            } else if (request.type === 'approval') {
                thread.refusals[request.id] = response.reason || '';
                thread.blanket[request.id] = response.always === true;
                await thread.decide(request.operation, response.approve === true, response.edits || null);
            }
        },

        get canContinueConversation() {
            if (!this.conversation || this.conversation.is_temporary) {
                return true;
            }

            return this.conversation.access?.capabilities?.edit !== false;
        },

        get canShareConversation() {
            return this.conversation?.access?.capabilities?.share !== false;
        },

        get canTrashConversation() {
            return this.conversation?.access?.capabilities?.trash !== false;
        },

        getToolParamDetail(p) {
            if (p.detail) return String(p.detail);
            if (isConnectorTool(p.name)) {
                return null;
            }
            if (p.name === 'generate_document') {
                const details = [];

                if (p.params?.title) {
                    details.push(String(p.params.title).trim());
                }

                if (p.params?.format) {
                    details.push(String(p.params.format).trim().toUpperCase());
                }

                return details.length > 0 ? details.join(' - ') : null;
            }

            const paramKey = this.tools[p.name]?.display_param;
            const val = paramKey && p.params?.[paramKey];
            return val != null ? String(val).trim() : null;
        },

        getToolLabel(p, isProcessing) {
            if (p.label) return String(p.label);
            // An answered Composio approval reads like a connector's: « — declined ».
            if (isConnectorTool(p.name) || (isComposioTool(p.name) && this.getApprovalResult(p))) {
                return this.getConnectorToolLabel(p, isProcessing);
            }
            // A creation for a page that waits for the price to be agreed made nothing yet (e12).
            if (typeof p.result === 'string' && p.result.includes('"needs_approval":true')) {
                return __('Price given, waiting for your go-ahead');
            }
            if (isProcessing && p.result === null) {
                return this.tools[p.name]?.processing_label || prettifyToolName(p.name, true);
            }
            return this.tools[p.name]?.label || prettifyToolName(p.name, false);
        },

        getToolIcon(p) {
            return isConnectorTool(p.name)
                ? 'ti-plug-connected'
                : (this.tools[p.name]?.icon || 'ti-tool');
        },

        isConnectorTool(name) {
            return isConnectorTool(name);
        },

        isApprovalTool(name) {
            return isApprovalTool(name);
        },

        /**
         * "Linear · Search issues" for a connector tool. A tool whose
         * connection has since been removed is no longer in the map, and
         * falls back to a generic name rather than its generated key.
         */
        getConnectorToolName(p) {
            if (isComposioTool(p.name)) {
                return prettifyToolName(p.name, false);
            }

            const tool = this.connectorTools?.[p.name];

            return tool
                ? `${tool.connector} · ${tool.name}`
                : (this.connectorLabels.tool || p.name);
        },

        getConnectorToolLabel(p, isProcessing) {
            const name = this.getConnectorToolName(p);
            const labels = this.connectorLabels;

            if (p.result === null || p.result === undefined) {
                return isProcessing && labels.using ? labels.using.replace(':name', name) : name;
            }

            const result = this.getApprovalResult(p);

            if (result?.approved === false && labels.declined) {
                return labels.declined.replace(':name', name);
            }

            if (result?.error && labels.failed) {
                return labels.failed.replace(':name', name);
            }

            return name;
        },

        /**
         * The id of the connector interface that shows this call's result,
         * if it has one: carried on the fenced result the model read, as
         * view="…", also inside an approved call's answer.
         */
        getConnectorView(p) {
            if (!this.connectorInterfaces || !isConnectorTool(p.name) || typeof p.result !== 'string') {
                return null;
            }

            const text = this.getApprovalResult(p)?.result ?? p.result;
            const match = typeof text === 'string'
                ? text.match(/^<connector_result source="[^"]*" view="([0-9a-f-]{36})">/)
                : null;

            return match ? match[1] : null;
        },

        /**
         * The outcome of an approved or denied connector call, or null for
         * one that ran without asking -- its result is the tool's own text.
         */
        getApprovalResult(p) {
            try {
                const result = JSON.parse(p.result);
                return result && typeof result === 'object' && 'approved' in result ? result : null;
            } catch (e) {
                return null;
            }
        },

        /**
         * A connector's interface writing a message for the user
         * (ui/message). Put in the composer, not sent: the user reads it,
         * finishes it and sends it themselves, so an interface can never
         * speak for them. Refused while a reply is being written or while the
         * user has something of their own in the composer.
         */
        sendFromInterface({ text, resolve, reject }) {
            if (this.hasActiveGeneration) {
                reject('A reply is still being written.');
                return;
            }

            if (this.prompt && this.prompt.trim()) {
                reject('The user is writing a message.');
                return;
            }

            this.prompt = text;
            this.$nextTick(() => this.$refs.prompt?.focus?.());
            resolve();
        },

        /**
         * Whether there is anything to send. Text is the usual case, but an
         * attachment, a recording or a set of Canvas comments is a message in
         * its own right and needs no prompt to go with it.
         */
        get canSend() {
            return !!(this.prompt && this.prompt.trim())
                || this.files.length > 0
                || !!this.recording
                || (this.$store?.canvas?.comments?.length || 0) > 0;
        },

        /**
         * Opens a Canvas document from its card. The contents are fetched here
         * rather than carried in the tool result, which keeps the document out
         * of the history the model re-reads on every turn.
         */
        async openCanvas(card) {
            if (!card?.id) {
                return;
            }

            const store = this.$store?.canvas;

            // Turning Canvas off leaves the cards of past conversations in
            // place; without this the click would do nothing at all.
            if (!store?.isAvailable) {
                toast.error(__('Canvas is not available.'));
                return;
            }

            store.openPending(card.title);

            try {
                // The card is the document as it stood at that turn, so it
                // opens at its own revision rather than at the latest.
                const path = card.version
                    ? `/library/artifacts/${card.id}/versions`
                    : `/library/artifacts/${card.id}`;

                const res = await api.get(path);
                store.open(res.data, card.version);
            } catch (err) {
                store.close();
                toast.error(__('Could not open the document.'));
            }
        },

        /** A text deliverable stays in this chat; older files are imported on first opening. */
        async openAgentCanvas(file) {
            if (!file?.id || !this.$store?.canvas?.isAvailable) return;
            const id = file.canvasArtifactId || file.canvas_artifact_id;
            const version = file.canvasVersion || file.canvas_version;
            if (id) { return this.openCanvas({ id, version, title: file.name || file.path?.split('/').pop() }); }
            const missionId = file.missionId || file.mission_id;
            if (!missionId) return;
            try {
                const response = await api.post(`/missions/${missionId}/artifacts/${file.id}/canvas`, {},
                    { headers: { 'Idempotency-Key': crypto.randomUUID() } });
                file.canvasArtifactId = response.data.id;
                file.canvasVersion = response.data.version;
                file.canvas_artifact_id = response.data.id;
                file.canvas_version = response.data.version;
                await this.openCanvas({ id: response.data.id, version: response.data.version, title: file.name || file.path?.split('/').pop() });
            } catch (err) {
                toast.error(__('Could not open the document.'));
            }
        },

        openAgentMedia(file) {
            this.$store?.canvas?.openMedia(file);
        },

        /* ---- staged Canvas comments -------------------------------------- */

        removeComment(id) {
            this.$store?.canvas?.unstage(id);

            // Unwrap the marks so the passage returns to plain text. A passage
            // that crossed element boundaries is several marks.
            for (const mark of this.commentMarks(id)) {
                mark.replaceWith(...mark.childNodes);
            }
        },

        clearComments() {
            for (const note of [...(this.$store?.canvas?.comments || [])]) {
                this.removeComment(note.id);
            }
        },

        commentMarks(id) {
            return document.querySelectorAll(
                `.canvas-highlight[data-comment-id="${CSS.escape(String(id))}"]`
            );
        },

        /** Ties a row in the stack to its passage in the document. */
        emphasizeComment(id, on) {
            for (const mark of this.commentMarks(id)) {
                mark.classList.toggle('is-active', on);
            }
        },

        revealComment(id) {
            this.commentMarks(id)[0]
                ?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        },

        /**
         * The clarifying-questions (or voice) call the turn is parked on.
         *
         * Derived rather than stored: it follows whichever branch is on
         * screen. Only the last message on the visible branch can be answered.
         */
        get pendingQuestions() {
            if (this.hasActiveGeneration) {
                return null;
            }

            const msg = this.getLastMessage();

            if (!msg || msg.role !== 'assistant' || msg.isProcessing) {
                return null;
            }

            const part = (msg.parts || []).find(
                p => isToolPart(p)
                    && isInteractiveTool(p.name)
                    && !p.result
            );

            return part ? { messageId: msg.id, part } : null;
        },

        isAnswerable(msg) {
            return !!msg && this.pendingQuestions?.messageId === msg.id;
        },

        /** Which card is open, so the message can name what it is waiting on. */
        get pendingPrompt() {
            const name = this.pendingQuestions?.part?.name || null;
            return isApprovalTool(name) ? 'approval' : name;
        },

        /** The voice the user picked, read back from the resolved call. */
        pickedVoiceName(part) {
            try {
                return JSON.parse(part.result)?.name || this.pickedVoiceFallback;
            } catch (e) {
                return this.pickedVoiceFallback;
            }
        },

        /** True when the user closed the card instead of answering it. */
        isDeclined(part) {
            try {
                return JSON.parse(part.result)?.declined === true;
            } catch (e) {
                return false;
            }
        },

        /** Question -> answer rows for an answered call. */
        summarize(part) {
            let result;

            try {
                result = JSON.parse(part.result);
            } catch (e) {
                return [];
            }

            return (result?.answers || []).map(answer => {
                const picked = [...(answer.selected || [])];

                if (answer.other) {
                    picked.push(answer.other);
                }

                return {
                    question: answer.question,
                    answer: picked.length ? picked.join(', ') : this.skippedLabel,
                };
            });
        },

        /**
         * Send the answers back as the pending call's result. Not a new user
         * message: it resumes the parked turn, so it goes out with parent_id
         * pointing at the message that asked, and no content.
         */
        async submitAnswers({ messageId, payload }) {
            if (this.hasActiveGeneration || !this.conversation || !messageId) {
                return;
            }

            const runnableModel = this.resolveRunnableModel(this.adapter?.model?.key);
            if (!runnableModel) {
                return;
            }

            const data = new FormData();
            data.append('model', runnableModel);
            this.rememberModel();
            data.append('parent_id', messageId);
            data.append('answers', JSON.stringify(payload));
            appendReasoningToFormData(data, this.reasoning);

            if (this.assistant?.id) {
                data.append('assistant_id', this.assistant.id);
            }

            this.isProcessing = true;
            this.startActiveRun({
                parentId: messageId,
                addUser: false,
                restorePrompt: false,
            });

            return this.ask(data);
        },

        /**
         * Close a questions card without answering it. The pending call is
         * resolved server-side (a call with no output is invalid history on
         * every provider) but nothing is generated.
         */
        async dismissQuestions({ messageId }) {
            if (this.hasActiveGeneration || !this.conversation || !messageId) {
                return;
            }

            const msg = this.findMessage(messageId);

            try {
                const response = await api.post(
                    `/ai/conversations/${this.conversation.id}/messages/${messageId}/dismiss`
                );

                // Swapping in the resolved parts clears pendingQuestions, which
                // is what brings the composer back.
                if (msg && response.data?.parts) {
                    msg.parts = response.data.parts;
                }

                this.setConversationState(this.conversation, ItemState.UNREAD);
                this.$nextTick(() => this.$refs.prompt?.focus());
            } catch (error) {
                this.error(error);
            }
        },

        /**
         * Mirror the state the server puts on the conversation while a message
         * streams, so the Recents dot tracks it without a refetch.
         */
        setConversationState(conversation, state) {
            if (!conversation || String(conversation.id || '').startsWith('tmp-')) {
                return;
            }

            conversation.state = state;

            const row = (this.history || []).find(item => item.id === conversation.id);

            if (row && row !== conversation) {
                row.state = state;
            }
        },

        /**
         * True for the first turn of a conversation the preset wizard started:
         * a user message nobody typed, whose body is the wizard's answers.
         */
        isPresetSeed(message) {
            return (message?.parts || []).some(part => part.type === 'preset');
        },

        /** A preset conversation whose seed turn was never answered. */
        get canResumePreset() {
            if (this.hasActiveGeneration) {
                return false;
            }

            const last = this.getLastMessage();

            return !!last && last.role === 'user' && this.isPresetSeed(last);
        },

        /** Generate a reply to an existing message (the regenerate path). */
        generateFrom(messageId) {
            if (this.hasActiveGeneration || !messageId) {
                return;
            }

            const runnableModel = this.resolveRunnableModel(this.adapter?.model?.key);
            if (!runnableModel) {
                return;
            }

            const data = new FormData();
            data.append('parent_id', messageId);
            data.append('model', runnableModel);
            this.rememberModel();
            appendReasoningToFormData(data, this.reasoning);

            this.isProcessing = true;
            this.startActiveRun({
                parentId: messageId,
                addUser: false,
                restorePrompt: false,
            });

            return this.ask(data);
        },

        parseToolMarkup(text = '') {
            const calls = [];
            const pattern = /<tool\b([^>]*)>(?:[\s\S]*?<\/tool>)?/gi;
            let match;

            while ((match = pattern.exec(String(text || ''))) !== null) {
                const attrs = match[1] || '';
                const name = this.extractToolMarkupAttribute(attrs, 'name') || '';
                if (!name) continue;

                calls.push({
                    name,
                    params: this.extractToolMarkupParams(attrs),
                });
            }

            return calls;
        },

        stripToolMarkup(text = '') {
            return String(text || '')
                .replace(/<tool\b[^>]*>[\s\S]*?<\/tool>/gi, '')
                .replace(/<tool\b[^>]*>[\s\S]*$/gi, '')
                .replace(/<\/tool>/gi, '');
        },

        extractToolMarkupAttribute(attrs = '', name = '') {
            const escapedName = String(name).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            const doubleQuoted = new RegExp(`\\b${escapedName}="([^"]*)"`, 'i').exec(attrs);
            if (doubleQuoted) return doubleQuoted[1];

            const singleQuoted = new RegExp(`\\b${escapedName}='([^']*)'`, 'i').exec(attrs);
            if (singleQuoted) return singleQuoted[1];

            return null;
        },

        extractToolMarkupParams(attrs = '') {
            const singleQuoted = /\bparams='([\s\S]*)'\s*$/i.exec(attrs);
            const doubleQuoted = /\bparams="([\s\S]*)"\s*$/i.exec(attrs);
            const raw = singleQuoted?.[1] || doubleQuoted?.[1] || '';

            if (!raw.trim()) return {};

            try {
                const textarea = document.createElement('textarea');
                textarea.innerHTML = raw;
                const decoded = textarea.value;
                const parsed = JSON.parse(decoded);
                return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? parsed : {};
            } catch {
                return {};
            }
        },

        ensureToolPart(message, call, result = null) {
            if (!message || !call?.name || message.silent) {
                return null;
            }

            message.parts = message.parts || [];
            const id = call.id || `legacy-${call.name}-${message.parts.length}`;
            const payload = {
                id,
                name: call.name,
                params: call.params || {},
            };

            if (arguments.length >= 3) {
                payload.result = result;
            }

            return upsertToolPart(message.parts, payload).part;
        },

        getGroupSummary(g, isProcessing) {
            if (g.type === 'error') {
                // Failure texts are stored in English and read in the person's language.
                const message = g.part?.message || '';
                return message ? __(message) : __('Error');
            }

            if (g.type === 'sources') {
                return `${__('Sources')} (${g.parts?.length || 0})`;
            }

            if (!g.parts || !g.parts.length) return this.processingLabel;

            if (isProcessing) {
                const last = g.parts[g.parts.length - 1];
                if (!last) return this.processingLabel;
                if (['thinking', 'reasoning'].includes(last.type)) {
                    return this.getReasoningSummary(last);
                }
                if (['tool', 'tool_call'].includes(last.type)) {
                    return this.getToolLabel(last, isProcessing);
                }
                return this.processingLabel;
            }

            const lastReasoning = [...g.parts].reverse().find(p => ['thinking', 'reasoning'].includes(p.type));
            if (lastReasoning) return this.getReasoningSummary(lastReasoning);
            const lastTool = [...g.parts].reverse().find(p => ['tool', 'tool_call'].includes(p.type));
            if (lastTool) return this.getToolLabel(lastTool, isProcessing);
            return this.processingLabel;
        },

        getReasoningSummary(part) {
            const sections = part.sections || [];
            const lastSection = sections[sections.length - 1];
            // Le modèle titre sa réflexion en anglais (« Refining Promo Strategy ») : hors anglais, un
            // libellé neutre plutôt qu'une phrase étrangère en tête de réponse (recette 27/09).
            const text = lastSection?.text || part.text || part.content || '';
            const summary = lastSection?.title ? generateReasoningSummary(lastSection.title) : (text ? generateReasoningSummary(text) : '');
            const english = /^[A-Z][a-z]+ing\b/.test(String(summary || '').replace(/^[*_#\s]+/, ''))
                && !String(document.documentElement.lang || 'en').toLowerCase().startsWith('en');
            return summary && !english ? summary : this.thinkingLabel;
        },

        reasoningContent(part) {
            const sections = Array.isArray(part?.sections) ? part.sections : [];
            const content = sections
                .map(section => [section?.title, section?.text].filter(Boolean).join('\n\n'))
                .filter(Boolean)
                .join('\n\n');

            return content || part?.text || part?.content || '';
        },

        generationPhaseLabel(phase, fallback = null) {
            if (fallback && String(fallback).trim() !== '') {
                return fallback;
            }

            const labels = {
                accepted: __('Message sent.'),
                preparing: __('Preparing the response...'),
                context: __('Reading the context...'),
                model: __('Connecting to the model...'),
                reasoning: this.thinkingLabel,
                tool: __('Checking tools...'),
                writing: __('Writing the response...'),
                finalizing: __('Finalizing...'),
                failed: __('The response couldn’t be generated.'),
            };

            return labels[phase] || this.processingLabel;
        },

        createTemporaryId(type) {
            this.runCounter += 1;
            return `tmp-${type}-${Date.now()}-${this.runCounter}`;
        },

        createOptimisticConversation() {
            const conversation = this.normalizeConversation({
                id: this.createTemporaryId('conversation'),
                object: 'conversation',
                title: null,
                cost: 0,
                meta: {},
                messages: [],
                user: this.currentUser,
                temporary: true,
            });

            this.conversation = conversation;
            this.map = new Map();
            this.generateTree();

            return conversation;
        },

        ensureConversationForRun() {
            if (this.conversation) {
                if (!this.map) {
                    this.map = new Map();
                    (this.conversation.messages || []).forEach(message => {
                        this.map.set(message.id, message);
                    });
                }

                return this.conversation;
            }

            return this.createOptimisticConversation();
        },

        createOptimisticMessage({ role, content = '', parentId = null, quote = null }) {
            const text = String(content || '');

            return {
                object: 'message',
                id: this.createTemporaryId(role),
                role,
                content: text,
                parts: text ? [{ type: 'text', text }] : [],
                quote,
                cost: 0,
                created_at: new Date().toISOString(),
                parent_id: parentId,
                user: role === 'user' ? this.currentUser : null,
                assistant: role === 'assistant' ? this.assistant : null,
                files: [],
                speech: null,
                items: [],
                conversation: this.conversation?.id || null,
                isProcessing: role === 'assistant',
                temporary: true,
                status_label: role === 'assistant'
                    ? this.generationPhaseLabel('preparing')
                    : null,
            };
        },

        addOptimisticMessage(message) {
            const conversation = this.ensureConversationForRun();
            message.conversation = conversation.id;
            conversation.messages.push(message);
            this.map.set(message.id, message);
            return message;
        },

        startActiveRun({
            prompt = '',
            parentId = null,
            quote = null,
            addUser = true,
            restorePrompt = true,
            idempotencyKey = null,
            queuedItemId = null,
        } = {}) {
            const conversation = this.ensureConversationForRun();
            const run = {
                id: this.createTemporaryId('run'),
                idempotencyKey: idempotencyKey || createIdempotencyKey(),
                queuedItemId,
                originalPrompt: String(prompt || ''),
                restorePrompt,
                parentId,
                userTempId: null,
                assistantTempId: null,
                userAccepted: false,
                assistantAccepted: false,
                conversationId: conversation.id,
                phase: 'preparing',
            };

            let assistantParentId = parentId;
            if (addUser) {
                const userMessage = this.addOptimisticMessage(this.createOptimisticMessage({
                    role: 'user',
                    content: prompt,
                    parentId,
                    quote,
                }));
                run.userTempId = userMessage.id;
                assistantParentId = userMessage.id;
            }

            const assistantMessage = this.addOptimisticMessage(this.createOptimisticMessage({
                role: 'assistant',
                parentId: assistantParentId,
            }));
            run.assistantTempId = assistantMessage.id;

            this.activeRun = run;
            this.generateTree(assistantMessage.id);
            this.scrollToBottom();

            return run;
        },

        activeRunMessageIds() {
            if (!this.activeRun) {
                return [];
            }

            return [
                this.activeRun.userTempId,
                this.activeRun.assistantTempId,
            ].filter(Boolean);
        },

        activeRunAssistantMessage() {
            if (!this.activeRun?.assistantTempId && !this.activeRun?.assistantMessageId) {
                return null;
            }

            return this.findMessage(this.activeRun.assistantMessageId || this.activeRun.assistantTempId);
        },

        setActiveRunPhase(phase, label = null) {
            if (!this.activeRun) {
                return;
            }

            this.activeRun.phase = phase;
            const message = this.activeRunAssistantMessage();
            if (message) {
                message.status_label = this.generationPhaseLabel(phase, label);
                message.isProcessing = true;
                message.silent = false;
            }
        },

        applyGenerationPhase(chunk) {
            const phase = chunk?.data?.phase || null;
            if (!phase) {
                return;
            }

            const label = chunk.data.label || null;
            const messageId = chunk.attributes?.message_id || null;
            const message = messageId ? this.findMessage(messageId) : null;

            if (message?.role === 'assistant') {
                message.status_label = this.generationPhaseLabel(phase, label);
                message.isProcessing = true;
                message.silent = false;
            }

            if (this.activeRun) {
                if (phase === 'accepted') {
                    this.activeRun.userAccepted = true;
                    return;
                }

                this.setActiveRunPhase(phase, label);
            }
        },

        markActiveRunWriting(message = null) {
            const target = message || this.activeRunAssistantMessage();
            if (!target) {
                return;
            }

            target.status_label = null;
            target.isProcessing = true;
            target.silent = false;
        },

        stopActiveRun({ failed = false } = {}) {
            const run = this.activeRun;
            if (!run) {
                return;
            }

            const assistantMessage = this.activeRunAssistantMessage();
            if (assistantMessage) {
                assistantMessage.isProcessing = false;
                assistantMessage.call = null;
                assistantMessage.silent = false;

                if (failed && !assistantMessage.content && (!assistantMessage.parts || assistantMessage.parts.length === 0)) {
                    assistantMessage.status_label = this.generationPhaseLabel('failed');
                    assistantMessage.generation_failed = true;
                } else if (!failed) {
                    assistantMessage.status_label = null;
                }
            }

            // Optimistic bubbles the server never acknowledged are dropped:
            // left in place they hid the real thread behind a second root on
            // the next send. The failed assistant bubble is kept only when it
            // has a persisted parent to retry from.
            // A refresh may already have replaced the thread with the server
            // copy; only what is still in the map is ours to remove.
            const keptId = failed && run.userAccepted ? run.assistantTempId : null;
            const orphaned = this.activeRunMessageIds().filter(id => id !== keptId && this.map?.has(id));
            const anchor = this.map?.has(keptId) ? keptId : this.lastPersistedMessageId();
            if (orphaned.length > 0) {
                const conversation = this.findConversation(run.conversationId) || this.conversation;
                if (conversation?.messages) {
                    conversation.messages = conversation.messages.filter(message => !orphaned.includes(message.id));
                }
                orphaned.forEach(id => this.map?.delete(id));
            }

            if (run.restorePrompt && !run.userAccepted && run.originalPrompt && !run.queuedItemId) {
                this.prompt = run.originalPrompt;
            }

            if (run.queuedItemId && run.userAccepted) {
                this.queue = this.queue.filter(item => item.id !== run.queuedItemId);
                this.saveQueue();
            }

            this.activeRun = null;

            if (orphaned.length > 0 && this.map) {
                this.generateTree(anchor);
            }
        },

        normalizeConversation(conversation) {
            if (!conversation) {
                return conversation;
            }

            const messagesLoaded = Array.isArray(conversation.messages);
            conversation.messages = conversation.messages || [];
            conversation.messages_loaded = conversation.messages_loaded ?? messagesLoaded;
            conversation.is_temporary = Boolean(
                conversation.is_temporary || conversation.temporary
            );
            conversation.temporary = conversation.is_temporary;
            conversation.is_pinned = Boolean(conversation.is_pinned);
            conversation.pinned_at = conversation.pinned_at || null;

            return conversation;
        },

        async openConversation(conversation) {
            if (!conversation?.id || this.hasActiveGeneration || this.loadingConversationId) {
                return;
            }

            if (conversation.messages_loaded) {
                this.select(conversation);
                return;
            }

            this.loadingConversationId = conversation.id;
            try {
                const response = await api.get(
                    `/library/conversations/${conversation.id}`,
                    {},
                    { errorHandler: false, cache: 'no-store' }
                );
                const loaded = this.normalizeConversation({
                    ...response.data,
                    messages_loaded: true,
                });
                this.applyConversationUpdate(loaded);
                this.select(loaded);
            } catch (error) {
                console.error('Unable to load conversation.', error);
                toast.error(__('Couldn’t load this conversation.'));
            } finally {
                this.loadingConversationId = null;
            }
        },

        isTemporaryConversation(conversation) {
            return conversationIsTemporary(conversation);
        },

        mergeConversation(target, source) {
            if (!target || !source) {
                return;
            }

            mergeConversationState(
                target,
                this.normalizeConversation({ ...source })
            );
        },

        compareConversations(a, b) {
            const pinnedDelta = Number(Boolean(b?.is_pinned)) - Number(Boolean(a?.is_pinned));
            if (pinnedDelta !== 0) {
                return pinnedDelta;
            }

            const pinnedAtDelta = (b?.pinned_at || 0) - (a?.pinned_at || 0);
            if (pinnedAtDelta !== 0) {
                return pinnedAtDelta;
            }

            const activityDelta = (b?.updated_at || b?.created_at || 0) - (a?.updated_at || a?.created_at || 0);
            if (activityDelta !== 0) {
                return activityDelta;
            }

            return String(b?.id || '').localeCompare(String(a?.id || ''));
        },

        sortHistory() {
            if (!this.history) {
                return;
            }

            this.history.sort((a, b) => this.compareConversations(a, b));
        },

        applyConversationUpdate(source) {
            const incoming = this.normalizeConversation({ ...source });
            if (!this.history) {
                this.history = [];
            }

            let historyConversation = this.history.find(item => item.id === incoming.id);
            if (historyConversation) {
                this.mergeConversation(historyConversation, incoming);
            } else {
                historyConversation = incoming;
                this.history.unshift(historyConversation);
            }

            if (
                this.conversation
                && this.conversation.id === incoming.id
                && this.conversation !== historyConversation
            ) {
                this.mergeConversation(this.conversation, incoming);
            }

            this.sortHistory();

            return historyConversation;
        },

        showScrollButton: false,
        scrollThreshold: 100,

        init() {
            services.forEach(service => {
                service.models.forEach(model => {
                    let adapter = this.buildAdapter(service, model);
                    this.adapters.push(adapter)
                });
            });

            this.sortAdapters();

            this.contentElement = this.$refs.messages || document.getElementById('content');
            // Qui lit en bas reste en bas quand un Agent ajoute une étape ou une création : sa ligne
            // en direct restait sous le pli pendant les longues attentes (recette 27/09). Qui est
            // remonté lire n'est jamais déplacé.
            this._followBottom = true;
            this._onContentScroll = () => {
                const el = this.contentElement;
                if (el) {
                    // Back at the bottom resumes following, far from it stops it; in between
                    // a pause stays a pause, or each small wheel step was pulled back down.
                    const gap = el.scrollHeight - el.scrollTop - el.clientHeight;
                    if (gap < 8) this._followBottom = true;
                    else if (gap >= 120) this._followBottom = false;
                }
                this.updateScrollButton();
            };
            this.contentElement?.addEventListener('scroll', this._onContentScroll, { passive: true });
            // Qui agit dans le fil (menu d'une carte d'accord, champ à modifier) n'est plus suivi : le minuteur
            // redescendait le fil chaque seconde et le clic tombait à côté (recette 27/09). Redescendre en bas le reprend.
            this._pauseFollow = () => { this._followBottom = false; };
            this.contentElement?.addEventListener('pointerdown', this._pauseFollow, { passive: true });
            this.contentElement?.addEventListener('focusin', this._pauseFollow);
            // Going up with a wheel or a trackpad is reading: the thread stops following at the first step.
            this.contentElement?.addEventListener('wheel', event => { if (event.deltaY < 0) this._pauseFollow(); }, { passive: true });
            // A composer hosted on another page (Veille) has no thread there: the page is not
            // a conversation to keep at its bottom, it opened at its foot and could not be scrolled (01/10).
            if (this.contentElement && typeof MutationObserver === 'function' && !this.handoff) {
                let queued = false;
                this._followObserver = new MutationObserver(() => {
                    if (queued || !this._followBottom) return;
                    queued = true;
                    requestAnimationFrame(() => {
                        queued = false;
                        const el = this.contentElement;
                        if (el && this._followBottom && el.scrollHeight > el.clientHeight) el.scrollTop = el.scrollHeight;
                    });
                });
                this._followObserver.observe(this.contentElement, { childList: true, subtree: true, characterData: true });
            }
            this.measurePinnedBarOffset();
            this._onPinnedBarResize = () => this.measurePinnedBarOffset();
            window.addEventListener('resize', this._onPinnedBarResize, { passive: true });
            // Un automatisme écrit dans la conversation sans que la page le sache.
            this._automationTimer = setInterval(() => this.refreshFromAutomation(), 60000);
            this._onVisible = () => { if (!document.hidden) this.refreshFromAutomation(); };
            document.addEventListener('visibilitychange', this._onVisible);

            // The workspace notice above the conversation only appears once its
            // capability answers, well after this runs. Measured then, the
            // actions would keep the height they saw at load and slide under it.
            if (this.contentElement && typeof MutationObserver === 'function') {
                this._pinnedBarObserver = new MutationObserver(
                    () => this.measurePinnedBarOffset()
                );
                this._pinnedBarObserver.observe(this.contentElement, { childList: true });
            }
            // V5's opening order (`?model`, recommendation, last used, the
            // assistant's, the default); a catalogue without that default
            // still opens on something the plan grants.
            if (!this.applyModel(this.findModel())) {
                this.applyModel(this.firstGrantedAdapter()?.model.key);
            }

            // The editor follows the side chat's model for its own actions.
            if (this.embedded) {
                const announce = adapter => adapter && window.dispatchEvent(new CustomEvent('avatawork:embedded-chat-model-selected', {
                    detail: { model: adapter.model.key, adapter },
                }));
                this.$watch('adapter', announce);
                announce(this.adapter);
            }
            if (!this.embedded && !this.brainstorm) {
                this._onAgentThread = event => this.followAgentThread(event.detail || {});
                window.addEventListener('agent-thread-refreshed', this._onAgentThread);
                // Changer de conversation change ce que le panneau montre.
                this.$watch('conversation?.id', () => { if (this.panelOpen()) this.loadPanel(this.panelTab); });
                // The head bar's "…" menu opens the pane through window.sidebar.
                window.addEventListener('sidebar-change', () => { if (this.panelOpen()) this.loadPanel(this.panelTab); });
            }
            this.fetchWorkspaceKnowledgeCapability();
            if (!this.embedded && !this.brainstorm) { this.loadAgents(); }
            // Un Agent lancé depuis la carte d'une réponse : son suivi se rattache à ce message.
            this._onAgentCallBound = event => {
                const message = (this.conversation?.messages || []).find(entry => entry.id === event.detail?.messageId);
                if (message && message.agent?.mission_id !== event.detail.missionId) {
                    message.agent = { state: 'running', mission_id: event.detail.missionId, embedded: true };
                }
            };
            window.addEventListener('agent-call-bound', this._onAgentCallBound);
            // Optional chaining: a workspace with no model at all has no adapter.
            this.$watch('adapter?.model?.key', () => this.fetchWorkspaceKnowledgeCapability());
            // La file part d'elle-même quand l'Agent et le chat ont fini.
            this.$watch(() => [this.agentWorking, this.agentMissionUnsettled, this.hasActiveGeneration, this.queuePaused, this.queue.length].join(), () => this.flushQueue());
            this.$watch(() => JSON.stringify(this.queue), () => this.saveQueue());
            // While an Agent works, the next message waits for it by default (as in Atoms).
            this.$watch(() => this.agentWorking, working => { this.composerRoute = working ? 'queue' : 'chat'; });
            this.$watch('conversation?.id', () => this.restoreQueue());
            if (!this.embedded) {
                const microsoftReturnUrl = new URL(window.location.href);
                const notice = microsoftConnectionReturnNotice(microsoftReturnUrl);
                if (notice) {
                    toast[notice.type](notice.message);
                    microsoftReturnUrl.searchParams.delete('microsoft');
                    microsoftReturnUrl.searchParams.delete('reason');
                    window.history.replaceState({}, '', microsoftReturnUrl.pathname + microsoftReturnUrl.search + microsoftReturnUrl.hash);
                }
            }

            // Read before select(), which rewrites the URL and clears the query.
            const pageParams = new URLSearchParams(window.location.search);
            // ?artifact=<id>: a row in the Artifacts library reopens a document
            // where it was written.
            const artifactId = this.embedded || this.brainstorm ? null : pageParams.get('artifact');
            // ?generate: the preset wizard created the conversation and its
            // first turn server-side and leaves the reply for this page.
            const autostart = !this.embedded && !this.brainstorm && pageParams.has('generate');

            if (conversation) {
                this.select(conversation);
                setTimeout(() => this.scrollToBottom(), 500);

                if (autostart) {
                    const seed = this.getLastMessage();

                    if (seed && seed.role === 'user') {
                        this.$nextTick(() => this.generateFrom(seed.id));
                    }
                }
            }

            if (artifactId) {
                this.openCanvas({ id: artifactId });

                const artifactUrl = new URL(window.location.href);
                artifactUrl.searchParams.delete('artifact');
                window.history.replaceState({}, '', artifactUrl);
            }

            this.$watch('workFolderQuery', () => this.fetchWorkFolders(true));

            if (this.embedded) {
                this._onEditorAskChat = event => this.receiveEditorPrompt(event.detail || {});
                window.addEventListener('editor-ask-chat', this._onEditorAskChat);
            }

            // The floating panel owns the shell, not the thread, so it hands
            // the selected passage over by event rather than reaching into this
            // component's scope.
            if (this.brainstorm) {
                this._onBrainstormSeed = event => this.receiveBrainstormSeed(event.detail || {});
                window.addEventListener('brainstorm-seed', this._onBrainstormSeed);
            } else {
                // The other side of the same exchange: a full-page chat that
                // hosts the panel receives the answer the user chose to keep.
                this._onBrainstormApply = event => this.receiveBrainstormResult(event.detail || {});
                window.addEventListener('brainstorm-apply', this._onBrainstormApply);
            }

            this._onDocumentMouseDown = (e) => {
                if (!this.$refs.quote) return;
                if (this.$refs.quote.contains(e.target)) return;
                this.$refs.quote.classList.add('hidden');
                this.$refs.quote.classList.remove('flex');
            };
            document.addEventListener('mousedown', this._onDocumentMouseDown);

            this._onDocumentMouseUp = (e) => {
                if (!this.$refs.quote) return;
                if (this.$refs.quote.contains(e.target)) return;
                setTimeout(() => this.handleTextSelection(), 0);
            };
            document.addEventListener('mouseup', this._onDocumentMouseUp);

            // Parse query parameters and find the parameter 'q'
            let url = new URL(window.location.href);
            let query = url.searchParams.get('q');
            // A hosted composer pins its own context; the Chat page reads it
            // from the URL.
            let workFolderId = this.workFolderId || url.searchParams.get('work_folder_id');

            if (workFolderId) {
                this.workFolderId = workFolderId;
                this.resolveWorkFolderSelection(workFolderId);
            }

            if (query) {
                this.prompt = query;
                this.submit();

                return;
            }

            // A message composed on another page: restore it whole — prompt,
            // attachments, model and reasoning — then send it from here.
            const ticket = url.searchParams.get('handoff');

            if (ticket) {
                takeHandoff(ticket).then(payload => this.resumeHandoff(payload));
            }

            // Ancien lien de préparation de mission : la demande revient dans
            // le composeur, elle n'est pas envoyée sans relecture.
            const preparation = url.searchParams.get('preparation_id');

            if (preparation) {
                api.get('/missions/preparations/' + encodeURIComponent(preparation))
                    .then(({ data }) => {
                        this.prompt = data.prompt || this.prompt;
                        toast.success(__('Your request is ready. Choose an assistant and send it.'));
                    })
                    .catch(() => toast.error(__('This draft has expired. Please write your request again.')));
            }
        },

        /** The Microsoft link, bringing the reader back to this conversation afterwards. */
        knowledgeLinkHref() {
            const href = this.workspaceKnowledge.actionUrl;
            if (!href) return null;
            return /^\/app\/chat\/[0-9a-f-]{36}$/.test(window.location.pathname)
                ? `${href}?return=${encodeURIComponent(window.location.pathname)}`
                : href;
        },

        async fetchWorkspaceKnowledgeCapability() {
            const endpoint = options.workspaceKnowledgeEndpoint;
            if (this.workspaceKnowledgeDestroyed || !this.workspaceKnowledge.enabled || !endpoint) return;
            clearTimeout(this.workspaceKnowledgeTimer);
            this.workspaceKnowledgeController?.abort();
            const controller = new AbortController();
            this.workspaceKnowledgeController = controller;
            const timeout = setTimeout(() => controller.abort(), 15000);

            try {
                const url = new URL(endpoint, window.location.origin);
                url.searchParams.set('model', this.adapter?.model?.key || '');
                const response = await fetch(url.toString(), { headers: { Accept: 'application/json' }, cache:'no-store', signal:controller.signal });
                if (!response.ok) throw new Error('unavailable');
                const capability = await response.json();
                if (this.workspaceKnowledgeDestroyed || this.workspaceKnowledgeController !== controller) return;
                if (capability?.reason === 'PERSONAL_WORKSPACE_KNOWLEDGE_NOT_AVAILABLE') {
                    this.workspaceKnowledge.enabled = false;
                    this.workspaceKnowledge.label = '';
                    this.workspaceKnowledge.action = null;
                    this.workspaceKnowledge.actionLabel = '';
                    this.workspaceKnowledge.actionHint = '';
                    return;
                }
                const status = capability?.status;
                this.workspaceKnowledge.status = ['disabled', 'action_required', 'preparing', 'ready', 'unavailable', 'forbidden'].includes(status)
                    ? status
                    : 'unavailable';
                const presentation = workspaceKnowledgePresentation(capability);
                this.workspaceKnowledge.action = presentation.personalAction?.key || capability?.action || null;
                this.workspaceKnowledge.actionLabel = presentation.personalAction?.label || '';
                this.workspaceKnowledge.actionHint = presentation.personalActionHint || presentation.actionHint;
                this.workspaceKnowledge.details = presentation;
                this.workspaceKnowledge.label = presentation.chatLabel;
            } catch (_) {
                if (this.workspaceKnowledgeDestroyed || this.workspaceKnowledgeController !== controller) return;
                this.workspaceKnowledge.status = 'unavailable';
                this.workspaceKnowledge.action = null;
                this.workspaceKnowledge.actionLabel = '';
                this.workspaceKnowledge.actionHint = '';
                this.workspaceKnowledge.details = workspaceKnowledgePresentation({status:'unavailable'});
                this.workspaceKnowledge.label = this.workspaceKnowledge.details.chatLabel;
            } finally {
                clearTimeout(timeout);
                // Each check costs the server about a second: every 30 s in every open tab, even ready
                // and hidden, it was the most frequent heavy call (27/09). Ready: every 5 min; hidden: skipped.
                if (!this.workspaceKnowledgeDestroyed && this.workspaceKnowledgeController === controller && this.workspaceKnowledge.enabled) {
                    const next = () => (document.hidden
                        ? (this.workspaceKnowledgeTimer = setTimeout(next, 30000))
                        : this.fetchWorkspaceKnowledgeCapability());
                    this.workspaceKnowledgeTimer = setTimeout(next, this.workspaceKnowledge.status === 'ready' ? 300000 : 30000);
                }
            }
        },

        resumeHandoff(payload) {
            if (!payload) {
                return;
            }

            if (payload.workFolderId) {
                this.workFolderId = payload.workFolderId;
                this.resolveWorkFolderSelection(payload.workFolderId);
            }

            if (payload.model) {
                this.applyModel(payload.model);
            }

            if (payload.reasoning) {
                this.reasoning = payload.reasoning;
            }

            this.files = payload.files || [];
            this.prompt = payload.prompt || '';
            this.submit();
        },

        destroy() {
            window.removeEventListener('agent-thread-refreshed', this._onAgentThread);
            window.removeEventListener('agent-call-bound', this._onAgentCallBound);
            this.workspaceKnowledgeDestroyed = true;
            clearTimeout(this.workspaceKnowledgeTimer);
            this.workspaceKnowledgeController?.abort();
            this.generationControllers.forEach(controller => controller.abort());
            this.generationControllers = [];
            this.contentElement?.removeEventListener('scroll', this._onContentScroll);
            this.contentElement?.removeEventListener('pointerdown', this._pauseFollow);
            this.contentElement?.removeEventListener('focusin', this._pauseFollow);
            this._followObserver?.disconnect();
            if (this._onPinnedBarResize) {
                window.removeEventListener('resize', this._onPinnedBarResize);
            }
            this._pinnedBarObserver?.disconnect();
            clearInterval(this._automationTimer);
            if (this._onVisible) {
                document.removeEventListener('visibilitychange', this._onVisible);
            }
            if (this._onEditorAskChat) {
                window.removeEventListener('editor-ask-chat', this._onEditorAskChat);
            }
            if (this._onBrainstormSeed) {
                window.removeEventListener('brainstorm-seed', this._onBrainstormSeed);
            }
            if (this._onBrainstormApply) {
                window.removeEventListener('brainstorm-apply', this._onBrainstormApply);
            }
            document.removeEventListener('mousedown', this._onDocumentMouseDown);
            document.removeEventListener('mouseup', this._onDocumentMouseUp);
            this.stopRecording({ discard: true });
            this.cleanupAudioResources(true);
            if (this.decodingAudioContext) {
                this.decodingAudioContext.close().catch(() => {});
                this.decodingAudioContext = null;
            }
            for (const url of this.previewUrls.values()) {
                URL.revokeObjectURL(url);
            }
            this.previewUrls.clear();
        },

        previewUrl(file) {
            if (!file) {
                return '';
            }

            if (!this.previewUrls.has(file)) {
                this.previewUrls.set(file, URL.createObjectURL(file));
            }

            return this.previewUrls.get(file);
        },

        revokePreview(file) {
            const url = this.previewUrls.get(file);
            if (url) {
                URL.revokeObjectURL(url);
                this.previewUrls.delete(file);
            }
        },

        receiveEditorPrompt(detail = {}) {
            const prompt = String(detail.prompt || '').trim();

            if (!prompt) {
                return;
            }

            this.prompt = prompt;

            if (detail.quote) {
                this.quote = String(detail.quote || '').trim();
            }

            // The page's media for an Agent (e24), in the page's order, as if picked from the Library.
            if (Array.isArray(detail.library)) {
                this.libraryAttachments = detail.library.slice(0, Math.max(0, this.maxFiles - this.files.length));
            }

            // An action of the page (e14) goes at once, as if sent.
            if (detail.send && !this.isProcessing) {
                this.$nextTick(() => this.submit());
                return;
            }

            this.$nextTick(() => {
                this.$refs.prompt?.focus?.();
            });
        },

        /**
         * Seeds the side discussion with the passage the user selected.
         *
         * It lands in the quote strip rather than in the prompt: the passage is
         * what the discussion is *about*, and the question is still the user's
         * to write.
         */
        /**
         * Brings an answer from the side discussion back into this composer.
         *
         * Appended rather than replacing: the user may already be mid-sentence,
         * and silently wiping what they typed would be worse than a stray
         * newline.
         */
        receiveBrainstormResult(detail = {}) {
            if (detail.target !== 'chat-prompt') {
                return;
            }

            const content = String(detail.content || '').trim();

            if (!content) {
                return;
            }

            const current = String(this.prompt || '').trim();
            this.prompt = current ? `${current}\n\n${content}` : content;

            this.$nextTick(() => {
                this.$refs.prompt?.focus?.();
            });
        },

        receiveBrainstormSeed(detail = {}) {
            const quote = String(detail.quote || '').trim();
            const ask = String(detail.ask || '').trim();
            const attach = Array.isArray(detail.attach) ? detail.attach : [];

            if (!quote && !ask && attach.length === 0) {
                return;
            }

            if (quote) {
                this.quote = quote;
            }

            // An opening request is a draft, never an order: it fills the
            // composer for the user to read, change and send. What they had
            // already started typing wins over it.
            if (ask && !String(this.prompt || '').trim()) {
                this.prompt = ask;
            }

            if (attach.length) {
                this.attachRemoteMedia(attach);
            }

            this.$nextTick(() => {
                this.$refs.prompt?.focus?.();
            });
        },

        /**
         * Attaches media the opener named by URL — a generated image the user
         * wants described, for instance.
         *
         * The message API takes uploaded files, so each one is read back into a
         * File here. A read that fails says so rather than leaving a silently
         * empty composer.
         */
        /**
         * The caller names the file from the item's title and guesses its
         * extension, so a JPEG or a WebP left the page called ".png". The
         * server compares the extension with what the bytes actually are and
         * refused the whole message. The type read from the downloaded blob
         * decides here, and the title only supplies the readable part.
         */
        remoteMediaName(item, blob) {
            const extensions = {
                'image/jpeg': 'jpg',
                'image/png': 'png',
                'image/webp': 'webp',
            };
            const extension = extensions[String(blob?.type || '').toLowerCase()] || 'png';
            const base = String(item?.name || 'image')
                .replace(/\.(png|jpe?g|webp)$/i, '')
                .trim() || 'image';

            return `${base}.${extension}`;
        },

        async attachRemoteMedia(items = []) {
            const files = [];

            for (const item of items.slice(0, this.maxFiles)) {
                try {
                    const response = await fetch(item.url, { credentials: 'omit' });
                    if (!response.ok) {
                        throw new Error(String(response.status));
                    }

                    const blob = await response.blob();
                    files.push(new File([blob], this.remoteMediaName(item, blob), {
                        type: blob.type || 'image/png',
                    }));
                } catch {
                    // Counted below: one message for the whole batch.
                }
            }

            const before = this.files.length;

            if (files.length) {
                await this.addFiles(files);
            }

            // addFiles() drops without a word what the model cannot read, so
            // what landed is counted rather than what was fetched: an image the
            // assistant will never see has to be said, not assumed.
            if (this.files.length - before < items.length) {
                toast.show(
                    __('This image couldn’t be attached to the conversation.'),
                    'ti ti-alert-square-rounded'
                );
            }
        },

        get selectedWorkFolderId() {
            return this.workFolder?.id || this.workFolderId || this.conversation?.meta?.work_folder_id || null;
        },

        hasTaskDocumentContext() {
            return this.embedded
                && typeof this.conversation?.meta?.work_folder_task_id === 'string'
                && this.conversation.meta.work_folder_task_id.trim() !== '';
        },

        assistantInsertLabel() {
            return this.hasTaskDocumentContext()
                ? __('Add to task document')
                : __('Insert below');
        },

        assistantReplaceLabel() {
            return this.hasTaskDocumentContext()
                ? __('Replace in task document')
                : __('Replace selection');
        },

        resolveWorkFolderSelection(folderId) {
            if (!folderId) {
                this.workFolder = null;
                this.workFolderId = null;
                return;
            }

            this.workFolderId = folderId;

            if (this.workFolder?.id === folderId && this.workFolder?.name) {
                return;
            }

            if (this.workFolderLoading && this.workFolder?.id === folderId) {
                return;
            }

            this.workFolder = {
                ...(this.workFolder || {}),
                id: folderId,
                name: this.workFolder?.id === folderId ? this.workFolder?.name : '',
                href: `/app/work-folders/${folderId}`,
            };
            this.workFolderLoading = true;
            api.get(`/work-folders/${folderId}`, {}, { errorHandler: false })
                .then((response) => {
                    this.workFolder = response.data;
                    this.workFolderId = response.data?.id || folderId;
                })
                .catch(() => {
                    this.workFolder = {
                        id: folderId,
                        name: __('Work folder'),
                        href: `/app/work-folders/${folderId}`,
                    };
                })
                .finally(() => {
                    this.workFolderLoading = false;
                });
        },

        workFolderDisplayName() {
            if (this.workFolder?.name) {
                return this.workFolder.name;
            }

            if (this.workFolderLoading) {
                return __('Loading folder...');
            }

            if (this.selectedWorkFolderId) {
                return __('Selected folder');
            }

            return __('No folder');
        },

        workFolderDisplayLabel() {
            if (!this.selectedWorkFolderId) {
                return __('No folder');
            }

            if (this.workFolderLoading && !this.workFolder?.name) {
                return __('Loading context');
            }

            return this.workFolderContextLabel(this.workFolder);
        },

        workFolderDisplayDescription() {
            if (!this.selectedWorkFolderId) {
                return __('Conversation without folder context.');
            }

            return this.workFolderContextDescription(this.workFolder);
        },

        fetchWorkFolders(force = false) {
            if (this.workFoldersLoading || (this.workFoldersLoaded && !force && !this.workFolderQuery)) {
                return;
            }

            this.workFoldersLoading = true;

            const params = {
                limit: 100,
                status: 'active',
                sort: 'created_at:desc',
            };

            if (this.workFolderQuery && this.workFolderQuery.trim() !== '') {
                params.query = this.workFolderQuery.trim();
            }

            api.get('/work-folders', params)
                .then((response) => {
                    this.workFolders = response.data.data || [];
                    this.workFoldersLoaded = true;

                    if (this.selectedWorkFolderId) {
                        const selected = this.workFolders.find(folder => folder.id === this.selectedWorkFolderId);
                        if (selected) {
                            this.workFolder = selected;
                            this.workFolderId = selected.id;
                        }
                    }
                })
                .finally(() => {
                    this.workFoldersLoading = false;
                });
        },

        openWorkFolderPicker() {
            this.fetchWorkFolders();
            window.modal.open(this.modalName('work-folder-context'));
        },

        chooseWorkFolder(folder) {
            this.workFolder = folder;
            this.workFolderId = folder.id;

            if (this.conversation) {
                this.conversation.meta = {
                    ...(this.conversation.meta || {}),
                    work_folder_id: folder.id,
                };
                this.save(this.conversation);
            }

            window.modal.close();
        },

        clearWorkFolder() {
            this.workFolder = null;
            this.workFolderId = null;

            if (this.conversation) {
                this.conversation.meta = {
                    ...(this.conversation.meta || {}),
                    work_folder_id: '',
                };
                this.save(this.conversation);
            }

            window.modal.close();
        },

        workFolderContextLabel(folder = null) {
            if (!folder) {
                return __('Folder');
            }

            return folder.type_label || (folder.type === 'client' ? __('Client folder') : __('Project folder'));
        },

        workFolderContextDescription(folder = null) {
            if (!folder) {
                return '';
            }

            const path = (folder.ancestors || []).map((ancestor) => ancestor.name).join(' / ');
            if (path || folder.parent?.name) {
                return path || folder.parent.name;
            }

            return folder.summary || folder.client_profile?.industry || '';
        },

        openMemorySaveModal(message) {
            const folderId = this.selectedWorkFolderId;
            const body = this.messagePlainText(message).trim();

            if (!folderId) {
                toast.error(__('Select a work folder first.'));
                this.openWorkFolderPicker();
                return;
            }

            if (!body) {
                toast.error(__('No AI output to save.'));
                return;
            }

            const currentUrl = new URL(window.location.href);
            const action = currentUrl.searchParams.get('action') || null;
            const sourceContext = currentUrl.searchParams.get('source') || null;
            const model = message?.model || this.adapter?.model?.key || null;
            const assistantId = this.assistant?.id || this.options?.assistant?.id || null;

            this.memorySaveDraft = {
                message,
                type: 'note',
                title: this.memoryOutputTitle(message, body, action),
                body,
                isSaving: false,
                target: 'work_folder',
                metadata: {
                    record_kind: 'work_folder_artifact',
                    artifact_type: this.memoryArtifactType(action, body),
                    context_role: 'work_folder_memory',
                    indexable: true,
                    source: 'ai_generation',
                    tool: this.embedded ? 'editor' : 'chat',
                    source_context: sourceContext,
                    action,
                    action_label: action ? this.memoryActionLabel(action) : null,
                    work_folder_id: folderId,
                    conversation_id: this.conversation?.id || null,
                    message_id: message?.id || null,
                    model,
                    assistant_id: assistantId,
                    saved_from_path: currentUrl.pathname,
                },
            };

            window.modal.open(this.modalName('save-memory-output'));
        },

        memorySaveModalTitle() {
            return __('Save to folder memory');
        },

        memoryArtifactType(action = null, body = '') {
            if (action) {
                return action;
            }

            const text = String(body || '').toLowerCase();

            if (
                text.includes('recherche')
                || text.includes('research')
                || text.includes('benchmark')
                || text.includes('analyse')
            ) {
                return 'research';
            }

            return 'knowledge';
        },

        memoryOutputTitle(message, body, action = null) {
            const actionLabel = action ? this.memoryActionLabel(action) : null;

            if (actionLabel) {
                return actionLabel;
            }

            if (this.conversation?.title && this.conversation.title !== 'Untitled') {
                return this.conversation.title.substring(0, 255);
            }

            const firstLine = body
                .split(/\n+/)
                .map(line => line.trim())
                .find(Boolean);

            return generateSummary(firstLine || body).substring(0, 255);
        },

        workFolderOutputTitle(message, body) {
            if (this.conversation?.title && this.conversation.title !== 'Untitled') {
                return this.conversation.title.substring(0, 255);
            }

            const firstLine = body
                .split(/\n+/)
                .map(line => line.trim())
                .find(Boolean);

            return generateSummary(firstLine || body).substring(0, 255);
        },

        memoryActionLabel(action) {
            return {
                follow_up: __('Client follow-up'),
                meeting_brief: __('Meeting note'),
                relationship_summary: __('Relationship summary'),
                action_plan: __('Action plan'),
            }[action] || __('AI output');
        },

        memorySaveTypeLabel(type) {
            return {
                follow_up: __('Follow-up'),
                meeting_brief: __('Meeting note'),
                relationship_summary: __('Relationship summary'),
                action_plan: __('Action plan'),
                research: __('Research'),
                knowledge: __('Folder knowledge'),
            }[type] || __('Folder knowledge');
        },

        saveMemoryOutput() {
            if (!this.memorySaveDraft || this.memorySaveDraft.isSaving) {
                return;
            }

            const folderId = this.selectedWorkFolderId;
            const title = String(this.memorySaveDraft.title || '').trim();
            const body = String(this.memorySaveDraft.body || '').trim();

            if (!folderId) {
                toast.error(__('Select a work folder first.'));
                return;
            }

            if (!title || !body) {
                toast.error(__('Title and content are required.'));
                return;
            }

            this.memorySaveDraft.isSaving = true;

            const payload = {
                type: 'artifact',
                title: title.substring(0, 255),
                body,
                is_done: true,
                metadata: this.memorySaveDraft.metadata || {},
            };

            const endpoint = `/work-folders/${folderId}/items`;

            api.post(endpoint, payload)
                .then((response) => {
                    if (this.memorySaveDraft?.message && response.data?.id) {
                        this.memorySaveDraft.message.work_folder_saved_item_id = response.data.id;
                        this.memorySaveDraft.message.work_folder_saved_at = Date.now();
                    }

                    window.dispatchEvent(new CustomEvent('work-folder-item-saved', {
                        detail: {
                            folder_id: folderId,
                            item: response.data || null,
                            conversation_id: this.conversation?.id || null,
                            message_id: this.memorySaveDraft?.message?.id || null,
                        },
                    }));

                    toast.success(__('The output was saved to folder memory.'));
                    window.modal.close();
                })
                .finally(() => {
                    if (this.memorySaveDraft) {
                        this.memorySaveDraft.isSaving = false;
                    }
                });
        },

        saveWorkFolderOutput(message) {
            const folderId = this.selectedWorkFolderId;
            const body = this.messagePlainText(message).trim();

            if (!folderId) {
                toast.error(__('Select a work folder first.'));
                return;
            }

            if (!body) {
                toast.error(__('No AI output to save.'));
                return;
            }

            if (message.work_folder_saving || this.workFolderOutputSaving) {
                return;
            }

            message.work_folder_saving = true;
            this.workFolderOutputSaving = true;

            const currentUrl = new URL(window.location.href);
            const payload = {
                type: 'artifact',
                title: this.workFolderOutputTitle(message, body),
                body,
                is_done: true,
            };

            api.post(`/work-folders/${folderId}/items`, payload)
                .then((response) => {
                    if (response.data?.id) {
                        message.work_folder_saved_item_id = response.data.id;
                        message.work_folder_saved_at = Date.now();
                    }

                    window.dispatchEvent(new CustomEvent('work-folder-item-saved', {
                        detail: {
                            folder_id: folderId,
                            item: response.data || null,
                            conversation_id: this.conversation?.id || null,
                            message_id: message?.id || null,
                            saved_from_path: currentUrl.pathname,
                        },
                    }));

                    toast.success(__('The output was saved to folder memory.'));
                })
                .finally(() => {
                    message.work_folder_saving = false;
                    this.workFolderOutputSaving = false;
                });
        },

        firstGrantedAdapter() {
            return this.adapters.find(adapter => adapter.model.granted) || null;
        },

        resolveRunnableModel(preferred = null, notifyFallback = false) {
            const preferredAdapter = preferred ? this.findAdapter(preferred) : null;

            if (preferredAdapter?.model?.granted) {
                return preferredAdapter.model.key;
            }

            if (this.adapter?.model?.granted) {
                if (notifyFallback && preferred) {
                    toast.show(__('The model used for this message is no longer available. Avatawork is using the selected model.'));
                }

                return this.adapter.model.key;
            }

            const grantedAdapter = this.firstGrantedAdapter();
            if (grantedAdapter) {
                this.applyModel(grantedAdapter.model.key);

                if (notifyFallback && preferred) {
                    toast.show(__('The model used for this message is no longer available. Avatawork is using the selected model.'));
                }

                return grantedAdapter.model.key;
            }

            this.error(__('No chat models are available on your plan.'));
            return null;
        },

        buildAdapter(service, model) {
            let adapter = { ...service };
            adapter.model = model;
            delete adapter.models;

            let t = [];
            if (model.modalities?.input?.includes('image')) {
                t.push('image/jpeg', 'image/png', 'image/webp', 'image/gif');
            }

            if (model.capabilities?.function_calling) {
                t.push(...types);

                // Recordings for the transcription tool, on the same condition:
                // the tool that reads them is what makes them worth attaching.
                t.push(...(options.mediaTypes || []));
            }

            adapter.file_types = t;
            adapter.file_accept = buildFileAccept(t);
            adapter.pinned = pins.isPinned(model.key, 'model');
            return adapter;
        },

        formatEffortLabel(value) {
            if (value === false) return options.effortLabel?.none || 'Off';
            if (value === true) return options.effortLabel?.on || 'On';

            return options.effortLabel?.[value] || value;
        },

        /**
         * The model menu, as Claude's: four models, the default and the chosen one
         * always among them (then pinned, then the registry's order), the rest
         * under « More models ».
         */
        featuredAdapters() {
            const granted = this.adapters.filter(a => a.model.granted);
            const kept = [granted.find(a => a.model.key === model), this.adapter]
                .filter((a, i, all) => a?.model.granted && all.indexOf(a) === i);
            const top = [...kept, ...granted.filter(a => !kept.includes(a))].slice(0, 4);

            return granted.filter(a => top.includes(a));
        },

        moreAdapters() {
            const top = this.featuredAdapters();

            return this.adapters.filter(a => a.model.granted && !top.includes(a));
        },

        /** Keys 1 to 4 pick a featured model while the menu is open. */
        pickFeatured(event) {
            const adapter = this.featuredAdapters()[Number(event.key) - 1];

            if (this.panel !== 'model' || !adapter || event.target.closest('input, textarea, [contenteditable]')) {
                return;
            }

            event.preventDefault();
            this.panel = null;
            this.chooseAdapter(adapter);
        },

        effortIndex() {
            return Math.max(0, this.effortStops(this.adapter?.model).indexOf(this.reasoning));
        },

        setEffortIndex(index) {
            const stops = this.effortStops(this.adapter?.model);

            this.reasoning = stops[Math.min(stops.length - 1, Math.max(0, Number(index)))] ?? false;
        },

        /** Where the ball stands on the track, 0 to 1. */
        effortRatio() {
            const count = this.effortStops(this.adapter?.model).length;

            return count > 1 ? this.effortIndex() / (count - 1) : 0;
        },

        /**
         * The stop under the pointer, snapped as Claude's slider does. The ball
         * is 24 px wide inside a 4 px inset: its centre runs from 16 px to the
         * width less 16 px.
         */
        effortFromPointer(event, track) {
            const rect = track.getBoundingClientRect();
            const count = this.effortStops(this.adapter?.model).length;
            let ratio = Math.min(1, Math.max(0, (event.clientX - rect.left - 16) / Math.max(1, rect.width - 32)));

            if (getComputedStyle(track).direction === 'rtl') {
                ratio = 1 - ratio;
            }

            this.setEffortIndex(Math.round(ratio * (count - 1)));
        },

        /** A short rise-in each time the effort's name changes; none when motion is reduced. */
        riseIn(el) {
            if (window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) {
                return;
            }

            el.animate?.(
                [{ opacity: 0, transform: 'translateY(6px)' }, { opacity: 1, transform: 'none' }],
                { duration: 240, easing: 'cubic-bezier(.2, .8, .2, 1)' },
            );
        },

        togglePin(object, type = 'model') {
            if (type == 'model') {
                pins.toggle(object.model.key, type);
                object.pinned = !object.pinned;
                this.sortAdapters();
            } else if (type == 'assistant') {
                pins.toggle(object.id, type);
                object.pinned = !object.pinned;
                this.sortAssistants();
            }
        },

        getLastMessage() {
            if (this.tree.length === 0) {
                return null;
            }

            let lastNode = this.tree[this.tree.length - 1];
            let lastMessage = lastNode.children[lastNode.index];

            return lastMessage;
        },

        select(conversation) {
            // A Recents row is a list entry without its messages: load it
            // first, openConversation() comes back here with the full thread.
            if (
                conversation?.id
                && !this.hasActiveGeneration
                && (!Array.isArray(conversation.messages) || conversation.messages_loaded === false)
                && !String(conversation.id).startsWith('tmp-')
            ) {
                return this.openConversation(conversation);
            }

            conversation = this.normalizeConversation(conversation);
            this.conversation = conversation;

            this.map = new Map();
            this.conversation.messages.forEach(message => {
                this.map.set(message.id, message);
            });

            let msgId = conversation.meta?.last_message_id || null;
            this.generateTree(msgId);

            if (!this.preserveCurrentUrl) {
                let url = new URL(window.location.href);
                url.pathname = conversationPath(conversation);
                url.search = '';

                if (conversation.is_temporary) {
                    window.history.replaceState({}, '', url);
                } else {
                    window.history.pushState({}, '', url);
                }
            }

            // Find the last message in the last tree node
            let lastMessage = this.getLastMessage();
            if (lastMessage) {
                // Set the assistant for the conversation based on the last message
                this.selectAssistant(lastMessage.assistant);
                this.applyModel(lastMessage.model);
            }

            this.resolveWorkFolderSelection(
                conversation.is_temporary
                    ? null
                    : (conversation.meta?.work_folder_id || this.workFolderId || null)
            );
        },

        generateTree(msgId = null) {
            if (msgId && !this.map.has(msgId)) {
                return;
            }

            this.tree.splice(0);
            let parentId = null;
            let save = false;

            while (true) {
                let node = {
                    index: 0,
                    children: []
                }

                this.map.forEach(message => {
                    if (parentId === message.parent_id) {
                        node.children.push(message);
                    }
                });

                let ids = node.children.map(msg => msg.id);

                if (node.children.length > 0) {
                    if (msgId) {
                        let msg = this.map.get(msgId);

                        // Update indices to ensure the selected message is visible
                        while (msg) {
                            if (ids.indexOf(msg.id) >= 0) {
                                save = true;
                                node.index = ids.indexOf(msg.id);
                                break;
                            }

                            if (msg.parent_id) {
                                msg = this.map.get(msg.parent_id);

                                continue;
                            }

                            break;
                        }
                    }

                    this.tree.push(node);
                    parentId = node.children[node.index].id;
                    continue;
                }

                break;
            }

            let lastMessage = this.getLastMessage();

            if (
                save
                && lastMessage?.id !== this.conversation.meta?.last_message_id
                && lastMessage?.role == 'assistant'
                && !lastMessage?.temporary
                && !this.isTemporaryConversation(this.conversation)
            ) {
                this.conversation.meta = {
                    ...this.conversation.meta ?? {},
                    last_message_id: msgId
                };

                this.save(this.conversation);
            }

            this.updateScrollButton();
        },

        findMessage(id) {
            if (this.map.has(id)) {
                return this.map.get(id);
            }

            if (!this.history) {
                return null;
            }

            for (const conversation of this.history) {
                let message = (conversation.messages || []).find(m => m.id === id);

                if (message) {
                    return message;
                }
            }

            return null;
        },

        /**
         * Nothing for the reader to see: no text, and no part that renders on
         * its own (tool, source, image, error…). A blank text part does not
         * count, the streamer creates one before the first delta arrives.
         */
        isMessageEmpty(message) {
            if (!message) {
                return true;
            }

            // Durable output can arrive after the chat request has finished.
            // Its headless adapter hydrates the native parts asynchronously.
            if (message.agent) {
                return false;
            }

            if (String(message.content || '').trim() !== '') {
                return false;
            }

            return !(message.parts || []).some(part => part
                && (part.type !== 'text'
                    || String(part.text ?? part.content ?? '').trim() !== ''));
        },

        reconcileActiveRunMessage(conversation, msg) {
            const run = this.activeRun;
            if (!run || msg.temporary) {
                return { message: msg, replaced: false };
            }

            // A message we already hold is an update, not this run's turn:
            // answering a questions card re-sends the message that asked.
            if (this.map?.has(msg.id)) {
                return { message: msg, replaced: false };
            }

            const tempId = msg.role === 'user'
                ? run.userTempId
                : (msg.role === 'assistant' ? run.assistantTempId : null);

            if (!tempId) {
                return { message: msg, replaced: false };
            }

            const index = conversation.messages.findIndex(message => message.id === tempId);
            if (index < 0) {
                return { message: msg, replaced: false };
            }

            const temp = conversation.messages[index];
            const merged = {
                ...temp,
                ...msg,
                temporary: false,
                parts: msg.parts || [],
                content: msg.content || '',
            };

            // Agent processing state is projected from the durable execution,
            // independently of the short request that acknowledges the turn.
            if (
                merged.role === 'assistant'
                && !merged.agent
                && !merged.content
                && (!merged.parts || merged.parts.length === 0)
            ) {
                merged.isProcessing = true;
                merged.status_label = temp.status_label || this.generationPhaseLabel(run.phase);
            }

            conversation.messages[index] = merged;

            if (this.map) {
                this.map.delete(tempId);
                this.map.set(merged.id, merged);
            }

            if (msg.role === 'user') {
                run.userAccepted = true;
                run.userTempId = null;
                run.userMessageId = merged.id;

                if (run.assistantTempId) {
                    const assistantTemp = this.findMessage(run.assistantTempId);
                    if (assistantTemp && assistantTemp.parent_id === tempId) {
                        assistantTemp.parent_id = merged.id;
                    }
                }
            } else if (msg.role === 'assistant') {
                run.assistantAccepted = true;
                run.assistantTempId = null;
                run.assistantMessageId = merged.id;
            }

            return { message: merged, replaced: true, tempId };
        },

        addMessage(msg) {
            let conversation = this.findConversation(msg.conversation.id || msg.conversation);

            if (!conversation) {
                return;
            }

            // A Recents row carries no thread of its own.
            conversation.messages = conversation.messages || [];

            let regen = this.isMessageVisible(msg.id);
            const reconciled = this.reconcileActiveRunMessage(conversation, msg);
            msg = reconciled.message;
            regen = regen || reconciled.replaced;

            if (msg.conversation.id) {
                // A streamed message only carries conversation metadata. Some
                // providers/legacy clients still include `messages: []` in
                // that nested object; merging it as a fully loaded
                // conversation would erase the local parent chain and make
                // edit/regenerate silently stop.
                const {
                    messages: _nestedMessages,
                    messages_loaded: _nestedMessagesLoaded,
                    ...conversationMetadata
                } = msg.conversation;
                this.mergeConversation(conversation, {
                    ...conversationMetadata,
                    messages_loaded: false,
                });
                this.sortHistory();
            }

            if (!conversation.messages.find(m => m.id === msg.id)) {
                conversation.messages.push(msg);
                if (conversation.id == this.conversation.id) {
                    regen = true;
                }
            } else {
                let index = conversation.messages.findIndex(m => m.id === msg.id);
                let existing = conversation.messages[index];

                if (existing.parts && existing.parts.length > 0
                    && (!msg.parts || msg.parts.length === 0)) {
                    msg.parts = existing.parts;
                }

                if (!msg.parts) {
                    msg.parts = [];
                }

                conversation.messages[index] = msg;
            }

            if (!this.conversation || conversation.id != this.conversation.id) {
                return;
            }

            this.map.set(msg.id, msg);

            if (regen) {
                this.generateTree(msg.id);
            }
        },

        findConversation(id) {
            if (this.conversation && this.conversation.id === id) {
                return this.conversation;
            }

            if (this.history) {
                return this.history.find(conversation => conversation.id === id);
            }

            return null;
        },

        markAsSilent(exceptIds = []) {
            const keepVisible = new Set(exceptIds);

            // Mark processing messages as silent in both current conversation and history
            if (this.history) {
                this.history.forEach(conversation => {
                    (conversation.messages || []).forEach(message => {
                        if (message.isProcessing && !keepVisible.has(message.id)) message.silent = true;
                    });
                });
            }

            if (this.conversation?.messages) {
                this.conversation.messages.forEach(message => {
                    if (message.isProcessing && !keepVisible.has(message.id)) message.silent = true;
                });
            }
        },

        isMessageVisible(messageId) {
            return this.tree.some(node => {
                // Check if the message at current node's index matches the messageId
                return node.children[node.index]?.id === messageId;
            });
        },

        // One pane of the shared right panel (beside V5's Details and Canvas);
        // its tabs are this component's own state.
        panelOpen() {
            return Boolean(document.documentElement.dataset.sidebar)
                && document.getElementById('sidebar')?.dataset.key === 'work';
        },

        openPanel(tab) {
            this.panelTab = tab;
            window.sidebar?.open('work');
            this.loadPanel(tab);
        },

        closePanel() {
            if (this.panelOpen()) {
                window.sidebar?.close();
            }
        },

        /**
         * Le suivi des Agents (25/09, comme l'espace de travail d'Atoms). Allumé par
         * défaut et retenu dans ce navigateur ; un clic ailleurs dans le panneau
         * le suspend jusqu'à « Suivre les agents ».
         */
        following: (() => { try { return localStorage.getItem('agent-follow') !== 'off'; } catch { return true; } })(),
        focusedStep: null,
        /** Une version ouverte depuis sa carte : le Suivi montre ce travail-là. */
        focusedThread: null,

        setFollowing(on) {
            this.following = on;
            this.focusedStep = null;
            this.focusedThread = null;
            try { localStorage.setItem('agent-follow', on ? 'on' : 'off'); } catch { /* préférence locale seulement */ }
            if (on) this.openPanel('follow');
        },

        /** Les travaux d'Agent de la conversation, le plus récent d'abord. */
        get conversationAgentThreads() {
            return (this.conversation?.messages || []).map(message => this.messageController(message)).filter(Boolean).reverse();
        },

        get followedThread() {
            return this.activeAgentThreads.at(-1) || this.conversationAgentThreads[0] || null;
        },

        /** L'Agent d'un travail, tel que le catalogue du chat le connaît (nom, visage, rôle). */
        agentOf(thread) {
            const call = [...(thread?.baseParts || []), ...(thread?.boundMessage?.parts || [])].find(part => part.name === 'call_agent');
            const id = call?.params?.agent_id || thread?.mission?.agent_id;
            return this.agents.find(agent => agent.id === id) || null;
        },

        /** La pile des Agents de la conversation : chacun une fois, celui qui travaille marqué. */
        get agentStack() {
            const stack = new Map();
            for (const thread of this.conversationAgentThreads) {
                const agent = this.agentOf(thread);
                if (!agent) continue;
                const entry = stack.get(agent.id) || { ...agent, working: false };
                entry.working ||= thread.isRunning();
                stack.set(agent.id, entry);
            }
            return [...stack.values()];
        },

        /** Ce que montre l'onglet Suivi : l'étape choisie, sinon la dernière de l'Agent suivi. */
        followView() {
            const thread = this.focusedThread || this.followedThread;
            if (this.focusedStep) return { thread, step: this.focusedStep };
            if (!thread) return null;
            const steps = (thread.boundMessage?.parts || []).filter(part => part.step && part.type === 'tool');
            return { thread, step: steps.at(-1) || null };
        },

        /** The icon and plain name of a deliverable's type, shared by every card that shows one. */
        deliverableType(file) {
            const extension = String(file?.extension || file?.format || file?.name?.split('.').pop() || '').toLowerCase();
            if (file?.kind === 'image' || file?.object === 'image_file') return { icon: 'ti-photo', label: __('Image') };
            if (file?.media === 'video' || file?.kind === 'video') return { icon: 'ti-movie', label: __('Video') };
            if (file?.media === 'audio' || file?.kind === 'audio') return { icon: 'ti-music', label: __('Audio') };
            const [icon, label] = {
                md: ['ti-markdown', 'Markdown'], txt: ['ti-file-text', __('Text')], pdf: ['ti-file-type-pdf', 'PDF'],
                doc: ['ti-file-type-doc', 'Word'], docx: ['ti-file-type-doc', 'Word'],
                xls: ['ti-file-spreadsheet', 'Excel'], xlsx: ['ti-file-spreadsheet', 'Excel'], csv: ['ti-file-spreadsheet', 'CSV'],
                ppt: ['ti-presentation', 'PowerPoint'], pptx: ['ti-presentation', 'PowerPoint'],
                html: ['ti-file-code', 'HTML'], json: ['ti-braces', 'JSON'], zip: ['ti-file-zip', 'ZIP'],
            }[extension] || ['ti-file', extension.toUpperCase() || __('File')];
            return { icon, label };
        },

        /**
         * The first opening of an Agent's deliverable, for the "deliverables opened"
         * measure; once per page, and never in the way of the opening itself.
         */
        markOpened(file) {
            const missionId = file?.missionId || file?.mission_id;
            if (!missionId || !file.id || (this._opened ||= new Set()).has(file.id)) return;
            this._opened.add(file.id);
            api.post(`/missions/${missionId}/artifacts/${file.id}/opened`, {},
                { headers: { 'Idempotency-Key': 'opened:' + file.id }, errorHandler: false }).catch(() => {});
        },

        /** A deliverable opens where it can be read: the chat's Canvas for a text or a media, else its file. */
        openDeliverable(file) {
            this.markOpened(file);
            const canvas = this.$store?.canvas?.isAvailable;
            const text = ['md', 'txt'].includes(String(file?.extension || '').toLowerCase());
            if (canvas && text && (file.missionId || file.canvasArtifactId)) return this.openAgentCanvas(file);
            if (canvas && (file.kind === 'image' || file.media === 'video')) {
                return this.openAgentMedia({ ...file, kind: file.media === 'video' ? 'video' : 'image' });
            }
            window.open(file.url, '_blank', 'noopener');
        },

        /**
         * The deliverables and the work folder an answer names become links the
         * answer's markdown renders as reference tags (input.css); a name the
         * model wrapped in ** or ` is taken whole.
         */
        linkDeliverables(text, message) {
            const hrefs = new Map((message?.files || []).filter(file => file.name && file.id)
                .map(file => [file.name, '#open:' + file.id]));
            if (this.workFolder?.name && this.workFolder?.href) hrefs.set(this.workFolder.name, '#open:folder');
            if (!hrefs.size) return String(text || '');
            // One pass, longest name first: a link just written is never matched again.
            const names = [...hrefs.keys()].sort((a, b) => b.length - a.length)
                .map(name => name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));
            return String(text || '').replace(new RegExp('(\\*\\*|`)?(' + names.join('|') + ')\\1', 'g'),
                (match, wrap, name) => `[${name}](${hrefs.get(name)})`);
        },

        openMention(event, message) {
            const link = event.target.closest?.('a[href^="#open:"]');
            if (!link) return;
            event.preventDefault();
            const target = link.getAttribute('href').slice('#open:'.length);
            if (target === 'folder') { if (this.workFolder?.href) window.location.href = this.workFolder.href; return; }
            const file = (message?.files || []).find(row => String(row.id) === target);
            if (file) this.openDeliverable(file);
        },

        /** Sharing a deliverable is confirmed in a V5 modal, after its review (was a block under the message). */
        sharing: null,

        confirmShare(thread, artifact) {
            if (!thread || !artifact) return;
            artifact.reviewAccepted = false;
            this.sharing = { thread, artifact };
            window.modal.open(this.modalName('agent-share'));
        },

        async shareConfirmed() {
            const { thread, artifact } = this.sharing || {};
            if (!thread || !artifact?.reviewAccepted) return;
            await thread.shareArtifact(artifact);
            window.modal.close();
            this.sharing = null;
        },

        /** The one notice the composer's strip carries, most urgent first; the Agent's route shares its line. */
        composerNotice() {
            if (this.conversation && !this.canContinueConversation) return 'readonly';
            if (this.resumingMessageId) return 'resume';
            if (typeof this.budgetBlocked !== 'undefined' && this.budgetBlocked && !this.queue.length) return 'budget';
            if (this.workspaceKnowledge?.enabled && !Alpine.store('privateMode')?.active && this.workspaceKnowledge.label && !this.queue.length
                && this.assistant?.reads_workspace_knowledge !== false) return 'knowledge';
            return null;
        },

        /** Un Agent de la conversation bloqué par son budget ou les crédits : le bandeau du composeur le dit. */
        get budgetBlocked() {
            const thread = this.conversationAgentThreads.find(row => row.exhausted() && row.canSteer());
            return thread && !this.budgetBannerDismissed[thread.missionId] ? thread : null;
        },
        budgetBannerDismissed: {},

        /** Un outil cliqué dans le fil s'ouvre ici ; rend faux quand il n'y a pas de panneau. */
        focusAgentStep(step) {
            if (this.embedded || !window.sidebar) return false;
            this.focusedStep = step;
            this.focusedThread = null;
            this.following = false;
            this.openPanel('follow');
            return true;
        },

        loadPanel(tab) {
            if (tab === 'tasks') {
                return this.fetchDeliverables(true);
            }
            if (tab === 'deliverables') {
                return this.fetchDeliverables();
            }
            if (tab === 'automations') {
                return this.fetchAutomations();
            }
            return Promise.resolve();
        },

        /** Les documents produits par l'assistant dans cette conversation. */
        async fetchDeliverables(force = false) {
            const id = this.conversation?.id;
            if (!id) {
                this.panelDeliverables = [];
                this.panelMissions = [];
                this.panelDeliverablesFor = null;
                return;
            }
            if (!force && this.panelDeliverablesFor === id) {
                return;
            }
            try {
                const missions = (await api.get('/missions', { conversation: id })).data.data || [];
                if (this.conversation?.id !== id) {
                    return;
                }
                this.panelMissions = missions;
                this.panelDeliverables = missions.flatMap(mission => (mission.artifacts || []).filter(artifact => artifact.path).map(artifact => ({ ...artifact, prompt: mission.prompt, mission_id: mission.id })));
                this.panelDeliverablesFor = id;
            } catch {
                // Le panneau reste vide ; le fil, lui, garde ses livrables.
            }
        },

        automationCheck: null,

        /**
         * Ajoute au fil ce qu'un automatisme y a écrit depuis l'ouverture de la page.
         *
         * 22/09 (recette) : le résultat n'apparaissait qu'au rechargement. Seuls les
         * nouveaux messages sont ajoutés : le modèle, l'assistant et le brouillon restent.
         */
        async refreshFromAutomation() {
            const id = this.conversation?.id;
            if (!id || String(id).startsWith('tmp-') || this.conversation.is_temporary
                || this.hasActiveGeneration || globalThis.document?.hidden) {
                return;
            }
            try {
                // La liste des automatismes est relue au plus toutes les 5 minutes.
                if (this.automationCheck?.id !== id || Date.now() - this.automationCheck.at > 300000) {
                    const triggers = (await api.get('/missions/triggers', {}, { errorHandler: false })).data.data || [];
                    this.automationCheck = { id, at: Date.now(), active: triggers.some(trigger =>
                        trigger.payload?.mission?.conversation_id === id && trigger.status === 'active') };
                }
                if (!this.automationCheck.active) {
                    return;
                }
                const loaded = (await api.get(`/library/conversations/${id}`, {}, { errorHandler: false, cache: 'no-store' })).data;
                if (this.conversation?.id !== id || this.hasActiveGeneration || !Array.isArray(loaded?.messages)) {
                    return;
                }
                const fresh = loaded.messages.filter(message => !this.map.has(message.id));
                if (!fresh.length) {
                    return;
                }
                fresh.forEach(message => { this.conversation.messages.push(message); this.map.set(message.id, message); });
                this.conversation.meta = loaded.meta ?? this.conversation.meta;
                this.generateTree(loaded.meta?.last_message_id || null);
            } catch {
                // La prochaine vérification réessaiera.
            }
        },

        async fetchAutomations(force = false) {
            if (!force && this.panelAutomationsLoaded) {
                return;
            }
            try {
                // Ceux de cette conversation : c'est là qu'ils ont été demandés et qu'ils rendent leurs résultats.
                this.panelAutomations = ((await api.get('/missions/triggers')).data.data || [])
                    .filter(trigger => trigger.payload?.mission?.conversation_id === this.conversation?.id);
                this.panelAutomationsLoaded = true;
            } catch {
                // Rien à lister : le panneau le dit.
            }
        },

        async automationAction(trigger, action) {
            if (!globalThis.crypto?.randomUUID) {
                return;
            }
            this.panelBusy = true;
            try {
                await api.post('/missions/triggers/' + trigger.id + '/' + action, {}, { headers: { 'Idempotency-Key': crypto.randomUUID() } });
                await this.fetchAutomations(true);
            } catch (error) {
                toast.error(error?.response?.data?.message || __('This action couldn’t be applied.'));
            } finally {
                this.panelBusy = false;
            }
        },

        automationLabel(status) {
            return {
                active: __('Active'),
                paused: __('Paused'),
                blocked: __('Blocked'),
                catchup_pending: __('To resume'),
                disabled: __('Paused'),
            }[status] || status;
        },

        /**
         * Refresh files silently. Only an explicit user gesture opens a pane;
         * generation stays in the conversation throughout the turn.
         */
        followAgentThread({ conversationId, missionId, running, artifacts, chargedCredits }) {
            if (!missionId || conversationId !== this.conversation?.id) {
                return;
            }
            const seen = this.agentThreadSeen[missionId] ||= { artifacts: null, running: false, conversationId };
            // Le panneau suit l'Agent qui part, comme chez Atoms : une fois par travail,
            // sur un écran assez large pour que le fil reste lisible à côté.
            if (running && this.following && !seen.followed && globalThis.window?.matchMedia?.('(min-width: 1024px)').matches) {
                seen.followed = true;
                this.openPanel('follow');
            }
            if (chargedCredits != null && seen.chargedCredits !== chargedCredits) {
                seen.chargedCredits = chargedCredits;
                this.refreshAgentConversationCost(conversationId);
            }
            if (seen.artifacts === null && artifacts > 0 || seen.artifacts !== null && artifacts > seen.artifacts) {
                this.fetchDeliverables(true);
            } else if (seen.running && !running) {
                this.fetchDeliverables(true);
            }
            seen.artifacts = artifacts;
            seen.running = running;
        },

        async refreshAgentConversationCost(conversationId) {
            try {
                const response = await api.get(`/library/conversations/${conversationId}`, {}, { errorHandler: false, cache: 'no-store' });
                if (this.conversation?.id === conversationId && response.data?.id === conversationId) {
                    this.conversation.cost = response.data.cost;
                }
            } catch (_) { /* The durable value is retried on the next refresh. */
                for (const seen of Object.values(this.agentThreadSeen)) delete seen.chargedCredits;
            }
        },

        /**
         * The Recents store pages the list (and the sidebar renders it); this
         * only asks it for the next page. Hosts without the store have no list.
         */
        fetchHistory() {
            if (!this.recentsStore) {
                return Promise.resolve(this.history);
            }

            // Not re-sorted here: the store pages from its last row's id.
            return this.recentsStore.fetch().then(() => this.history);
        },

        getAssistants(cursor = null) {
            if (!cursor && this.assistantsRequest) {
                return this.assistantsRequest;
            }
            if (!cursor && assistantSessionCache
                && Date.now() - assistantSessionCache.savedAt < CHAT_SESSION_CACHE_TTL
            ) {
                this.assistants = assistantSessionCache.data.map((item) => ({ ...item }));
                this.assistantsCursor = assistantSessionCache.cursor;
                this.sortAssistants();
                return Promise.resolve(this.assistants);
            }

            let params = {
                limit: 250,
                all: true
            };

            const requestedCursor = cursor || this.assistantsCursor;
            if (requestedCursor) {
                params.starting_after = requestedCursor;
            }

            this.assistantsLoading = true;
            this.assistantsLoadFailed = false;

            const request = api.get('/assistants', params)
                .then(response => response.json())
                .then(list => {
                    if (!this.assistants) {
                        this.assistants = [];
                    }

                    const data = Array.isArray(list.data) ? list.data : [];
                    const nextCursor = pageCursor(data);
                    data.forEach(a => {
                        a.granted = !(
                            this.$store.workspace.subscription?.plan.config.assistants != null
                            && !this.$store.workspace.subscription?.plan.config.assistants.includes(a.id)
                        );

                        a.pinned = pins.isPinned(a.id, 'assistant');
                    });

                    this.assistants = mergeById(this.assistants, data);
                    this.sortAssistants();
                    this.assistantsCursor = nextCursor || this.assistantsCursor;

                    if (data.length > 0 && data.length === params.limit && nextCursor) {
                        return nextCursor;
                    } else {
                        assistantSessionCache = {
                            cursor: this.assistantsCursor,
                            data: this.assistants.map((item) => ({ ...item })),
                            savedAt: Date.now(),
                        };
                        let lastMessage = this.getLastMessage();
                        if (lastMessage) {
                            this.selectAssistant(lastMessage.assistant);
                            this.applyModel(lastMessage.model);
                        }
                    }
                    return null;
                })
                .then(nextCursor => {
                    this.assistantsLoading = false;
                    if (nextCursor) {
                        return this.getAssistants(nextCursor);
                    }
                    return null;
                })
                .catch(error => {
                    this.assistantsLoading = false;
                    this.assistantsLoadFailed = true;
                    if (!this.assistants) {
                        this.assistants = [];
                    }
                    console.error('Unable to load assistants.', error);
                    toast.error(__('Couldn’t load assistants.'));
                })
                .finally(() => {
                    if (!cursor) {
                        this.assistantsRequest = null;
                    }
                });

            if (!cursor) {
                this.assistantsRequest = request;
            }
            return request;
        },

        openAssistantList() {
            this.getAssistants();
            window.modal.open(this.modalName('assistant-list-modal'));
        },

        sortAssistants() {
            // Sort assistants by granted first, then by pinned status and order (same as models)
            this.assistants.sort((a, b) => {
                const grantedA = a.granted || false;
                const grantedB = b.granted || false;

                // First sort by granted status (granted assistants first)
                if (grantedA !== grantedB) {
                    return grantedB - grantedA;
                }

                // If granted status is the same, sort by pinned status
                const pinnedA = a.pinned || false;
                const pinnedB = b.pinned || false;

                if (pinnedA !== pinnedB) {
                    return pinnedB - pinnedA;
                }

                // If both are pinned, sort by pin order (most recently pinned first)
                if (pinnedA && pinnedB) {
                    const orderA = pins.getPinOrder(a.id, 'assistant');
                    const orderB = pins.getPinOrder(b.id, 'assistant');
                    return orderA - orderB;
                }

                return 0;
            });
        },

        stopProcessing() {
            this.isProcessing = false;
        },

        markProcessingMessagesStopped(includeAgents = false) {
            const stopMessage = (message) => {
                if (!message?.isProcessing || (message.agent && !includeAgents)) {
                    return;
                }

                message.isProcessing = false;
                message.silent = false;
                message.call = null;
            };

            if (this.history) {
                this.history.forEach(conversation => {
                    (conversation.messages || []).forEach(stopMessage);
                });
            }

            (this.conversation?.messages || []).forEach(stopMessage);

            if (this.map) {
                this.generateTree();
            }
        },

        async stopAllGenerations(includeAgents = false) {
            if (this.isStoppingGeneration) {
                return;
            }

            this.isStoppingGeneration = true;

            const threads = includeAgents ? this.activeAgentThreads : [];
            try {
                await Promise.all(threads.map(thread => thread.stop()));
            } catch {
                this.isStoppingGeneration = false;
                return;
            }
            if (threads.some(thread => thread.error)) {
                this.isStoppingGeneration = false;
                return;
            }

            for (const controller of this.generationControllers) {
                controller.abort();
            }

            this.generationControllers = [];
            this.stopProcessing();
            this.stopActiveRun();
            this.markProcessingMessagesStopped(includeAgents);
            toast.success(__('Generation stopped.'));
            this.isStoppingGeneration = false;
        },

        async submit() {
            if (!this.canContinueConversation) {
                return;
            }

            // A precision or a queued message goes to the Agent, not to the chat:
            // it must not wait for the chat to finish its handoff sentence, or it
            // is silently dropped (recette 26/09). Only a chat turn waits.
            const toAgent = !this.resumingMessageId && this.composerRoute !== 'chat' && this.agentWorking;
            if (this.hasActiveGeneration && !toAgent) {
                return;
            }

            if (this.resumingMessageId) {
                const message = (this.conversation?.messages || []).find(row => row.id === this.resumingMessageId);
                const thread = this.messageController(message);
                if (!thread?.canSteer() || thread.busy || (thread.revoked() && !thread.confirmResume) || !this.prompt?.trim()) return;
                if (this.files.length || this.recording) {
                    this.error(__('To attach new documents, start a new request.'));
                    return;
                }
                thread.resumePrompt = this.prompt;
                await thread.resume();
                if (!thread.error) {
                    this.prompt = '';
                    this.resumingMessageId = null;
                }
                return;
            }

            if (this.agentWorking && this.composerRoute !== 'chat') {
                if (!this.prompt?.trim() || this.sendingAgentMessage) return;
                if (this.files.length || this.recording || this.libraryAttachments?.length) {
                    this.error(__('Send the attachments to the chat, or remove them before adding details to the Agent’s work.'));
                    return;
                }
                if (this.composerRoute === 'queue') {
                    this.queue.push({ id: crypto.randomUUID(), text: this.prompt.trim() });
                    this.prompt = '';
                    return;
                }
                const thread = this.activeAgentThreads[0];
                if (!thread) return;
                this.sendingAgentMessage = true;
                try {
                    const item = { id: crypto.randomUUID(), text: this.prompt.trim(), source: 'composer',
                        agentMissionId: thread.missionId, commandKey: crypto.randomUUID() };
                    this.queue.push(item);
                    this.saveQueue();
                    this.prompt = '';
                    await this.sendQueuedNow(item);
                } finally {
                    this.sendingAgentMessage = false;
                }
                return;
            }

            if (!this.agentWorking && this.composerRoute !== 'chat') this.composerRoute = 'chat';
            this.planDeclined = false;

            const runnableModel = this.resolveRunnableModel(this.adapter?.model?.key);
            if (!runnableModel) {
                return;
            }

            if (!this.adapter?.model?.granted) {
                this.error(__('No chat models are available on your plan.'));
                return;
            }

            // Hand-off mode: this composer is hosted outside the Chat, where no
            // answer could be read. Nothing is generated here — the message
            // travels to the Chat, which sends it and streams the reply.
            if (this.handoff) {
                await this.handOff(runnableModel);

                return;
            }

            if (!this.canSend) {
                return;
            }

            const promptText = this.prompt || '';
            const quote = this.quote;
            // Comments staged in the Canvas panel ride on this message rather
            // than each firing one of their own.
            const comments = this.$store?.canvas?.toPayload?.() || [];
            const selectedWorkFolderId = this.selectedWorkFolderId;
            // Scoped to this instance's own thread, never the document: the
            // Chat page and the floating side panel each render `.message`
            // elements, and a document-wide lookup handed one conversation's
            // last message to the other as parent_id — a guaranteed 404.
            const parentId = this.lastPersistedMessageId();

            this.isProcessing = true;
            this.startActiveRun({
                prompt: promptText,
                parentId,
                quote,
                addUser: Boolean(promptText || this.recording || this.files.length || comments.length),
                restorePrompt: Boolean(promptText),
                queuedItemId: this.queuedChatItemId,
                idempotencyKey: this.queue.find(item => item.id === this.queuedChatItemId)?.chatKey,
            });
            this.prompt = null;
            this.quote = null;

            if (!this.conversation || String(this.conversation.id || '').startsWith('tmp-')) {
                try {
                    await this.createConversation();
                } catch (error) {
                    this.stopProcessing();
                    this.stopActiveRun({ failed: true });
                    return;
                }
            }

            let data = new FormData();
            if (promptText) {
                data.append('content', promptText);
            }
            data.append('model', runnableModel);
            this.rememberModel();

            if (comments.length) {
                data.append('comments', JSON.stringify(comments));
            }
            appendReasoningToFormData(data, this.reasoning);

            if (this.recording) {
                data.append('recording', this.recording);
            }

            if (this.assistant?.id) {
                data.append('assistant_id', this.assistant.id);
            }

            if (quote) {
                data.append('quote', quote);
            }

            if (selectedWorkFolderId) {
                data.append('work_folder_id', selectedWorkFolderId);
            }

            if (this.showsAgentControls()) {
                data.append('authorization_mode', this.agentModeId());
            }

            // L'Agent choisi vaut pour ce message : le suivant repart en automatique.
            if (this.selectedAgentId) {
                data.append('agent_id', this.selectedAgentId);
                this.selectedAgentId = null;
            }

            if (parentId) {
                data.append('parent_id', parentId);
            }

            for (const file of this.files) {
                data.append('files[]', file);
            }

            for (const item of this.libraryAttachments) {
                data.append('library_item_ids[]', item.id);
            }

            const brief = this.studioBrief();
            if (brief) {
                data.append('studio', JSON.stringify(brief));
            }

            await this.ask(data);
        },

        async handOff(model) {
            const prompt = this.prompt || '';

            if (!prompt && !this.files.length) {
                return;
            }

            this.isProcessing = true;

            const workFolderId = this.selectedWorkFolderId || null;
            const ticket = await storeHandoff({
                prompt,
                model,
                reasoning: JSON.parse(JSON.stringify(this.reasoning ?? false)),
                workFolderId,
                files: this.files.map(file => Alpine.raw(file)),
            });

            const target = new URL('/app/chat', window.location.origin);

            if (ticket) {
                target.searchParams.set('handoff', ticket);
            } else {
                // No storage available: the prompt still travels, its
                // attachments cannot.
                target.searchParams.set('q', prompt);

                if (workFolderId) {
                    target.searchParams.set('work_folder_id', workFolderId);
                }
            }

            window.location.href = target.toString();
        },

        async ask(data, url = null) {
            const run = this.activeRun;
            if (!run) {
                return;
            }

            const controller = new AbortController();
            this.generationControllers.push(controller);
            let reader = null;
            let msg = null;
            let terminal = null;

            // Captured up front: the user can open another conversation while
            // this one streams. The server ends at UNREAD, or AWAITING_INPUT
            // when the turn parks on a card; Recents has to agree.
            const streamedConversation = this.conversation;
            let failed = false;
            let parked = false;
            this.setConversationState(streamedConversation, ItemState.PROCESSING);

            try {
                let response = await api.post(
                    url || '/ai/conversations/' + this.conversation.id + '/messages',
                    data,
                    {
                        signal: controller.signal,
                        headers: {
                            'Idempotency-Key': run.idempotencyKey,
                        },
                        errorHandler: false,
                    }
                );

                // Get the readable stream from the response body
                const stream = response.body
                    .pipeThrough(new TextDecoderStream())
                    .pipeThrough(new EventSourceParserStream());

                // Get the reader from the stream
                reader = stream.getReader();

                this.files.forEach(file => this.revokePreview(file));
                this.files = [];
                this.libraryAttachments = [];
                this.removeRecording();
                let index = 0;
                while (true) {
                    index++;
                    if (index >= 100) {
                        this.updateScrollButton();
                        index = 0;
                    }

                    const { value, done } = await reader.read();
                    if (done) {
                        if (!terminal) {
                            const reconciled = await this.refreshConversationAfterStreamError();
                            // Re-read by id: after a refresh `msg` is a detached
                            // copy. `msg` is the last message touched, which may
                            // be the user's; only the answer is « interrupted ».
                            const pending = this.findMessage(
                                (msg?.role === 'assistant' ? msg : this.activeRunAssistantMessage())?.id
                            );
                            if (pending) {
                                pending.isProcessing = false;
                                pending.call = null;
                                pending.generation_incomplete = true;
                                pending.status_label = reconciled
                                    ? null
                                    : __('Response interrupted. You can try again.');
                            }
                            const failureMessage = this.activeRun?.streamError
                                || __('The connection was lost before the response was confirmed.');
                            failed = true;
                            this.stopActiveRun({ failed: true });
                            toast.error(failureMessage);
                            break;
                        }

                        if (terminal.status === 'completed' && terminal.persisted) {
                            // The server says the answer is written. If none of
                            // it reached this message — no deltas applied, or
                            // the message never resolved — the reader would be
                            // left with a blank bubble in front of an answer
                            // that exists. Fetch the stored copy instead.
                            const answer = msg?.role === 'assistant'
                                ? msg
                                : this.activeRunAssistantMessage();
                            if (!answer || this.isMessageEmpty(answer)) {
                                await this.refreshConversationAfterStreamError();
                                this.stopActiveRun();
                                break;
                            }

                            if (msg) {
                                msg.call = null;
                                msg.isProcessing = false;
                                msg.status_label = null;
                                parked = (answer.parts || []).some(
                                    p => isToolPart(p) && isInteractiveTool(p.name) && !p.result
                                );
                                if (this.isMessageVisible(msg.id)) {
                                    this.generateTree(msg.id);
                                }
                            }
                            this.stopActiveRun();
                        } else {
                            const failureMessage = (terminal.message && __(terminal.message))
                                || this.activeRun?.streamError
                                || __('The response couldn’t be generated.');
                            await this.refreshConversationAfterStreamError();
                            failed = terminal.status === 'failed';
                            this.stopActiveRun({ failed: terminal.status === 'failed' });
                            if (terminal.status === 'failed') {
                                toast.error(failureMessage);
                            }
                        }
                        break;
                    }

                    if (value.event == 'phase') {
                        let chunk = JSON.parse(value.data);
                        this.applyGenerationPhase(chunk);
                        await this.$nextTick();
                        continue;
                    }

                    if (value.event === 'text-delta' || value.event === 'token') {
                        const chunk = JSON.parse(value.data);
                        msg = this.findMessage(chunk.attributes.message_id);

                        if (msg) {
                            if (!msg.silent) {
                                const rawDelta = String(chunk.delta ?? chunk.data ?? '');
                                const toolCalls = this.parseToolMarkup(rawDelta);
                                toolCalls.forEach(call => this.ensureToolPart(msg, call));
                                const delta = this.stripToolMarkup(rawDelta);

                                if (delta !== '') {
                                    const parts = msg.parts || (msg.parts = []);
                                    if (parts.length === 0 || parts[parts.length - 1].type !== 'text') {
                                        parts.push({ type: 'text', text: '' });
                                    }
                                    parts[parts.length - 1].text = (parts[parts.length - 1].text || '') + delta;
                                    msg.content = (msg.content || '') + delta;
                                    msg.call = null;
                                    this.markActiveRunWriting(msg);
                                }
                            }

                            msg.isProcessing = true;
                        }

                        await this.$nextTick();
                        continue;
                    }

                    if (
                        value.event === 'reasoning-section-start'
                        || value.event === 'reasoning-delta'
                        || value.event === 'reasoning-token'
                    ) {
                        const chunk = JSON.parse(value.data);
                        msg = this.findMessage(chunk.attributes.message_id);

                        if (msg) {
                            if (!msg.silent) {
                                const parts = msg.parts || (msg.parts = []);
                                if (parts.length === 0 || !['reasoning', 'thinking'].includes(parts[parts.length - 1].type)) {
                                    parts.push({ type: 'reasoning', text: '', sections: [] });
                                }
                                const part = parts[parts.length - 1];
                                part.type = 'reasoning';
                                part.text = part.text || part.content || '';
                                part.sections = part.sections || [];

                                if (value.event === 'reasoning-section-start') {
                                    part.sections.push({ title: chunk.title || null, text: '' });
                                } else {
                                    const delta = String(chunk.delta ?? chunk.data ?? '');
                                    part.text += delta;
                                    const sectionIndex = chunk.sectionIndex
                                        ?? Math.max(0, part.sections.length - 1);
                                    while (part.sections.length <= sectionIndex) {
                                        part.sections.push({ title: null, text: '' });
                                    }
                                    if (chunk.title && !part.sections[sectionIndex].title) {
                                        part.sections[sectionIndex].title = chunk.title;
                                    }
                                    part.sections[sectionIndex].text += delta;
                                }

                                msg.call = { name: 'reasoning' };
                                this.setActiveRunPhase('reasoning');
                            }

                            msg.isProcessing = true;
                        }

                        await this.$nextTick();
                        continue;
                    }

                    if (value.event === 'call' || value.event === 'tool-call') {
                        const chunk = JSON.parse(value.data);
                        msg = this.findMessage(chunk.attributes.message_id);

                        if (msg) {
                            const call = value.event === 'tool-call'
                                ? { id: chunk.id, name: chunk.name, params: chunk.params }
                                : chunk.data;
                            msg.call = call;
                            this.ensureToolPart(msg, call, null);
                            this.setActiveRunPhase('tool', this.getToolLabel({ ...call, result: null }, true));

                            if (this.isMessageVisible(msg.id)) {
                                this.generateTree(msg.id);
                            }
                        }

                        await this.$nextTick();
                        continue;
                    }

                    // A tool call has begun but its arguments are still
                    // streaming. For Canvas that gap is the whole document
                    // being written, so the row and its card appear now.
                    if (value.event === 'tool-start') {
                        const chunk = JSON.parse(value.data);
                        msg = this.findMessage(chunk.attributes.message_id);

                        if (msg) {
                            msg.call = { id: chunk.id, name: chunk.name, params: {} };
                            this.ensureToolPart(msg, msg.call, null);
                            this.setActiveRunPhase('tool', this.getToolLabel({ ...msg.call, result: null }, true));

                            if (this.isMessageVisible(msg.id)) {
                                this.generateTree(msg.id);
                            }
                        }

                        await this.$nextTick();
                        continue;
                    }

                    // Part of the arguments has parsed while the rest is still
                    // being written: lets a Canvas placeholder take the shape
                    // the document will land in. tool-call overwrites this.
                    if (value.event === 'tool-args') {
                        const chunk = JSON.parse(value.data);
                        msg = this.findMessage(chunk.attributes.message_id);

                        if (msg) {
                            if (msg.call && msg.call.name === chunk.name) {
                                msg.call = { ...msg.call, params: { ...(msg.call.params || {}), ...(chunk.params || {}) } };
                            }

                            const started = (msg.parts || []).find(p => isToolPart(p) && p.id === chunk.id);
                            const part = this.ensureToolPart(msg, {
                                id: chunk.id,
                                name: chunk.name,
                                params: { ...(started?.params || {}), ...(chunk.params || {}) },
                            }, null);

                            // Nothing further will be read out of this call
                            // before it completes.
                            if (part && chunk.final === true) {
                                part.argsSettled = true;
                            }

                            if (this.isMessageVisible(msg.id)) {
                                this.generateTree(msg.id);
                            }
                        }

                        await this.$nextTick();
                        continue;
                    }

                    if (value.event === 'call-result' || value.event === 'tool-result') {
                        const chunk = JSON.parse(value.data);
                        msg = this.findMessage(chunk.attributes.message_id);

                        if (msg && !msg.silent) {
                            const result = value.event === 'tool-result' ? chunk.result : chunk.data.result;
                            const name = value.event === 'tool-result' ? chunk.name : chunk.data.name;
                            const id = chunk.id || chunk.data?.id;
                            let parts = msg.parts || (msg.parts = []);
                            if (id) {
                                const existing = parts.find(p => isToolPart(p) && String(p.id || '') === String(id));
                                upsertToolPart(parts, {
                                    id,
                                    name,
                                    params: chunk.params || chunk.data?.params || existing?.params || {},
                                    result,
                                });
                            }

                            // The editor next to this chat brings the text it
                            // shows to what the assistant wrote.
                            if (name === 'editor_document_edit') {
                                try {
                                    window.dispatchEvent(new CustomEvent('editor-document-agent-edit', {
                                        detail: JSON.parse(result),
                                    }));
                                } catch (e) {
                                    // A refused edit reports itself in the activity row.
                                }
                            }

                            if (name === 'canvas_create' || name === 'canvas_update') {
                                try {
                                    const written = JSON.parse(result);

                                    // A document whose kind puts it in the
                                    // thread is already on screen under the
                                    // reply; only a long-form one opens the panel.
                                    if (!written.kind || written.kind === 'document') {
                                        this.openCanvas(written);
                                    }
                                } catch (e) {
                                    // A failed write reports its error through
                                    // the activity row.
                                    this.$store?.canvas?.close();
                                }
                            }
                        }

                        continue;
                    }

                    if (value.event == 'message') {
                        msg = JSON.parse(value.data);

                        if (!msg.parts) {
                            msg.parts = [];
                        }

                        msg.content = msg.content || '';
                        // Only an assistant message is still being written: a
                        // user message with no text (voice note, files only)
                        // marked as processing locked the composer for good.
                        // A message we already hold is an update, not a new
                        // turn: resuming a questions card re-sends the message
                        // that asked, and it would otherwise shimmer forever.
                        const held = this.map?.get(msg.id);
                        if (!msg.content && msg.role === 'assistant' && (!held || held.isProcessing)) {
                            msg.isProcessing = true;
                        }

                        this.addMessage(msg);

                        if (msg.role === 'user') {
                            // The staged Canvas comments now live on this message.
                            this.clearComments();
                            this.scrollToMessage(msg.id);
                        }

                        continue;
                    }

                    if (value.event === 'source') {
                        const chunk = JSON.parse(value.data);
                        msg = this.findMessage(chunk.attributes.message_id);

                        if (msg && !msg.silent) {
                            msg.parts.push({
                                type: 'source',
                                url: chunk.url,
                                title: chunk.title || null,
                                snippet: chunk.snippet || null,
                            });
                            msg.isProcessing = true;
                        }

                        await this.$nextTick();
                        continue;
                    }

                    if (value.event === 'finish') {
                        const raw = JSON.parse(value.data);
                        terminal = normalizeFinishPayload(raw.data || raw);
                        if (!terminal) {
                            throw new Error('Invalid terminal generation event.');
                        }

                        if (terminal.runId && this.activeRun) {
                            this.activeRun.serverRunId = terminal.runId;
                        }
                        if (terminal.messageId) {
                            msg = this.findMessage(terminal.messageId) || msg;
                        }
                        continue;
                    }

                    if (value.event == 'error') {
                        let payload = {};
                        try {
                            payload = JSON.parse(value.data);
                        } catch {
                            payload = { message: __('The response couldn’t be generated.') };
                        }
                        // The server writes failure texts in English.
                        if (typeof payload.message === 'string' && payload.message) {
                            payload.message = __(payload.message);
                        }
                        if (this.activeRun) {
                            this.activeRun.streamError = payload.message
                                || __('The response couldn’t be generated.');
                        }
                        const target = msg || this.activeRunAssistantMessage();
                        if (target) {
                            target.parts = target.parts || [];
                            const part = {
                                type: 'error',
                                code: payload.code || 'generation_failed',
                                message: payload.message || __('The response couldn’t be generated.'),
                                retryable: payload.retryable === true,
                                // Identifies the failed run in the server logs.
                                // `correlation_id` is what the stream layer
                                // sends when the failure never reached a run.
                                reference: payload.reference || payload.correlation_id || null,
                            };
                            target.parts.push(part);
                            // Kept on the run: a successful refresh replaces
                            // every message with its server copy, which does
                            // not carry the error part.
                            if (this.activeRun) {
                                this.activeRun.streamErrorPart = { messageId: target.id, part };
                            }
                        }
                        await this.$nextTick();
                        continue;
                    }
                }
            } catch (error) {
                if (error?.name === 'AbortError') {
                    this.stopProcessing();
                    this.stopActiveRun();
                    this.markProcessingMessagesStopped();
                    return;
                }

                failed = true;
                this.stopActiveRun({ failed: true });
                await this.refreshConversationAfterStreamError();
                this.error(error);
            } finally {
                this.setConversationState(
                    streamedConversation,
                    failed
                        ? ItemState.FAILED
                        : (parked ? ItemState.AWAITING_INPUT : ItemState.UNREAD)
                );
                this.isProcessing = false;
                if (reader) {
                    try {
                        reader.releaseLock();
                    } catch {
                        // Stream may already have released its lock.
                    }
                }
                this.generationControllers = this.generationControllers.filter(item => item !== controller);
                // The balance and the session-limit banner read the workspace
                // store; a generation just charged it.
                state.refreshWorkspace();
            }
        },

        updateScrollButton() {
            if (!this.contentElement) return;

            const { scrollHeight, scrollTop, clientHeight } = this.contentElement;
            const atBottom = scrollHeight - scrollTop - clientHeight < this.scrollThreshold;
            this.showScrollButton = !atBottom && !!this.conversation && this.tree.length > 0;
        },

        measurePinnedBarOffset() {
            const content = this.contentElement;

            if (!content) {
                this.pinnedBarOffset = 0;
                return;
            }

            let offset = 0;
            for (const child of content.children) {
                if (child.hasAttribute('data-chat-pinned-actions')) {
                    continue;
                }

                if (getComputedStyle(child).position !== 'sticky') {
                    continue;
                }

                offset += child.getBoundingClientRect().height;
            }

            this.pinnedBarOffset = Math.round(offset);
        },

        getScrollOffset() {
            return 16;
        },

        scrollToMessage(messageId, behavior = 'smooth') {
            if (!this.contentElement) return;

            this.$nextTick(() => {
                // Scoped like lastPersistedMessageId(): with two chat instances
                // on one page, a document-wide match could scroll this one to a
                // message that belongs to the other.
                const scope = this.$refs.messages || this.contentElement;
                const el = scope.querySelector(`.message[data-id="${messageId}"]`);

                if (!el) return;

                const offset = this.getScrollOffset();
                const elTop = el.getBoundingClientRect().top;
                const containerTop = this.contentElement.getBoundingClientRect().top;
                const scrollTop = this.contentElement.scrollTop + (elTop - containerTop) - offset;

                this.contentElement.scrollTo({ top: scrollTop, behavior });
                setTimeout(() => this.updateScrollButton(), behavior === 'smooth' ? 300 : 0);
            });
        },

        scrollToBottom() {
            const target = this.$refs.messages || this.contentElement;

            if (!target) return;

            this.$nextTick(() => {
                target.scrollTo({
                    top: target.scrollHeight,
                    behavior: 'smooth'
                });

                setTimeout(() => this.updateScrollButton(), 300);
            });
        },

        errorMessage(error) {
            if (!error) {
                return __('An unexpected error occurred.');
            }

            if (typeof error === 'string') {
                return error;
            }

            // Un code technique (« mission_resource_not_found ») n'est pas un
            // message : le travail d'Agent a ses propres phrases.
            const code = error?.response?.data?.code ?? error?.response?.data?.message;
            if (typeof code === 'string' && /^[a-z][a-z0-9_:]*$/.test(code)) {
                return friendlyError({ code });
            }

            if (typeof error?.response?.data?.message === 'string') {
                return error.response.data.message;
            }

            if (typeof error?.data?.message === 'string') {
                return error.data.message;
            }

            // fetch() rejects with a TypeError when the network drops: its
            // text (« Failed to fetch ») is the browser's, not ours.
            if (error instanceof TypeError) {
                return __('Can’t reach the server. Check your connection and try again.');
            }

            // A non-JSON failure (proxy page, 413, 5xx) only has a statusText.
            if (error?.response) {
                return __('The server couldn’t process the request. Try again in a moment.');
            }

            if (typeof error?.message === 'string' && error.message.trim() !== '') {
                return error.message;
            }

            return __('An unexpected error occurred.');
        },

        error(error) {
            this.stopProcessing();
            toast.error(this.errorMessage(error));
            console.error(error);
            this.generateTree();
        },

        async createConversation() {
            const pendingWorkFolder = this.workFolder;
            const pendingModel = this.adapter?.model?.key || null;
            const pendingReasoning = this.reasoning;
            // Only this run's bubbles travel: a temporary message left over
            // from an earlier failed send would otherwise be shown twice.
            const pendingRunIds = this.activeRunMessageIds();
            const pendingRunMessages = (this.conversation?.messages || [])
                .filter(message => pendingRunIds.includes(message.id));
            // Private mode rides on the request header: the server makes the
            // conversation temporary.
            let resp = await api.post(this.conversationEndpoint || '/ai/conversations', {});
            let conversation = this.normalizeConversation(resp.data);

            if (pendingRunMessages.length > 0) {
                conversation.messages.push(...pendingRunMessages.map(message => ({
                    ...message,
                    conversation: conversation.id,
                })));
            }

            if (!this.disableHistory && !conversation.is_temporary) {
                this.applyConversationUpdate(conversation);
            }
            this.select(conversation);
            if (pendingModel) {
                this.applyModel(pendingModel);
                if (this.adapter?.model?.key === pendingModel) {
                    this.reasoning = pendingReasoning;
                }
            }
            if (this.activeRun) {
                this.activeRun.conversationId = conversation.id;
            }

            if (pendingWorkFolder) {
                this.chooseWorkFolder(pendingWorkFolder);
            }
        },


        async refreshConversationAfterStreamError() {
            const streamError = this.activeRun?.streamErrorPart || null;
            const conversationId = this.conversation?.id;
            if (!conversationId || String(conversationId).startsWith('tmp-')) {
                return false;
            }

            try {
                const response = await api.get(
                    `/library/conversations/${conversationId}`,
                    {},
                    { errorHandler: false, cache: 'no-store' }
                );
                const conversation = this.normalizeConversation(response.data);
                if (!conversation?.id) {
                    return false;
                }

                if (!this.disableHistory && !conversation.is_temporary) {
                    this.applyConversationUpdate(conversation);
                }

                this.select(conversation);

                // The server copy has no error part: put it back on the
                // message it was reported for, so the failure stays visible.
                const failed = streamError ? this.findMessage(streamError.messageId) : null;
                if (failed) {
                    failed.parts = failed.parts || [];
                    if (!failed.parts.some(part => part.type === 'error')) {
                        failed.parts.push(streamError.part);
                    }
                    failed.isProcessing = false;
                }

                return true;
            } catch (refreshError) {
                console.error('Unable to refresh conversation after stream failure.', refreshError);
                return false;
            }
        },

        messagePlainText(message) {
            if (!message) {
                return '';
            }

            if (Array.isArray(message.parts) && message.parts.length > 0) {
                const text = message.parts
                    .filter(part => part.type === 'text')
                    .map(part => part.text ?? part.content ?? '')
                    .join('');

                if (text.trim() !== '') {
                    return text;
                }
            }

            return message.content || '';
        },

        save(conversation, attempt = 0) {
            if (!conversation?.id || this.isTemporaryConversation(conversation)) {
                return;
            }

            let data = {};

            // Only include title if it's not null
            if (typeof conversation.title === 'string') {
                data.title = conversation.title;
            }

            let meta = {};
            let lastMessage = this.getLastMessage();
            if (typeof lastMessage?.id === 'string' && lastMessage.id.trim() !== '') {
                meta.last_message_id = lastMessage.id;
            }

            const selectedWorkFolderId = this.selectedWorkFolderId;

            if (typeof selectedWorkFolderId === 'string' && selectedWorkFolderId.trim() !== '') {
                meta.work_folder_id = selectedWorkFolderId;
            } else if (Object.prototype.hasOwnProperty.call(conversation.meta || {}, 'work_folder_id')) {
                meta.work_folder_id = '';
            }

            if (Object.keys(meta).length > 0) {
                data.meta = meta;
            }

            if (Object.keys(data).length === 0) {
                return;
            }

            api.post(`/library/conversations/${conversation.id}`, data, { errorHandler: false })
                .then((resp) => {
                    this.applyConversationUpdate(resp.data);
                })
                .catch((error) => {
                    console.error('Unable to save conversation metadata.', error);

                    if (attempt < 2) {
                        window.setTimeout(() => {
                            this.save(conversation, attempt + 1);
                        }, 800 * (attempt + 1));
                    } else {
                        toast.error(__('Couldn’t save the conversation context.'));
                    }
                });
        },

        enter(e) {
            // Enter confirms a candidate in an IME (Japanese, Chinese, Korean…);
            // it is not a send. 229 is what older engines report instead.
            if (e.isComposing || e.keyCode === 229) {
                return;
            }

            if (e.key === 'Enter' && !e.shiftKey && !this.hasActiveGeneration && this.canSend) {
                e.preventDefault();
                this.submit();
            }
        },

        async paste(e) {
            if (!this.adapter || this.adapter.file_types.length === 0) {
                return; // Allow default paste behavior if no file types are supported
            }

            const files = [];
            const items = e.clipboardData.items;

            for (let i = 0; i < items.length; i++) {
                if (items[i].kind === 'file') {
                    const file = items[i].getAsFile();

                    if (file) {
                        files.push(file);
                    }
                }
            }

            if (files.length > 0) {
                e.preventDefault();
                await this.addFiles(files);
            }
        },

        async addFiles(fileList) {
            // Every drop is told once: a file that silently vanished from the
            // composer looked like an attached one to the person sending.
            for (const f of fileList) {
                if (this.files.length + this.libraryAttachments.length >= this.maxFiles) {
                    toast.error(__('You can attach up to :count files.').replace(':count', this.maxFiles));
                    break;
                }

                let file = f;

                if (needsImageNormalization(file)) {
                    try {
                        file = await normalizeImageFile(file);
                    } catch {
                        toast.error(__('Couldn’t read the image :name.').replace(':name', f.name));
                        continue;
                    }
                }

                if (!isFileTypeAllowed(file, this.adapter?.file_types || [])) {
                    toast.error(__('Unsupported file type: :name').replace(':name', file.name));
                    continue;
                }

                if (file.size > CHAT_MAX_FILE_BYTES) {
                    toast.error(__(':name exceeds the 25 MB size limit.').replace(':name', file.name));
                    continue;
                }

                const total = this.files.reduce((sum, existing) => sum + (existing.size || 0), 0);
                if (total + file.size > CHAT_MAX_TOTAL_BYTES) {
                    toast.error(__('Attachments can’t exceed 50 MB in total.'));
                    break;
                }

                file.extension = file.name.split('.').pop();
                file.id = file.name + file.lastModified + file.size;

                if (!this.files.some(existing => existing.id === file.id)) {
                    this.files.push(file);
                }
            }
        },

        removeFile(index) {
            const [file] = this.files.splice(index, 1);
            this.revokePreview(file);
            if (this.files.length === 0) {
                this.attachmentsExpanded = false;
            }
        },

        removeRecording() {
            this.revokePreview(this.recording);
            this.recording = null;
        },

        copy(message) {
            const content = this.messagePlainText(message);

            if (navigator.clipboard?.writeText) {
                navigator.clipboard.writeText(content)
                    .then(() => {
                        toast.success(__('Copied to clipboard!'));
                    });
                return;
            }

            const textarea = document.createElement('textarea');
            textarea.value = content;
            textarea.style.position = 'fixed';
            textarea.style.opacity = '0';
            document.body.appendChild(textarea);
            textarea.select();
            document.execCommand('copy');
            textarea.remove();
            toast.success(__('Copied to clipboard!'));
        },

        openMessageInEditor(message) {
            if (!message?.id) {
                return;
            }

            api.post('/editor/documents/from-message', { message_id: message.id })
                .then(response => {
                    if (response.data?.id) {
                        window.location.href = `/app/editor/${response.data.id}`;
                    }
                });
        },

        handleTextSelection() {
            if (!this.$refs.quote) return;

            this.$refs.quote.classList.add('hidden');
            this.$refs.quote.classList.remove('flex');

            let selection = window.getSelection();

            if (selection.rangeCount <= 0) {
                return;
            }

            let range = selection.getRangeAt(0);
            // Rendered text, not the DOM's: stringifying the range would drag
            // in hidden nodes and the citation chips.
            let text = selectionText(range);

            if (text.trim() == '') {
                return;
            }

            // Verify selection is within an assistant message's content div
            let ancestor = range.commonAncestorContainer;
            let contentEl = ancestor.nodeType === Node.TEXT_NODE
                ? ancestor.parentElement
                : ancestor;
            contentEl = contentEl?.closest?.('.content');
            if (!contentEl) return;

            let messageEl = contentEl.closest('.message[data-role="assistant"]');
            if (!messageEl) return;

            // The mouseup listener is on `document`, so both chat instances on
            // a page see every selection. Without this the page's instance
            // claimed text selected inside the floating panel and would have
            // branched a side discussion from the wrong conversation.
            let ownScope = this.$refs.messages || this.contentElement;
            if (ownScope && !ownScope.contains(messageEl)) return;

            // V5: the button sits over the start of the selection, placed in
            // its parent's coordinates so it scrolls with the thread.
            let startNode = range.startContainer;
            let startOffset = range.startOffset;

            let rect;
            if (startNode.nodeType === Node.TEXT_NODE) {
                let tempRange = document.createRange();
                tempRange.setStart(startNode, startOffset);
                tempRange.setEnd(startNode, Math.min(startOffset + 1, startNode.length));
                rect = tempRange.getBoundingClientRect();
            } else if (startNode.nodeType === Node.ELEMENT_NODE) {
                rect = startNode.getBoundingClientRect();
            }

            if (!rect) return;

            let container = this.$refs.quote.parentElement;
            let containerRect = container.getBoundingClientRect();

            this.$refs.quote.style.top = (rect.top - containerRect.top + container.scrollTop) + 'px';
            this.$refs.quote.style.left = (rect.left - containerRect.left + container.scrollLeft) + 'px';

            this.$refs.quote.classList.add('flex');
            this.$refs.quote.classList.remove('hidden');

            this.$refs.quote.dataset.value = text;
        },

        /**
         * Opens the floating panel on a side discussion about the selected
         * passage, without disturbing the conversation it came from.
         */
        startSideDiscussion() {
            const seed = String(this.$refs.quote?.dataset.value || '').trim();

            this.hideQuoteBar();
            window.getSelection()?.removeAllRanges?.();

            if (!seed || !this.conversation?.id) {
                return;
            }

            window.dispatchEvent(new CustomEvent('brainstorm-open', {
                detail: {
                    seed,
                    context: this.conversation.id,
                    // Without a target the panel's « use this » button has
                    // nowhere to write, so it silently did nothing.
                    target: 'chat-prompt',
                    label: __('Side conversation'),
                },
            }));
        },

        hideQuoteBar() {
            if (!this.$refs.quote) {
                return;
            }

            this.$refs.quote.dataset.value = null;
            this.$refs.quote.classList.add('hidden');
            this.$refs.quote.classList.remove('flex');
        },

        selectQuote() {
            this.quote = this.$refs.quote.dataset.value;
            this.$refs.quote.dataset.value = null;

            this.$refs.quote.classList.add('hidden');
            this.$refs.quote.classList.remove('flex');

            // Clear selection
            window.getSelection().removeAllRanges();
        },

        regenerate(message, model = null, assistant = null) {
            if (this.hasActiveGeneration) {
                return;
            }

            if (message.agent) {
                this.prepareMessageResume(message);
                return;
            }

            if (!message.parent_id) {
                return;
            }

            let parentMessage = this.conversation.messages.find(
                msg => msg.id === message.parent_id
            );

            if (!parentMessage) {
                return;
            }

            const runnableModel = this.resolveRunnableModel(model || message.model, true);
            if (!runnableModel) {
                return;
            }

            // Retrying a failed bubble the server never stored: drop it, or
            // the retry would sit beside it as a « 1/2 » branch.
            if (message.temporary) {
                this.conversation.messages = this.conversation.messages.filter(item => item.id !== message.id);
                this.map?.delete(message.id);
            }

            let data = new FormData();
            data.append('parent_id', parentMessage.id);
            data.append('model', runnableModel);
            appendReasoningToFormData(data, this.reasoning);

            if (assistant) {
                data.append('assistant_id', assistant.id);
            }

            this.isProcessing = true;
            this.startActiveRun({
                parentId: parentMessage.id,
                addUser: false,
                restorePrompt: false,
            });
            return this.ask(data);
        },

        edit(message, content) {
            if (this.hasActiveGeneration) {
                return;
            }

            const runnableModel = this.resolveRunnableModel(message.model, true);
            if (!runnableModel) {
                return;
            }

            let data = new FormData();

            data.append('model', runnableModel);
            data.append('content', content);
            appendReasoningToFormData(data, this.reasoning);

            if (message.parent_id) {
                data.append('parent_id', message.parent_id);
            }

            if (message.assistant?.id) {
                data.append('assistant_id', message.assistant.id);
            }

            if (message.quote) {
                data.append('quote', message.quote);
            }

            this.isProcessing = true;
            this.startActiveRun({
                prompt: content,
                parentId: message.parent_id || null,
                quote: message.quote || null,
                addUser: true,
                restorePrompt: true,
            });
            return this.ask(data);
        },

        remove(conversation) {
            // The server keeps generating (and billing) a stream whose client
            // merely went away; abort it before the conversation disappears.
            if (this.hasActiveGeneration || this.activeAgentThreads.length) {
                this.stopAllGenerations(true);
            }

            this.isDeleting = true;

            api.delete(`/library/conversations/${conversation.id}`)
                .then(() => {
                    this.conversation = false;
                    window.modal.close();

                    toast.show(__('Conversation has been deleted successfully.'), 'ti ti-trash');
                    this.isDeleting = false;

                    if (!this.preserveCurrentUrl) {
                        let url = new URL(window.location.href);
                        url.pathname = '/app/chat/';
                        window.history.pushState({}, '', url);
                    }

                    this.history = (this.history || []).filter(item => item.id !== conversation.id);

                    setTimeout(() => this.conversation = null, 100);
                })
                .catch(error => this.isDeleting = false);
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

        search(query, object, type) {
            query = query.trim().toLowerCase();

            if (!query) {
                return true;
            }

            let fields = [];

            if (type == 'assistant') {
                fields = ['name', 'expertise', 'description'];
            } else if (type == 'adapter') {
                fields = [
                    'name',
                    'model.name',
                    'model.description',
                    'model.chat_category_label',
                    'model.chat_category_description',
                ];
            }

            for (let field of fields) {
                const value = this.getNestedValue(object, field);
                if (value && typeof value === 'string' && value.toLowerCase().includes(query)) {
                    return true;
                }
            }

            return false;
        },

        selectAssistant(assistant) {
            this.assistant = assistant;
            window.modal.close();

            if (!this.conversation && !this.preserveCurrentUrl) {
                let url = new URL(window.location.href);
                url.pathname = '/app/chat/' + (assistant?.id || '');
                window.history.pushState({}, '', url);
            }

            if (
                !assistant
                || !this.assistants
                || this.assistants.length === 0
                || !this.assistants.find(a => a.id === assistant.id)
            ) {
                return;
            }

            if (this.assistant.model) {
                this.applyModel(this.assistant.model);
            }
        },

        toolKey(item) {
            switch (item.object) {
                case 'image':
                    return 'imagine';

                case 'video':
                    return 'video';

                case 'speech':
                    return 'voiceover';

                case 'composition':
                    return 'composer';

                case 'transcription':
                    return 'transcriber';

                // The Writer form is gone; documents open in the Editor.
                case 'document':
                    return 'editor';

                default:
                    return 'library';
            }
        },

        chooseAdapter(adapter) {
            if (this.options) {
                this.options.adapter = adapter;

                if (this.assistants?.length > 0) {
                    window.modal.open(this.modalName('chat-options'));
                } else {
                    this.applyOptions();
                }
            } else {
                this.applyModel(adapter.model.key)
                window.modal.close();
            }
        },

        chooseAssistant(asssitant) {
            if (this.options) {
                this.options.assistant = asssitant;
                this.options.model = asssitant?.model || this.options.model;
                window.modal.open(this.modalName('chat-options'));
            } else {
                this.selectAssistant(asssitant)
                window.modal.close();
            }
        },

        /**
         * Namespaces a modal name to this chat instance.
         *
         * Templates call it too, so the same name resolves identically whether
         * it is opened from JS or from an inline handler.
         */
        modalName(name) {
            return this.modalPrefix + name;
        },

        /**
         * Id of the last message actually saved in *this* conversation, used as
         * the parent of the next one.
         *
         * Walks this instance's own thread, so the Chat page and the floating
         * side panel never hand each other a parent. Optimistic messages carry
         * a temporary id the server never saw: they are skipped up the chain
         * rather than returning nothing, which would open a second root.
         */
        lastPersistedMessageId() {
            let message = this.getLastMessage();

            while (message && String(message.id).startsWith('tmp-')) {
                message = message.parent_id ? this.map?.get(message.parent_id) : null;
            }

            return message?.id || null;
        },

        showOptions(message) {
            if (message) {
                let adapter = this.findAdapter(message.model) || this.adapter;

                this.options = {
                    assistant: message.assistant,
                    message: message,
                    adapter: adapter,
                };


                window.modal.open(this.modalName('chat-options'));
                return;
            } else {
                this.options = null;
                this.openAssistantList();
            }
        },

        applyOptions() {
            if (this.hasActiveGeneration || !this.options?.message || !this.options?.adapter?.model?.key) {
                return;
            }

            this.regenerate(
                this.options.message,
                this.options.adapter.model.key,
                this.options.assistant
            );

            this.options = null;
            window.modal.close();
        },

        getMicrophoneUnavailableMessage() {
            if (!window.isSecureContext) {
                return __('Microphone recording requires a secure context. Use HTTPS, or localhost for local development.');
            }

            if (!navigator.mediaDevices?.getUserMedia || !window.MediaRecorder) {
                return __('Audio recording isn’t supported in this browser.');
            }

            return null;
        },

        ensureAudioContext() {
            if (this.audioContext) {
                return true;
            }

            const AudioContextClass = window.AudioContext || window.webkitAudioContext;
            if (!AudioContextClass) {
                return false;
            }

            this.audioContext = new AudioContextClass();
            return true;
        },

        startRecording() {
            const unavailableMessage = this.getMicrophoneUnavailableMessage();
            if (unavailableMessage) {
                this.error(unavailableMessage);
                return;
            }

            if (!this.ensureAudioContext()) {
                this.error(__('Audio recording isn’t supported in this browser.'));
                return;
            }

            navigator.mediaDevices.getUserMedia({ audio: true })
                .then(stream => {
                    this.mediaStream = stream;
                    const mimeType = selectMediaRecorderMimeType(window.MediaRecorder);
                    const recorderOptions = { audioBitsPerSecond: 128000 };
                    if (mimeType) {
                        recorderOptions.mimeType = mimeType;
                    }

                    try {
                        this.mediaRecorder = new MediaRecorder(stream, recorderOptions);
                    } catch (error) {
                        stream.getTracks().forEach(track => track.stop());
                        this.mediaStream = null;
                        throw error;
                    }
                    this.isRecording = true;

                    this.audioChunks = [];

                    // Resume the pre-initialized audio context if suspended
                    if (this.audioContext.state === 'suspended') {
                        this.audioContext.resume();
                    }

                    this.audioSource = this.audioContext.createMediaStreamSource(stream);
                    this.analyser = this.audioContext.createAnalyser();
                    this.analyser.fftSize = 32;
                    this.audioSource.connect(this.analyser);

                    this.dataArray = new Uint8Array(this.analyser.frequencyBinCount);
                    this.updateVisualizer();

                    this.mediaRecorder.ondataavailable = (event) => {
                        this.audioChunks.push(event.data);
                    };

                    this.mediaRecorder.onstop = async () => {
                        const recordedBlob = new Blob(
                            this.audioChunks,
                            { type: this.mediaRecorder?.mimeType || mimeType || 'audio/webm' }
                        );
                        const fileSpec = recordedAudioFileSpec(recordedBlob.type);

                        try {
                            if (!fileSpec.needsTranscoding) {
                                this.recording = new File(
                                    [recordedBlob],
                                    `voice_sample.${fileSpec.extension}`,
                                    { type: fileSpec.mimeType }
                                );
                            } else {
                                const AudioContextClass = window.AudioContext || window.webkitAudioContext;
                                this.decodingAudioContext = new AudioContextClass();
                                const arrayBuffer = await recordedBlob.arrayBuffer();
                                const audioBuffer = await this.decodingAudioContext.decodeAudioData(arrayBuffer);
                                const wavBlob = await this.audioBufferToWav(audioBuffer);

                                this.recording = new File([wavBlob], 'voice_sample.wav', {
                                    type: 'audio/wav'
                                });
                            }
                        } catch (error) {
                            console.error('Unable to decode microphone recording.', error);
                            this.error(__('An unexpected error occurred. Please try again later.'));
                        } finally {
                            if (this.decodingAudioContext) {
                                await this.decodingAudioContext.close().catch(() => {});
                                this.decodingAudioContext = null;
                            }
                            this.cleanupAudioResources(false);
                        }
                    };

                    this.mediaRecorder.start();

                    let seconds = 0;
                    this.recordingTimer = setInterval(() => {
                        seconds++;
                        const minutes = Math.floor(seconds / 60);
                        const remainingSeconds = seconds % 60;
                        this.recordingTime = `${minutes.toString().padStart(2, '0')}:${remainingSeconds.toString().padStart(2, '0')}`;

                        // Stop recording after 600 seconds
                        if (seconds >= 600) {
                            this.stopRecording();
                        }
                    }, 1000);
                })
                .catch(error => {
                    console.error(error);
                    this.cleanupAudioResources(false);
                    this.error(__('Couldn’t access the microphone. Check your browser permissions.'));
                });
        },

        updateVisualizer() {
            if (!this.isRecording) return;

            this.analyser.getByteFrequencyData(this.dataArray);

            // Get average volume level
            const average = Array.from(this.dataArray).slice(0, 10).reduce((a, b) => a + b, 0) / 10;
            const normalizedValue = average / 255;

            // Calculate how many bars should be active based on volume
            const activeBars = Math.floor(normalizedValue * this.visualizerBars.length);

            // Update bars active state and heights
            this.visualizerBars.forEach((bar, index) => {
                bar.active = index < activeBars;

                // Create wave-like pattern
                let baseHeight = 20; // minimum height
                let maxVariation = 12; // maximum additional height

                // Create a wave pattern using sine function
                let waveHeight = Math.sin((Date.now() / 200) + (index * 0.8)) * maxVariation;

                // If bar is active, add the wave height
                if (bar.active) {
                    bar.height = baseHeight + Math.abs(waveHeight);
                } else {
                    // Inactive bars maintain minimum height
                    bar.height = baseHeight;
                }
            });

            this.animationFrame = requestAnimationFrame(() => this.updateVisualizer());
        },

        stopRecording({ discard = false } = {}) {
            if (this.mediaRecorder && this.mediaRecorder.state !== 'inactive') {
                if (discard) {
                    this.mediaRecorder.onstop = null;
                    this.audioChunks = [];
                }
                this.mediaRecorder.stop();
            }

            this.cleanupAudioResources(false);
        },

        cleanupAudioResources(closeContext = false) {
            this.mediaStream?.getTracks().forEach(track => track.stop());
            this.mediaStream = null;

            if (this.animationFrame) {
                cancelAnimationFrame(this.animationFrame);
                this.animationFrame = null;
            }

            clearInterval(this.recordingTimer);
            this.recordingTimer = null;
            this.recordingTime = '00:00';
            this.isRecording = false;

            this.visualizerBars = this.visualizerBars.map(bar => ({
                ...bar,
                active: false,
                height: 20,
            }));

            this.audioSource?.disconnect();
            this.audioSource = null;
            this.analyser?.disconnect();
            this.analyser = null;
            this.dataArray = null;

            if (closeContext && this.audioContext) {
                this.audioContext.close().catch(() => {});
                this.audioContext = null;
            }
        },

        audioBufferToWav(buffer) {
            const numberOfChannels = buffer.numberOfChannels;
            const sampleRate = buffer.sampleRate;
            const length = buffer.length * numberOfChannels * 2;
            const arrayBuffer = new ArrayBuffer(44 + length);
            const view = new DataView(arrayBuffer);

            // Write WAV header
            const writeString = (view, offset, string) => {
                for (let i = 0; i < string.length; i++) {
                    view.setUint8(offset + i, string.charCodeAt(i));
                }
            };

            writeString(view, 0, 'RIFF');                     // RIFF identifier
            view.setUint32(4, 36 + length, true);            // File length
            writeString(view, 8, 'WAVE');                     // WAVE identifier
            writeString(view, 12, 'fmt ');                    // fmt chunk
            view.setUint32(16, 16, true);                    // Length of fmt chunk
            view.setUint16(20, 1, true);                     // Format type (1 = PCM)
            view.setUint16(22, numberOfChannels, true);      // Number of channels
            view.setUint32(24, sampleRate, true);            // Sample rate
            view.setUint32(28, sampleRate * numberOfChannels * 2, true); // Byte rate
            view.setUint16(32, numberOfChannels * 2, true);  // Block align
            view.setUint16(34, 16, true);                    // Bits per sample
            writeString(view, 36, 'data');                   // data chunk
            view.setUint32(40, length, true);                // Data length

            // Write audio data
            const channelData = [];
            for (let channel = 0; channel < numberOfChannels; channel++) {
                channelData[channel] = buffer.getChannelData(channel);
            }

            let position = 44;  // Starting position after WAV header
            for (let i = 0; i < buffer.length; i++) {
                for (let channel = 0; channel < numberOfChannels; channel++) {
                    const sample = Math.max(-1, Math.min(1, channelData[channel][i]));
                    view.setInt16(position, sample < 0 ? sample * 0x8000 : sample * 0x7FFF, true);
                    position += 2;
                }
            }

            return new Blob([view], { type: 'audio/wav' });
        },

    }));
}
