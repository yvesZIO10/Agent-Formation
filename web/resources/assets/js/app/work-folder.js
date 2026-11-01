'use strict';

import Alpine from 'alpinejs';
import api from './api';
import { toast } from '../base/toast';
import { __, p__ } from '../base/translate';
import {
  WATCH_STATUS_LABELS,
  watchOperationalLabel,
} from './watch-labels.js';
import { createIdempotencyKey } from './chat-utils.js';
import { taskOrigin, withTaskOrigin } from './meeting-report.js';
import { BLOCKS, blockTitle } from './process-blocks.js';

const blankFolder = () => ({
  type: 'client',
  name: '',
  summary: '',
  parent_id: '',
  website: '',
  industry: '',
  primary_need: '',
});

/** "Client / Project / Subfolder": the folder's readable path, itself last. */
export const folderPath = (folder) => [
  ...(folder?.ancestors || []).map((ancestor) => ancestor.name),
  folder?.name,
].filter(Boolean).join(' / ');

/**
 * Every folder of the workspace with its path, for the "Inside folder" and
 * "Move to" pickers, sorted by path.
 */
export async function fetchFolderPaths() {
  // One answer with every readable folder and its path, however many.
  const response = await api.get('/work-folders/paths');
  return response.data.data || [];
}

/**
 * "Move…": pick where a project goes, see who gains or loses access, confirm.
 * Spread into an Alpine component; `afterMove(folder)` reloads what it shows.
 */
export const folderMover = () => ({
  moveTarget: null,
  moveDestination: '',
  moveCandidates: [],
  movePreview: null,
  moveLoading: false,
  moveProcessing: false,
  moveError: '',

  canMove(folder) {
    // A BU stays at the top; a client moves into a BU or back to the top
    // (trou n°7); projects and subfolders move anywhere. Not from the trash.
    return Boolean(folder)
      && folder.type !== 'team'
      && !folder.trash?.deleted_at
      && folder.access?.capabilities?.move !== false;
  },

  async openMove(folder) {
    if (!this.canMove(folder)) {
      return;
    }
    this.moveTarget = folder;
    this.moveDestination = folder.parent?.id || '';
    this.movePreview = null;
    this.moveError = '';
    this.moveLoading = true;
    window.modal.open('work-folder-move');
    try {
      const id = String(folder.id);
      // Not into itself nor into one of its own subfolders.
      this.moveCandidates = (await fetchFolderPaths()).filter((candidate) => String(candidate.id) !== id
        && !(candidate.ancestor_ids || []).includes(id)
        && (folder.type !== 'client' || candidate.type === 'team'));
    } finally {
      this.moveLoading = false;
    }
  },

  moveDestinationPath() {
    if (!this.moveDestination) {
      return __('Top level, unfiled');
    }
    return this.moveCandidates.find((candidate) => String(candidate.id) === String(this.moveDestination))?.path || '';
  },

  moveIsNoop() {
    return String(this.moveDestination || '') === String(this.moveTarget?.parent?.id || '');
  },

  previewMove() {
    this.movePreview = null;
    this.moveError = '';
    if (!this.moveTarget || this.moveIsNoop()) {
      return Promise.resolve();
    }
    const destination = this.moveDestination;
    return api.post(`/access/work_folder/${this.moveTarget.id}/move-preview`, { folder_id: destination || null }, { errorHandler: false })
      .then((response) => {
        if (destination === this.moveDestination) {
          this.movePreview = response.data;
        }
      })
      .catch(() => {
        this.moveError = __('This folder cannot be moved there.');
      });
  },

  moveAccessSummary() {
    const preview = this.movePreview;
    if (!preview) {
      return '';
    }
    const gained = (preview.gained || []).length;
    const lost = (preview.lost || []).length;
    const changed = (preview.changed || []).length;
    if (!gained && !lost && !changed) {
      return __('Access stays the same.');
    }
    const say = (count, one, many) => (count === 1 ? one : many.replace(':count', count));
    return [
      gained ? say(gained, __('1 person gains access'), __(':count people gain access')) : null,
      lost ? say(lost, __('1 person loses access'), __(':count people lose access')) : null,
      changed ? say(changed, __('1 person changes role'), __(':count people change role')) : null,
    ].filter(Boolean).join(' · ');
  },

  confirmMove() {
    if (!this.movePreview || this.moveProcessing) {
      return;
    }
    this.moveProcessing = true;
    api.post(`/access/work_folder/${this.moveTarget.id}/move`, {
      folder_id: this.moveDestination || null,
      fingerprint: this.movePreview.fingerprint,
    })
      .then(() => {
        window.modal.close('work-folder-move');
        toast.success(__('Folder moved.'));
        this.afterMove?.(this.moveTarget);
      })
      .finally(() => {
        this.moveProcessing = false;
      });
  },
});

const blankWorkSystemDraft = () => ({
  root_name: '',
  profile: '',
  prompt: '',
  context: '',
  deadline: '',
});

const blankItem = () => ({
  type: 'note',
  title: '',
  body: '',
  is_done: false,
  due_at: '',
});

const memoryItemTypes = ['note', 'artifact'];

const blankTask = () => ({
  title: '',
  description: '',
  status: 'todo',
  priority: 'normal',
  due_at: '',
  remind_at: '',
  assignee_id: '',
});

const blankFolderProfile = () => ({
  name: '',
  summary: '',
  status: 'active',
  website: '',
  industry: '',
  primary_need: '',
});

const blankLink = () => ({
  type: 'library_item',
  resource_id: '',
  title: '',
  share_mode: 'viewer',
});

/**
 * Mirrors WebIngestionService::MAX_URLS_PER_IMPORT. The server refuses to do
 * more in one request, so the interface must not select more than that: the
 * picker used to let someone choose 100 pages and silently import 25.
 */
const WEB_IMPORT_MAX_PER_RUN = 25;

/** Mirrors the cap in WebIngestionService::searchTerms(). */
const WEB_IMPORT_MAX_FILTERS = 5;

const WEB_IMPORT_ACTIVE_JOB_STATUSES = ['pending', 'launching', 'running'];
const WEB_IMPORT_TERMINAL_JOB_STATUSES = ['completed', 'failed'];
const UUID_PATTERN =
  /^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;

const stableWebImportValue = (value) => {
  if (Array.isArray(value)) {
    return value.map(stableWebImportValue);
  }
  if (value && typeof value === 'object') {
    return Object.keys(value)
      .sort()
      .reduce((normalized, key) => {
        normalized[key] = stableWebImportValue(value[key]);
        return normalized;
      }, {});
  }

  return value;
};

/**
 * A compact, non-reversible browser fingerprint. The backend still validates
 * its own SHA-256 request fingerprint, so a browser-side collision fails
 * closed instead of reusing an operation for different provider input.
 */
export function webImportRequestFingerprint(operation, payload) {
  const serialized = JSON.stringify({
    operation,
    payload: stableWebImportValue(payload),
  });
  let first = 0x811c9dc5;
  let second = 0x9e3779b9;

  for (let index = 0; index < serialized.length; index++) {
    const code = serialized.charCodeAt(index);
    first = Math.imul(first ^ code, 0x01000193);
    second = Math.imul(second ^ code, 0x85ebca6b);
  }

  return [
    serialized.length.toString(16),
    (first >>> 0).toString(16).padStart(8, '0'),
    (second >>> 0).toString(16).padStart(8, '0'),
  ].join('-');
}

export function isWebImportJobActive(job) {
  return WEB_IMPORT_ACTIVE_JOB_STATUSES.includes(job?.status);
}

export function isWebImportJobTerminal(job) {
  return WEB_IMPORT_TERMINAL_JOB_STATUSES.includes(job?.status);
}

const blankWebImport = () => ({
  url: '',
  search: '',
  limit: 50,
  include_subdomains: false,
  ignore_query_parameters: true,
  save_initial_source: true,
});

const linkResourceSources = {
  library_item: {
    endpoint: '/library',
    params: { limit: 50, sort: 'updated_at:desc' },
  },
  conversation: {
    endpoint: '/library/conversations',
    params: { limit: 50 },
  },
  source: {
    endpoint: '/sources',
    params: { limit: 50, type: 'link' },
  },
  assistant: {
    endpoint: '/assistants',
    params: { limit: 50, all: true },
  },
  file: {
    endpoint: '/sources',
    params: { limit: 50, type: 'file' },
  },
  preset: {
    endpoint: '/promptkit/templates',
    params: { limit: 50 },
  },
  canvas: {
    endpoint: '/visual-studio/projects',
    params: { limit: 50 },
  },
  voice: {
    endpoint: '/voices',
    params: { limit: 50 },
  },
};

const blankPerson = () => ({
  name: '',
  email: '',
  phone: '',
  role: '',
  notes: '',
  is_primary: false,
});

// The V5 head bar and Details pane read an item's `title`; a folder has a name.
const withTitle = (folder) => (folder ? { ...folder, title: folder.name } : folder);

const blankInspector = () => ({
  children: [],
  tasks: [],
  items: [],
  links: [],
  people: [],
});

