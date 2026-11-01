'use strict';

import Alpine from 'alpinejs';
import api from './api.js';
import agentApi from './agent-api.js';
import { friendlyError } from './missions.js';
import { runOutcomeClass, runOutcomeLabel } from './run-outcome.js';
import { monthDayOptions, monthlyLabel } from './monthly-label.js';
import '../../css/veille.css';
import '../../css/citation.css';
import { __, p__ } from '../base/translate';
import { bindCitationCardPositioning } from './citations.js';
import {
  WATCH_OPERATIONAL_STATUS_LABELS,
  WATCH_STATUS_LABELS,
  watchOperationalLabel,
  watchOperationalStatus,
} from './watch-labels.js';

export const createWatchDraft = (folderId = '') => ({
  folder_id: folderId,
  name: '',
  mode: 'url',
  topic: '',
  objective: '',
  urls_text: '',
  primary_urls_text: '',
  frequency_minutes: 1440,
  timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC',
  min_confidence: 0.85,
  min_novelty: 0.70,
  notify_urgent: true,
  digest_enabled: true,
  digest_time: '08:00',
});

export const WATCH_SENSITIVITY_PRESETS = Object.freeze({
  recommended: Object.freeze({ confidence: 0.85, novelty: 0.70 }),
  strict: Object.freeze({ confidence: 0.90, novelty: 0.80 }),
  very_strict: Object.freeze({ confidence: 0.95, novelty: 0.90 }),
});

export const resolveWatchSensitivity = (confidence, novelty) => {
  const normalizedConfidence = Number(confidence);
  const normalizedNovelty = Number(novelty);
  return Object.entries(WATCH_SENSITIVITY_PRESETS).find(([, preset]) => (
    Math.abs(normalizedConfidence - preset.confidence) < 0.001
    && Math.abs(normalizedNovelty - preset.novelty) < 0.001
  ))?.[0] || 'custom';
};

export const watchFrequencyLabel = (minutes) => {
  const value = Number(minutes);
  const labels = {
    15: 'every 15 minutes',
    30: 'every 30 minutes',
    60: 'every hour',
    360: 'every 6 hours',
    720: 'every 12 hours',
    1440: 'every day',
    10080: 'every week',
    43200: 'every month',
  };
  if (labels[value]) return __(labels[value]);
  if (value > 0 && value % 1440 === 0) return __('every :count days').replace(':count', value / 1440);
  if (value > 0 && value % 60 === 0) return __('every :count hours').replace(':count', value / 60);
  return __('every :count minutes').replace(':count', value);
};

export const watchTimezoneLabel = (timezone) => {
  const value = String(timezone || 'UTC');
  try {
    const offset = new Intl.DateTimeFormat('fr-FR', {
      timeZone: value,
      timeZoneName: 'shortOffset',
    }).formatToParts(new Date()).find((part) => part.type === 'timeZoneName')?.value || 'UTC';
    if (value === 'UTC') return 'UTC';
    const city = value.split('/').pop().replaceAll('_', ' ');
    return `${city} (${offset})`;
  } catch {
    return value;
  }
};

const timezoneOptions = () => {
  const detected = Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
  let supported = [];
  try {
    supported = typeof Intl.supportedValuesOf === 'function' ? Intl.supportedValuesOf('timeZone') : [];
  } catch {
    supported = [];
  }
  return [...new Set(['UTC', detected, ...supported])]
    .map((value) => ({ value, label: watchTimezoneLabel(value) }))
    .sort((left, right) => left.label.localeCompare(right.label));
};

export const filterWatchList = (watches, query = '', status = 'all') => {
  const needle = query.trim().toLocaleLowerCase();

  return watches.filter((watch) => {
    const operationalStatus = watchOperationalStatus(watch);
    const matchesStatus = (status === 'all' && watch.status !== 'archived')
      || (status === 'archived' && watch.status === 'archived')
      || (status === 'active' && watch.status === 'active')
      || (status === 'attention' && ['error', 'degraded', 'overdue'].includes(operationalStatus))
      || (['error', 'degraded', 'overdue'].includes(status) && operationalStatus === status)
      || (status === 'paused' && watch.status === 'paused');
    const haystack = `${watch.name} ${watch.topic || ''} ${watch.folder_name || ''}`.toLocaleLowerCase();

    return matchesStatus && (!needle || haystack.includes(needle));
  });
};

export const watchCreatePayload = (draft) => {
  const urls = draft.urls_text
    .split(/\r?\n|,/)
    .map((url) => url.trim())
    .filter(Boolean);
  const payload = { ...draft, urls };
  const primaryUrls = (draft.primary_urls_text || '')
    .split(/\r?\n|,/)
    .map((url) => url.trim())
    .filter(Boolean);

  delete payload.folder_id;
  delete payload.urls_text;
  delete payload.primary_urls_text;
  payload.config = { ...(draft.config || {}), primary_urls: primaryUrls };
  if (payload.mode === 'url') payload.topic = null;

  return payload;
};

const listData = (response) => response?.data?.data || [];
const listMeta = (response) => response?.data?.meta || {};
const safeCitationUrl = (value) => {
  try {
    const url = new URL(value);
    return ['https:', 'http:'].includes(url.protocol) && !url.username && !url.password ? url.href : '';
  } catch { return ''; }
};
const citationHost = (url) => {
  try {
    return new URL(url).hostname;
  } catch {
    return '';
  }
};

/**
 * A citation is read at a glance, so it shows the name of the outlet rather
 * than its address: "lemonde", not "www.lemonde.fr".
 */
export const citationLabel = (domain) => (domain || '')
  .replace(/^www\./, '')
  .replace(/\.[a-z.]{2,8}$/i, '');

const safeDate = (value) => {
  const raw = value?.timestamp ?? value?.value ?? value;
  if (!raw) return '—';
  const date = typeof raw === 'number' ? new Date(raw * 1000) : new Date(raw);
  return Number.isNaN(date.getTime()) ? '—' : new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' }).format(date);
};

const dateTimeValue = (value) => {
  const raw = value?.timestamp ?? value?.value ?? value;
  if (!raw) return '';
  const date = typeof raw === 'number' ? new Date(raw * 1000) : new Date(raw);
  return Number.isNaN(date.getTime()) ? '' : date.toISOString();
};

const toDate = (value) => {
  const raw = value?.timestamp ?? value?.value ?? value;
  if (!raw) return null;
  const date = typeof raw === 'number' ? new Date(raw * 1000) : new Date(raw);
  return Number.isNaN(date.getTime()) ? null : date;
};

const RELATIVE_UNITS = Object.freeze([
  ['year', 31536000],
  ['month', 2592000],
  ['week', 604800],
  ['day', 86400],
  ['hour', 3600],
  ['minute', 60],
]);

/**
 * A reader wants to know how fresh the information is, not the exact clock time
 * of the run that found it.
 */
export const relativeTimeLabel = (value, now = new Date()) => {
  const date = toDate(value);
  if (date === null) return '';
  const seconds = Math.round((date.getTime() - now.getTime()) / 1000);
  const absolute = Math.abs(seconds);
  if (absolute < 60) return __('just now');
  const formatter = new Intl.RelativeTimeFormat(globalThis.document?.documentElement.lang || 'en-US', { numeric: 'auto' });
  for (const [unit, size] of RELATIVE_UNITS) {
    if (absolute >= size) {
      return formatter.format(Math.round(seconds / size), unit);
    }
  }
  return formatter.format(Math.round(seconds / 60), 'minute');
};

/**
 * Reading order: what needs action, then what was kept, then what is waiting on
 * the reader, then the noise the engine already discarded.
 */
export const SIGNAL_GROUPS = Object.freeze([
  { id: 'immediate', label: 'Alerts', hint: 'Confirmed and sent immediately.' },
  { id: 'digest', label: 'Kept', hint: 'Useful new items kept for your digest.' },
  { id: 'review', label: 'Needs review', hint: 'Critical but not corroborated enough.' },
  { id: 'dismissed', label: 'Set aside', hint: 'Already known or not new enough.' },
]);

/** @returns {Array<{id:string,label:string,hint:string,signals:Array}>} */
export const groupSignalsByDisposition = (signals = []) => SIGNAL_GROUPS
  .map((group) => ({
    ...group,
    signals: signals.filter((signal) => signal.disposition === group.id),
  }))
  .filter((group) => group.signals.length > 0);