export function workFolderView() {
  // « Tracking » of a team or a client (trou n°10): what the viewer can read below it.
  // Trou n°13: the processes launched on the folder, step by step, and one to launch.
  Alpine.data('folderProcesses', (folderId) => ({
    runs: [],
    processes: [],
    me: null,
    loading: true,
    choice: '',
    busy: false,
    reasons: {},

    init() {
      this.load();
    },

    async load() {
      try {
        const data = (await api.get(`/work-folders/${folderId}/processes`, {}, { errorHandler: false })).data;
        this.runs = data.runs || [];
        this.processes = data.processes || [];
        this.me = data.me;
        this.choice = this.choice || this.processes[0]?.id || '';
      } catch (error) {
        toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
      } finally {
        this.loading = false;
      }
    },

    async launch() {
      if (!this.choice || this.busy) return;
      this.busy = true;
      try {
        await api.post(`/work-folders/${folderId}/processes`, { process_id: this.choice }, { errorHandler: false });
        toast.success(__('The process is launched.'));
        await this.load();
      } catch (error) {
        toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
      } finally {
        this.busy = false;
      }
    },

    async answer(run, nodeId, action) {
      if (this.busy) return;
      const reason = (this.reasons[run.id + nodeId] || '').trim();
      if (action === 'refuse' && reason === '') {
        toast.error(__('Say why you refuse: the person who redoes the step will read it.'));
        return;
      }
      if (action === 'cancel' && !window.confirm(__('Stop this process? The tasks already given stay.'))) return;
      this.busy = true;
      try {
        await api.post(`/processes/runs/${run.id}/${action}`, { node: nodeId, reason }, { errorHandler: false });
        await this.load();
      } catch (error) {
        toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
      } finally {
        this.busy = false;
      }
    },

    /** The blocks in the order of the drawing, from the start along its arrows. */
    steps(run) {
      const order = [];
      const queue = [run.nodes.find((node) => node.type === 'start')?.id];
      while (queue.length) {
        const current = queue.shift();
        if (!current || order.includes(current)) continue;
        order.push(current);
        run.edges.filter((edge) => edge.from === current).forEach((edge) => queue.push(edge.to));
      }
      return order
        .map((id) => run.nodes.find((node) => node.id === id))
        .filter((node) => node && node.type !== 'start' && node.type !== 'end')
        .map((node) => ({ node, step: run.steps[node.id] || null }));
    },

    icon(node) {
      return 'ti ti-' + (BLOCKS[node.type]?.icon || 'point');
    },

    title(node) {
      return node.label || blockTitle(node.type);
    },

    canAnswer(run, item) {
      return run.status === 'active' && item.node.type === 'approval' && item.step?.status === 'active'
        && (item.step.assignee === this.me || run.launcher_id === this.me);
    },

    stateLabel(item) {
      const step = item.step;
      if (!step) return p__('process', 'Not reached');
      if (step.status === 'blocked') return this.reason(step.reason);
      if (step.status === 'active') {
        if (item.node.type === 'client') return p__('process', 'Waiting for the client');
        if (item.node.type === 'agent') return p__('process', 'The Agent is working');
        if (item.node.type === 'wait') return p__('process', 'Waiting');
        return step.assignee_name ? __('With :name', { ':name': step.assignee_name }) : p__('process', 'Under way');
      }
      if (step.port === 'yes') return p__('process', 'Approved');
      if (step.port === 'no') return p__('process', 'Refused');
      return p__('process', 'Done');
    },

    reason(code) {
      return {
        no_one: __('No one can take this step: nobody holds the position, or the person cannot see the folder.'),
        agent_failed: __('The Agent could not finish. Look at its work in Agents, then launch the process again.'),
        agent_unavailable: __('Agents are not available in this workspace.'),
        task_missing: __('The step’s task was deleted.'),
        loop_limit: __('This step came back too many times.'),
      }[code] || __('The process stopped here.');
    },

    runLabel(run) {
      return {
        active: p__('process', 'Under way'),
        done: p__('process', 'Finished'),
        blocked: p__('process', 'Stopped'),
        cancelled: p__('process', 'Cancelled'),
      }[run.status] || run.status;
    },

    date(timestamp) {
      return new Intl.DateTimeFormat(document.documentElement.lang || undefined, { dateStyle: 'medium' }).format(new Date(timestamp * 1000));
    },
  }));

  /**
   * A team's members, on its page (26/10): the people its folder is shared with, as the
   * share window sets them. Shown to whoever may share the team; refreshed by that window.
   */
  Alpine.data('teamMembers', (folderId) => ({
    owner: null,
    members: [],
    wholeWorkspace: false,
    canShare: false,
    loaded: false,

    init() {
      this.load();
      this.onUpdate = (event) => {
        if (event.detail?.type === 'work_folder' && String(event.detail.id) === String(folderId)) this.apply(event.detail.state);
      };
      window.addEventListener('resource-access-updated', this.onUpdate);
    },

    destroy() {
      window.removeEventListener('resource-access-updated', this.onUpdate);
    },

    load() {
      api.get(`/access/work_folder/${folderId}`, {}, { errorHandler: false })
        .then((response) => this.apply(response.data))
        .catch(() => { this.canShare = false; })
        .finally(() => { this.loaded = true; });
    },

    apply(state) {
      this.canShare = Boolean(state?.grants);
      this.owner = state?.owner || null;
      this.wholeWorkspace = Boolean(state?.grants?.workspace);
      const ownerId = String(this.owner?.id || '');
      this.members = (state?.grants?.members || []).map((grant) => grant.user).filter((user) => String(user.id) !== ownerId);
    },

    nameOf(user) {
      return user?.name || user?.email || '';
    },

    add() {
      window.openResourceAccessPanel?.('work_folder', folderId);
    },
  }));

  Alpine.data('folderTracking', (url) => ({
    report: null,
    loading: true,
    failed: false,

    init() {
      api.get(url, {}, { errorHandler: false })
        .then((response) => {
          this.report = response.data;
        })
        .catch(() => {
          this.failed = true;
        })
        .finally(() => {
          this.loading = false;
        });
    },

    credits(value) {
      return new Intl.NumberFormat(document.documentElement.lang || undefined, { maximumFractionDigits: 0 }).format(Number(value || 0));
    },

    share(row) {
      return row.budget ? Math.round((row.credits * 100) / row.budget) : 0;
    },

    date(timestamp) {
      return timestamp
        ? new Intl.DateTimeFormat(document.documentElement.lang || undefined, { dateStyle: 'medium' }).format(new Date(timestamp * 1000))
        : '';
    },
  }));

  // « Stop receiving these alerts » (trou n°9): the person leaves a routine's or a watch's list.
  Alpine.data('alertStop', (target = {}) => ({
    done: false,
    name: '',
    isProcessing: false,

    stop() {
      if (this.isProcessing) {
        return;
      }
      this.isProcessing = true;
      api.post('/alert-recipients/stop', target)
        .then((response) => {
          this.name = response.data.name || '';
          this.done = true;
        })
        .finally(() => {
          this.isProcessing = false;
        });
    },

    doneMessage() {
      return this.name
        ? __('You will no longer receive the alerts of “:name”.').replace(':name', this.name)
        : __('You will no longer receive these alerts.');
    },
  }));

  // « My tasks » (trou n°8): the open tasks I must do, every folder, the earliest due first.
  Alpine.data('myTasks', () => ({
    tasks: [],
    loading: true,
    reasons: {},
    busy: false,

    init() {
      api.get('/work-folder-tasks/mine')
        .then((response) => {
          this.tasks = response.data.data || [];
        })
        .finally(() => {
          this.loading = false;
        });
    },

    complete(task) {
      api.patch(`/work-folder-tasks/${task.id}`, { status: 'done' })
        .then(() => {
          this.tasks = this.tasks.filter((current) => current.id !== task.id);
          toast.success(__('Task completed.'));
        });
    },

    isApproval(task) {
      return task.metadata?.process_kind === 'approval' && Boolean(task.metadata?.process_run);
    },

    /** Yes or no on a process's approval (trou n°13), as in the folder's « Processes » tab. */
    async answer(task, action) {
      if (this.busy) return;
      const reason = (this.reasons[task.id] || '').trim();
      if (action === 'refuse' && reason === '') {
        toast.error(__('Say why you refuse: the person who redoes the step will read it.'));
        return;
      }
      this.busy = true;
      try {
        const body = { node: task.metadata.process_node, reason };
        await api.post(`/processes/runs/${task.metadata.process_run}/${action}`, body, { errorHandler: false });
        this.tasks = this.tasks.filter((current) => current.id !== task.id);
        toast.success(action === 'approve' ? __('Approved.') : __('Refused. The process follows the refusal arrow.'));
      } catch (error) {
        toast.error(error?.response?.data?.message || __('The request didn’t go through. Your input has been kept: you can try again.'));
      } finally {
        this.busy = false;
      }
    },

    isLate(task) {
      return Boolean(task.due_at) && task.due_at * 1000 < new Date().setHours(0, 0, 0, 0);
    },

    formatDate(value) {
      return new Intl.DateTimeFormat(document.documentElement.lang || undefined, { dateStyle: 'medium' })
        .format(new Date(value * 1000));
    },
  }));

  Alpine.data('workFolders', () => ({
    ...folderMover(),
    folders: [],
    rootFolders: [],
    canCreateTeam: false,
    selectedFolderId: null,
    selectedFolder: null,
    view: 'tree',
    expanded: {},
    sort: 'recent',
    isLoading: true,
    isLoadingMore: false,
    hasMore: false,
    nextCursor: '',
    fetchRequestId: 0,
    inspectorLoading: false,
    inspectorRequestId: 0,
    inspector: blankInspector(),
    isProcessing: false,
    isGeneratingSystem: false,
    isApplyingSystem: false,
    workSystemGenerationStep: 0,
    workSystemGenerationTimer: null,
    deletingId: null,
    trashTarget: null,
    purgeTarget: null,
    query: '',
    creationMode: 'manual',
    workSystemStep: 1,
    model: blankFolder(),
    systemDraftModel: blankWorkSystemDraft(),
    systemDraft: null,
    systemDraftCatalog: [],
    systemBlueprintJson: '',
    editingPhaseKey: null,
    editingPhaseTitle: '',

    init() {
      const params = new URLSearchParams(window.location.search);
      const requestedView = params.get('view') || this.viewFromLegacyType(params.get('type')) || this.view;
      this.view = this.normalizeView(requestedView);
      this.query = params.get('query') || '';
      if (requestedView !== this.view || params.has('type')) {
        this.replaceUrl();
      }
      this.fetch({ reset: true });
      this.fetchRootFolders();
      this.$watch('query', () => {
        this.replaceUrl();
        this.fetch({ reset: true });
      });

      if (params.has('create')) {
        window.requestAnimationFrame(() => {
          this.openCreate(params.get('type') || 'client', params.get('parent_id') || '');
        });
      }
    },

    fetch({ reset = true } = {}) {
      if (!reset && (!this.hasMore || this.isLoadingMore)) {
        return Promise.resolve();
      }

      const requestId = ++this.fetchRequestId;

      if (reset) {
        this.isLoading = true;
        this.nextCursor = '';
        this.hasMore = false;
      } else {
        this.isLoadingMore = true;
      }

      return api.get('/work-folders', this.params({ reset }))
        .then((response) => {
          if (requestId !== this.fetchRequestId) {
            return null;
          }

          const folders = (response.data.data || []).map(withTitle).map((folder) => ({ ...folder, _depth: 0 }));
          if (reset) {
            this.expanded = {};
          }
          this.folders = reset ? folders : [...this.folders, ...folders];
          this.hasMore = Boolean(response.data.has_more);
          this.nextCursor = response.data.next_cursor || '';

          // The preview lives in the Details pane: only worth fetching
          // while that pane is showing.
          if (reset && window.sidebar?.isOpen('details')) {
            const selected = this.selectedFolderId
              ? this.folders.find((folder) => folder.id === this.selectedFolderId)
              : null;

            this.selectFolder(selected || this.folders[0] || null, { force: !selected });
          }

          return null;
        })
        .finally(() => {
          if (requestId === this.fetchRequestId) {
            this.isLoading = false;
            this.isLoadingMore = false;
          }
        });
    },

    loadMore() {
      return this.fetch({ reset: false });
    },

    /** Every folder a new one can go into: clients and projects, by path. */
    async fetchRootFolders() {
      const response = await api.get('/work-folders/paths');
      this.rootFolders = response.data.data || [];
      this.canCreateTeam = response.data.can_create_team === true;
    },

    /** The teams a client can go into (trou n°7). */
    teams() {
      return this.rootFolders.filter((folder) => folder.type === 'team');
    },

    afterMove() {
      this.fetch({ reset: true });
      this.fetchRootFolders();
    },

    /** The parent picked in the creation form, to say what the new folder becomes. */
    selectedParent() {
      return this.rootFolders.find((folder) => folder.id === this.model.parent_id) || null;
    },

    /** The tree shows the top level and opens on demand; a search lists matches with their path. */
    isTree() {
      return this.view === 'tree' && !this.query.trim();
    },

    params({ reset = true } = {}) {
      const params = {
        limit: 20,
        include_stats: 1,
        sort: this.sort,
        view: this.view,
      };

      if (this.view === 'tree') {
        params.view = 'all';
        params.sort = 'name:asc';
        if (!this.query.trim()) {
          params.root = 1;
        }
      }

      if (this.query.trim()) {
        params.query = this.query.trim();
      }

      if (!reset && this.nextCursor) {
        params.cursor = this.nextCursor;
      }

      return params;
    },

    views() {
      return [
        {
          id: 'tree',
          label: __('Tree'),
          icon: 'ti ti-binary-tree-2',
          description: __('Clients, their projects and subfolders. Open a line to see what it holds.'),
        },
        {
          id: 'actionable',
          label: __('To handle'),
          icon: 'ti ti-list-check',
          description: __('Folders with open tasks, items or recent signals.'),
        },
        {
          id: 'recent',
          label: __('Recent'),
          icon: 'ti ti-clock',
          description: __('Most recently active folders, newest first.'),
        },
        {
          id: 'shared_with_me',
          label: __('Shared with me'),
          icon: 'ti ti-user-share',
          description: __('Folders you can access through direct or workspace sharing, even if their parent stays hidden.'),
        },
      ];
    },

    /** Reached from the link under the list, not from the tabs. */
    trashView() {
      return {
        id: 'trash',
        label: __('Trash'),
        icon: 'ti ti-trash',
        description: __('Deleted folders, kept for 30 days before they’re automatically purged.'),
      };
    },

    currentView() {
      if (this.view === 'trash') {
        return this.trashView();
      }
      return this.views().find((view) => view.id === this.view) || this.views()[0];
    },

    currentViewDescription() {
      return this.currentView().description;
    },

    setView(view) {
      const nextView = this.normalizeView(view);
      if (nextView === this.view) {
        return;
      }

      this.view = nextView;
      this.replaceUrl();
      this.fetch({ reset: true });
    },

    setType(type) {
      this.setView(this.viewFromLegacyType(type) || 'all');
    },

    normalizeView(view) {
      // The old cuts by type all live in the tree now.
      if (['systems', 'clients', 'projects', 'unfiled', 'all'].includes(view)) {
        return 'tree';
      }

      const views = ['tree', 'actionable', 'recent', 'shared_with_me', 'trash'];
      return views.includes(view) ? view : 'tree';
    },

    viewFromLegacyType(type) {
      return ['client', 'project', 'system'].includes(type) ? 'tree' : null;
    },

    hasChildren(folder) {
      return this.stat(folder, 'children_count') > 0;
    },

    isExpanded(folder) {
      return Boolean(this.expanded[folder.id]);
    },

    /** Opens a line of the tree in place, or folds it with everything under it. */
    toggleFolder(folder) {
      const index = this.folders.findIndex((item) => item.id === folder.id);
      if (index < 0) {
        return Promise.resolve();
      }

      if (this.isExpanded(folder)) {
        let end = index + 1;
        while (end < this.folders.length && this.folders[end]._depth > folder._depth) {
          delete this.expanded[this.folders[end].id];
          end += 1;
        }
        this.folders.splice(index + 1, end - index - 1);
        delete this.expanded[folder.id];
        return Promise.resolve();
      }

      this.expanded[folder.id] = 'loading';
      // ponytail: first 50 children of a folder; paginate here if one holds more.
      return api.get('/work-folders', {
        view: 'all', parent_id: folder.id, include_stats: 1, sort: 'name:asc', limit: 50,
      })
        .then((response) => {
          const at = this.folders.findIndex((item) => item.id === folder.id);
          if (at < 0 || this.expanded[folder.id] !== 'loading') {
            return;
          }
          const children = (response.data.data || [])
            .map(withTitle)
            .map((child) => ({ ...child, _depth: (folder._depth || 0) + 1 }));
          this.folders.splice(at + 1, 0, ...children);
          this.expanded[folder.id] = true;
        })
        .catch(() => {
          delete this.expanded[folder.id];
        });
    },

    rowIndent(folder) {
      // The whole line steps in, so each level reads as sitting inside the one above.
      return this.isTree() && folder._depth ? `margin-inline-start: ${folder._depth * 1.75}rem` : '';
    },

    replaceUrl() {
      const params = new URLSearchParams(window.location.search);
      params.delete('type');

      if (this.view && this.view !== 'tree') {
        params.set('view', this.view);
      } else {
        params.delete('view');
      }

      if (this.query.trim()) {
        params.set('query', this.query.trim());
      } else {
        params.delete('query');
      }

      const query = params.toString();
      window.history.replaceState({}, '', query ? `${window.location.pathname}?${query}` : window.location.pathname);
    },

    selectFolder(folder, { force = false } = {}) {
      if (!folder) {
        this.selectedFolderId = null;
        this.selectedFolder = null;
        this.inspectorLoading = false;
        this.inspector = blankInspector();
        return;
      }

      const changed = this.selectedFolderId !== folder.id;
      this.selectedFolderId = folder.id;
      this.selectedFolder = folder;

      if (this.view === 'trash') {
        this.inspectorLoading = false;
        this.inspector = blankInspector();
        return;
      }

      if (changed || force) {
        this.fetchInspector(folder);
      }
    },

    fetchInspector(folder) {
      const requestId = ++this.inspectorRequestId;
      this.inspectorLoading = true;
      this.inspector = blankInspector();
      const clientId = this.folderClientId(folder);

      const requests = {
        children: api.get(`/work-folders/${folder.id}/children`, { limit: 4 }),
        links: api.get(`/work-folders/${folder.id}/links`, { limit: 3 }),
      };

      if (folder.type === 'project') {
        requests.tasks = api.get(`/work-folders/${folder.id}/tasks`, { limit: 4, open: 1 });
        requests.items = api.get(`/work-folders/${folder.id}/items`, { limit: 3 });
      }

      if (clientId) {
        requests.people = api.get(`/work-folders/${clientId}/contacts`, { limit: 3 });
      }

      return Promise.allSettled(Object.entries(requests).map(([key, promise]) => (
        promise.then((response) => [key, response.data.data || []])
      )))
        .then((results) => {
          if (requestId !== this.inspectorRequestId || this.selectedFolderId !== folder.id) {
            return;
          }

          const inspector = blankInspector();
          results.forEach((result) => {
            if (result.status === 'fulfilled') {
              const [key, data] = result.value;
              inspector[key] = data;
            }
          });

          this.inspector = inspector;
        })
        .finally(() => {
          if (requestId === this.inspectorRequestId) {
            this.inspectorLoading = false;
          }
        });
    },

    openSelectedInChat() {
      if (!this.selectedFolderId) {
        return;
      }

      window.location.href = `/app/chat?work_folder_id=${this.selectedFolderId}`;
    },

    stat(folder, key) {
      return Number(folder?.stats?.[key] || 0);
    },

    statLabel(folder, key, singular, plural) {
      const count = this.stat(folder, key);
      return `${count} ${count > 1 ? plural : singular}`;
    },

    folderClientId(folder) {
      if (folder?.type === 'client') {
        return folder.id;
      }

      return folder?.root_client?.id || null;
    },

    folderPath,

    activityAt(folder) {
      return folder?.stats?.last_activity_at || folder?.updated_at || folder?.created_at || null;
    },

    inspectorLinkCategoryDefinitions() {
      return [
        {
          id: 'conversations',
          label: __('Conversations'),
          description: __('Chat conversations linked to the folder.'),
          icon: 'ti ti-message-circle',
          iconKey: 'chat',
          color: 'bg-linear-to-br from-[#00A6FB] to-[#006ABF]',
        },
        {
          id: 'documents',
          label: __('Documents'),
          description: __('Documents linked to the folder.'),
          icon: 'ti ti-pencil',
          iconKey: 'writer',
          color: 'bg-linear-to-br from-[#FCBF49] to-[#F77F00]',
        },
        {
          id: 'images',
          label: __('Images'),
          description: __('Images linked to the folder.'),
          icon: 'ti ti-photo',
          iconKey: 'imagine',
          color: 'bg-linear-to-br from-[#E6C0FE] to-[#984CF8]',
        },
        {
          id: 'videos',
          label: __('Videos'),
          description: __('Videos linked to the folder.'),
          icon: 'ti ti-player-play-filled',
          iconKey: 'video',
          color: 'bg-linear-to-br from-[#FF188F] to-[#F38383]',
        },
        {
          id: 'transcriptions',
          label: __('Meetings'),
          description: __('Transcriptions, summaries and meeting notes linked to the folder.'),
          icon: 'ti ti-headphones',
          iconKey: 'transcriber',
          color: 'bg-linear-to-br from-[#30C862] to-[#00A6FB]',
        },
        {
          id: 'speeches',
          label: __('Voice-over'),
          description: __('Generated voices linked to the folder.'),
          icon: 'ti ti-microphone',
          iconKey: 'voiceover',
          color: 'bg-linear-to-br from-[#BCE143] to-[#30C862]',
        },
        {
          id: 'isolated_voices',
          label: __('Isolated voices'),
          description: __('Cleaned-up voices linked to the folder.'),
          icon: 'ti ti-wave-sine',
          iconKey: 'voice-isolator',
          color: 'bg-linear-to-br from-[#6283FB] to-[#C883F3]',
        },
        {
          id: 'classifications',
          label: __('Classifications'),
          description: __('Classification reports linked to the folder.'),
          icon: 'ti ti-list-details',
          iconKey: 'classifier',
          color: 'bg-linear-to-br from-[#E562FB] to-[#F8C06D]',
        },
        {
          id: 'compositions',
          label: __('Music tracks'),
          description: __('Music, sound effects and tracks linked to the folder.'),
          icon: 'ti ti-music',
          iconKey: 'composer',
          color: 'bg-linear-to-br from-[#600989] to-[#CF83F3]',
        },
        {
          id: 'sources',
          label: __('Sources'),
          description: __('Sources and reference links.'),
          icon: 'ti ti-database',
          color: 'bg-linear-to-br from-[#64748B] to-[#111827]',
        },
        {
          id: 'assistants',
          label: __('Assistants'),
          description: __('Assistants linked to the folder.'),
          icon: 'ti ti-robot',
          color: 'bg-linear-to-br from-[#14B8A6] to-[#0F766E]',
        },
        {
          id: 'files',
          label: __('Files'),
          description: __('Files attached to the folder.'),
          icon: 'ti ti-file',
          color: 'bg-linear-to-br from-[#94A3B8] to-[#475569]',
        },
        {
          id: 'library',
          label: __('Library'),
          description: __('Other Library items.'),
          icon: 'ti ti-files',
          color: 'bg-linear-to-br from-[#A78BFA] to-[#6D28D9]',
        },
      ];
    },

    inspectorLinkCategoryId(link) {
      const object = link?.metadata?.resource_object || link?.resolved_object || '';

      if (link?.type === 'conversation' || object === 'conversation') {
        return 'conversations';
      }

      if (link?.type === 'assistant' || object === 'assistant') {
        return 'assistants';
      }

      if (link?.type === 'source' || object === 'link_unit') {
        return 'sources';
      }

      if (link?.type === 'file' || object === 'file_unit') {
        return 'files';
      }

      return {
        document: 'documents',
        code_document: 'documents',
        image: 'images',
        video: 'videos',
        transcription: 'transcriptions',
        speech: 'speeches',
        isolated_voice: 'isolated_voices',
        classification: 'classifications',
        composition: 'compositions',
      }[object] || (link?.type === 'library_item' ? 'documents' : 'library');
    },

    inspectorLinkCategory(link) {
      const definitions = this.inspectorLinkCategoryDefinitions();

      return definitions
        .find((category) => category.id === this.inspectorLinkCategoryId(link))
        || definitions[definitions.length - 1];
    },

    inspectorLinkTitle(link) {
      return link?.resolved_title
        || link?.title
        || link?.resource_id
        || __('Linked item');
    },

    inspectorLinkMeta(link) {
      return link?.resolved_description
        || link?.type_label
        || this.inspectorLinkCategory(link)?.label
        || link?.type
        || __('Linked item');
    },

    inspectorLinkHref(link) {
      if (link?.href) {
        return link.href;
      }

      if (link?.metadata?.resource_href) {
        return link.metadata.resource_href;
      }

      const sourceQuery = link?.type === 'file' ? '?type=file' : '?type=link';

      return {
        conversation: `/app/chat/${link?.resource_id || ''}`,
        assistant: `/app/assistants/${link?.resource_id || ''}`,
        source: `/app/sources${sourceQuery}`,
        file: `/app/sources${sourceQuery}`,
        library_item: '/app/library',
      }[link?.type] || '#';
    },

    inspectorLinkIsOpenable(link) {
      const href = this.inspectorLinkHref(link);
      return Boolean(href && href !== '#' && !href.endsWith('/'));
    },

    openCreate(type = 'client', parentId = '') {
      this.creationMode = 'manual';
      this.model = { ...blankFolder(), type, parent_id: parentId };
      this.resetWorkSystemDraft();
      window.modal.open('create-work-folder');
    },

    openCreateWithAi() {
      this.creationMode = 'ai';
      this.model = blankFolder();
      this.resetWorkSystemDraft();
      this.workSystemStep = 1;
      window.modal.open('create-work-folder');
    },

    setCreationMode(mode) {
      this.creationMode = mode === 'ai' ? 'ai' : 'manual';
      if (this.creationMode === 'ai') {
        this.workSystemStep = 1;
      }
    },

    workSystemSteps() {
      return [
        { id: 1, label: __('Scoping'), hint: __('Need'), icon: 'ti ti-target-arrow' },
        { id: 2, label: __('Context'), hint: __('Constraints'), icon: 'ti ti-adjustments-horizontal' },
        { id: 3, label: __('Draft'), hint: __('Approval'), icon: 'ti ti-checkup-list' },
      ];
    },

    setWorkSystemStep(step) {
      this.workSystemStep = Math.min(3, Math.max(1, Number(step) || 1));
    },

    nextWorkSystemStep() {
      if (!this.canAdvanceWorkSystemStep()) {
        return;
      }

      this.setWorkSystemStep(this.workSystemStep + 1);
    },

    previousWorkSystemStep() {
      this.setWorkSystemStep(this.workSystemStep - 1);
    },

    canAdvanceWorkSystemStep() {
      if (this.workSystemStep === 1) {
        return this.systemDraftModel.prompt.trim().length > 0;
      }

      return true;
    },

    /** Row menu "Details": preview the folder in the right-hand pane. */
    openDetails(folder) {
      this.selectFolder(folder);
      window.sidebar.open('details');
    },

    /** Figures under a row's name: type, parent, and what the folder holds. */
    rowMeta(folder) {
      return [
        folder.type_label || folder.type,
        // In the tree the indentation already says where a folder sits.
        this.isTree() ? null : ((folder.ancestors || []).map((ancestor) => ancestor.name).join(' / ') || null),
        this.stat(folder, 'open_tasks_count') > 0 ? this.statLabel(folder, 'open_tasks_count', __('task'), __('tasks')) : null,
        this.stat(folder, 'links_count') > 0 ? this.statLabel(folder, 'links_count', __('item'), __('items')) : null,
        this.stat(folder, 'children_count') > 0
          ? ({
            client: () => this.statLabel(folder, 'children_count', __('project'), __('projects')),
            team: () => this.statLabel(folder, 'children_count', __('client'), __('clients')),
          }[folder.type] || (() => this.statLabel(folder, 'children_count', __('subfolder'), __('subfolders'))))()
          : null,
      ].filter(Boolean).join(' · ');
    },

    /** sections/empty.twig offers "reset filters" when this is true. */
    get isFiltered() {
      return this.query.trim() !== '';
    },

    create() {
      if (this.isProcessing) {
        return;
      }

      this.isProcessing = true;
      api.post('/work-folders', this.payload({
        ...this.model,
        // A BU stays at the top; a client goes at the top or into a BU.
        parent_id: this.model.type === 'team' ? '' : this.model.parent_id,
      }))
        .then((response) => {
          toast.success(__('Folder created.'));
          if (this.model.type === 'team') {
            // A BU is seen by its members only: choose them right away.
            window.modal.close();
            this.fetch({ reset: true });
            this.fetchRootFolders();
            window.openResourceAccessPanel?.('work_folder', response.data.id);
            return;
          }
          window.location.href = response.data.href || `/app/work-folders/${response.data.id}`;
        })
        .finally(() => {
          this.isProcessing = false;
        });
    },

    generateWorkSystemDraft() {
      if (this.isGeneratingSystem || !this.systemDraftModel.prompt.trim()) {
        return;
      }

      this.isGeneratingSystem = true;
      this.startWorkSystemGenerationProgress();
      api.post('/work-systems/drafts', this.payload(this.systemDraftModel))
        .then((response) => {
          this.systemDraft = response.data.blueprint || null;
          this.systemDraftCatalog = response.data.catalog || [];
          this.systemBlueprintJson = JSON.stringify(this.systemDraft, null, 2);
          this.workSystemStep = 3;
          toast.success(__('Draft generated.'));
        })
        .finally(() => {
          this.isGeneratingSystem = false;
          this.stopWorkSystemGenerationProgress();
        });
    },

    startWorkSystemGenerationProgress() {
      this.stopWorkSystemGenerationProgress();
      this.workSystemGenerationStep = 0;
      this.workSystemGenerationTimer = window.setInterval(() => {
        this.workSystemGenerationStep = (this.workSystemGenerationStep + 1) % this.workSystemGenerationMessages().length;
      }, 2400);
    },

    stopWorkSystemGenerationProgress() {
      if (this.workSystemGenerationTimer) {
        window.clearInterval(this.workSystemGenerationTimer);
        this.workSystemGenerationTimer = null;
      }
    },

    workSystemGenerationMessages() {
      return [
        __('Analyzing the need and context...'),
        __('Identifying the folder’s steps...'),
        __('Organizing tasks and deliverables...'),
        __('Preparing the draft for approval...'),
      ];
    },

    workSystemGenerationMessage() {
      const messages = this.workSystemGenerationMessages();
      return messages[this.workSystemGenerationStep] || messages[0];
    },

    applyWorkSystemDraft() {
      if (this.isApplyingSystem || !this.systemBlueprintJson.trim()) {
        return;
      }

      const blueprint = this.normalizedSystemDraft();
      if (!blueprint) {
        return;
      }

      this.isApplyingSystem = true;
      api.post('/work-systems', { blueprint })
        .then((response) => {
          toast.success(__('Client folder created.'));
          window.location.href = response.data.root_folder_href || `/app/work-folders/${response.data.root_folder_id}`;
        })
        .finally(() => {
          this.isApplyingSystem = false;
        });
    },

    parseSystemBlueprint() {
      try {
        return JSON.parse(this.systemBlueprintJson);
      } catch (error) {
        toast.error(__('The JSON draft is invalid.'));
        return null;
      }
    },

    normalizedSystemDraft() {
      if (this.systemDraft && typeof this.systemDraft === 'object') {
        return this.cloneWorkSystemDraft(this.systemDraft);
      }

      return this.parseSystemBlueprint();
    },

    cloneWorkSystemDraft(draft) {
      if (!draft || typeof draft !== 'object') {
        return null;
      }

      try {
        return JSON.parse(JSON.stringify(draft));
      } catch (error) {
        return null;
      }
    },

    workSystemTypeLabel(type) {
      const labels = {
        phase: __('Project'),
        task: __('Task'),
        checklist: __('Checklist'),
        note: __('Note'),
        document: __('Document'),
        deliverable: __('Deliverable'),
        contact_role: __('Role'),
        deadline: __('Due date'),
        decision: __('Decision'),
        risk: __('Risk'),
        resource: __('Resource'),
      };

      return labels[type] || type || __('Item');
    },

    workSystemPhases() {
      const blocks = Array.isArray(this.systemDraft?.blocks) ? this.systemDraft.blocks : [];
      return blocks.filter((block) => block?.type === 'phase');
    },

    /** The draft's phases and the keys of one phase and all its sub-phases. */
    draftSubtreeKeys(phase) {
      const keys = new Set([phase.key]);
      let grew = true;
      while (grew) {
        grew = false;
        this.workSystemPhases().forEach((item) => {
          if (!keys.has(item.key) && keys.has(item.parent_key)) {
            keys.add(item.key);
            grew = true;
          }
        });
      }
      return keys;
    },

    /** Keeps phases parent first, depth first, as the server orders them. */
    reorderDraftPhases() {
      const blocks = this.systemDraft?.blocks || [];
      const phases = blocks.filter((block) => block.type === 'phase');
      const keys = new Set(phases.map((phase) => phase.key));
      const ordered = [];
      const visit = (parentKey) => phases
        .filter((phase) => (keys.has(phase.parent_key) ? phase.parent_key : '') === parentKey)
        .forEach((phase) => {
          ordered.push(phase);
          visit(phase.key);
        });
      visit('');
      this.systemDraft.blocks = [...ordered, ...blocks.filter((block) => block.type !== 'phase')];
    },

    syncDraftJson() {
      this.systemBlueprintJson = JSON.stringify(this.systemDraft, null, 2);
    },

    startRenameDraftPhase(phase) {
      this.editingPhaseKey = phase.key;
      this.editingPhaseTitle = phase.title;
      this.$nextTick(() => document.getElementById(`draft-phase-${phase.key}`)?.focus());
    },

    saveRenameDraftPhase(phase) {
      const title = this.editingPhaseTitle.trim();
      if (this.editingPhaseKey === phase.key && title) {
        phase.title = title.slice(0, 255);
        this.syncDraftJson();
      }
      this.editingPhaseKey = null;
    },

    /** Takes the folder out of the draft, with its subfolders and what they hold. */
    removeDraftPhase(phase) {
      const keys = this.draftSubtreeKeys(phase);
      this.systemDraft.blocks = (this.systemDraft.blocks || []).filter((block) => !keys.has(block.key)
        && !(block.type !== 'phase' && keys.has(block.parent_key)));
      this.syncDraftJson();
    },

    /** One level up: the subfolder joins its parent's level, its own subfolders with it. */
    outdentDraftPhase(phase) {
      const parent = this.workSystemPhases().find((item) => item.key === phase.parent_key);
      if (!parent) {
        return;
      }
      phase.parent_key = parent.parent_key || '';
      this.reorderDraftPhases();
      this.syncDraftJson();
    },

    workSystemItemsLabel(count) {
      return count <= 1
        ? __(':count element').replace(':count', count)
        : __(':count elements').replace(':count', count);
    },

    /** 0 for a phase under the client, 1 for a sub-phase, and so on. */
    workSystemPhaseDepth(phase) {
      const byKey = Object.fromEntries(this.workSystemPhases().map((item) => [item.key, item]));
      let depth = 0;
      for (let parent = byKey[phase?.parent_key]; parent && depth < 5; parent = byKey[parent.parent_key]) {
        depth += 1;
      }
      return depth;
    },

    workSystemPhaseParentTitle(phase) {
      return this.workSystemPhases().find((item) => item.key === phase?.parent_key)?.title || '';
    },

    workSystemBlocksForPhase(phaseKey) {
      const blocks = Array.isArray(this.systemDraft?.blocks) ? this.systemDraft.blocks : [];
      return blocks.filter((block) => block?.type !== 'phase' && block?.parent_key === phaseKey);
    },

    workSystemUngroupedBlocks() {
      const blocks = Array.isArray(this.systemDraft?.blocks) ? this.systemDraft.blocks : [];
      const phaseKeys = new Set(this.workSystemPhases().map((phase) => phase.key));
      return blocks.filter((block) => block?.type !== 'phase' && !phaseKeys.has(block?.parent_key));
    },

    resetWorkSystemDraft() {
      this.systemDraftModel = blankWorkSystemDraft();
      this.systemDraft = null;
      this.systemDraftCatalog = [];
      this.systemBlueprintJson = '';
      this.workSystemStep = 1;
      this.isGeneratingSystem = false;
      this.stopWorkSystemGenerationProgress();
      this.isApplyingSystem = false;
    },

    confirmTrash(folder) {
      if (this.deletingId) return;
      this.trashTarget = folder;
      window.modal.open('work-folder-trash-modal');
    },

    deleteFolder(folder) {
      if (this.deletingId || !folder) {
        return;
      }

      this.deletingId = folder.id;
      api.delete(`/work-folders/${folder.id}`)
        .then(() => {
          window.modal.close();
          this.trashTarget = null;
          this.folders = this.folders.filter((item) => item.id !== folder.id);
          if (this.selectedFolderId === folder.id) {
            this.selectFolder(null);
          }
          toast.show(__('Folder deleted.'), 'ti ti-trash');
        })
        .finally(() => {
          this.deletingId = null;
        });
    },

    restoreFolder(folder) {
      if (this.deletingId) return;
      this.deletingId = folder.id;
      api.post(`/access/work_folder/${folder.id}/restore`)
        .then(() => {
          this.folders = this.folders.filter((item) => item.id !== folder.id);
          if (this.selectedFolderId === folder.id) {
            this.selectFolder(null);
          }
          toast.success(__('Folder restored.'));
        })
        .finally(() => { this.deletingId = null; });
    },

    askPurgeFolder(folder) {
      if (this.deletingId) return;
      this.purgeTarget = folder;
      window.modal.open('work-folder-delete-modal');
    },

    purgeFolder(folder) {
      if (this.deletingId || !folder) return;
      this.deletingId = folder.id;
      api.delete(`/access/work_folder/${folder.id}/permanent`)
        .then(() => {
          window.modal.close();
          this.purgeTarget = null;
          this.folders = this.folders.filter((item) => item.id !== folder.id);
          if (this.selectedFolderId === folder.id) {
            this.selectFolder(null);
          }
          toast.show(__('Folder permanently deleted.'), 'ti ti-trash');
        })
        .finally(() => { this.deletingId = null; });
    },

    payload(model) {
      return Object.entries(model).reduce((payload, [key, value]) => {
        if (value === '' || value === null || value === undefined) {
          return payload;
        }
        payload[key] = value;
        return payload;
      }, {});
    },

    icon(folder) {
      return { client: 'ti ti-building', team: 'ti ti-building-community' }[folder.type] || 'ti ti-folder';
    },
  }));

  Alpine.data('workFolderDetail', (initialFolder, options = {}) => ({
    ...folderMover(),
    childrenLimit: 6,
    showAllChildren: false,

    visibleChildren() {
      return this.showAllChildren ? this.children : this.children.slice(0, this.childrenLimit);
    },

    childMeta(child) {
      const count = Number(this.childTaskCounts[child?.id] || child?.open_tasks_count || 0);
      return [
        count > 0 ? this.childTaskCountLabel(child) : null,
        child.status !== 'active' ? (child.status_label || child.status) : null,
        child.summary || null,
      ].filter(Boolean).join(' · ');
    },

    afterMove() {
      window.location.reload();
    },

    folder: withTitle(initialFolder),
    visualStudioEnabled: Boolean(options.visualStudioEnabled),
    watchEnabled: Boolean(options.watchEnabled),
    overviewEnabled: options.overviewEnabled !== false,
    overviewController: null,
    collectionMeta: {},
    items: [],
    links: [],
    children: [],
    siblings: [],
    people: [],
    tasks: [],
    visualStudioProjects: [],
    documents: [],
    watches: [],
    taskLinks: {},
    childTaskCounts: {},
    childOpenTasks: [],
    taskDraftLinks: [],
    taskDueTouched: false,
    taskPriorityTouched: false,
    taskModel: blankTask(),
    taskEditModel: blankTask(),
    folderProfileModel: blankFolderProfile(),
    monthlyBudget: '',

    /** The workspace's owner sets a client's budget (t29); the server holds the same rule. */
    ownsWorkspace() {
      return Alpine.store('workspace')?.owner?.id === Alpine.store('user')?.id;
    },
    taskComposerOpen: false,
    taskMenu: null,
    taskEditOrigin: null,
    taskFilter: 'open',
    // Who a task can be given to: members who see this folder (trou n°8).
    taskAssignees: [],
    taskAssigneesRequest: null,
    // Projects and subfolders show above the tabs; the tabs hold the work.
    activePanel: initialFolder?.type === 'project' ? 'tasks' : 'tracking',
    isProcessing: false,
    deletingId: null,
    pendingTaskDelete: null,
    pendingItemDelete: null,
    childProjectModel: {
      name: '',
      summary: '',
    },
    itemModel: blankItem(),
    linkModel: blankLink(),
    webImportModel: blankWebImport(),
    webImportPreview: [],
    webImportSelectedUrls: [],
    webImportPreviewed: false,
    webImportJob: null,
    webImportJobRequest: null,
    webImportIdempotencyRequests: {},
    webImportPollTimer: null,
    webImportLimitOptions: [10, 25, 50, 100],
    /*
     * Labels are translated. The search values are not: they are matched
     * against the target site's own URLs, so they follow the language of the
     * site being imported, not the reader's. They assume a French-language
     * site — the shortcut simply finds nothing on an English one, and the
     * free-text field above remains the way to search any other language.
     */
    webImportFilterPresets: [
      { label: __('Blog'), value: 'blog' },
      { label: __('Pricing'), value: 'tarifs' },
      { label: __('Documentation'), value: 'docs' },
      { label: __('News'), value: 'actualites' },
      { label: __('Products'), value: 'produits' },
    ],
    linkResources: [],
    linkResourceQuery: '',
    linkResourcesType: null,
    selectedLinkResourceIds: [],
    selectedLinkResourceMeta: [],
    linkAccessPreviews: [],
    personModel: blankPerson(),
    currentItem: null,
    viewItem: null,
    currentLink: null,
    currentLinkCategoryId: null,
    currentTaskForLink: null,
    currentTask: null,
    currentPerson: null,
    loading: {
      items: true,
      links: true,
      children: true,
      childTasks: false,
      siblings: true,
      people: true,
      tasks: true,
      visualStudioProjects: true,
      documents: true,
      watches: Boolean(options.watchEnabled),
      linkResources: false,
      presentation: false,
      webImport: false,
    },

    init() {
      if (this.watchEnabled) {
        this.fetchWatches();
      }
      this.fetchDocuments();
      if (this.overviewEnabled) {
        this.fetchOverview();
      } else {
        this.fetchLegacyOverview();
      }
      this.$watch('linkModel.type', () => {
        this.linkModel.resource_id = '';
        this.linkModel.title = '';
        this.linkResourceQuery = '';
        this.selectedLinkResourceIds = [];
        this.selectedLinkResourceMeta = [];
        this.fetchLinkResources(true);
      });
      this.$watch('linkResourceQuery', () => {
        this.fetchLinkResources(true);
      });
      this.$watch('selectedLinkResourceIds', () => {
        this.previewSelectedLinkAccess();
      });
    },

    destroy() {
      this.overviewController?.abort();
      this.overviewController = null;
      this.stopWebImportPolling();
    },

    fetchOverview() {
      this.overviewController?.abort();

      const controller = new AbortController();
      let fallbackStarted = false;
      this.overviewController = controller;

      return api.get(`/work-folders/${this.folder.id}/overview`, { limit: 20 }, {
        signal: controller.signal,
        errorHandler: false,
      }).then((response) => {
        if (controller.signal.aborted || this.overviewController !== controller) {
          return;
        }

        const collections = response.data.collections || {};
        const collection = (name) => collections[name] || { data: [], has_more: false, next_cursor: null };
        const children = collection('children').data || [];
        const tasks = collection('tasks').data || [];

        this.items = collection('items').data || [];
        this.links = collection('folder_links').data || [];
        this.children = children;
        this.childTaskCounts = children.reduce((counts, child) => ({
          ...counts,
          [child.id]: Number(child.open_tasks_count || 0),
        }), {});
        this.childOpenTasks = collection('child_open_tasks').data || [];
        this.siblings = collection('siblings').data || [];
        if (this.folder.type === 'project' && this.siblings.length === 0) {
          this.siblings = [this.folder];
        }
        this.people = collection('contacts').data || [];
        this.tasks = tasks;
        this.taskLinks = tasks.reduce((links, task) => ({
          ...links,
          [task.id]: task.links || [],
        }), {});
        this.visualStudioProjects = collection('visual_studio_projects').data || [];
        this.collectionMeta = Object.fromEntries(Object.entries(collections).map(([name, page]) => [
          name,
          {
            hasMore: Boolean(page?.has_more),
            nextCursor: page?.next_cursor || null,
          },
        ]));
      }).catch((error) => {
        if (error?.name === 'AbortError' || controller.signal.aborted) {
          return;
        }

        this.overviewEnabled = false;
        fallbackStarted = true;
        this.fetchLegacyOverview();
      }).finally(() => {
        if (this.overviewController !== controller) {
          return;
        }

        this.overviewController = null;
        if (fallbackStarted) {
          return;
        }

        Object.keys(this.loading).forEach((key) => {
          if (!['linkResources', 'presentation', 'webImport', 'watches', 'documents'].includes(key)) {
            this.loading[key] = false;
          }
        });
      });
    },

    fetchLegacyOverview() {
      this.fetchItems();
      this.fetchLinks();
      this.fetchChildren();
      this.fetchSiblings();
      this.fetchPeople();
      this.fetchTasks();
      if (this.visualStudioEnabled) {
        this.fetchVisualStudioProjects();
      } else {
        this.loading.visualStudioProjects = false;
      }
    },

    endpoint(collection, id = null) {
      const path = `/work-folders/${this.folder.id}/${collection}`;
      return id ? `${path}/${id}` : path;
    },

    // The Work Folder panel mirrors the Veille vocabulary so a user never
    // reads a raw technical state such as `active` or `degraded`.
    watchStatusLabel(watch) {
      return __(WATCH_STATUS_LABELS[watch?.status] || 'Unknown status');
    },

    watchOperationalLabel(watch) {
      return __(watchOperationalLabel(watch));
    },

    fetchWatches() {
      this.loading.watches = true;
      return api.get(`/work-folders/${this.folder.id}/watches`, { limit: 100 })
        .then((response) => {
          this.watches = response.data.data || [];
        })
        .catch(() => {
          this.watches = [];
        })
        .finally(() => {
          this.loading.watches = false;
        });
    },

    // The folder's pages (e19): the Library's, filtered by folder, so the account's rights apply.
    fetchDocuments() {
      this.loading.documents = true;
      return api.get('/library/documents', { work_folder: this.folder.id, sort: 'updated_at:desc', limit: 50 })
        .then((response) => {
          this.documents = response.data.data || [];
        })
        .catch(() => {
          this.documents = [];
        })
        .finally(() => {
          this.loading.documents = false;
        });
    },

    // Held and linked pages together, the latest worked on first.
    folderDocuments() {
      const untitled = __('Untitled document');
      const held = this.documents.map((page) => ({
        id: page.id,
        title: page.title || untitled,
        href: `app/editor/${page.id}`,
        updated_at: page.updated_at || page.created_at,
        linked: false,
      }));
      const ids = new Set(held.map((page) => page.id));
      const linked = this.links
        .filter((link) => link.is_available && link.resolved_object === 'document' && !ids.has(link.resource_id))
        .map((link) => ({
          id: link.resource_id,
          title: link.resolved_title || link.title || untitled,
          href: link.href,
          updated_at: link.updated_at,
          linked: true,
        }));

      return [...held, ...linked].sort((a, b) => (b.updated_at || 0) - (a.updated_at || 0));
    },

    clientCompanyId() {
      if (this.folder.type === 'client') {
        return this.folder.id;
      }

      return this.folder.root_client?.id || null;
    },

    /** Root first, for the breadcrumb: the readable folders above this one. */
    ancestors() {
      return this.folder.ancestors || [];
    },

    folderContextText() {
      return this.folder.client_profile?.primary_need
        || this.folder.summary
        || this.folder.client_profile?.summary
        || __('No saved context for this folder.');
    },

    openTasksCount() {
      return this.tasks.filter((task) => task.status !== 'done' && task.status !== 'cancelled').length;
    },

    totalOpenChildTasks() {
      return Object.values(this.childTaskCounts).reduce((total, count) => total + (Number(count) || 0), 0);
    },

    childOpenTasksCount() {
      return this.childOpenTasks.length || this.totalOpenChildTasks();
    },

    childTaskCount(child) {
      return Number(this.childTaskCounts[child?.id] || 0);
    },

    childTaskCountLabel(child) {
      const count = this.childTaskCount(child);
      return count === 1 ? __('1 task') : __('%s tasks').replace('%s', count);
    },

    normalizedLabel(value) {
      return String(value || '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase();
    },

    isGeneralChild(child) {
      return this.normalizedLabel(child?.name).trim() === 'general';
    },

    projectSiblings() {
      if (this.siblings.length > 0) {
        return this.siblings;
      }

      return this.folder.parent ? [this.folder] : [];
    },

    compactProjectSiblings(limit = 4) {
      const siblings = this.projectSiblings();
      const current = siblings.find((sibling) => String(sibling.id) === String(this.folder.id)) || this.folder;
      const others = siblings
        .filter((sibling) => String(sibling.id) !== String(this.folder.id))
        .slice(0, Math.max(0, limit - 1));

      return current ? [current, ...others] : others;
    },

    overflowCountLabel(count) {
      return count === 1 ? __('+ 1 more') : __('+ %s more').replace('%s', count);
    },

    parentFolderHref() {
      if (!this.folder.parent) {
        return null;
      }

      return this.folder.parent.href || `/app/work-folders/${this.folder.parent.id}`;
    },

    parentFolderName() {
      return this.folder.parent?.name || __('Client');
    },

    compactPeople(limit = 2) {
      return [...this.people]
        .sort((a, b) => Number(Boolean(b.is_primary)) - Number(Boolean(a.is_primary)))
        .slice(0, limit);
    },

    openPeopleList() {
      window.modal.open('work-folder-people-list');
    },

    openEditFolderProfile() {
      this.folderProfileModel = {
        name: this.folder.name || '',
        summary: this.folder.summary || '',
        status: this.folder.status || 'active',
        website: this.folder.client_profile?.website || '',
        industry: this.folder.client_profile?.industry || '',
        primary_need: this.folder.client_profile?.primary_need || '',
      };
      // The client's monthly budget (t29), set by the workspace's owner only; empty means none.
      this.monthlyBudget = this.folder.client_profile?.monthly_budget ?? '';
      // The client's brand kit (t13), edited on a copy until saved.
      const kit = this.folder.client_profile?.brand_kit || {};
      this.brandKitModel = {
        colors: (kit.colors || []).map((color) => ({ ...color })),
        fonts: (kit.fonts || []).join('\n'),
        tagline: kit.tagline || '',
        tone: kit.tone || '',
        legal: kit.legal || '',
        instructions: kit.instructions || '',
        roles: Object.fromEntries((kit.files || []).map((file) => [file.id, file.role])),
        loras: (kit.loras || []).map((lora) => ({ ...lora })),
      };
      this.loraModel = { name: '', trigger: '', files: {} };
      window.modal.open('work-folder-profile');
      this.loadLoras();
    },

    brandKitModel: null,
    loraModel: { name: '', trigger: '', files: {} },
    loraEstimate: 0,
    loraBusy: false,
    loraTimer: null,

    /** Kit photos a model can learn from: the Product and Photo roles. */
    loraPhotos() {
      return this.brandKitFiles().filter((link) => ['product', 'photo'].includes(this.brandKitModel?.roles[link.resource_id]));
    },

    loraChosen() {
      return this.loraPhotos().filter((link) => this.loraModel.files[link.resource_id]).map((link) => link.resource_id);
    },

    /** The trained models, asked again every 30 s while one is still training. */
    loadLoras() {
      clearTimeout(this.loraTimer);
      if (this.folder.type !== 'client') return;
      api.get(`/work-folders/${this.folder.id}/brand-loras`)
        .then((response) => this.showLoras(response.data))
        .catch(() => {});
    },

    showLoras(data) {
      this.loraEstimate = data.estimate || 0;
      const kept = new Set((this.brandKitModel?.loras || []).map((lora) => lora.id));
      if (this.brandKitModel) this.brandKitModel.loras = (data.data || []).filter((lora) => kept.has(lora.id) || lora.id === data.created);
      if ((data.data || []).some((lora) => lora.status === 'training')) this.loraTimer = setTimeout(() => this.loadLoras(), 30000);
    },

    /** Saves the kit first (the server trains on the roles it holds), then starts the training. */
    trainLora() {
      if (this.loraBusy) return;
      this.loraBusy = true;
      api.patch(`/work-folders/${this.folder.id}`, this.brandKitPayload())
        .then((response) => {
          this.folder = withTitle(response.data);
          return api.post(`/work-folders/${this.folder.id}/brand-loras`, { name: this.loraModel.name, trigger: this.loraModel.trigger, files: this.loraChosen() });
        })
        .then((response) => {
          this.showLoras(response.data);
          this.loraModel = { name: '', trigger: '', files: {} };
          toast.success(__('Training started. It takes about half an hour.'));
        })
        .catch(() => {})
        .finally(() => {
          this.loraBusy = false;
        });
    },

    /** The folder's library files that can join the kit. */
    brandKitFiles() {
      return (this.links || []).filter((link) => link.type === 'library_item' && link.is_available && link.resource_id);
    },

    addBrandColor() {
      if (this.brandKitModel.colors.length < 12) this.brandKitModel.colors.push({ name: '', hex: '#000000' });
    },

    brandKitPayload() {
      const model = this.brandKitModel;
      if (!model || this.folder.type !== 'client') return {};
      return { brand_kit: {
        // Sent as typed: a code that is not hexadecimal is refused by the server, in words (not dropped without a word).
        colors: model.colors.map((color) => ({ name: color.name, hex: String(color.hex || '').trim() })),
        fonts: model.fonts.split('\n').map((font) => font.trim()).filter(Boolean),
        tagline: model.tagline, tone: model.tone, legal: model.legal, instructions: model.instructions,
        files: Object.entries(model.roles).filter(([, role]) => role).map(([id, role]) => ({ id, role })),
        loras: model.loras.map((lora) => ({ id: lora.id })),
      } };
    },

    saveFolderProfile() {
      if (this.isProcessing) {
        return;
      }

      this.isProcessing = true;
      const budget = this.folder.type === 'client' && this.ownsWorkspace()
        ? { monthly_budget: this.monthlyBudget === '' || this.monthlyBudget === null ? null : Number(this.monthlyBudget) }
        : {};
      api.patch(`/work-folders/${this.folder.id}`, { ...this.payload(this.folderProfileModel), ...this.brandKitPayload(), ...budget })
        .then((response) => {
          this.folder = withTitle(response.data);
          window.modal.close('work-folder-profile');
          toast.success(__('Folder saved.'));
        })
        .finally(() => {
          this.isProcessing = false;
        });
    },

    /** The head bar's inline rename (item-actions.js, `rename_fn`). */
    renameFolder(item, name) {
      return api.patch(`/work-folders/${this.folder.id}`, { name })
        .then((response) => {
          this.folder = withTitle(response.data);
        })
        .catch(() => {});
    },

    /** The head bar's Delete: to the trash, then back to the list. */
    trashFolder() {
      if (this.deletingId) return;
      this.deletingId = this.folder.id;
      api.delete(`/work-folders/${this.folder.id}`)
        .then(() => {
          toast.show(__('Folder deleted.'), 'ti ti-trash');
          window.location.href = this.parentFolderHref() || '/app/work-folders';
        })
        .catch(() => {
          this.deletingId = null;
        });
    },

    openPresentation() {
      if (this.loading.presentation) {
        return;
      }

      this.loading.presentation = true;
      api.post(`/work-folders/${this.folder.id}/presentations`, {})
        .then((response) => {
          window.location.href = `/app/presentations/${response.data.id}`;
        })
        .finally(() => {
          this.loading.presentation = false;
        });
    },

    openWebImport() {
      this.webImportModel = {
        ...blankWebImport(),
        url: this.folder.client_profile?.website
          ? this.normalizeWebsite(this.folder.client_profile.website)
          : '',
      };
      this.webImportPreview = [];
      this.webImportSelectedUrls = [];
      this.webImportPreviewed = false;
      // A background import started earlier may still be running; picking it
      // back up is what makes closing the modal safe.
      this.resumeWebImportJob();
      window.modal.open('work-folder-web-import');
    },

    resetWebImportPreview() {
      this.webImportPreview = [];
      this.webImportSelectedUrls = [];
      this.webImportPreviewed = false;
    },

    /**
     * The filter field holds a comma-separated list, which is what its
     * placeholder has always promised. Presets add and remove terms from that
     * one list rather than replacing it, so several can be combined.
     */
    webImportFilterTerms() {
      return (this.webImportModel.search || '')
        .split(',')
        .map((term) => term.trim())
        .filter(Boolean);
    },

    webImportFilterActive(value) {
      return this.webImportFilterTerms()
        .some((term) => term.toLowerCase() === value.toLowerCase());
    },

    toggleWebImportFilterPreset(value) {
      const terms = this.webImportFilterTerms();
      const next = this.webImportFilterActive(value)
        ? terms.filter((term) => term.toLowerCase() !== value.toLowerCase())
        : [...terms, value];

      this.webImportModel.search = next.join(', ');
      this.resetWebImportPreview();
    },

    clearWebImportFilters() {
      this.webImportModel.search = '';
      this.resetWebImportPreview();
    },

    /**
     * Each term is a separate provider lookup, so the cost of combining them
     * is stated rather than discovered on the bill.
     */
    webImportFilterHint() {
      const count = Math.min(this.webImportFilterTerms().length, WEB_IMPORT_MAX_FILTERS);

      return __('Results from the :count filters are combined, without duplicates.')
        .replace(':count', count);
    },

    setWebImportLimit(value) {
      this.webImportModel.limit = Number(value);
      this.resetWebImportPreview();
    },

    webImportIdempotencyStorageKey(operation) {
      return `work-folder-web-import-idempotency:${this.folder.id}:${operation}`;
    },

    readWebImportIdempotencyRecords(operation) {
      try {
        const decoded = JSON.parse(
          window.localStorage.getItem(
            this.webImportIdempotencyStorageKey(operation)
          ) || '{}'
        );
        return decoded && typeof decoded === 'object' && !Array.isArray(decoded)
          ? decoded
          : {};
      } catch {
        return {};
      }
    },

    writeWebImportIdempotencyRecords(operation, records) {
      try {
        window.localStorage.setItem(
          this.webImportIdempotencyStorageKey(operation),
          JSON.stringify(records)
        );
      } catch {
        // The in-memory copy below still keeps retries in this tab idempotent
        // when private browsing refuses persistent storage.
      }
    },

    webImportIdempotencyRequest(operation, payload) {
      const fingerprint = webImportRequestFingerprint(operation, payload);
      const memoryKey = `${operation}:${fingerprint}`;
      const remembered = this.webImportIdempotencyRequests[memoryKey];
      if (UUID_PATTERN.test(remembered?.key || '')) {
        return remembered;
      }

      const records = this.readWebImportIdempotencyRecords(operation);
      const stored = records[fingerprint];
      if (UUID_PATTERN.test(stored?.key || '')) {
        const request = { operation, fingerprint, key: stored.key };
        this.webImportIdempotencyRequests[memoryKey] = request;
        return request;
      }

      const request = {
        operation,
        fingerprint,
        key: createIdempotencyKey(),
      };
      this.webImportIdempotencyRequests[memoryKey] = request;
      records[fingerprint] = {
        key: request.key,
        created_at: Date.now(),
      };
      this.writeWebImportIdempotencyRecords(operation, records);

      return request;
    },

    completeWebImportIdempotencyRequest(request) {
      if (!request?.operation || !request?.fingerprint) {
        return;
      }

      delete this.webImportIdempotencyRequests[
        `${request.operation}:${request.fingerprint}`
      ];
      const records = this.readWebImportIdempotencyRecords(request.operation);
      delete records[request.fingerprint];
      if (Object.keys(records).length === 0) {
        try {
          window.localStorage.removeItem(
            this.webImportIdempotencyStorageKey(request.operation)
          );
        } catch {
          // The in-memory entry was already removed.
        }
        return;
      }
      this.writeWebImportIdempotencyRecords(request.operation, records);
    },

    webImportRequestOptions(request) {
      return {
        headers: {
          'Idempotency-Key': request.key,
        },
      };
    },

    previewWebImport() {
      if (this.loading.webImport || !this.webImportModel.url.trim()) {
        return;
      }

      this.loading.webImport = true;
      this.webImportPreviewed = false;
      const payload = this.payload(this.webImportModel);
      const request = this.webImportIdempotencyRequest('preview', payload);

      return api.post(
        `/work-folders/${this.folder.id}/web-import/preview`,
        payload,
        this.webImportRequestOptions(request)
      )
        .then((response) => {
          this.completeWebImportIdempotencyRequest(request);
          this.webImportPreview = response.data.links || [];
          this.webImportSelectedUrls = this.webImportPreview
            .slice(0, WEB_IMPORT_MAX_PER_RUN)
            .map((item) => item.url)
            .filter(Boolean);
          this.webImportPreviewed = true;
          toast.success(__('URLs found.'));
        })
        .finally(() => {
          this.loading.webImport = false;
        });
    },

    toggleWebImportUrl(url, checked = null) {
      if (!url) {
        return;
      }

      const shouldSelect = checked ?? !this.webImportSelectedUrls.includes(url);
      if (shouldSelect && !this.webImportSelectedUrls.includes(url)) {
        this.webImportSelectedUrls = [...this.webImportSelectedUrls, url];
        return;
      }

      if (!shouldSelect) {
        this.webImportSelectedUrls = this.webImportSelectedUrls.filter((item) => item !== url);
      }
    },

    selectAllWebImportUrls() {
      // Capped at what one run can actually import, so the button never
      // promises more than the server will do in a single request.
      this.webImportSelectedUrls = this.webImportPreview
        .slice(0, WEB_IMPORT_MAX_PER_RUN)
        .map((item) => item.url)
        .filter(Boolean);
    },

    /**
     * Imports the whole site in the background instead of page by page.
     *
     * The reader stays free: the crawl runs at the provider, and the job id is
     * remembered so closing the modal — or the tab — does not lose it.
     */
    startBackgroundWebImport() {
      if (
        this.loading.webImport
        || !this.webImportModel.url.trim()
        || this.webImportJobBlocksNewStart()
      ) {
        return;
      }

      this.loading.webImport = true;
      const payload = {
        ...this.payload(this.webImportModel),
        confirmed_over_default_limit: true,
      };
      const request = this.webImportIdempotencyRequest('crawl', payload);

      return api.post(
        `/work-folders/${this.folder.id}/web-import/crawl`,
        payload,
        this.webImportRequestOptions(request)
      )
        .then((response) => {
          this.webImportJobRequest = request;
          const state = this.applyWebImportJobState(response.data);
          if (state === 'active') {
            this.pollWebImportJob();
            toast.success(__('Import started in the background.'));
          }
        })
        .finally(() => {
          this.loading.webImport = false;
        });
    },

    /** Survives a closed modal or a reloaded page. */
    rememberWebImportJob(id, request = this.webImportJobRequest) {
      try {
        if (id) {
          window.localStorage.setItem(this.webImportJobKey(), JSON.stringify({
            id,
            request: request?.operation && request?.fingerprint && request?.key
              ? request
              : null,
          }));
        } else {
          window.localStorage.removeItem(this.webImportJobKey());
        }
      } catch {
        // Private browsing refuses storage; the job still runs, it simply
        // cannot be picked back up after a reload.
      }
      if (!id) {
        this.webImportJobRequest = null;
      }
    },

    webImportJobKey() {
      return `work-folder-web-import-job:${this.folder.id}`;
    },

    resumeWebImportJob() {
      let tracking = null;
      try {
        const raw = window.localStorage.getItem(this.webImportJobKey());
        if (raw) {
          try {
            const decoded = JSON.parse(raw);
            tracking = decoded && typeof decoded === 'object'
              ? decoded
              : { id: raw, request: null };
          } catch {
            // Backwards compatibility with the former raw-id storage format.
            tracking = { id: raw, request: null };
          }
        }
      } catch {
        return;
      }
      if (!tracking?.id) {
        return;
      }
      this.webImportJobRequest = tracking.request || null;

      return api.get(
        `/work-folders/${this.folder.id}/web-import/jobs/${tracking.id}`,
        {},
        { errorHandler: false }
      )
        .then((response) => {
          const state = this.applyWebImportJobState(
            response.data,
            { notify: false }
          );
          if (state === 'active') {
            this.pollWebImportJob();
          }
        })
        .catch(() => {
          // A network failure is not a terminal job state. Keep the durable
          // id and request key so reopening the modal can retry safely.
          this.stopWebImportPolling();
        });
    },

    pollWebImportJob(delay = 2000) {
      if (this.webImportPollTimer || !this.webImportJob?.id) {
        return;
      }

      const tick = () => {
        this.webImportPollTimer = null;
        api.get(
          `/work-folders/${this.folder.id}/web-import/jobs/${this.webImportJob.id}`,
          {},
          { errorHandler: false }
        )
          .then((response) => {
            if (this.applyWebImportJobState(response.data) === 'active') {
              this.pollWebImportJob(4000);
            }
          })
          .catch(() => this.stopWebImportPolling());
      };

      this.webImportPollTimer = setTimeout(tick, delay);
    },

    stopWebImportPolling() {
      if (this.webImportPollTimer) {
        clearTimeout(this.webImportPollTimer);
        this.webImportPollTimer = null;
      }
    },

    webImportJobIsActive(job = this.webImportJob) {
      return isWebImportJobActive(job);
    },

    webImportJobBlocksNewStart(job = this.webImportJob) {
      return this.webImportJobIsActive(job)
        || job?.status === 'blocked_credits';
    },

    applyWebImportJobState(job, { notify = true } = {}) {
      if (!job || typeof job !== 'object') {
        return 'unknown';
      }

      this.webImportJob = job;
      if (this.webImportJobIsActive(job)) {
        this.rememberWebImportJob(job.id);
        return 'active';
      }

      this.stopWebImportPolling();
      if (job.status === 'blocked_credits') {
        this.rememberWebImportJob(job.id);
        if (notify) {
          toast.error(__('Not enough credits. Top up your balance, then resume this import.'
          ));
        }
        return 'blocked';
      }

      if (!isWebImportJobTerminal(job)) {
        // Unknown/new server states are retained and never presented as a
        // successful import. A later explicit refresh can resolve them.
        this.rememberWebImportJob(job.id);
        return 'unknown';
      }

      const completedRequest = this.webImportJobRequest;
      if (completedRequest) {
        this.completeWebImportIdempotencyRequest(completedRequest);
      }
      this.rememberWebImportJob(null);
      this.fetchLinks();
      if (!notify) {
        return 'terminal';
      }
      if (job.status === 'failed') {
        toast.error(__('The background import failed.'));
        return 'terminal';
      }
      toast.success(
        __(':count page(s) imported.')
          .replace(':count', job.imported_count || 0)
      );
      return 'terminal';
    },

    resumeBlockedWebImport() {
      if (
        this.loading.webImport
        || this.webImportJob?.status !== 'blocked_credits'
        || !this.webImportJob?.id
      ) {
        return;
      }

      this.loading.webImport = true;
      return api.get(
        `/work-folders/${this.folder.id}/web-import/jobs/${this.webImportJob.id}`,
        {},
        { errorHandler: false }
      )
        .then((response) => {
          const state = this.applyWebImportJobState(response.data);
          if (state === 'active') {
            this.pollWebImportJob();
          }
        })
        .finally(() => {
          this.loading.webImport = false;
        });
    },

    webImportJobProgress() {
      if (this.webImportJob?.status === 'blocked_credits') {
        return __('Paused — credit top-up required.');
      }
      if (this.webImportJob?.status === 'launching') {
        return __('Starting to explore…');
      }
      if (this.webImportJob?.status === 'pending') {
        return __('Import waiting to start…');
      }

      const total = Number(this.webImportJob?.total || 0);
      const done = Number(this.webImportJob?.ingested || 0);
      if (total <= 0) {
        return __('Exploring the site…');
      }

      return __(':done of :total pages processed.')
        .replace(':done', done)
        .replace(':total', total);
    },

    /** Tells the reader when the preview holds more than one run can take. */
    webImportOverflowNotice() {
      const extra = this.webImportPreview.length - WEB_IMPORT_MAX_PER_RUN;
      if (extra <= 0) {
        return '';
      }

      return __('Import limited to :max pages per batch. Run it again to import the remaining :extra.')
        .replace(':max', WEB_IMPORT_MAX_PER_RUN)
        .replace(':extra', extra);
    },

    importSelectedWebUrls() {
      if (this.loading.webImport || this.webImportSelectedUrls.length === 0) {
        return;
      }

      this.loading.webImport = true;
      const payload = {
        ...this.payload(this.webImportModel),
        selected_urls: this.webImportSelectedUrls,
      };
      const request = this.webImportIdempotencyRequest(
        'selected-import',
        payload
      );

      return api.post(
        `/work-folders/${this.folder.id}/web-import/crawl`,
        payload,
        this.webImportRequestOptions(request)
      )
        .then((response) => {
          this.completeWebImportIdempotencyRequest(request);
          const results = response.data.results || [];
          const created = results.filter((item) => item.status === 'created').length;
          const failed = results.filter((item) => item.status === 'failed').length;
          const skipped = results.filter((item) => item.status === 'skipped').length;

          this.fetchLinks();
          this.webImportSelectedUrls = results
            .filter((item) => item.status === 'skipped')
            .map((item) => item.url);

          // Anything left is kept selected so a second click resumes exactly
          // where this run stopped; already-imported pages are deduplicated
          // server-side, so re-running costs nothing extra.
          if (skipped > 0) {
            toast.error(__(':done page(s) imported, :left remaining — run it again to continue.')
              .replace(':done', created)
              .replace(':left', skipped));
            return;
          }

          window.modal.close('work-folder-web-import');
          if (failed > 0) {
            toast.error(__(':done page(s) imported, :failed failed.')
              .replace(':done', created)
              .replace(':failed', failed));
            return;
          }
          toast.success(created > 0 ? __('Web sources imported.') : __('Sources already linked.'));
        })
        .finally(() => {
          this.loading.webImport = false;
        });
    },

    fetchItems() {
      if (this.folder.type !== 'project') {
        this.items = [];
        this.loading.items = false;
        return;
      }

      this.loading.items = true;
      api.get(this.endpoint('items'), { limit: 50 })
        .then((response) => {
          this.items = response.data.data || [];
        })
        .finally(() => {
          this.loading.items = false;
        });
    },

    fetchLinks() {
      this.loading.links = true;
      api.get(this.endpoint('links'), { limit: 50 })
        .then((response) => {
          this.links = response.data.data || [];
        })
        .finally(() => {
          this.loading.links = false;
        });
    },

    fetchChildren() {
      this.loading.children = true;
      api.get(`/work-folders/${this.folder.id}/children`, { limit: 50 })
        .then((response) => {
          this.children = response.data.data || [];
          this.childTaskCounts = {};
          this.childOpenTasks = [];
          this.fetchChildTaskCounts();
        })
        .finally(() => {
          this.loading.children = false;
        });
    },

    fetchSiblings() {
      if (this.folder.type !== 'project' || !this.folder.parent?.id) {
        this.siblings = [];
        this.loading.siblings = false;
        return;
      }

      this.loading.siblings = true;
      api.get('/work-folders', {
        parent_id: this.folder.parent.id,
        type: 'project',
        limit: 50,
        sort: 'name:asc',
      })
        .then((response) => {
          const siblings = response.data.data || [];
          this.siblings = siblings.length > 0 ? siblings : [this.folder];
        })
        .catch(() => {
          this.siblings = [this.folder];
        })
        .finally(() => {
          this.loading.siblings = false;
        });
    },

    fetchChildTaskCounts() {
      if (this.children.length === 0) {
        this.childTaskCounts = {};
        this.childOpenTasks = [];
        this.loading.childTasks = false;
        return;
      }

      this.loading.childTasks = true;
      Promise.all(this.children.map((child) => {
        return api.get(`/work-folders/${child.id}/tasks`, { limit: 50, open: 1 })
          .then((response) => {
            const tasks = (response.data.data || []).map((task) => ({
              ...task,
              work_folder_id: child.id,
              work_folder_name: child.name,
              work_folder_href: child.href || `/app/work-folders/${child.id}`,
            }));

            return { id: child.id, count: tasks.length, tasks };
          })
          .catch(() => ({ id: child.id, count: 0, tasks: [] }));
      })).then((results) => {
        const childOrder = new Map(this.children.map((child, index) => [String(child.id), index]));

        this.childTaskCounts = results.reduce((carry, item) => ({
          ...carry,
          [item.id]: item.count,
        }), {});
        this.childOpenTasks = results
          .flatMap((item) => item.tasks)
          .sort((a, b) => {
            const folderDelta = (childOrder.get(String(a.work_folder_id)) ?? 0)
              - (childOrder.get(String(b.work_folder_id)) ?? 0);

            return folderDelta || (this.taskSortValue(a) - this.taskSortValue(b));
          });
      }).finally(() => {
        this.loading.childTasks = false;
      });
    },

    fetchPeople() {
      const companyId = this.clientCompanyId();
      if (!companyId) {
        this.people = [];
        this.loading.people = false;
        return;
      }

      this.loading.people = true;
      api.get(`/work-folders/${companyId}/contacts`, { limit: 50 })
        .then((response) => {
          this.people = response.data.data || [];
        })
        .finally(() => {
          this.loading.people = false;
        });
    },

    fetchTasks() {
      if (this.folder.type !== 'project') {
        this.tasks = [];
        this.loading.tasks = false;
        return;
      }

      this.loading.tasks = true;
      api.get(this.endpoint('tasks'), { limit: 50 })
        .then((response) => {
          this.tasks = response.data.data || [];
          this.taskLinks = {};
          this.tasks.forEach((task) => this.fetchTaskLinks(task));
        })
        .finally(() => {
          this.loading.tasks = false;
        });
    },

    fetchVisualStudioProjects() {
      if (!this.visualStudioEnabled || this.folder.type !== 'project') {
        this.visualStudioProjects = [];
        this.loading.visualStudioProjects = false;
        return;
      }

      this.loading.visualStudioProjects = true;
      api.get('/visual-studio/projects', { limit: 50, work_folder_id: this.folder.id })
        .then((response) => {
          this.visualStudioProjects = response.data.data || [];
        })
        .finally(() => {
          this.loading.visualStudioProjects = false;
        });
    },

    fetchTaskLinks(task) {
      if (!task?.id) {
        return Promise.resolve([]);
      }

      return api.get(`/work-folder-tasks/${task.id}/links`, { limit: 50 })
        .then((response) => {
          this.taskLinks = {
            ...this.taskLinks,
            [task.id]: response.data.data || [],
          };

          return this.taskLinks[task.id];
        })
        .catch(() => {
          this.taskLinks = {
            ...this.taskLinks,
            [task.id]: [],
          };

          return [];
        });
    },

    taskAttachedLinks(task) {
      return task?.id ? (this.taskLinks[task.id] || []) : [];
    },

    taskLevelLinks() {
      return this.tasks.flatMap((task) => {
        return this.taskAttachedLinks(task).map((link) => ({
          ...link,
          task_id: task.id,
          task_title: task.title || __('Task'),
        }));
      });
    },

    openTaskComposer() {
      if (this.folder.type !== 'project') {
        return;
      }

      this.taskComposerOpen = true;
      this.fetchTaskAssignees().then(() => {
        this.taskModel.assignee_id ||= this.myId();
      });
      this.$nextTick(() => this.$refs.taskTitle?.focus());
    },

    // Who a task can be given to, read once per page: members who see this folder (trou n°8).
    fetchTaskAssignees() {
      this.taskAssigneesRequest ||= api.get(this.endpoint('tasks/assignees'))
        .then((response) => {
          this.taskAssignees = response.data.data || [];
        })
        .catch(() => {
          this.taskAssigneesRequest = null;
        });

      return this.taskAssigneesRequest;
    },

    cancelTaskComposer() {
      this.taskComposerOpen = false;
      this.taskModel = blankTask();
      this.taskDraftLinks = [];
      this.taskDueTouched = false;
      this.taskPriorityTouched = false;
    },

    createTask() {
      if (this.isProcessing || this.folder.type !== 'project') {
        return;
      }

      const payload = this.taskPayload();
      if (!payload.title) {
        toast.error(__('Task title is required.'));
        this.$refs.taskTitle?.focus();
        return;
      }

      this.isProcessing = true;
      const draftLinks = [...this.taskDraftLinks];

      api.post(this.endpoint('tasks'), payload)
        .then(async (response) => {
          const task = response.data;
          this.tasks.unshift(task);
          this.taskLinks = {
            ...this.taskLinks,
            [task.id]: [],
          };

          if (draftLinks.length > 0) {
            await this.attachDraftLinksToTask(task, draftLinks);
          }

          this.taskModel = blankTask();
          this.taskDraftLinks = [];
          this.taskDueTouched = false;
          this.taskPriorityTouched = false;
          this.taskComposerOpen = false;
          toast.success(__('Task created.'));
        })
        .finally(() => {
          this.isProcessing = false;
        });
    },

    openTaskDraftLinkPicker() {
      if (this.folder.type !== 'project') {
        return;
      }

      this.currentLink = null;
      this.currentTaskForLink = {
        id: '__draft__',
        title: this.taskModel.title || __('New task'),
        isDraft: true,
      };
      this.linkModel = blankLink();
      this.linkResourceQuery = '';
      this.selectedLinkResourceIds = [];
      this.selectedLinkResourceMeta = [];
      this.fetchLinkResources(true);
      window.modal.open('work-folder-link');
    },

    attachDraftLinksToTask(task, draftLinks) {
      if (!task?.id || draftLinks.length === 0) {
        return Promise.resolve([]);
      }

      return Promise.all(draftLinks.map((link) => {
        return api.post(`/work-folder-tasks/${task.id}/links`, this.payload({
          type: link.type,
          resource_id: link.resource_id,
          title: link.title,
          metadata: link.metadata || null,
          share_mode: link.share_mode || 'viewer',
        }));
      }))
        .then((responses) => {
          const attached = responses.map((response) => response.data);
          this.taskLinks = {
            ...this.taskLinks,
            [task.id]: [
              ...(this.taskLinks[task.id] || []),
              ...attached,
            ],
          };

          return attached;
        })
        .catch(() => {
          toast.error(__('The task was created, but some items couldn’t be attached.'));
          return [];
        });
    },

    taskPayload() {
      const parsed = this.parseTaskTitle(this.taskModel.title);
      const payload = {
        title: parsed.title,
        description: this.taskModel.description,
        status: this.taskModel.status,
        priority: !this.taskPriorityTouched && this.taskModel.priority === 'normal' && parsed.priority
          ? parsed.priority
          : this.taskModel.priority,
        due_at: this.taskDueTouched
          ? (this.taskModel.due_at || '')
          : (this.taskModel.due_at || parsed.due_at || ''),
        remind_at: this.taskModel.remind_at,
        assignee_id: this.taskModel.assignee_id,
      };

      return this.payload(payload);
    },

    openEditTask(task) {
      if (!task?.id) {
        return;
      }

      const origin = taskOrigin(task.description);
      this.currentTask = task;
      this.taskMenu = null;
      this.taskEditOrigin = origin.link;
      this.taskEditModel = {
        title: task.title || '',
        description: origin.text,
        status: task.status || 'todo',
        priority: task.priority || 'normal',
        due_at: this.dateInputValue(task.due_at),
        remind_at: this.dateInputValue(task.remind_at),
        assignee_id: task.assignee?.id || '',
      };
      this.fetchTaskAssignees();
      window.modal.open('work-folder-task-edit');
    },

    taskEditAssigneeName() {
      const person = this.taskAssignees.find((candidate) => candidate.id === this.taskEditModel.assignee_id);

      return person ? person.name || person.email : '';
    },

    saveTask() {
      if (this.isProcessing || !this.currentTask?.id) {
        return;
      }

      const payload = {
        title: String(this.taskEditModel.title || '').trim(),
        description: withTaskOrigin(this.taskEditOrigin, this.taskEditModel.description),
        status: this.taskEditModel.status || 'todo',
        priority: this.taskEditModel.priority || 'normal',
        due_at: this.taskEditModel.due_at || '',
        remind_at: this.taskEditModel.remind_at || '',
        assignee_id: this.taskEditModel.assignee_id || null,
      };

      if (!payload.title) {
        toast.error(__('The task title is required.'));
        return;
      }

      this.isProcessing = true;
      api.patch(`/work-folder-tasks/${this.currentTask.id}`, payload)
        .then((response) => {
          this.tasks = this.tasks.map((task) => task.id === response.data.id ? response.data : task);
          this.currentTask = null;
          this.taskEditModel = blankTask();
          window.modal.close('work-folder-task-edit');
          toast.success(__('Task updated.'));
        })
        .finally(() => {
          this.isProcessing = false;
        });
    },

    parseTaskTitle(value) {
      const originalTitle = String(value || '').trim();
      let title = originalTitle;
      let priority = null;
      let dueAt = null;

      title = title.replace(/\bp([1-4])\b/gi, (_match, level) => {
        priority = {
          1: 'urgent',
          2: 'high',
          3: 'normal',
          4: 'low',
        }[level] || priority;

        return '';
      });

      const patterns = [
        { regex: /\b(aujourd'hui|aujourdhui|today)\b/i, date: () => new Date() },
        { regex: /\b(demain|tomorrow)\b/i, date: () => this.addDays(new Date(), 1) },
        { regex: /\b(lundi|mardi|mercredi|jeudi|vendredi|samedi|dimanche|monday|tuesday|wednesday|thursday|friday|saturday|sunday)\b/i, date: (match) => this.nextWeekday(match[1]) },
        { regex: /\b(\d{4}-\d{2}-\d{2})\b/i, date: (match) => this.parseDateParts(match[1]) },
        { regex: /\b(\d{1,2})\/(\d{1,2})(?:\/(\d{4}))?\b/i, date: (match) => this.parseDateParts(match[3] || new Date().getFullYear(), match[2], match[1]) },
        { regex: /\b(\d{1,2})\s+(janvier|février|fevrier|mars|avril|mai|juin|juillet|août|aout|septembre|octobre|novembre|décembre|decembre)\b/i, date: (match) => this.parseMonthName(match[1], match[2]) },
      ];

      for (const pattern of patterns) {
        const match = title.match(pattern.regex);
        if (match) {
          dueAt = this.isoDate(pattern.date(match));
          title = title.replace(pattern.regex, '');
          break;
        }
      }

      title = title.replace(/\s{2,}/g, ' ').trim();

      return { title: title || originalTitle, priority, due_at: dueAt };
    },

    addDays(date, days) {
      const copy = new Date(date);
      copy.setDate(copy.getDate() + days);
      return copy;
    },

    nextWeekday(name) {
      const weekdays = {
        dimanche: 0,
        sunday: 0,
        lundi: 1,
        monday: 1,
        mardi: 2,
        tuesday: 2,
        mercredi: 3,
        wednesday: 3,
        jeudi: 4,
        thursday: 4,
        vendredi: 5,
        friday: 5,
        samedi: 6,
        saturday: 6,
      };

      const target = weekdays[this.normalizeDateToken(name)];
      const date = this.startOfToday();
      if (target === undefined) {
        return date;
      }

      let days = target - date.getDay();
      if (days <= 0) {
        days += 7;
      }

      return this.addDays(date, days);
    },

    normalizeDateToken(value) {
      return String(value || '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase();
    },

    parseDateParts(year, month = null, day = null) {
      if (month === null && day === null) {
        return new Date(`${year}T00:00:00`);
      }

      return new Date(Number(year), Number(month) - 1, Number(day));
    },

    parseMonthName(day, monthName) {
      const months = {
        janvier: 0,
        février: 1,
        fevrier: 1,
        mars: 2,
        avril: 3,
        mai: 4,
        juin: 5,
        juillet: 6,
        août: 7,
        aout: 7,
        septembre: 8,
        octobre: 9,
        novembre: 10,
        décembre: 11,
        decembre: 11,
      };

      const now = new Date();
      const month = months[String(monthName || '').toLowerCase()];
      if (month === undefined) {
        return now;
      }

      const date = new Date(now.getFullYear(), month, Number(day));
      if (date < this.startOfToday()) {
        date.setFullYear(date.getFullYear() + 1);
      }

      return date;
    },

    isoDate(date) {
      if (!(date instanceof Date) || Number.isNaN(date.getTime())) {
        return null;
      }

      const year = date.getFullYear();
      const month = String(date.getMonth() + 1).padStart(2, '0');
      const day = String(date.getDate()).padStart(2, '0');
      return `${year}-${month}-${day}`;
    },

    startOfToday() {
      const today = new Date();
      today.setHours(0, 0, 0, 0);
      return today;
    },

    filteredTasks() {
      return this.tasks.filter((task) => {
        if (this.taskFilter === 'done') {
          return task.status === 'done';
        }

        if (this.taskFilter === 'waiting') {
          return task.status === 'waiting';
        }

        if (this.taskFilter === 'mine') {
          return task.status !== 'done' && task.status !== 'cancelled' && task.assignee?.id === this.myId();
        }

        if (this.taskFilter === 'today') {
          return task.status !== 'done' && this.isSameDay(task.due_at, new Date());
        }

        if (this.taskFilter === 'upcoming') {
          return task.status !== 'done' && this.isAfterToday(task.due_at);
        }

        return task.status !== 'done' && task.status !== 'cancelled';
      });
    },

    taskEmptyMessage() {
      const messages = {
        open: __('Capture a task to start the work in a document.'),
        today: __('No tasks scheduled for today. Add a date to a task to see it here.'),
        upcoming: __('Tasks with a future due date will show up here.'),
        waiting: __('Pending tasks will stay grouped here.'),
        mine: __('No open task is yours in this folder.'),
        done: __('Completed tasks will remain available here.'),
      };

      return messages[this.taskFilter] || messages.open;
    },

    myId() {
      return Alpine.store('user')?.id || '';
    },

    isSameDay(timestamp, date) {
      if (!timestamp) {
        return false;
      }

      const current = new Date(timestamp * 1000);
      return current.getFullYear() === date.getFullYear()
        && current.getMonth() === date.getMonth()
        && current.getDate() === date.getDate();
    },

    isAfterToday(timestamp) {
      if (!timestamp) {
        return false;
      }

      const current = new Date(timestamp * 1000);
      current.setHours(0, 0, 0, 0);
      return current > this.startOfToday();
    },

    dateInputValue(value) {
      if (!value) {
        return '';
      }

      if (Number.isFinite(Number(value))) {
        return String(Number(value));
      }

      const date = new Date(value);
      if (!(date instanceof Date) || Number.isNaN(date.getTime())) {
        return '';
      }

      return String(Math.floor(Date.UTC(
        date.getFullYear(),
        date.getMonth(),
        date.getDate(),
        0, 0, 0, 0
      ) / 1000));
    },

    toggleTaskDone(task) {
      const status = task.status === 'done' ? 'todo' : 'done';
      api.patch(`/work-folder-tasks/${task.id}`, { status })
        .then((response) => {
          this.tasks = this.tasks.map((current) => current.id === task.id ? response.data : current);
        });
    },

    moveTask(task, direction) {
      if (!task?.id || ![-1, 1].includes(direction)) {
        return;
      }

      const ordered = [...this.tasks].sort((a, b) => this.taskSortValue(a) - this.taskSortValue(b));
      const index = ordered.findIndex((current) => current.id === task.id);
      const nextIndex = index + direction;

      if (index < 0 || nextIndex < 0 || nextIndex >= ordered.length) {
        return;
      }

      const [moved] = ordered.splice(index, 1);
      ordered.splice(nextIndex, 0, moved);
      this.tasks = ordered.map((current, order) => ({
        ...current,
        sort_order: order,
      }));

      Promise.all(this.tasks.map((current) => {
        return api.patch(`/work-folder-tasks/${current.id}/reorder`, {
          sort_order: current.sort_order,
        });
      })).catch(() => {
        this.fetchTasks();
      });
    },

    taskSortValue(task) {
      return Number.isFinite(Number(task?.sort_order)) ? Number(task.sort_order) : 0;
    },

    confirmDeleteTask(task) {
      this.pendingTaskDelete = task;
      window.modal.open('work-folder-task-delete-modal');
    },

    deleteTask(task) {
      if (!task || this.deletingId) return;
      this.deletingId = task.id;
      api.delete(`/work-folder-tasks/${task.id}`)
        .then(() => {
          window.modal.close();
          this.pendingTaskDelete = null;
          this.tasks = this.tasks.filter((current) => current.id !== task.id);
          const { [task.id]: _removed, ...links } = this.taskLinks;
          this.taskLinks = links;
          toast.show(__('Task deleted.'), 'ti ti-trash');
        })
        .finally(() => {
          this.deletingId = null;
        });
    },

    openTaskDocument(task) {
      if (task.document_href) {
        window.location.href = task.document_href;
      }
    },

    openCreateChildProject() {
      this.childProjectModel = {
        name: '',
        summary: '',
      };
      window.modal.open('work-folder-child-project');
    },

    createChildProject() {
      if (this.isProcessing) {
        return;
      }

      this.isProcessing = true;
      api.post('/work-folders', this.payload({
        type: 'project',
        parent_id: this.folder.id,
        name: this.childProjectModel.name,
        summary: this.childProjectModel.summary,
      }))
        .then((response) => {
          this.children.unshift(response.data);
          window.modal.close('work-folder-child-project');
          toast.success(this.folder.type === 'client'
            ? __('Project created in this client folder.')
            : __('Subfolder created.'));
          window.location.href = response.data.href || `/app/work-folders/${response.data.id}`;
        })
        .finally(() => {
          this.isProcessing = false;
        });
    },

    openCreateItem(type = 'note') {
      this.currentItem = null;
      this.itemModel = { ...blankItem(), type: memoryItemTypes.includes(type) ? type : 'note' };
      window.modal.open('work-folder-item');
      this.$nextTick(() => this.$refs.itemTitle?.focus());
    },

    openViewItem(item) {
      this.viewItem = item;
      window.modal.open('work-folder-item-view');
    },

    openEditItem(item) {
      this.currentItem = item;
      this.itemModel = {
        type: item.type || 'note',
        title: item.title || '',
        body: this.memoryItemReadableBody(item),
        is_done: Boolean(item.is_done),
        due_at: this.dateInput(item.due_at),
      };
      window.modal.open('work-folder-item');
      this.$nextTick(() => this.$refs.itemTitle?.focus());
    },

    saveItem() {
      if (this.isProcessing) {
        return;
      }

      const model = this.currentItem
        ? this.itemModel
        : {
          ...this.itemModel,
          type: memoryItemTypes.includes(this.itemModel.type) ? this.itemModel.type : 'note',
        };
      const request = this.currentItem
        ? api.post(this.endpoint('items', this.currentItem.id), this.payload(model))
        : api.post(this.endpoint('items'), this.payload(model));

      this.isProcessing = true;
      request
        .then((response) => {
          if (this.currentItem) {
            this.items = this.items.map((item) => item.id === response.data.id ? response.data : item);
            if (this.viewItem?.id === response.data.id) {
              this.viewItem = response.data;
            }
          } else {
            this.items.unshift(response.data);
          }
          this.currentItem = null;
          this.itemModel = blankItem();
          window.modal.close('work-folder-item');
          toast.success(__('Memory saved.'));
        })
        .finally(() => {
          this.isProcessing = false;
        });
    },

    toggleItem(item) {
      api.post(this.endpoint('items', item.id), { is_done: !item.is_done })
        .then((response) => {
          this.items = this.items.map((current) => current.id === item.id ? response.data : current);
        });
    },

    confirmDeleteItem(item) {
      this.pendingItemDelete = item;
      window.modal.open('work-folder-item-delete-modal');
    },

    deleteItem(item) {
      if (!item || this.deletingId) return;
      this.deleteResource('items', item).then(() => {
        window.modal.close();
        this.pendingItemDelete = null;
      }, () => {});
    },

    openCreateLink(task = null) {
      this.currentLink = null;
      this.currentTaskForLink = task;
      this.linkModel = blankLink();
      this.linkResourceQuery = '';
      this.selectedLinkResourceIds = [];
      this.selectedLinkResourceMeta = [];
      this.fetchLinkResources(true);
      window.modal.open('work-folder-link');
    },

    openEditLink(link) {
      this.currentLink = link;
      this.linkModel = {
        type: link.type || 'library_item',
        resource_id: link.resource_id || '',
        title: link.title || '',
        share_mode: link.share_mode || 'locked',
      };
      this.linkResourceQuery = '';
      this.selectedLinkResourceIds = link.resource_id ? [link.resource_id] : [];
      this.selectedLinkResourceMeta = [];
      this.fetchLinkResources(true);
      window.modal.open('work-folder-link');
    },

    saveLink() {
      if (this.isProcessing) {
        return;
      }

      if (this.currentLink) {
        const resource = this.getSelectedLinkResources()[0];
        const model = {
          type: this.linkModel.type,
          resource_id: resource?.id || this.linkModel.resource_id,
          title: this.linkModel.title || this.linkResourceTitle(resource),
          metadata: resource ? this.linkResourceMetadata(resource, this.linkModel.type) : (this.currentLink.metadata || null),
          share_mode: this.linkModel.share_mode,
        };

        if (!model.resource_id) {
          toast.error(__('Select an available item.'));
          return;
        }

        this.isProcessing = true;
        api.post(this.endpoint('links', this.currentLink.id), this.payload(model))
          .then((response) => {
            this.links = this.links.map((link) => link.id === response.data.id ? response.data : link);
            this.resetLink();
            window.modal.close('work-folder-link');
            toast.success(__('Item linked.'));
          })
          .finally(() => {
            this.isProcessing = false;
          });
        return;
      }

      this.createSelectedLinks();
    },

    resetLink() {
      this.currentLink = null;
      this.currentTaskForLink = null;
      this.linkModel = blankLink();
      this.linkResources = [];
      this.linkResourcesType = null;
      this.linkResourceQuery = '';
      this.selectedLinkResourceIds = [];
      this.selectedLinkResourceMeta = [];
      this.linkAccessPreviews = [];
    },

    fetchLinkResources(reset = false) {
      const source = linkResourceSources[this.linkModel.type];

      if (!source) {
        return;
      }

      if (!reset && this.loading.linkResources) {
        return;
      }

      if (!reset && this.linkResourcesType === this.linkModel.type && this.linkResources.length > 0) {
        return;
      }

      this.loading.linkResources = true;
      this.linkResourcesType = this.linkModel.type;

      const params = { ...source.params };
      const query = this.linkResourceQuery.trim();
      const requestType = this.linkModel.type;
      const requestQuery = query;

      if (query) {
        params.query = query;
      }

      api.get(source.endpoint, params)
        .then((response) => {
          if (requestType !== this.linkModel.type || requestQuery !== this.linkResourceQuery.trim()) {
            return;
          }

          this.linkResources = response.data.data || [];
          this.selectedLinkResourceMeta = this.selectedLinkResourceIds
            .map((id) => {
              return this.linkResources.find((resource) => resource.id === id)
                || this.selectedLinkResourceMeta.find((resource) => resource.id === id);
            })
            .filter(Boolean);
        })
        .catch(() => {
          this.linkResources = [];
        })
        .finally(() => {
          this.loading.linkResources = false;
        });
    },

    createSelectedLinks() {
      const resources = this.getSelectedLinkResources()
        .filter((resource) => !this.isLinkResourceLinked(resource));

      if (resources.length === 0) {
        toast.error(__('Select at least one available item.'));
        return;
      }

      const linkedTask = this.currentTaskForLink;

      if (linkedTask?.isDraft) {
        const staged = resources.map((resource) => ({
          type: this.linkModel.type,
          resource_id: resource.id,
          title: this.linkResourceTitle(resource),
          metadata: this.linkResourceMetadata(resource, this.linkModel.type),
          share_mode: this.linkModel.share_mode,
        }));

        this.taskDraftLinks = [
          ...this.taskDraftLinks,
          ...staged.filter((resource) => {
            return !this.taskDraftLinks.some((current) => {
              return current.type === resource.type
                && current.resource_id === resource.resource_id;
            });
          }),
        ];

        this.resetLink();
        window.modal.close('work-folder-link');
        toast.success(resources.length === 1
          ? __('Item ready to be attached to the task.')
          : __('Items ready to be attached to the task.'));
        return;
      }

      this.isProcessing = true;
      Promise.all(resources.map((resource) => {
        const endpoint = linkedTask
          ? `/work-folder-tasks/${linkedTask.id}/links`
          : this.endpoint('links');

        return api.post(endpoint, this.payload({
          type: this.linkModel.type,
          resource_id: resource.id,
          title: this.linkResourceTitle(resource),
          metadata: this.linkResourceMetadata(resource, this.linkModel.type),
          share_mode: this.linkModel.share_mode,
        }));
      }))
        .then((responses) => {
          if (linkedTask) {
            const attached = responses.map((response) => response.data);
            this.taskLinks = {
              ...this.taskLinks,
              [linkedTask.id]: [
                ...(this.taskLinks[linkedTask.id] || []),
                ...attached,
              ],
            };
          } else {
            responses
              .map((response) => response.data)
              .reverse()
              .forEach((link) => this.links.unshift(link));
          }

          this.resetLink();
          window.modal.close('work-folder-link');
          toast.success(resources.length === 1
            ? (linkedTask ? __('Item attached to the task.') : __('Item linked.'))
            : (linkedTask ? __('Items attached to the task.') : __('Items linked.')));
        })
        .finally(() => {
          this.isProcessing = false;
        });
    },

    getSelectedLinkResources() {
      return this.selectedLinkResourceIds
        .map((id) => {
          return this.linkResources.find((resource) => resource.id === id)
            || this.selectedLinkResourceMeta.find((resource) => resource.id === id);
        })
        .filter(Boolean);
    },

    previewSelectedLinkAccess() {
      const resources = this.getSelectedLinkResources();
      if (resources.length === 0) {
        this.linkAccessPreviews = [];
        return Promise.resolve([]);
      }

      return Promise.all(resources.map((resource) => (
        api.post(`/work-folders/${this.folder.id}/links/access-preview`, {
          type: this.linkModel.type,
          resource_id: resource.id,
        }, { errorHandler: false }).then((response) => ({ resource, ...response.data }))
      )))
        .then((previews) => {
          this.linkAccessPreviews = previews;
          const allowedForAll = ['LOCKED', 'VIEWER', 'FOLDER_ROLE'].filter((mode) => (
            previews.every((preview) => (preview.allowed_modes || []).includes(mode))
          ));
          const selected = String(this.linkModel.share_mode || '').toUpperCase();
          if (!allowedForAll.includes(selected)) {
            this.linkModel.share_mode = allowedForAll.includes('VIEWER') ? 'viewer' : 'locked';
          }
          return previews;
        })
        .catch(() => {
          this.linkAccessPreviews = [];
          this.linkModel.share_mode = 'locked';
          return [];
        });
    },

    linkShareModeAllowed(mode) {
      if (this.linkAccessPreviews.length === 0) {
        return mode === 'locked';
      }
      return this.linkAccessPreviews.every((preview) => (
        (preview.allowed_modes || []).includes(String(mode).toUpperCase())
      ));
    },

    linkAccessPreviewReady() {
      return this.selectedLinkResourceIds.length > 0
        && this.linkAccessPreviews.length === this.selectedLinkResourceIds.length;
    },

    linkShareModeLabel(mode) {
      return {
        locked: __('Locked link'),
        viewer: __('Viewer'),
        folder_role: __('Folder role'),
      }[mode] || mode;
    },

    isLinkResourceSelected(resource) {
      return this.selectedLinkResourceIds.includes(resource.id);
    },

    isLinkResourceLinked(resource) {
      if (this.currentTaskForLink?.isDraft) {
        return this.taskDraftLinks.some((link) => {
          return link.type === this.linkModel.type
            && link.resource_id === resource.id;
        });
      }

      if (this.currentTaskForLink) {
        return this.taskAttachedLinks(this.currentTaskForLink).some((link) => {
          return link.type === this.linkModel.type
            && link.resource_id === resource.id;
        });
      }

      return this.links.some((link) => {
        return link.type === this.linkModel.type
          && link.resource_id === resource.id
          && (!this.currentLink || link.id !== this.currentLink.id);
      });
    },

    toggleLinkResource(resource, checked = null) {
      if (this.isLinkResourceLinked(resource)) {
        return;
      }

      const shouldSelect = checked ?? !this.isLinkResourceSelected(resource);

      if (this.currentLink) {
        this.selectedLinkResourceIds = shouldSelect ? [resource.id] : [];
        this.selectedLinkResourceMeta = shouldSelect ? [resource] : [];
        this.linkModel.resource_id = shouldSelect ? resource.id : '';
        this.linkModel.title = shouldSelect ? this.linkResourceTitle(resource) : '';
        return;
      }

      if (shouldSelect && !this.isLinkResourceSelected(resource)) {
        this.selectedLinkResourceIds = [...this.selectedLinkResourceIds, resource.id];
        this.selectedLinkResourceMeta = [...this.selectedLinkResourceMeta, resource];
        return;
      }

      if (!shouldSelect) {
        this.selectedLinkResourceIds = this.selectedLinkResourceIds
          .filter((id) => id !== resource.id);
        this.selectedLinkResourceMeta = this.selectedLinkResourceMeta
          .filter((item) => item.id !== resource.id);
      }
    },

    deleteLink(link) {
      this.deleteResource('links', link);
    },

    openCreatePerson() {
      if (!this.clientCompanyId()) {
        return;
      }

      this.currentPerson = null;
      this.personModel = blankPerson();
      window.modal.open('work-folder-person');
    },

    openEditPerson(person) {
      this.currentPerson = person;
      this.personModel = {
        name: person.name || '',
        email: person.email || '',
        phone: person.phone || '',
        role: person.role || '',
        notes: person.notes || '',
        is_primary: Boolean(person.is_primary),
      };
      window.modal.open('work-folder-person');
    },

    savePerson() {
      if (this.isProcessing || !this.clientCompanyId()) {
        return;
      }

      const base = `/work-folders/${this.clientCompanyId()}/contacts`;
      const request = this.currentPerson
        ? api.post(`${base}/${this.currentPerson.id}`, this.payload(this.personModel))
        : api.post(base, this.payload(this.personModel));

      this.isProcessing = true;
      request
        .then((response) => {
          if (this.currentPerson) {
            this.people = this.people.map((person) => person.id === response.data.id ? response.data : person);
          } else {
            this.people.unshift(response.data);
          }
          this.currentPerson = null;
          this.personModel = blankPerson();
          window.modal.close('work-folder-person');
          toast.success(__('Client contact saved.'));
        })
        .finally(() => {
          this.isProcessing = false;
        });
    },

    deleteResource(collection, resource) {
      this.deletingId = resource.id;
      return api.delete(this.endpoint(collection, resource.id))
        .then(() => {
          this[collection] = this[collection].filter((item) => item.id !== resource.id);
          toast.show(__('Item deleted.'), 'ti ti-trash');
        })
        .finally(() => {
          this.deletingId = null;
        });
    },

    payload(model) {
      return Object.entries(model).reduce((payload, [key, value]) => {
        if (value === '' || value === null || value === undefined) {
          return payload;
        }
        payload[key] = value;
        return payload;
      }, {});
    },

    dateInput(value) {
      if (!value) {
        return '';
      }
      return String(value);
    },

    normalizeWebsite(value) {
      const url = String(value || '').trim();
      if (!url) {
        return '#';
      }

      return /^https?:\/\//i.test(url) ? url : `https://${url}`;
    },

    formatDate(value) {
      if (!value) {
        return __('No date');
      }
      return new Intl.DateTimeFormat(
        document.documentElement.lang || undefined,
        { dateStyle: 'medium' }
      ).format(new Date(value * 1000));
    },

    formatDateTime(value) {
      if (!value) {
        return __('No date');
      }
      return new Intl.DateTimeFormat(
        document.documentElement.lang || undefined,
        { dateStyle: 'medium', timeStyle: 'short' }
      ).format(new Date(value * 1000));
    },

    visualStudioProjectHref(project) {
      return `/app/visual-studio?project=${encodeURIComponent(project.id)}`;
    },

    visualStudioProjectStats(project) {
      const flow = project?.flow || {};
      const nodes = Array.isArray(flow.nodes) ? flow.nodes.length : 0;
      const edges = Array.isArray(flow.edges) ? flow.edges.length : 0;
      return `${nodes} noeuds / ${edges} liens`;
    },

    visualStudioProjectDate(project) {
      return this.formatDateTime(project?.updated_at || project?.created_at || null);
    },

    taskStatusLabel(task) {
      return {
        todo: __('To do'),
        in_progress: __('In progress'),
        waiting: __('Pending'),
        done: p__('task', 'Completed'),
        cancelled: __('Canceled'),
      }[task?.status] || task?.status_label || task?.status || __('To do');
    },

    taskPriorityLabel(task) {
      return {
        low: __('Minor'),
        normal: __('Normal'),
        high: __('Major'),
        urgent: __('Urgent'),
      }[task?.priority] || task?.priority_label || task?.priority || __('Normal');
    },

    taskPriorityClass(task) {
      return {
        low: 'text-content-dimmed',
        normal: 'text-content-dimmed',
        high: 'text-alert',
        urgent: 'text-failure',
      }[task?.priority] || 'text-content-dimmed';
    },

    taskPriorityIcon(task) {
      return {
        low: 'ti-arrow-down',
        normal: 'ti-flag-3',
        high: 'ti-arrow-up',
        urgent: 'ti-alert-square-rounded',
      }[task?.priority] || 'ti-flag-3';
    },

    linkResourceTitle(resource) {
      if (!resource) {
        return '';
      }

      return resource.title
        || resource.name
        || resource.file?.name
        || resource.url
        || resource.id;
    },

    linkResourceDescription(resource) {
      if (!resource) {
        return '';
      }

      if (resource.object === 'assistant') {
        return resource.description || resource.expertise || resource.model || resource.id;
      }

      if (resource.object === 'conversation') {
        return this.formatDateTime(resource.updated_at || resource.created_at);
      }

      if (resource.object === 'file_unit') {
        return resource.file?.name || resource.file?.extension || resource.id;
      }

      if (resource.object === 'link_unit') {
        return resource.url || resource.id;
      }

      return resource.object || resource.id;
    },

    linkResourceIcon(resource) {
      if (resource?.object === 'file_unit') {
        return 'ti ti-file-text';
      }

      if (resource?.object === 'link_unit') {
        return 'ti ti-link';
      }

      return this.linkIcon(this.linkModel.type);
    },

    linkCategoryDefinitions() {
      return [
        {
          id: 'conversations',
          label: __('Conversations'),
          description: __('Chat conversations linked to the folder.'),
          icon: 'ti ti-message-circle',
          iconKey: 'chat',
          color: 'bg-linear-to-br from-[#00A6FB] to-[#006ABF]',
        },
        {
          id: 'documents',
          label: __('Documents'),
          description: __('Documents linked to the folder.'),
          icon: 'ti ti-pencil',
          iconKey: 'writer',
          color: 'bg-linear-to-br from-[#FCBF49] to-[#F77F00]',
        },
        {
          id: 'images',
          label: __('Images'),
          description: __('Images linked to the folder.'),
          icon: 'ti ti-photo',
          iconKey: 'imagine',
          color: 'bg-linear-to-br from-[#E6C0FE] to-[#984CF8]',
        },
        {
          id: 'videos',
          label: __('Videos'),
          description: __('Videos linked to the folder.'),
          icon: 'ti ti-player-play-filled',
          iconKey: 'video',
          color: 'bg-linear-to-br from-[#FF188F] to-[#F38383]',
        },
        {
          id: 'transcriptions',
          label: __('Meetings'),
          description: __('Transcriptions, summaries and meeting notes linked to the folder.'),
          icon: 'ti ti-headphones',
          iconKey: 'transcriber',
          color: 'bg-linear-to-br from-[#30C862] to-[#00A6FB]',
        },
        {
          id: 'speeches',
          label: __('Voice-over'),
          description: __('Generated voices linked to the folder.'),
          icon: 'ti ti-microphone',
          iconKey: 'voiceover',
          color: 'bg-linear-to-br from-[#BCE143] to-[#30C862]',
        },
        {
          id: 'isolated_voices',
          label: __('Isolated voices'),
          description: __('Cleaned-up voices linked to the folder.'),
          icon: 'ti ti-wave-sine',
          iconKey: 'voice-isolator',
          color: 'bg-linear-to-br from-[#6283FB] to-[#C883F3]',
        },
        {
          id: 'classifications',
          label: __('Classifications'),
          description: __('Classification reports linked to the folder.'),
          icon: 'ti ti-list-details',
          iconKey: 'classifier',
          color: 'bg-linear-to-br from-[#E562FB] to-[#F8C06D]',
        },
        {
          id: 'compositions',
          label: __('Music tracks'),
          description: __('Music, sound effects and tracks linked to the folder.'),
          icon: 'ti ti-music',
          iconKey: 'composer',
          color: 'bg-linear-to-br from-[#600989] to-[#CF83F3]',
        },
        {
          id: 'sources',
          label: __('Sources'),
          description: __('Sources and reference links.'),
          icon: 'ti ti-database',
          color: 'bg-linear-to-br from-[#64748B] to-[#111827]',
        },
        {
          id: 'assistants',
          label: __('Assistants'),
          description: __('Assistants linked to the folder.'),
          icon: 'ti ti-robot',
          color: 'bg-linear-to-br from-[#14B8A6] to-[#0F766E]',
        },
        {
          id: 'files',
          label: __('Files'),
          description: __('Files attached to the folder.'),
          icon: 'ti ti-file',
          color: 'bg-linear-to-br from-[#94A3B8] to-[#475569]',
        },
        {
          id: 'library',
          label: __('Library'),
          description: __('Other Library items.'),
          icon: 'ti ti-files',
          color: 'bg-linear-to-br from-[#A78BFA] to-[#6D28D9]',
        },
      ];
    },

    linkCategoryId(link) {
      const object = link?.metadata?.resource_object || link?.resolved_object || '';

      if (link?.type === 'conversation' || object === 'conversation') {
        return 'conversations';
      }

      if (link?.type === 'assistant' || object === 'assistant') {
        return 'assistants';
      }

      if (link?.type === 'source' || object === 'link_unit') {
        return 'sources';
      }

      if (link?.type === 'file' || object === 'file_unit') {
        return 'files';
      }

      return {
        document: 'documents',
        code_document: 'documents',
        image: 'images',
        video: 'videos',
        transcription: 'transcriptions',
        speech: 'speeches',
        isolated_voice: 'isolated_voices',
        classification: 'classifications',
        composition: 'compositions',
      }[object] || (link?.type === 'library_item' ? 'documents' : 'library');
    },

    linkCategories() {
      return this.linkCategoryDefinitions()
        .map((category) => ({
          ...category,
          count: this.links.filter((link) => this.linkCategoryId(link) === category.id).length,
        }))
        .filter((category) => category.count > 0);
    },

    linkCategoryLinks(categoryId = null) {
      const id = categoryId || this.currentLinkCategoryId;
      return this.links.filter((link) => this.linkCategoryId(link) === id);
    },

    openLinkCategory(category) {
      this.currentLinkCategoryId = category?.id || category;
      window.modal.open('work-folder-link-category');
    },

    currentLinkCategory() {
      return this.linkCategoryDefinitions()
        .find((category) => category.id === this.currentLinkCategoryId) || null;
    },

    linkCategoryCountLabel(count) {
      return count === 1 ? __('1 item') : `${count} ${__('items')}`;
    },

    linkResourceMetadata(resource, type = null) {
      if (!resource) {
        return null;
      }

      return {
        resource_object: resource.object || null,
        resource_href: this.linkResourceHref(resource, type || this.linkModel.type),
        source_url: resource.url || null,
      };
    },

    linkResourceHref(resource, type = null) {
      const resourceType = type || this.linkModel.type;
      const object = resource?.object || '';
      const id = resource?.id || '';

      if (!id) {
        return '';
      }

      if (resourceType === 'source' && resource?.url) {
        return resource.url;
      }

      if (resourceType === 'conversation' || object === 'conversation') {
        return `/app/chat/${id}`;
      }

      if (resourceType === 'assistant' || object === 'assistant') {
        return `/app/assistants/${id}`;
      }

      if (resourceType === 'source' || object === 'link_unit') {
        return '/app/sources?type=link';
      }

      if (resourceType === 'file' || object === 'file_unit') {
        return '/app/sources?type=file';
      }

      return {
        document: `/app/editor/${id}`,
        code_document: `/app/coder/${id}`,
        image: `/app/imagine/${id}`,
        video: `/app/video/${id}`,
        transcription: `/app/transcriber/${id}`,
        conversation: `/app/chat/${id}`,
      }[object] || `/app/library`;
    },

    linkHref(link) {
      if (link?.href) {
        return link.href;
      }

      if (link?.metadata?.resource_href) {
        return link.metadata.resource_href;
      }

      const sourceQuery = link?.type === 'file'
        ? '?type=file'
        : '?type=link';

      return {
        conversation: `/app/chat/${link.resource_id}`,
        assistant: `/app/assistants/${link.resource_id}`,
        source: `/app/sources${sourceQuery}`,
        file: `/app/sources${sourceQuery}`,
        library_item: '/app/library',
      }[link?.type] || '#';
    },

    isLinkOpenable(link) {
      const href = this.linkHref(link);
      return Boolean(href && href !== '#');
    },

    linkItemIcon(link) {
      const object = link?.metadata?.resource_object || link?.resolved_object || '';

      return {
        document: 'ti ti-pencil',
        code_document: 'ti ti-code',
        image: 'ti ti-photo',
        video: 'ti ti-player-play-filled',
        transcription: 'ti ti-headphones',
        conversation: 'ti ti-message-circle',
        link_unit: 'ti ti-link',
        file_unit: 'ti ti-file-text',
      }[object] || this.linkIcon(link?.type);
    },

    memoryItemTypeLabel(item) {
      return {
        note: __('Note'),
        task: __('Legacy item'),
        artifact: __('AI output'),
      }[item?.type] || item?.type_label || item?.type || __('Item');
    },

    memoryItemDate(item) {
      const date = item?.updated_at || item?.created_at || null;
      return date ? this.formatDate(date) : '';
    },

    memoryItemPlainText(item) {
      return this.memoryItemReadableBody(item)
        .replace(/```[\s\S]*?```/g, ' ')
        .replace(/`([^`]+)`/g, '$1')
        .replace(/^#{1,6}\s+/gm, '')
        .replace(/^\s*[-*+]\s+/gm, '')
        .replace(/^\s*\d+\.\s+/gm, '')
        .replace(/[*_~>#\[\]()]/g, '')
        .replace(/\s+/g, ' ')
        .trim();
    },

    memoryItemReadableBody(item) {
      let text = String(typeof item === 'string' ? item : item?.body || '').trim();

      if (!text) {
        return '';
      }

      text = text
        .replace(/\r\n?/g, '\n')
        .replace(/^[ \t]*```[a-z0-9_-]*[ \t]*$/gmi, '')
        .replace(/^[ \t]*#{1,6}[ \t]*(.+?)[ \t]*#*[ \t]*$/gmu, '$1')
        .replace(/^[ \t]{0,3}>[ \t]?/gm, '')
        .replace(/^[ \t]*[-*+][ \t]+/gm, '- ')
        .replace(/^[ \t]*(\d+)[.)][ \t]+/gm, '$1. ')
        .replace(/!\[([^\]]*)\]\(([^)]+)\)/gu, '$1 ($2)')
        .replace(/\[([^\]]+)\]\(([^)]+)\)/gu, '$1 ($2)')
        .replace(/\*\*([^*\n]+)\*\*/gu, '$1')
        .replace(/__([^_\n]+)__/gu, '$1')
        .replace(/\*([^*\n]+)\*/gu, '$1')
        .replace(/_([^_\n]+)_/gu, '$1')
        .replace(/~~([^~\n]+)~~/gu, '$1')
        .replace(/`([^`\n]+)`/gu, '$1')
        .replace(/^[ \t]*[-*_]{3,}[ \t]*$/gm, '')
        .replace(/[ \t]+\n/g, '\n')
        .replace(/\n{3,}/g, '\n\n')
        .trim();

      const element = document.createElement('textarea');
      element.innerHTML = text;

      return element.value;
    },

    memoryItemExcerpt(item) {
      const text = this.memoryItemPlainText(item);

      if (!text) {
        return __('No content.');
      }

      return text.length > 180 ? `${text.slice(0, 177)}...` : text;
    },

    memoryItemModalTitle() {
      if (this.currentItem) {
        return __('Edit item');
      }

      return this.itemModel.type === 'artifact'
        ? __('Add an AI output')
        : __('Add a note');
    },

    itemIcon(type) {
      return {
        note: 'ti ti-note',
        task: 'ti ti-checkbox',
        artifact: 'ti ti-sparkles',
      }[type] || 'ti ti-notes';
    },

    linkIcon(type) {
      return {
        library_item: 'ti ti-files',
        conversation: 'ti ti-messages',
        source: 'ti ti-database',
        assistant: 'ti ti-robot',
        file: 'ti ti-file',
      }[type] || 'ti ti-link';
    },
  }));
}