export { WATCH_OPERATIONAL_STATUS_LABELS, WATCH_STATUS_LABELS } from './watch-labels.js';

const RUN_STATUS_LABELS = Object.freeze({
  pending: 'Pending',
  launching: 'Waiting to start',
  running: 'In progress',
  succeeded: 'Completed',
  partial: 'Partial',
  failed: 'Failed',
  cancelled: 'Canceled',
});

const RUN_STAGE_LABELS = Object.freeze({
  planning: 'Planning',
  discovery: 'Discovery',
  collection: 'Collection',
  normalization: 'Normalization',
  deduplication: 'Deduplication',
  analysis: 'Analysis',
  corroboration: 'Corroboration',
  persistence: 'Saving',
  alert_decision: 'Alert decision',
  delivery: 'Notification',
  cancellation: 'Cancellation',
  failure: 'Failed',
});

const SIGNAL_SEVERITY_LABELS = Object.freeze({
  info: 'Information',
  critical: 'Critical',
  high: 'Elevated',
  medium: 'Mid-level',
  low: 'Low',
});

const SIGNAL_DISPOSITION_LABELS = Object.freeze({
  review: 'Needs review',
  digest: 'Digest',
  immediate: 'Immediate',
  dismissed: 'Declined',
});

const DELIVERY_STATUS_LABELS = Object.freeze({
  pending: 'Pending',
  delivering: 'Sending',
  delivered: 'Sent',
  acknowledged: 'Acknowledged',
  failed: 'Failed',
});

const DEFAULT_SUMMARY = Object.freeze({
  active: 0,
  attention: 0,
  overdue: 0,
  archived: 0,
  recent_alerts: 0,
  recent_alert_window_hours: 24,
  covered_folders: 0,
});

export function watchView() {
  bindCitationCardPositioning();

  Alpine.data('watchApp', (initialFolderId = '', initialWatchId = '', enabled = { watch: true, agents: false }) => ({
    initialFolderId,
    initialWatchId,
    enabled,
    // « Les vôtres » ou « Modèles », comme la page Routines de Claude.
    routinesTab: 'mine',
    // Les routines d'Agent (déclencheurs d'AgentWork), listées avec les veilles.
    agentRoutines: [],
    agentRoutinesLoading: false,
    routineBusy: false,
    routineDeleteTarget: null,
    // « Nouvelle routine » : le formulaire copié de Claude, ouvert à la place de la liste.
    routineForm: null,
    routineFormTab: 'behaviour',
    routineFormError: '',
    routineAgents: null,
    // Les exécutions de la routine ouverte, chacune avec sa conversation.
    routineRuns: null,
    // Les outils Composio ouverts à l'espace, et ceux que la personne a connectés.
    routineConnectors: null,
    // Le jeton d'API d'une routine, montré une seule fois après l'enregistrement.
    routineApiToken: null,
    // Les modèles préparés par l'admin (onglet « Modèles »).
    routineTemplates: [],
    folders: [],
    routineFolders: [],
    watches: [],
    selectedWatch: null,
    runs: [],
    signals: [],
    alerts: [],
    digests: [],
    summary: { ...DEFAULT_SUMMARY },
    query: '',
    statusFilter: 'all',
    sortBy: 'recent',
    page: 1,
    limit: 50,
    hasMore: false,
    overviewToken: 0,
    detailTab: 'timeline',
    documents: [],
    followUpDraft: '',
    unseen: 0,
    loading: true,
    loadingMore: false,
    folderLoading: false,
    detailLoading: false,
    detailToken: 0,
    refreshTimer: null,
    destroyed: false,
    saving: false,
    creatingFolder: false,
    running: false,
    error: '',
    createError: '',
    folderError: '',
    detailError: '',
    createOpen: false,
    archiving: false,
    createStep: 1,
    newFolderName: '',
    sensitivityPreset: 'recommended',
    advancedSettingsOpen: false,
    summaryExpanded: false,
    sourcesExpanded: false,
    archiveTarget: null,
    timezoneOptions: timezoneOptions(),
    model: createWatchDraft(initialFolderId),

    async init() {
      await Promise.all([
        this.enabled.watch ? this.reloadOverview() : (this.loading = false),
        this.enabled.watch ? this.loadFolders() : null,
        this.loadAgentRoutines(),
        this.loadRoutineTemplates(),
      ]);
      if (this.initialFolderId) {
        this.model.folder_id = this.initialFolderId;
      }
      if (this.enabled.proposal) await this.openProposal(this.enabled.proposal);
      const params = new URLSearchParams(globalThis.location?.search || '');
      // A link to one Agent routine (r06): the editor's « Edit », the e-mails.
      const routine = params.get('routine_id') && this.agentRoutines.find((r) => r.id === params.get('routine_id'));
      if (routine) {
        await this.openRoutineForm(routine);
      } else if (this.initialWatchId) {
        const requested = this.watches.find((watch) => watch.id === this.initialWatchId);
        await this.selectWatch(requested || { id: this.initialWatchId });
      } else if (this.initialFolderId || params.has('new')) {
        // `?new` is where « + › Routine » leads: the Agent form when asked, or when the watch is closed (r06).
        if ((params.get('new') === 'agent' || !this.enabled.watch) && this.enabled.agents) await this.openRoutineForm();
        else if (this.enabled.watch) this.openCreate(this.initialFolderId);
        this.syncUrl(null);
      }
      this.scheduleRefresh();
    },

    /** The settings modal is open: its unsaved edits live on selectedWatch. */
    editingSettings() {
      return globalThis.document?.body?.dataset?.modal === 'watch-settings-modal';
    },

    openSettings() {
      if (!this.selectedWatch) return;
      this.syncSettingsUi();
      globalThis.modal?.open('watch-settings-modal');
    },

    scheduleRefresh() {
      if (this.destroyed) return;
      this.refreshTimer = setTimeout(async () => {
        // Do not overwrite unsaved settings or refresh a hidden browser tab.
        if (!document.hidden && this.selectedWatch && !this.editingSettings()
          && !this.detailLoading && !this.saving && !this.running) {
          await this.loadDetail({ background: true });
        }
        this.scheduleRefresh();
      }, 15000);
    },

    destroy() {
      this.destroyed = true;
      clearTimeout(this.refreshTimer);
      this.detailToken++;
    },

    async reload() {
      await Promise.all([this.reloadOverview(), this.loadFolders()]);
    },

    async reloadOverview() {
      // Typing in the search box fires overlapping requests; only the newest
      // one is allowed to write into the view.
      const token = ++this.overviewToken;
      this.loading = true;
      this.error = '';
      try {
        const response = await api.get('/watches', {
          page: 1,
          limit: this.limit,
          query: this.query.trim(),
          state: this.statusFilter,
        });
        if (token !== this.overviewToken) return;
        const meta = listMeta(response);
        this.watches = listData(response);
        this.summary = { ...DEFAULT_SUMMARY, ...(meta.summary || {}) };
        this.page = Number(meta.page || 1);
        this.hasMore = Boolean(meta.has_more);
        if (this.selectedWatch) {
          const refreshed = this.watches.find((watch) => watch.id === this.selectedWatch.id);
          if (refreshed) {
            this.selectedWatch = {
              ...refreshed,
              primary_urls_text: (refreshed.config?.primary_urls || []).join('\n'),
            };
          }
        }
      } catch (error) {
        if (token !== this.overviewToken) return;
        this.error = this.errorMessage(error, __('Couldn’t load watches.'));
      } finally {
        if (token === this.overviewToken) this.loading = false;
      }
    },

    async loadFolders() {
      this.folderLoading = true;
      this.folderError = '';
      try {
        const response = await api.get('/work-folders', {
          limit: 100,
          status: 'active',
          sort: 'name:asc',
        });
        this.folders = listData(response);
      } catch (error) {
        this.folderError = this.errorMessage(error, __('Couldn’t load folders.'));
      } finally {
        this.folderLoading = false;
      }
    },

    async loadMore() {
      if (this.loadingMore || !this.hasMore) return;
      const token = this.overviewToken;
      this.loadingMore = true;
      this.error = '';
      try {
        const response = await api.get('/watches', {
          page: this.page + 1,
          limit: this.limit,
          query: this.query.trim(),
          state: this.statusFilter,
        });
        // A filter or search change started a fresh overview: drop this page.
        if (token !== this.overviewToken) return;
        const meta = listMeta(response);
        const known = new Set(this.watches.map((watch) => watch.id));
        this.watches = [
          ...this.watches,
          ...listData(response).filter((watch) => !known.has(watch.id)),
        ];
        this.page = Number(meta.page || this.page + 1);
        this.hasMore = Boolean(meta.has_more);
        this.summary = { ...DEFAULT_SUMMARY, ...(meta.summary || this.summary) };
      } catch (error) {
        if (token !== this.overviewToken) return;
        this.toastError(error, __('Couldn’t load more watches.'));
      } finally {
        this.loadingMore = false;
      }
    },

    /** Read by sections/empty.twig to offer « Reset filters ». */
    get isFiltered() {
      return this.statusFilter !== 'all' || this.query.trim() !== '';
    },

    resetFilters() {
      this.query = '';
      this.statusFilter = 'all';
      this.reloadOverview();
    },

    /** « Le plus récent » keeps the server's order; « Nom » sorts by name. */
    sorted(list, name) {
      return this.sortBy === 'name' ? [...list].sort((a, b) => (name(a) || '').localeCompare(name(b) || '')) : list;
    },

    visibleTemplates() {
      const needle = this.query.trim().toLocaleLowerCase();
      return this.routineTemplates.filter((t) => !needle || [t.name, t.description].join(' ').toLocaleLowerCase().includes(needle));
    },

    /** The list's state for V5's `group/list` (initial, empty or list). */
    listState() {
      if (this.loading || this.agentRoutinesLoading) return 'initial';
      return this.watches.length || this.visibleAgentRoutines().length ? 'list' : 'empty';
    },

    async loadAgentRoutines() {
      if (!this.enabled.agents) return;
      this.agentRoutinesLoading = true;
      try {
        this.agentRoutines = (await agentApi.get('/missions/triggers')).data?.data || [];
      } catch (error) {
        this.error = friendlyError(error);
      } finally {
        this.agentRoutinesLoading = false;
      }
    },

    /**
     * Une routine proposée par le chat (« refais ça chaque lundi »), reprise dans
     * le formulaire : l'enregistrer vaut activation de la proposition.
     */
    async openProposal(id) {
      try {
        const proposal = (await agentApi.get('/missions/schedules/' + id)).data;
        if (proposal.status !== 'active') {
          if (proposal.status === 'accepted') globalThis.toast?.success(__('This proposal is already turned on: you will find it in the list.'));
          else globalThis.toast?.error(__('This proposal is no longer open. Create the routine here instead.'));
          return;
        }
        const first = proposal.first_run ? new Date(proposal.first_run) : null;
        await this.openRoutineForm(null, {
          name: proposal.label, task: proposal.task, agent_id: proposal.agent_id, folder_id: proposal.folder_id || '',
          schedule: {
            every: proposal.every, time: (proposal.first_run || '').slice(11, 16) || '09:00', weekday: first ? ((first.getDay() + 6) % 7) + 1 : 1,
            month_day: first && first.getDate() <= 28 ? first.getDate() : 0,
          },
        });
        this.routineForm.proposal_id = proposal.id;
        if (proposal.credit_cap) this.routineForm.credit_cap = Math.floor(proposal.credit_cap);
      } catch (error) {
        globalThis.toast?.error(friendlyError(error));
      }
    },

    async loadRoutineTemplates() {
      if (!this.enabled.agents) return;
      try { this.routineTemplates = (await agentApi.get('/missions/routine-templates')).data?.data || []; }
      catch { this.routineTemplates = []; }
    },

    /** « En semaine à 09:00 », comme les modèles de Claude. */
    templateScheduleLabel(template) {
      const s = template.schedule || {};
      if (s.every === 'month' || s.every === 'quarter') return monthlyLabel(s.every, s.month_day, s.time);
      if (s.every === 'week') {
        const day = new Date(Date.UTC(2024, 0, s.weekday || 1)).toLocaleDateString(undefined, { weekday: 'long', timeZone: 'UTC' });
        return __('Every :day at :time').replace(':day', day).replace(':time', s.time);
      }
      return {
        hour: __('Hourly'), day: __('Every day at :time').replace(':time', s.time), weekdays: __('Weekdays at :time').replace(':time', s.time),
        none: __('On another trigger'),
      }[s.every] || '';
    },

    /** La recherche et le filtre d'état de la page valent aussi pour les routines d'Agent. */
    visibleAgentRoutines() {
      const needle = this.query.trim().toLocaleLowerCase();
      const states = {
        all: null, active: ['active'], paused: ['disabled'], error: ['blocked'],
        attention: ['blocked', 'catchup_pending'],
      };
      if (!Object.hasOwn(states, this.statusFilter)) return [];
      return this.agentRoutines.filter((routine) => {
        const p = routine.payload || {};
        const text = [p.label, p.mission?.prompt, p.agent].filter(Boolean).join(' ').toLocaleLowerCase();
        return (!needle || text.includes(needle))
          && (!states[this.statusFilter] || states[this.statusFilter].includes(routine.status));
      });
    },

    routineName(routine) { return routine.payload?.label || routine.payload?.mission?.prompt || __('Routine'); },

    /** « Tous les jours à 09:00 », comme les modèles de Claude, suivi des autres déclencheurs. */
    routineRhythm(routine) {
      const p = routine.payload || {};
      const extras = [...(p.events || []).map((event) => this.eventLabel(event)), p.api?.token_hash ? __('API call') : ''].filter(Boolean);
      if (p.schedule?.every === 'none') return extras.join(' · ') || __('No trigger');
      return [this.scheduleLabel(routine), ...extras].join(' · ');
    },

    scheduleLabel(routine) {
      const p = routine.payload || {};
      if (p.type === 'event') {
        return p.event_type === 'sharepoint.document_ready'
          ? __('When a SharePoint version is ready')
          : __('When a document arrives in the folder');
      }
      const next = routine.next_at && routine.next_at < 1e11 ? new Date(routine.next_at * 1000) : null;
      const time = (p.wall_time || '').slice(0, 5) || (next ? next.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' }) : '');
      if (p.schedule?.every === 'weekdays') return __('Weekdays at :time').replace(':time', p.schedule.time);
      if (p.schedule?.every === 'month' || p.schedule?.every === 'quarter') return monthlyLabel(p.schedule.every, p.schedule.month_day, p.schedule.time);
      if (p.schedule?.every === 'once') {
        const day = new Date(p.schedule.date + 'T12:00').toLocaleDateString(undefined, { day: 'numeric', month: 'long' });
        return __('Once, on :date at :time').replace(':date', day).replace(':time', p.schedule.time);
      }
      if (p.interval_seconds === 3600) return __('Every hour');
      if (p.interval_seconds === 604800 && next) {
        return __('Every :day at :time').replace(':day', next.toLocaleDateString(undefined, { weekday: 'long' })).replace(':time', time);
      }
      if (p.interval_seconds === 86400) return __('Every day at :time').replace(':time', time);
      return __('At regular intervals');
    },

    routineStatusLabel(routine) {
      return {
        active: __('Active'), disabled: __('Paused'), blocked: __('Needs review'), catchup_pending: __('Resume to confirm'), completed: p__('routine', 'Completed'),
      }[routine.status] || __('Unknown status');
    },

    routineNextLabel(routine) {
      if (routine.status !== 'active') return '—';
      // Sans planification, la prochaine exécution vient d'un autre déclencheur : on le nomme.
      if (!routine.next_at || routine.next_at >= 1e11) {
        const p = routine.payload || {};
        // Each event by its own name: « A task is completed », not always « On each added document » (26/10).
        return [...(p.events || []).map((event) => this.eventLabel(event)), p.api?.token_hash ? __('On call') : ''].filter(Boolean).join(' · ') || '—';
      }
      return new Date(routine.next_at * 1000).toLocaleString(undefined, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
    },

    routineError(routine) {
      return routine.status === 'blocked' && routine.payload?.error ? friendlyError({ code: routine.payload.error }) : '';
    },

    routineConversation(routine) {
      const id = routine.payload?.mission?.conversation_id;
      return id ? 'app/chat/' + id : '';
    },

    async routineAction(routine, action) {
      if (this.routineBusy) return false;
      this.routineBusy = true;
      try {
        await agentApi.post('/missions/triggers/' + routine.id + '/' + action, {}, { headers: { 'Idempotency-Key': crypto.randomUUID() } });
        await this.loadAgentRoutines();
        return true;
      } catch (error) {
        globalThis.toast?.error(friendlyError(error));
        return false;
      } finally {
        this.routineBusy = false;
      }
    },

    deleteRoutine(routine) { this.routineDeleteTarget = routine; globalThis.modal?.open('routine-delete-modal'); },

    /** Les Agents qu'une routine peut mobiliser : ceux que l'admin laisse travailler sans témoin. */
    async loadRoutineAgents() {
      if (this.routineAgents) return;
      try {
        const agents = (await agentApi.get('/missions/catalogue')).data?.agents || [];
        // Seuls les Agents que l'admin a rendus automatisables.
        this.routineAgents = agents.filter((agent) => (agent.automation ? agent.automation.enabled : (agent.modes || []).includes('bypass')));
      } catch (error) {
        this.routineAgents = [];
        this.routineFormError = friendlyError(error);
      }
    },

    /** Ouvre le formulaire, vide ou avec la routine à modifier (y compris une routine née dans le chat). */
    async openRoutineForm(routine = null, template = null) {
      // A routine from before the form (a folder event alone) can't be saved from it (r06).
      if (routine?.payload?.type === 'event') {
        globalThis.toast?.error(__('This older routine can’t be edited here. Pause or delete it, then create it again.'));
        return;
      }
      this.routineFormError = '';
      this.routineFormTab = 'connectors';
      const p = routine?.payload || {};
      const next = routine?.next_at && routine.next_at < 1e11 ? new Date(routine.next_at * 1000) : null;
      const tomorrow = new Date(Date.now() + 86400000);
      const schedule = p.schedule || (routine ? {
        every: p.interval_seconds === 604800 ? 'week' : 'day',
        time: (p.wall_time || '09:00').slice(0, 5),
        weekday: next ? ((next.getDay() + 6) % 7) + 1 : 1,
      } : { every: 'weekdays', time: '09:00' });
      this.routineFormLeaving = false;
      this.routineForm = {
        id: routine?.id || null,
        name: p.label || '',
        task: p.mission?.prompt || '',
        agent_id: p.mission?.agent_id || '',
        folder_id: (p.mission?.sources || []).find((source) => source.type === 'work_folder')?.id || '',
        every: schedule.every,
        time: schedule.time || '09:00',
        weekday: Number(schedule.weekday || 1),
        month_day: Number(schedule.month_day ?? 1),
        date: schedule.date || tomorrow.toISOString().slice(0, 10),
        credit_cap: p.mission?.credit_cap ? Math.floor(p.mission.credit_cap) : '',
        notify: p.notify !== false,
        notify_only_when: p.notify_only_when === true,
        recipients: [...(p.recipients || [])],
        muted: [...(p.muted || [])],
        events: [...(p.events || [])],
        api: Boolean(p.api?.token_hash),
        api_hint: p.api?.hint || '',
        api_regenerate: false,
        connectors: [...(p.mission?.connectors || [])],
      };
      // Un modèle remplit le formulaire ; la personne relit, ajuste et enregistre. Rempli AVANT
      // les chargements : après, il écrasait ce que la personne avait déjà tapé (24/09).
      if (template) {
        Object.assign(this.routineForm, {
          name: template.name, task: template.task, every: template.schedule?.every || 'weekdays', time: template.schedule?.time || '09:00',
          weekday: Number(template.schedule?.weekday || 1), month_day: Number(template.schedule?.month_day ?? 1), connectors: [...(template.connectors || [])], notify_only_when: template.notify_only_when === true,
          ...(template.folder_id ? { folder_id: template.folder_id } : {}),
        });
      }
      const form = this.routineForm;
      this.routineRuns = null;
      if (routine?.id) this.loadRoutineRuns(routine.id);
      await Promise.all([this.loadRoutineAgents(), this.loadRoutineConnectors(), this.loadRoutineFolders()]);
      // Le formulaire a pu être fermé ou rouvert pendant le chargement : on ne touche qu'au sien, et seulement à l'Agent.
      if (this.routineForm !== form) return;
      if (template?.agent_id && !form.agent_id && (this.routineAgents || []).some((agent) => agent.id === template.agent_id)) form.agent_id = template.agent_id;
      if (!form.agent_id && this.routineAgents?.length) form.agent_id = this.routineAgents[0].id;
      // « Chaque heure » from a template or the chat, for an Agent that doesn't allow it: every day instead (r06).
      if (form.every === 'hour' && !this.hourlyAllowed()) form.every = 'day';
    },

    async loadRoutineConnectors() {
      if (this.routineConnectors) return;
      try { this.routineConnectors = (await agentApi.get('/missions/connectors')).data?.data || []; }
      catch { this.routineConnectors = []; }
    },

    /** L'Agent choisi dans le formulaire, et ce que l'admin lui permet. */
    routineAgent() { return (this.routineAgents || []).find((agent) => agent.id === this.routineForm?.agent_id) || null; },
    hourlyAllowed() { return this.routineAgent()?.automation?.hourly === true; },
    agentMaxCredits() { return this.routineAgent()?.automation?.max_credits ?? null; },

    /** Les connecteurs que l'admin permet à l'Agent choisi, ouverts à l'espace. */
    connectorChoices() {
      const agent = (this.routineAgents || []).find((candidate) => candidate.id === this.routineForm?.agent_id);
      const allowed = agent?.connectors || [];
      return (this.routineConnectors || []).filter((connector) => allowed.includes(connector.toolkit));
    },

    /** Ceux de la routine, parmi ce que l'Agent choisi permet encore. */
    selectedConnectors() {
      return this.connectorChoices().filter((connector) => this.routineForm?.connectors.includes(connector.toolkit));
    },

    unconnectedConnectors() { return this.connectorChoices().filter((connector) => !connector.connected); },

    // The form leaves first, then its object: emptied in the same tick, Alpine
    // still ran every binding of the form once against null before x-if released them.
    routineFormLeaving: false,
    closeRoutineForm() {
      this.routineFormLeaving = true;
      this.$nextTick(() => { if (this.routineFormLeaving) { this.routineForm = null; this.routineFormError = ''; this.routineFormLeaving = false; } });
    },

    /** « En semaine à 09:00 », comme les modèles de Claude. */
    routineFormSummary() {
      const f = this.routineForm;
      if (!f) return '';
      if (f.every === 'once') {
        const day = f.date ? new Date(f.date + 'T12:00').toLocaleDateString(undefined, { weekday: 'long', day: 'numeric', month: 'long' }) : '';
        return __('Once, on :date at :time').replace(':date', day).replace(':time', f.time);
      }
      if (f.every === 'none') return __('No schedule: only on another trigger');
      if (f.every === 'hour') return __('Every hour, at minute :minute').replace(':minute', (f.time || '00:00').slice(3, 5));
      if (f.every === 'weekdays') return __('Weekdays at :time').replace(':time', f.time);
      if (f.every === 'month' || f.every === 'quarter') return monthlyLabel(f.every, f.month_day, f.time);
      if (f.every === 'week') {
        const day = new Date(Date.UTC(2024, 0, f.weekday)).toLocaleDateString(undefined, { weekday: 'long', timeZone: 'UTC' });
        return __('Every :day at :time').replace(':day', day).replace(':time', f.time);
      }
      return __('Every day at :time').replace(':time', f.time);
    },

    monthDayOptions() {
      return monthDayOptions();
    },

    weekdayOptions() {
      // 1er janvier 2024 = lundi : le jour ISO n tombe le n janvier.
      return [1, 2, 3, 4, 5, 6, 7].map((n) => ({ value: n, label: new Date(Date.UTC(2024, 0, n)).toLocaleDateString(undefined, { weekday: 'long', timeZone: 'UTC' }) }));
    },

    routineFormValid() {
      const f = this.routineForm;
      const triggered = f?.every !== 'none' || f.events.length > 0 || f.api;
      return Boolean(f && f.name.trim() && f.task.trim() && f.agent_id && (f.every === 'none' || f.time) && (f.every !== 'once' || f.date) && triggered);
    },

    /** « Ajouter un autre déclencheur », comme chez Claude. Un événement de dossier demande d'abord un dossier. */
    triggerChoices() {
      return [
        ...this.folderEvents(),
        { id: 'api', label: __('Call through the API'), icon: 'code', needsFolder: false },
      ].filter((choice) => (choice.id === 'api' ? !this.routineForm.api : !this.routineForm.events.includes(choice.id)));
    },

    /** The folder's events a routine can listen to, in its folder or one below it (trou n°12). */
    folderEvents() {
      return [
        { id: 'folder.document_added', label: __('Document added to the folder'), icon: 'file-plus', needsFolder: true,
          hint: __('In the routine’s folder or one below it. The document received is attached to the run.') },
        { id: 'sharepoint.document_ready', label: __('New SharePoint version'), icon: 'brand-windows', needsFolder: true,
          hint: __('In the routine’s folder or one below it. The document received is attached to the run.') },
        { id: 'meeting.transcribed', label: __('Meeting transcript filed'), icon: 'microphone', needsFolder: true,
          hint: __('A transcript filed in the routine’s folder or one below it. It is attached to the run.') },
        { id: 'presentation.approved', label: __('The client approves a presentation'), icon: 'circle-check', needsFolder: true,
          hint: __('A presentation of the routine’s folder or one below it. The run is told which one.') },
        { id: 'presentation.changes_requested', label: __('The client asks for changes'), icon: 'message-2', needsFolder: true,
          hint: __('A presentation of the routine’s folder or one below it. The run gets the client’s comment.') },
        { id: 'task.completed', label: __('A task is completed'), icon: 'checkbox', needsFolder: true,
          hint: __('A task of the routine’s folder or one below it. Its document is attached to the run.') },
        { id: 'folder.created', label: __('A folder is created'), icon: 'folder-plus', needsFolder: true,
          hint: __('A folder created inside the routine’s folder or one below it. It is attached to the run.') },
      ];
    },

    eventChoice(id) {
      return this.folderEvents().find((choice) => choice.id === id) || { label: id, icon: 'bolt', hint: '' };
    },

    addTrigger(choice) {
      if (choice.needsFolder && !this.routineForm.folder_id) return;
      if (choice.id === 'api') this.routineForm.api = true;
      else this.routineForm.events = [...this.routineForm.events, choice.id];
    },

    removeEvent(id) { this.routineForm.events = this.routineForm.events.filter((value) => value !== id); },

    eventLabel(id) {
      return this.eventChoice(id).label;
    },

    routineApiUrl(id) { return globalThis.location?.origin + '/api/routines/' + id + '/fire'; },

    routineCurl() {
      const t = this.routineApiToken;
      if (!t) return '';
      const body = JSON.stringify({ text: __('Extra details for this run') });
      return ['curl -X POST ' + t.url, '  -H "Authorization: Bearer ' + t.token + '"', '  -H "Content-Type: application/json"', "  -d '" + body + "'"].join(' \\\n');
    },

    async copyRoutineToken() {
      try { await navigator.clipboard.writeText(this.routineApiToken.token); globalThis.toast?.success(__('Token copied.')); }
      catch { globalThis.toast?.error(__('Copy the token manually.')); }
    },

    async saveRoutineForm() {
      const f = this.routineForm;
      if (!this.routineFormValid() || this.routineBusy) return;
      this.routineBusy = true;
      this.routineFormError = '';
      try {
        const saved = (await agentApi.post(f.id ? '/missions/routines/' + f.id : '/missions/routines', {
          name: f.name.trim(), task: f.task.trim(), agent_id: f.agent_id, folder_id: f.folder_id || null,
          schedule: { every: f.every, time: f.time, weekday: f.weekday, date: f.date, month_day: f.month_day },
          credit_cap: f.credit_cap === '' || f.credit_cap === null ? null : Number(f.credit_cap),
          events: f.folder_id ? f.events : [], api: f.api, api_regenerate: f.api_regenerate, proposal_id: f.proposal_id || null,
          notify: f.notify, notify_only_when: f.notify && f.notify_only_when, recipients: f.folder_id ? f.recipients : [], connectors: this.selectedConnectors().map((connector) => connector.toolkit), timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC',
        }, { headers: { 'Idempotency-Key': crypto.randomUUID() } }))?.data;
        globalThis.toast?.success(f.id ? __('Routine saved.') : __('Routine created.'));
        // Le jeton n'est montré qu'ici : seule son empreinte est gardée.
        if (saved?.api_token) {
          this.routineApiToken = { token: saved.api_token, url: this.routineApiUrl(saved.id) };
          globalThis.modal?.open('routine-token-modal');
        }
        this.closeRoutineForm();
        // Créée depuis un modèle : la nouvelle routine est dans « Les vôtres », on y va.
        this.routinesTab = 'mine';
        await this.loadAgentRoutines();
      } catch (error) {
        this.routineFormError = friendlyError(error);
      } finally {
        this.routineBusy = false;
      }
    },

    /** Les dossiers que la routine acceptera à l'enregistrement, pas tous ceux de l'espace. */
    async loadRoutineFolders() {
      try {
        this.routineFolders = (await agentApi.get('/missions/folders')).data?.data || [];
      } catch {
        this.routineFolders = [];
      }
    },

    async loadRoutineRuns(id) {
      try {
        const runs = (await agentApi.get('/missions/triggers/' + id + '/runs')).data?.data || [];
        if (this.routineForm?.id === id) this.routineRuns = runs;
      } catch {
        if (this.routineForm?.id === id) this.routineRuns = [];
      }
    },

    /**
     * Le budget signé ne monte jamais seul : quand les dernières exécutions
     * coûtent 80 % de ce budget ou plus, on propose de le relever (1,5 fois le
     * plus haut coût, jusqu'au maximum de l'Agent). Enregistrer vaut accord.
     * 24/09 : une routine signée à 54 coûtait 43 dès qu'elle lisait Gmail.
     */
    budgetAdvice() {
      const cap = Number(this.routineForm?.credit_cap);
      const costs = (this.routineRuns || []).filter((run) => run.outcome !== 'running' && run.charged_credits > 0)
        .slice(0, 5).map((run) => run.charged_credits);
      if (!cap || !costs.length) return null;
      const highest = Math.max(...costs);
      const max = this.agentMaxCredits() || Infinity;
      const suggested = Math.ceil(Math.min(1.5 * highest, max));
      return highest >= 0.8 * cap && suggested > cap ? { highest: Math.ceil(highest), cap, suggested } : null;
    },

    /** Ce qui s'est vraiment passé, pas seulement « terminé ». */
    runOutcomeLabel,
    runOutcomeClass,

    runDate(run) {
      return run.created_at ? new Date(run.created_at * 1000).toLocaleString(undefined, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '';
    },

    async renewRoutine(routine) {
      if (await this.routineAction(routine, 'renew')) globalThis.toast?.success(__('Routine extended by one year.'));
    },

    async runRoutineNow(routine) {
      if (await this.routineAction(routine, 'run')) globalThis.toast?.success(__('Run started. The result will be sent to you.'));
    },

    async confirmDeleteRoutine() {
      if (this.routineDeleteTarget && await this.routineAction(this.routineDeleteTarget, 'delete')) {
        globalThis.modal?.close();
        this.routineDeleteTarget = null;
        globalThis.toast?.success(__('Routine deleted.'));
      }
    },

    watchIcon(watch) {
      return watch?.mode === 'url' ? 'link' : watch?.mode === 'hybrid' ? 'route' : 'world-search';
    },

    modeLabel(mode) {
      return this.watchModes().find((entry) => entry.id === mode)?.label || '';
    },

    watchModes() {
      return [
        {
          id: 'url',
          label: __('Known URLs'),
          icon: 'ti-link',
          help: __('Only the addresses you list are monitored: no search is run.'),
        },
        {
          id: 'topic',
          label: __('Topic'),
          icon: 'ti-world-search',
          help: __('The watch finds new sources on this topic by itself on each run.'),
        },
        {
          id: 'hybrid',
          label: __('Hybrid'),
          icon: 'ti-route',
          help: __('Your fixed URLs stay monitored, and a search on the topic runs as well.'),
        },
      ];
    },

    stat(status) {
      if (Object.hasOwn(this.summary, status)) return Number(this.summary[status] || 0);
      if (status === 'review') return this.signals.filter((signal) => signal.disposition === 'review').length;
      return this.watches.filter((watch) => watch.status === status).length;
    },

    openCreate(folderId = '') {
      this.model = createWatchDraft(folderId || this.initialFolderId || this.folders[0]?.id || '');
      this.createStep = 1;
      this.createError = '';
      this.newFolderName = '';
      this.createOpen = true;
      globalThis.modal?.open('watch-create-modal');
    },

    closeCreate() {
      if (this.saving) return;
      this.createOpen = false;
      globalThis.modal?.close();
    },

    nextCreateStep() {
      this.createError = '';
      if (this.createStep === 1 && (!this.model.folder_id || !this.model.name.trim())) {
        this.createError = __('Choose a folder and give the watch a name.');
      } else if (this.createStep === 2 && this.model.mode !== 'url' && !this.model.topic.trim()) {
        this.createError = __('Enter the topic or question to monitor.');
      } else if (this.createStep === 2 && this.model.mode !== 'topic' && !this.model.urls_text.trim()) {
        this.createError = __('Add at least one URL to monitor.');
      }
      if (this.createError) return;
      this.createStep = Math.min(3, this.createStep + 1);
    },

    async createFolder() {
      const name = this.newFolderName.trim();
      if (this.creatingFolder || !name) return;
      this.creatingFolder = true;
      this.folderError = '';
      try {
        const response = await api.post('/work-folders', { name, type: 'project', status: 'active' });
        const created = response?.data;
        if (!created?.id) throw new Error(__('The folder created is invalid.'));
        this.folders = [...this.folders, created].sort((left, right) => left.name.localeCompare(right.name));
        this.model.folder_id = created.id;
        this.newFolderName = '';
        this.$nextTick(() => this.$refs.watchName?.focus());
      } catch (error) {
        this.folderError = this.errorMessage(error, __('The folder couldn’t be created.'));
      } finally {
        this.creatingFolder = false;
      }
    },

    async createWatch() {
      if (this.saving) return;
      this.saving = true;
      this.error = '';
      try {
        const payload = watchCreatePayload(this.model);
        const response = await api.post(`/work-folders/${this.model.folder_id}/watches`, payload);
        this.createOpen = false;
        globalThis.modal?.close();
        await this.reloadOverview();
        await this.selectWatch(response.data);
      } catch (error) {
        this.toastError(error, __('The watch couldn’t be created.'));
      } finally {
        this.saving = false;
      }
    },

    async selectWatch(watch) {
      this.selectedWatch = watch;
      this.detailTab = 'timeline';
      this.summaryExpanded = false;
      this.sourcesExpanded = false;
      this.syncUrl(watch?.id);
      await this.loadDetail();
    },

    closeDetail() {
      this.detailToken++;
      this.detailLoading = false;
      this.selectedWatch = null;
      this.runs = [];
      this.signals = [];
      this.alerts = [];
      this.digests = [];
      this.syncUrl(null);
    },

    /** The open watch stays in the address, so a reload or a shared link reopens it. */
    syncUrl(id) {
      if (!globalThis.location || !globalThis.history?.replaceState) return;
      const url = new URL(globalThis.location.href);
      url.searchParams.delete('new');
      url.searchParams.delete('folder_id');
      url.searchParams.delete('routine_id');
      if (id) url.searchParams.set('watch_id', id);
      else url.searchParams.delete('watch_id');
      globalThis.history.replaceState(globalThis.history.state, '', url);
    },

    async loadDetail({ background = false } = {}) {
      if (!this.selectedWatch) return;
      const token = ++this.detailToken;
      if (!background) {
        this.detailLoading = true;
        this.detailError = '';
      }
      const id = this.selectedWatch.id;
      try {
        const [watch, runs, signals, alerts, digests, documents] = await Promise.all([
          api.get(`/watches/${id}`),
          api.get(`/watches/${id}/runs`, { limit: 50 }),
          api.get(`/watches/${id}/signals`, { limit: 100 }),
          api.get(`/watches/${id}/alerts`, { limit: 50 }),
          api.get(`/watches/${id}/digests`, { limit: 30 }),
          api.get(`/watches/${id}/documents`, { limit: 12 }),
        ]);
        if (token !== this.detailToken || this.selectedWatch?.id !== id
          || (background && this.editingSettings())) return;
        this.detailError = '';
        this.selectedWatch = {
          ...watch.data,
          folder_name: this.selectedWatch.folder_name,
          primary_urls_text: (watch.data?.config?.primary_urls || []).join('\n'),
        };
        this.syncSettingsUi();
        this.runs = listData(runs);
        this.signals = listData(signals);
        this.unseen = Number(listMeta(signals).unseen || 0);
        this.documents = listData(documents);
        if (!background) this.followUpDraft = '';
        this.alerts = listData(alerts);
        this.digests = listData(digests);
      } catch (error) {
        if (token !== this.detailToken || this.selectedWatch?.id !== id) return;
        this.detailError = this.errorMessage(error, __('The watch details are unavailable.'));
      } finally {
        if (token === this.detailToken) this.detailLoading = false;
      }
    },

    async runWatch() {
      if (!this.selectedWatch || this.running) return;
      this.running = true;
      try {
        await api.post(`/watches/${this.selectedWatch.id}/run`, {});
        await this.loadDetail();
      } catch (error) {
        this.toastError(error, __('The run couldn’t be started.'));
      } finally {
        this.running = false;
      }
    },

    /** From the open watch or from a row of the list: `watch` says which. */
    async setStatus(status, watch = this.selectedWatch) {
      if (!watch) return;
      try {
        const response = await api.patch(`/watches/${watch.id}`, { status });
        if (this.selectedWatch?.id === watch.id) {
          this.selectedWatch = {
            ...response.data,
            folder_name: this.selectedWatch.folder_name,
            primary_urls_text: (response.data?.config?.primary_urls || []).join('\n'),
          };
        }
        await this.reloadOverview();
      } catch (error) {
        this.toastError(error, __('The status couldn’t be changed.'));
      }
    },

    archiveWatch(watch = this.selectedWatch) {
      if (!watch) return;
      this.archiveTarget = watch;
      globalThis.modal?.open('watch-archive-modal');
    },

    async confirmArchiveWatch() {
      const watch = this.archiveTarget || this.selectedWatch;
      if (!watch || this.archiving) return;
      this.archiving = true;
      try {
        await this.setStatus('archived', watch);
      } finally {
        this.archiving = false;
        this.archiveTarget = null;
        globalThis.modal?.close();
      }
    },

    async restoreWatch(watch = this.selectedWatch) {
      if (!watch) return;
      await this.setStatus('active', watch);
    },

    // « Also tell » (trou n°9): who else gets the alerts, among those who can see the folder.
    alertCandidates: {},
    alertPick: '',

    loadAlertCandidates(folderId) {
      if (!folderId || this.alertCandidates[folderId]) return;
      this.alertCandidates = { ...this.alertCandidates, [folderId]: { people: [], teams: [] } };
      api.get('/alert-recipients', { folder_id: folderId })
        .then((response) => {
          this.alertCandidates = { ...this.alertCandidates, [folderId]: { ...response.data, loaded: true } };
        })
        .catch(() => {
          const { [folderId]: _dropped, ...rest } = this.alertCandidates;
          this.alertCandidates = rest;
        });
    },

    alertChoices(list, folderId, ownerId) {
      const found = this.alertCandidates[folderId] || { people: [], teams: [] };
      return [
        ...found.people.filter((person) => person.id !== ownerId).map((person) => ({ value: `user:${person.id}`, label: person.name || person.email, description: person.name ? person.email : '', icon: null })),
        ...found.teams.map((team) => ({ value: `team:${team.id}`, label: team.name, description: __('Everyone in this team'), icon: 'users' })),
        // Trou n°9 (Yves, 21/10): whoever holds the position when the alert leaves.
        ...(found.positions || []).map((position) => ({ value: `position:${position.id}`, label: position.name, description: __('Whoever holds this position'), icon: 'briefcase' })),
      ].filter((choice) => !(list || []).includes(choice.value));
    },

    alertLabel(entry, folderId) {
      const [type, id] = String(entry).split(':');
      const found = this.alertCandidates[folderId] || { people: [], teams: [] };
      if (type === 'position') {
        return (found.positions || []).find((position) => position.id === id)?.name || __('Position deleted');
      }
      const match = type === 'team' ? found.teams.find((team) => team.id === id) : found.people.find((person) => person.id === id);
      return match ? (match.name || match.email) : __('No longer sees the folder');
    },

    mutedNames(muted, folderId) {
      const people = (this.alertCandidates[folderId] || { people: [] }).people;
      return (muted || []).map((id) => people.find((person) => person.id === id)?.name).filter(Boolean).join(', ');
    },

    addAlertRecipient(list) {
      if (this.alertPick && !list.includes(this.alertPick)) list.push(this.alertPick);
      this.alertPick = '';
    },

    removeAlertRecipient(list, entry) {
      const index = list.indexOf(entry);
      if (index >= 0) list.splice(index, 1);
    },

    async saveSettings() {
      if (!this.selectedWatch || this.saving) return;
      this.saving = true;
      try {
        const fields = ['name', 'topic', 'objective', 'frequency_minutes', 'timezone', 'min_confidence', 'min_novelty', 'notify_urgent', 'digest_enabled', 'digest_time', 'alert_recipients', 'every_change'];
        const payload = Object.fromEntries(fields.map((field) => [field, this.selectedWatch[field]]));
        payload.config = {
          ...(this.selectedWatch.config || {}),
          primary_urls: (this.selectedWatch.primary_urls_text || '')
            .split(/\r?\n|,/)
            .map((url) => url.trim())
            .filter(Boolean),
        };
        const response = await api.patch(`/watches/${this.selectedWatch.id}`, payload);
        this.selectedWatch = {
          ...response.data,
          folder_name: this.selectedWatch.folder_name,
          primary_urls_text: (response.data?.config?.primary_urls || []).join('\n'),
        };
        this.syncSettingsUi();
        globalThis.modal?.close();
        globalThis.toast?.success(__('Settings saved.'));
        await this.reloadOverview();
      } catch (error) {
        this.toastError(error, __('The settings couldn’t be saved.'));
      } finally {
        this.saving = false;
      }
    },

    syncSettingsUi() {
      if (!this.selectedWatch) return;
      this.selectedWatch.min_confidence = Math.max(0.85, Number(this.selectedWatch.min_confidence ?? 0.85));
      this.selectedWatch.min_novelty = Math.max(0.70, Number(this.selectedWatch.min_novelty ?? 0.70));
      this.selectedWatch.timezone ||= Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
      this.sensitivityPreset = resolveWatchSensitivity(
        this.selectedWatch.min_confidence,
        this.selectedWatch.min_novelty,
      );
      this.advancedSettingsOpen = this.sensitivityPreset === 'custom';
      if (!this.timezoneOptions.some((option) => option.value === this.selectedWatch.timezone)) {
        this.timezoneOptions.push({
          value: this.selectedWatch.timezone,
          label: watchTimezoneLabel(this.selectedWatch.timezone),
        });
        this.timezoneOptions.sort((left, right) => left.label.localeCompare(right.label));
      }
    },

    applySensitivityPreset() {
      const preset = WATCH_SENSITIVITY_PRESETS[this.sensitivityPreset];
      if (!preset || !this.selectedWatch) return;
      this.selectedWatch.min_confidence = preset.confidence;
      this.selectedWatch.min_novelty = preset.novelty;
      this.advancedSettingsOpen = false;
    },

    setThreshold(field, percentage) {
      if (!this.selectedWatch) return;
      const minimum = field === 'min_confidence' ? 85 : 70;
      const value = Math.max(minimum, Math.min(100, Number(percentage)));
      this.selectedWatch[field] = value / 100;
      this.sensitivityPreset = resolveWatchSensitivity(
        this.selectedWatch.min_confidence,
        this.selectedWatch.min_novelty,
      );
    },

    useDetectedTimezone() {
      if (!this.selectedWatch) return;
      this.selectedWatch.timezone = Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
    },

    frequencyLabel(minutes) { return watchFrequencyLabel(minutes); },
    timezoneLabel(timezone) { return watchTimezoneLabel(timezone); },
    settingsSummary() {
      if (!this.selectedWatch) return '';
      const summary = [__('Avatawork will check the sources :frequency.')
        .replace(':frequency', watchFrequencyLabel(this.selectedWatch.frequency_minutes))];
      if (this.selectedWatch.notify_urgent) {
        summary.push(__('Confirmed critical information will be sent immediately.'));
      }
      if (this.selectedWatch.digest_enabled) {
        summary.push(__('The summary will arrive at :time, :timezone time.')
          .replace(':time', this.selectedWatch.digest_time)
          .replace(':timezone', watchTimezoneLabel(this.selectedWatch.timezone)));
      } else {
        summary.push(__('No daily summary will be sent.'));
      }
      return summary.join(' ');
    },

    async reviewSignal(signal, disposition) {
      try {
        await api.post(`/watch-signals/${signal.id}/review`, { disposition });
        await this.loadDetail();
      } catch (error) {
        this.toastError(error, __('The review couldn’t be saved.'));
      }
    },

    async acknowledge(alert) {
      try {
        await api.post(`/watch-alerts/${alert.id}/acknowledge`, {});
        await this.loadDetail();
      } catch (error) {
        this.toastError(error, __('The alert couldn’t be acknowledged.'));
      }
    },

    async feedback(alert, type) {
      try {
        await api.post(`/watch-alerts/${alert.id}/feedback`, { type });
      } catch (error) {
        this.toastError(error, __('The feedback couldn’t be saved.'));
      }
    },

    signalGroups() { return groupSignalsByDisposition(this.signals); },

    groupLabel(group) { return __(group.label); },
    groupHint(group) { return __(group.hint); },

    /** The AI briefing of the latest run that produced one: a partial or empty run must not blank it. */
    runSummary() { return this.runs.find((run) => run.summary)?.summary || ''; },
    /**
     * The briefing arrives as one block. Two sentences a paragraph reads like
     * an answer instead of a wall; a text that already breaks lines is kept.
     */
    runSummaryText() {
      const text = this.runSummary().trim();
      if (text === '' || /\n\s*\n/.test(text)) return text;
      // A sentence ends on punctuation followed by a capital: « 4.2 » is not an end.
      const sentences = text.split(/(?<=[.!?])\s+(?=[A-ZÀ-ÝŒ«"(])/);
      const paragraphs = [];
      for (let i = 0; i < sentences.length; i += 2) {
        paragraphs.push(sentences.slice(i, i + 2).join(' ').trim());
      }
      return paragraphs.join('\n\n');
    },
    /** Roughly a screen of text: beyond that the briefing folds. */
    summaryLong() { return this.runSummary().length > 600; },

    unseenLabel() {
      if (!this.unseen) return '';
      return this.unseen > 1
        ? __(':count new items since your last visit').replace(':count', this.unseen)
        : __('1 new item since your last visit');
    },

    /**
     * Nothing new is information too, never an empty screen that reads like a
     * breakdown.
     */
    quietStateLabel() {
      const last = relativeTimeLabel(this.selectedWatch?.last_run_at);
      return last === ''
        ? __('Nothing new on this topic for now.')
        : __('Nothing new since your last visit. Last checked :when.')
          .replace(':when', last);
    },

    async markRead() {
      if (!this.selectedWatch || this.unseen === 0) return;
      try {
        await api.post(`/watches/${this.selectedWatch.id}/read`, {});
        this.unseen = 0;
      } catch (error) {
        this.toastError(error, __('The read status couldn’t be saved.'));
      }
    },

    /** Lead line, used when the run produced no AI briefing. */
    timelineLead() {
      const kept = this.signals.filter(
        (signal) => signal.disposition === 'digest' || signal.disposition === 'immediate',
      ).length;
      const discarded = this.signals.filter((signal) => signal.disposition === 'dismissed').length;
      if (this.signals.length === 0) return '';
      if (kept === 0) {
        return __('Nothing new on this topic: :discarded signals analyzed, all already known.')
          .replace(':discarded', discarded);
      }
      const lead = kept > 1
        ? __(':count new items kept.').replace(':count', kept)
        : __('1 new item kept.');
      return discarded > 0
        ? `${lead} ${__(':discarded already known signals were set aside.').replace(':discarded', discarded)}`
        : lead;
    },

    /** Confidence is only worth showing when it discriminates. */
    showsConfidence(signal) { return Number(signal?.confidence ?? 1) < 1; },
    showsCorroboration(signal) { return Number(signal?.corroboration_count ?? 0) >= 2; },
    corroborationLabel(signal) {
      return __('confirmed by :count sources').replace(':count', signal.corroboration_count);
    },
    signalTime(signal) { return relativeTimeLabel(signal?.event_date ?? signal?.published_at ?? signal?.created_at); },
    signalDateTime(signal) { return dateTimeValue(signal?.event_date ?? signal?.published_at ?? signal?.created_at); },
    sourceDomains(signal) { return signal?.source_domains || []; },

    /**
     * A signal reads as a short article once the editorial pass has written
     * one. Until then — and if writing it failed — the verified claim still
     * carries the item on its own, so the briefing is never empty.
     */
    signalHeadline(signal) { return signal?.article?.headline || signal?.claim || ''; },
    signalSummary(signal) {
      const summary = signal?.article?.summary;
      // Without an article the claim is already the headline; repeating it
      // underneath would read as a rendering bug.
      return summary || '';
    },
    signalAnalysis(signal) { return signal?.article?.analysis || ''; },
    signalTakeaways(signal) {
      const takeaways = signal?.article?.takeaways;
      return Array.isArray(takeaways) ? takeaways : [];
    },
    signalSoWhat(signal) { return signal?.article?.so_what || ''; },

    /**
     * The pages a claim rests on, resolved against the documents this run
     * actually read so the citation can show their title and their lead.
     *
     * Everything shown comes from what the watch already collected: rendering
     * a citation must never send the reader's browser out to the source site.
     */
    signalCitations(signal) {
      const urls = signal?.source_urls || [];
      const domains = signal?.source_domains || [];
      const seen = new Set();
      const citations = [];

      for (const rawUrl of urls) {
        const url = safeCitationUrl(rawUrl);
        if (!url) continue;
        const document = this.documents.find((item) => item.url === url);
        const domain = document?.domain || citationHost(url);
        if (!domain || seen.has(domain)) continue;
        seen.add(domain);
        citations.push({
          url,
          domain,
          label: citationLabel(domain),
          title: document?.title || '',
          excerpt: rawUrl === urls[0] ? (signal?.source_quote || '') : '',
        });
      }

      // Signals recorded before exact pages were kept still cite their hosts.
      for (const domain of domains) {
        if (!domain || seen.has(domain)) continue;
        seen.add(domain);
        const document = this.documents.find((item) => item.domain === domain);
        citations.push({
          url: safeCitationUrl(document?.url),
          domain,
          label: citationLabel(domain),
          title: document?.title || '',
          excerpt: '',
        });
      }

      return citations;
    },

    /** The first source is named; the rest are counted, as a reader scans. */
    citationOverflow(signal) { return Math.max(0, this.signalCitations(signal).length - 1); },

    /** The chip is two words wide; screen readers get the whole attribution. */
    citationAriaLabel(signal, citation) {
      const others = this.citationOverflow(signal);
      const source = __('Source: :name').replace(':name', citation.title || citation.domain);
      return others > 0
        ? `${source} ${__('and :count other source(s)').replace(':count', others)}`
        : source;
    },

    /**
     * Deep links into the existing Chat module, which already accepts `?q=`.
     * The watch folder travels along so the conversation opens in context.
     */
    chatLink(prompt) {
      const params = new URLSearchParams({ q: prompt });
      const folder = this.selectedWatch?.folder_id;
      if (folder) params.set('work_folder_id', folder);
      return `/app/chat?${params.toString()}`;
    },

    /**
     * Questions written by the run against its own signals. Falls back to
     * subject-based questions when a run produced none, so the block is never
     * generic filler and never empty.
     */
    followUps() {
      const watch = this.selectedWatch;
      if (!watch) return [];
      const generated = this.runs[0]?.follow_ups || [];
      const questions = generated.length > 0 ? generated : this.fallbackFollowUps();

      return questions.slice(0, 4).map((question, index) => ({
        id: `follow-${index}`,
        label: question,
        href: this.chatLink(question),
      }));
    },

    fallbackFollowUps() {
      const subject = this.selectedWatch?.topic || this.selectedWatch?.name || '';
      const top = this.signals.find(
        (signal) => signal.disposition === 'immediate' || signal.disposition === 'digest',
      );
      const questions = [
        __('What should I remember about :subject this week?').replace(':subject', subject),
        __('What are the concrete consequences for my business regarding :subject?').replace(':subject', subject),
      ];
      if (top) {
        questions.unshift(
          __('Explain this in detail: :claim').replace(':claim', String(top.claim).slice(0, 120)),
        );
      }
      return questions;
    },

    /** Free-form question typed in the floating bar, handed over to the Chat. */
    askFollowUp() {
      const question = this.followUpDraft.trim();
      if (question === '') return;
      window.location.href = this.chatLink(question);
    },

    // One card per page: a source seen by several runs must not repeat.
    sources() {
      const seen = new Set();
      return this.documents.filter((document) => {
        const key = document.url || document.id;
        if (seen.has(key)) return false;
        seen.add(key);
        return true;
      });
    },
    runErrorLabel(run) {
      return (run.errors || []).map((error) => (error.message ? __(error.message) : error.code)).filter(Boolean).join(' · ');
    },
    // Stored in English by the workers; older runs kept their French text.
    watchErrorLabel(watch) { return watch?.last_error?.message ? __(watch.last_error.message) : ''; },
    // Falls back to the outlet name rather than the bare host, so the source
    // cards read like the inline citations below them.
    sourceLabel(document) { return document.site_name || citationLabel(document.domain) || ''; },
    sourceTime(document) { return relativeTimeLabel(document.published_at ?? document.collected_at); },
    sourceDateTime(document) { return dateTimeValue(document.published_at ?? document.collected_at); },
    sourceTitle(document) { return document.title || document.domain || document.url; },

    reviewSignals() { return this.signals.filter((signal) => signal.disposition === 'review'); },
    immediateAlertFor(signal) { return this.alerts.find((alert) => alert.signal?.id === signal.id); },
    folderName(watch) { return watch.folder_name || this.folders.find((folder) => folder.id === watch.folder_id)?.name || __('Folder'); },
    date(value) { return safeDate(value); },
    dateTime(value) { return dateTimeValue(value); },
    statusLabel(status) { return __(WATCH_STATUS_LABELS[status] || 'Unknown status'); },
    operationalStatus(watch) { return watchOperationalStatus(watch); },
    operationalLabel(watch) { return __(watchOperationalLabel(watch)); },
    openWatchLabel(watch) { return __('Open the watch :name').replace(':name', watch?.name || ''); },
    operationalClass(watch) {
      const status = this.operationalStatus(watch);
      if (status === 'error') return 'badge-failure';
      if (status === 'overdue' || status === 'degraded') return 'badge-alert';
      return '';
    },
    nextRunLabel(watch) {
      const nextRun = safeDate(watch?.next_run_at);
      const status = this.operationalStatus(watch);
      if (status === 'archived') return __('Watch archived — no run scheduled');
      if (status === 'paused') return __('Watch paused — no run scheduled');
      if (watch?.overdue) {
        return nextRun === '—'
          ? __('Deadline passed — no run scheduled')
          : __('Deadline passed since :date').replace(':date', nextRun);
      }
      return nextRun === '—'
        ? __('No run scheduled')
        : __('Next run on :date').replace(':date', nextRun);
    },
    runStatusLabel(status) { return __(RUN_STATUS_LABELS[status] || 'Unknown status'); },
    runStageLabel(stage) { return __(RUN_STAGE_LABELS[stage] || 'Unknown step'); },
    severityLabel(severity) { return __(SIGNAL_SEVERITY_LABELS[severity] || 'Unknown level'); },
    dispositionLabel(disposition) { return __(SIGNAL_DISPOSITION_LABELS[disposition] || 'Unknown handling'); },
    deliveryStatusLabel(status) { return __(DELIVERY_STATUS_LABELS[status] || 'Unknown status'); },
    score(value) { return `${Math.round(Number(value || 0) * 100)} %`; },
    severityClass(severity) {
      return severity === 'critical' ? 'badge-failure' : severity === 'high' ? 'badge-alert' : severity === 'medium' ? 'badge-info' : 'badge-outline';
    },
    healthLabel(health) { return __(WATCH_OPERATIONAL_STATUS_LABELS[health] || 'Unknown status'); },
    // A server message may quote what the user typed; the toast renders HTML.
    toastError(error, fallback) {
      const text = String(this.errorMessage(error, fallback));
      globalThis.toast?.error(text.replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`));
    },

    errorMessage(error, fallback) {
      // The shared Api client exposes the server payload on `response.data`;
      // `error.message` already mirrors it and falls back to an untranslated
      // HTTP status text, which must never reach the interface.
      const payload = error?.response?.data?.message;
      if (typeof payload === 'string' && payload.trim() !== '') return payload;
      const status = error?.response?.status;
      if (typeof status === 'number') return fallback;
      return error?.message || fallback;
    },
  }));
}
