import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({
  data: vi.fn(),
  get: vi.fn(),
  post: vi.fn(),
  patch: vi.fn(),
}));

vi.mock('alpinejs', () => ({
  default: { data: mocks.data },
}));

vi.mock('../../resources/assets/js/app/api.js', () => ({
  default: { get: mocks.get, post: mocks.post, patch: mocks.patch },
}));

import {
  createWatchDraft,
  filterWatchList,
  groupSignalsByDisposition,
  relativeTimeLabel,
  resolveWatchSensitivity,
  WATCH_OPERATIONAL_STATUS_LABELS,
  WATCH_STATUS_LABELS,
  watchFrequencyLabel,
  watchCreatePayload,
  watchTimezoneLabel,
  watchView,
} from '../../resources/assets/js/app/veille.js';

const folder = { id: 'folder-1', name: 'Conformité' };
const watch = {
  id: 'watch-1',
  folder_id: folder.id,
  name: 'Réglementation IA',
  topic: 'AI Act',
  mode: 'hybrid',
  status: 'active',
  health: 'healthy',
  frequency_minutes: 1440,
  timezone: 'UTC',
  min_confidence: 0.85,
  min_novelty: 0.70,
  notify_urgent: true,
  digest_enabled: true,
  digest_time: '08:00',
};
const list = (data, meta = {}) => ({ data: { data, meta } });
const overview = (data = [watch], overrides = {}) => list(data, {
  page: 1,
  limit: 50,
  total: data.length,
  has_more: false,
  summary: {
    active: data.filter((item) => item.status === 'active').length,
    attention: data.filter((item) => item.overdue || item.health !== 'healthy').length,
    overdue: data.filter((item) => item.overdue).length,
    recent_alerts: 3,
    recent_alert_window_hours: 24,
    covered_folders: data.length ? 1 : 0,
  },
  ...overrides,
});

const component = (initialFolderId = '', initialWatchId = '', enabled = undefined) => {
  watchView();
  const registration = mocks.data.mock.calls.find(([name]) => name === 'watchApp');
  const state = registration[1](initialFolderId, initialWatchId, enabled);
  state.$nextTick = (callback) => callback();
  state.$refs = { createTrigger: { focus: vi.fn() } };
  return state;
};

describe('routine budget advice', () => {
  // 24/09 : une routine signée à 54 coûtait 43 dès qu'elle lisait Gmail ; le budget signé ne monte jamais seul.
  it('offers to raise a signed budget the recent runs come close to, never above the Agent maximum', () => {
    const state = component();
    state.routineForm = { credit_cap: 54 };
    state.routineAgent = () => ({ automation: { max_credits: 60 } });
    state.routineRuns = [{ outcome: 'delivered', charged_credits: 43.7 }, { outcome: 'running', charged_credits: 90 }, { outcome: 'delivered', charged_credits: 42.4 }];

    expect(state.budgetAdvice()).toEqual({ highest: 44, cap: 54, suggested: 60 });

    state.routineForm.credit_cap = 60;
    expect(state.budgetAdvice()).toBeNull();
    state.routineForm.credit_cap = 200;
    expect(state.budgetAdvice()).toBeNull();
  });
});

describe('veille application', () => {
  it('refreshes scheduled runs without erasing an unfinished follow-up', async () => {
    mocks.get.mockImplementation((path) => Promise.resolve(
      path === `/watches/${watch.id}` ? {data: watch}
        : list(path.endsWith('/runs') ? [{id:'scheduled-run',status:'running'}] : []),
    ));
    const state = component();
    state.selectedWatch = {...watch};
    state.followUpDraft = 'Ma question en cours';
    await state.loadDetail({background:true});
    expect(state.runs[0].id).toBe('scheduled-run');
    expect(state.followUpDraft).toBe('Ma question en cours');
    expect(state.detailLoading).toBe(false);
  });

  it('does not reopen a detail closed while requests were in flight', async () => {
    let resolve;
    mocks.get.mockReturnValue(new Promise((done) => {resolve=done;}));
    const state=component();
    state.selectedWatch={...watch};
    const pending=state.loadDetail();
    state.closeDetail();
    resolve(list([]));
    await pending;
    expect(state.selectedWatch).toBeNull();
    expect(state.detailLoading).toBe(false);
  });

  it('does not overwrite settings opened during a background refresh', async () => {
    let resolve;
    mocks.get.mockReturnValue(new Promise((done) => {resolve=done;}));
    const state=component();
    state.selectedWatch={...watch};
    const pending=state.loadDetail({background:true});
    // The settings modal opens (modal.js marks <body data-modal>).
    vi.stubGlobal('document', { body: { dataset: { modal: 'watch-settings-modal' } } });
    state.selectedWatch.name='Mon réglage non enregistré';
    resolve(list([]));
    await pending;
    vi.unstubAllGlobals();
    expect(state.selectedWatch.name).toBe('Mon réglage non enregistré');
  });
  it('explains missing inputs before moving to the next creation step', () => {
    const state = component();
    state.createStep = 2;
    state.model = {...createWatchDraft('folder-1'), name:'Audit'};
    state.nextCreateStep();
    expect(state.createStep).toBe(2);
    expect(state.createError).toContain('URL');
    state.model.urls_text = 'https://example.com/news';
    state.nextCreateStep();
    expect(state.createStep).toBe(3);
    expect(state.createError).toBe('');
  });

  it('never creates executable evidence links from source data', () => {
    const state = component();
    state.documents = [{domain:'example.com',url:'javascript:alert(1)'}];
    const citations = state.signalCitations({source_urls:['javascript:alert(1)','https://example.org/news'],source_domains:['example.com']});
    expect(citations.map(item => item.url)).toEqual(['https://example.org/news','']);
  });
  beforeEach(() => {
    Object.values(mocks).forEach((mock) => mock.mockReset());
  });

  it('builds strict payloads for URL, topic and hybrid watches', () => {
    const urlDraft = { ...createWatchDraft('folder-1'), name: 'Sites', urls_text: 'https://a.test\n https://b.test,https://a.test', primary_urls_text: 'https://a.test', topic: 'ignored' };
    expect(watchCreatePayload(urlDraft)).toMatchObject({
      mode: 'url',
      topic: null,
      urls: ['https://a.test', 'https://b.test', 'https://a.test'],
      config: { primary_urls: ['https://a.test'] },
    });
    expect(watchCreatePayload({ ...urlDraft, mode: 'topic', topic: 'AI Act', urls_text: '' })).toMatchObject({
      mode: 'topic',
      topic: 'AI Act',
      urls: [],
    });
    expect(watchCreatePayload({ ...urlDraft, mode: 'hybrid', topic: 'AI Act' })).toMatchObject({
      mode: 'hybrid',
      topic: 'AI Act',
      urls: ['https://a.test', 'https://b.test', 'https://a.test'],
    });
  });

  it('filters by functional status, technical health and accessible text', () => {
    const watches = [
      watch,
      { ...watch, id: 'watch-2', name: 'Presse marché', folder_name: 'Direction', status: 'paused', health: 'degraded', operational_status: 'paused' },
      { ...watch, id: 'watch-3', name: 'Échéance', topic: 'Calendrier', overdue: true, operational_status: 'overdue' },
    ];

    expect(filterWatchList(watches, 'ai act', 'active')).toEqual([watch]);
    expect(filterWatchList(watches, 'direction', 'degraded')).toEqual([]);
    expect(filterWatchList(watches, '', 'attention')).toEqual([watches[2]]);
    expect(filterWatchList(watches, 'absent', 'all')).toEqual([]);
  });

  it('translates technical watch settings into user-facing labels', () => {
    expect(watchFrequencyLabel(1440)).toBe('every day');
    expect(watchFrequencyLabel(120)).toBe('every 2 hours');
    expect(watchTimezoneLabel('UTC')).toBe('UTC');
    expect(watchTimezoneLabel('Atlantic/Reykjavik')).toMatch(/^Reykjavik \(UTC/);
    expect(resolveWatchSensitivity(0.85, 0.70)).toBe('recommended');
    expect(resolveWatchSensitivity(0.90, 0.80)).toBe('strict');
    expect(resolveWatchSensitivity(0.92, 0.84)).toBe('custom');
    expect(WATCH_STATUS_LABELS.active).toBe('Active');
    expect(WATCH_OPERATIONAL_STATUS_LABELS.overdue).toBe('Overdue');
    const state = component();
    expect(state.nextRunLabel({ overdue: true, next_run_at: null })).toBe('Deadline passed — no run scheduled');
    expect(state.statusLabel('unexpected')).toBe('Unknown status');
    expect(state.runStatusLabel('launching')).toBe('Waiting to start');
  });

  it('groups signals by what the reader must do with them', () => {
    const signal = (id, disposition) => ({ id, disposition, claim: `Signal ${id}` });
    const groups = groupSignalsByDisposition([
      signal('a', 'dismissed'),
      signal('b', 'digest'),
      signal('c', 'immediate'),
      signal('d', 'dismissed'),
      signal('e', 'review'),
    ]);

    // Reading order: act, then keep, then verify, then noise.
    expect(groups.map((group) => group.id)).toEqual(['immediate', 'digest', 'review', 'dismissed']);
    expect(groups.at(-1).signals).toHaveLength(2);
    // Empty groups never render.
    expect(groupSignalsByDisposition([signal('a', 'digest')]).map((g) => g.id)).toEqual(['digest']);
    expect(groupSignalsByDisposition([])).toEqual([]);
  });

  it('summarises what was kept and what was filtered out', () => {
    const state = component();
    state.signals = [
      { id: '1', disposition: 'digest' },
      { id: '2', disposition: 'digest' },
      { id: '3', disposition: 'dismissed' },
      { id: '4', disposition: 'dismissed' },
      { id: '5', disposition: 'dismissed' },
    ];

    expect(state.timelineLead()).toBe('2 new items kept. 3 already known signals were set aside.');

    state.signals = [{ id: '1', disposition: 'dismissed' }];
    expect(state.timelineLead()).toBe('Nothing new on this topic: 1 signals analyzed, all already known.');

    state.signals = [];
    expect(state.timelineLead()).toBe('');
  });

  it('hides metrics that never discriminate and dates the information', () => {
    const state = component();

    // Confidence pinned at 100% on every signal carries no information.
    expect(state.showsConfidence({ confidence: 1 })).toBe(false);
    expect(state.showsConfidence({ confidence: 0.92 })).toBe(true);
    expect(state.showsCorroboration({ corroboration_count: 1 })).toBe(false);
    expect(state.showsCorroboration({ corroboration_count: 3 })).toBe(true);
    expect(state.corroborationLabel({ corroboration_count: 3 })).toBe('confirmed by 3 sources');

    // Publication date wins over the time the crawler happened to run.
    const published = new Date('2026-07-25T02:00:00Z').toISOString();
    const created = new Date('2026-07-25T07:33:00Z').toISOString();
    expect(state.signalDateTime({ published_at: published, created_at: created })).toBe(published);
    expect(state.signalDateTime({ created_at: created })).toBe(created);
    expect(state.sourceDomains({})).toEqual([]);

    // The date the change happened beats the date an aggregator republished it.
    const event = new Date('2026-08-02T00:00:00Z').toISOString();
    expect(state.signalDateTime({ event_date: event, published_at: published, created_at: created }))
      .toBe(event);
  });

  it('gives each surveillance mode its own hover explanation', () => {
    const modes = component().watchModes();

    expect(modes).toHaveLength(3);
    modes.forEach((mode) => expect(mode.help).toBeTruthy());
    // Each option explains only itself: no mode's help text bleeds into
    // another's, which a single combined tooltip could not guarantee.
    const [url, topic, hybrid] = modes;
    expect(url.help).toMatch(/no search is run/);
    expect(topic.help).toMatch(/finds new sources/);
    expect(hybrid.help).toMatch(/as well/);
  });

  it('attributes each claim to the exact page it rests on', () => {
    const state = component();
    state.documents = [
      {
        url: 'https://www.20minutes.fr/ia/article',
        domain: 'www.20minutes.fr',
        title: 'L’actualité en direct et info du jour en continu',
        excerpt: 'Retrouvez chaque jour toutes les dernières actualités.',
      },
      { url: 'https://www.lemonde.fr/ia', domain: 'www.lemonde.fr', title: 'Le Monde', excerpt: '' },
    ];

    const signal = {
      source_urls: ['https://www.20minutes.fr/ia/article', 'https://www.lemonde.fr/ia'],
      source_quote: 'Le passage exact qui justifie ce signal.',
      source_domains: ['www.20minutes.fr', 'www.lemonde.fr'],
    };
    const citations = state.signalCitations(signal);

    expect(citations).toHaveLength(2);
    // The outlet is named, not its address.
    expect(citations[0].label).toBe('20minutes');
    expect(citations[0].title).toBe('L’actualité en direct et info du jour en continu');
    expect(citations[0].excerpt).toBe('Le passage exact qui justifie ce signal.');
    expect(citations[1].excerpt).toBe('');
    // One source is named and the others counted, as on a briefing line.
    expect(state.citationOverflow(signal)).toBe(1);
    expect(state.citationAriaLabel(signal, citations[0])).toContain('1');

    // A signal recorded before exact pages were kept still cites its hosts.
    const legacy = { source_domains: ['www.lemonde.fr'] };
    expect(state.signalCitations(legacy)[0]).toMatchObject({
      label: 'lemonde',
      url: 'https://www.lemonde.fr/ia',
    });

    // The source cards above the briefing read the same way.
    expect(state.sourceLabel({ domain: 'www.dailymotion.com' })).toBe('dailymotion');
    expect(state.sourceLabel({ site_name: 'Le Monde', domain: 'www.lemonde.fr' })).toBe('Le Monde');

    // A page the run never read still gets a usable chip.
    state.documents = [];
    expect(state.signalCitations({ source_urls: ['https://goal.com/x'] })[0]).toMatchObject({
      domain: 'goal.com',
      label: 'goal',
    });
    expect(state.signalCitations({})).toEqual([]);
  });

  it('reads a signal as an article, and degrades to the claim without one', () => {
    const state = component();
    const bare = { claim: 'L’étiquetage devient obligatoire.' };

    // Nothing written yet: the verified claim carries the item on its own, and
    // no empty article furniture is rendered under it.
    expect(state.signalHeadline(bare)).toBe('L’étiquetage devient obligatoire.');
    expect(state.signalSummary(bare)).toBe('');
    expect(state.signalAnalysis(bare)).toBe('');
    expect(state.signalTakeaways(bare)).toEqual([]);
    expect(state.signalSoWhat(bare)).toBe('');

    const written = {
      claim: 'L’étiquetage devient obligatoire.',
      article: {
        headline: 'Bruxelles impose l’étiquetage des contenus générés par IA',
        summary: 'Les contenus générés par IA devront être signalés.',
        analysis: 'Le texte ferme une zone grise.',
        takeaways: ['Anticiper la mise en conformité'],
        so_what: 'Vos clients devront revoir leurs supports.',
      },
    };

    expect(state.signalHeadline(written)).toBe('Bruxelles impose l’étiquetage des contenus générés par IA');
    expect(state.signalSummary(written)).toBe('Les contenus générés par IA devront être signalés.');
    expect(state.signalAnalysis(written)).toBe('Le texte ferme une zone grise.');
    expect(state.signalTakeaways(written)).toEqual(['Anticiper la mise en conformité']);
    expect(state.signalSoWhat(written)).toBe('Vos clients devront revoir leurs supports.');
    // A malformed payload must never break the briefing.
    expect(state.signalTakeaways({ article: { takeaways: 'oops' } })).toEqual([]);
  });

  it('formats freshness the way a reader thinks about it', () => {
    const now = new Date('2026-07-25T12:00:00Z');
    expect(relativeTimeLabel(new Date('2026-07-25T11:59:30Z'), now)).toBe("just now");
    expect(relativeTimeLabel(new Date('2026-07-25T07:00:00Z'), now)).toBe('5 hours ago');
    expect(relativeTimeLabel(new Date('2026-07-24T12:00:00Z'), now)).toBe('yesterday');
    expect(relativeTimeLabel(null, now)).toBe('');
    expect(relativeTimeLabel('pas une date', now)).toBe('');
  });

  it('prefers the questions the run wrote about its own signals', () => {
    const state = component();
    state.selectedWatch = { ...watch, topic: 'AI Act' };
    state.runs = [{ id: 'run-1', follow_ups: ['Quand la biométrie sera-t-elle interdite ?', 'Qui contrôle ?'] }];

    const query = (href) => new URLSearchParams(href.split('?')[1]);
    const actions = state.followUps();
    expect(actions.map((a) => a.label)).toEqual([
      'Quand la biométrie sera-t-elle interdite ?',
      'Qui contrôle ?',
    ]);
    expect(query(actions[0].href).get('q')).toBe('Quand la biométrie sera-t-elle interdite ?');
    // The watch folder travels with the question so the Chat opens in context.
    expect(query(actions[0].href).get('work_folder_id')).toBe(watch.folder_id);

    // No generated question: fall back on the subject and the top signal,
    // never on empty or generic filler.
    state.runs = [{ id: 'run-1', follow_ups: [] }];
    state.signals = [{ id: 's1', disposition: 'immediate', claim: 'La biométrie temps réel est interdite.' }];
    const fallback = state.followUps();
    expect(fallback.length).toBeGreaterThanOrEqual(3);
    expect(fallback[0].label).toContain('La biométrie temps réel est interdite.');
    expect(query(fallback[1].href).get('q')).toContain('AI Act');

    state.selectedWatch = null;
    expect(state.followUps()).toEqual([]);
  });

  it('hands a free-form question to the Chat from the pinned composer', () => {
    const state = component();
    state.selectedWatch = { ...watch };
    const location = { href: '' };
    vi.stubGlobal('window', { location });

    state.followUpDraft = '   ';
    state.askFollowUp();
    expect(location.href).toBe('');

    state.followUpDraft = '  Quel impact sur mes contrats ?  ';
    state.askFollowUp();
    expect(location.href).toMatch(/^\/app\/chat\?q=/);
    expect(new URLSearchParams(location.href.split('?')[1]).get('q'))
      .toBe('Quel impact sur mes contrats ?');
    vi.unstubAllGlobals();
  });

  it('presents sources with their origin and freshness', () => {
    const state = component();
    state.documents = [{
      id: 'd1',
      url: 'https://www.lemonde.fr/article',
      domain: 'www.lemonde.fr',
      site_name: 'Le Monde',
      title: 'Titre de la source',
      published_at: new Date('2026-07-25T06:00:00Z').toISOString(),
    }];

    expect(state.sources()).toHaveLength(1);
    expect(state.sourceLabel(state.documents[0])).toBe('Le Monde');
    expect(state.sourceTitle(state.documents[0])).toBe('Titre de la source');
    // Falls back to the outlet name when the provider returned none.
    expect(state.sourceLabel({ domain: 'cnil.fr' })).toBe('cnil');
    expect(state.sourceTitle({ domain: 'cnil.fr', url: 'https://cnil.fr' })).toBe('cnil.fr');
  });

  it('applies safe sensitivity presets and clamps expert thresholds', () => {
    const state = component(folder.id);
    state.selectedWatch = { ...watch };
    state.sensitivityPreset = 'strict';

    state.applySensitivityPreset();
    expect(state.selectedWatch.min_confidence).toBe(0.90);
    expect(state.selectedWatch.min_novelty).toBe(0.80);

    state.setThreshold('min_confidence', 40);
    state.setThreshold('min_novelty', 20);
    expect(state.selectedWatch.min_confidence).toBe(0.85);
    expect(state.selectedWatch.min_novelty).toBe(0.70);
    // The send time is a native time input bound with x-model (V5 has no picker).
    state.selectedWatch.digest_time = '14:30';
    expect(state.selectedWatch.digest_time).toBe('14:30');
    expect(state.settingsSummary()).toContain('every day');
    expect(state.settingsSummary()).toContain('14:30');
  });

  it('loads the workspace overview and honors a watch deep link', async () => {
    mocks.get.mockImplementation((path) => {
      if (path === '/work-folders') return Promise.resolve(list([folder]));
      if (path === '/watches') return Promise.resolve(overview());
      if (path === `/watches/${watch.id}`) return Promise.resolve({ data: watch });
      return Promise.resolve(list([]));
    });
    const state = component(folder.id, watch.id);

    await state.init();

    expect(state.model.folder_id).toBe(folder.id);
    expect(state.selectedWatch).toMatchObject(watch);
    expect(mocks.get).toHaveBeenCalledWith(`/watches/${watch.id}`);
    expect(mocks.get).toHaveBeenCalledWith('/watches', {
      page: 1,
      limit: 50,
      query: '',
      state: 'all',
    });
    expect(state.summary.recent_alerts).toBe(3);
    expect(state.loading).toBe(false);
    expect(state.detailLoading).toBe(false);
  });

  it('opens the creation assistant from a Work Folder deep link', async () => {
    mocks.get.mockImplementation((path) => {
      if (path === '/work-folders') return Promise.resolve(list([folder]));
      if (path === '/watches') return Promise.resolve(overview([]));
      return Promise.resolve(list([]));
    });
    const state = component(folder.id);

    await state.init();

    expect(state.createOpen).toBe(true);
    expect(state.model.folder_id).toBe(folder.id);
  });

  it('creates and selects a project folder when the workspace has none', async () => {
    mocks.post.mockResolvedValue({ data: folder });
    const state = component();
    state.newFolderName = '  Conformité  ';

    await state.createFolder();

    expect(mocks.post).toHaveBeenCalledWith('/work-folders', {
      name: 'Conformité',
      type: 'project',
      status: 'active',
    });
    expect(state.folders).toEqual([folder]);
    expect(state.model.folder_id).toBe(folder.id);
    expect(state.newFolderName).toBe('');
    expect(state.folderError).toBe('');
  });

  it('keeps the folder creation error visible without changing the draft', async () => {
    mocks.post.mockRejectedValue(new Error('Service indisponible'));
    const state = component();
    state.newFolderName = 'Conformité';

    await state.createFolder();

    expect(state.folders).toEqual([]);
    expect(state.model.folder_id).toBe('');
    expect(state.folderError).toBe('Service indisponible');
    expect(state.creatingFolder).toBe(false);
  });

  it('requires both a topic and imposed URLs for a hybrid watch', () => {
    const state = component(folder.id);
    state.createStep = 2;
    state.model = { ...createWatchDraft(folder.id), name: 'Hybrid', mode: 'hybrid', topic: 'AI Act', urls_text: '' };

    state.nextCreateStep();
    expect(state.createStep).toBe(2);

    state.model.urls_text = 'https://official.test';
    state.nextCreateStep();
    expect(state.createStep).toBe(3);
  });

  it('opens the creation wizard as a V5 modal (the modal owns focus and Escape)', () => {
    const state = component(folder.id);
    const open = vi.fn();
    const close = vi.fn();
    vi.stubGlobal('modal', { open, close });

    state.openCreate(folder.id);
    expect(open).toHaveBeenCalledWith('watch-create-modal');
    state.closeCreate();
    expect(close).toHaveBeenCalledOnce();
    expect(state.trapCreateFocus).toBeUndefined();
    vi.unstubAllGlobals();
  });

  it('creates a watch once and refreshes the selected detail', async () => {
    mocks.get.mockImplementation((path) => {
      if (path === '/work-folders') return Promise.resolve(list([folder]));
      if (path === '/watches') return Promise.resolve(overview());
      if (path === `/watches/${watch.id}`) return Promise.resolve({ data: watch });
      return Promise.resolve(list([]));
    });
    mocks.post.mockResolvedValue({ data: watch });
    const state = component(folder.id);
    state.model = {
      ...createWatchDraft(folder.id),
      name: watch.name,
      mode: 'hybrid',
      topic: watch.topic,
      urls_text: 'https://official.test/ai-act',
      primary_urls_text: 'https://official.test/ai-act',
    };

    await state.createWatch();

    expect(mocks.post).toHaveBeenCalledTimes(1);
    expect(mocks.post).toHaveBeenCalledWith(`/work-folders/${folder.id}/watches`, expect.objectContaining({
      mode: 'hybrid',
      topic: watch.topic,
      urls: ['https://official.test/ai-act'],
      config: { primary_urls: ['https://official.test/ai-act'] },
    }));
    expect(state.createOpen).toBe(false);
    expect(state.selectedWatch).toMatchObject(watch);
  });

  it('keeps overview and folder failures independent', async () => {
    mocks.get.mockImplementation((path) => {
      if (path === '/watches') return Promise.reject(new Error('Aperçu indisponible'));
      return Promise.resolve(list([folder]));
    });
    const state = component();

    await Promise.all([state.reloadOverview(), state.loadFolders()]);

    expect(state.error).toBe('Aperçu indisponible');
    expect(state.folderError).toBe('');
    expect(state.folders).toEqual([folder]);

    mocks.get.mockImplementation((path) => {
      if (path === '/work-folders') return Promise.reject(new Error('Dossiers indisponibles'));
      return Promise.resolve(overview());
    });
    await Promise.all([state.reloadOverview(), state.loadFolders()]);

    expect(state.error).toBe('');
    expect(state.folderError).toBe('Dossiers indisponibles');
    expect(state.watches).toEqual([watch]);
  });

  it('loads additional pages without duplicates and keeps global summary values', async () => {
    const second = { ...watch, id: 'watch-2', name: 'Deuxième veille' };
    mocks.get.mockResolvedValue(overview([watch, second], { page: 2, has_more: false }));
    const state = component();
    state.watches = [watch];
    state.page = 1;
    state.hasMore = true;

    await state.loadMore();

    expect(state.watches).toEqual([watch, second]);
    expect(state.page).toBe(2);
    expect(state.hasMore).toBe(false);
    expect(state.summary.recent_alerts).toBe(3);
  });

  it('lists Agent routines beside the veilles, under the same search and state filter', async () => {
    const daily = {
      id: 'routine-1', status: 'active', next_at: 1_900_000_000,
      payload: { type: 'schedule', interval_seconds: 86400, wall_time: '09:00:00', label: 'Actualité du café', agent: 'Rapports',
        mission: { prompt: 'Trois lignes sur le café', conversation_id: 'conv-1' } },
    };
    const paused = {
      id: 'routine-2', status: 'disabled', next_at: 1_900_000_000,
      payload: { type: 'event', event_type: 'folder.document_added', label: 'Compte rendu', agent: 'Rapports', mission: { prompt: 'Résumer' } },
    };
    mocks.get.mockImplementation((path) => Promise.resolve(
      path === '/missions/triggers' ? { data: { data: [daily, paused] } } : overview([watch]),
    ));
    const state = component('', '', { watch: true, agents: true });
    await state.init();
    state.destroy();

    expect(state.listState()).toBe('list');
    expect(state.visibleAgentRoutines().map((routine) => routine.id)).toEqual(['routine-1', 'routine-2']);
    expect(state.routineRhythm(daily)).toBe('Every day at 09:00');
    expect(state.routineRhythm(paused)).toBe('When a document arrives in the folder');
    expect(state.routineConversation(daily)).toBe('app/chat/conv-1');
    expect(state.routineConversation(paused)).toBe('');
    expect(state.routineNextLabel(paused)).toBe('—');
    // Started by events only: each named for what it is, not always « a document added » (26/10).
    const onTask = { id: 'routine-3', status: 'active', next_at: null, payload: { events: ['task.completed'] } };
    expect(state.routineNextLabel(onTask)).toBe('A task is completed');
    const onTwo = { ...onTask, payload: { events: ['meeting.transcribed', 'task.completed'], api: { token_hash: 'x' } } };
    expect(state.routineNextLabel(onTwo)).toBe(`${state.eventLabel('meeting.transcribed')} · A task is completed · On call`);

    state.statusFilter = 'paused';
    expect(state.visibleAgentRoutines().map((routine) => routine.id)).toEqual(['routine-2']);
    // A veille-only state (archived, degraded…) has no Agent routine to show.
    state.statusFilter = 'archived';
    expect(state.visibleAgentRoutines()).toEqual([]);
    state.statusFilter = 'all';
    state.query = 'café';
    expect(state.visibleAgentRoutines().map((routine) => routine.id)).toEqual(['routine-1']);
  });

  it('asks nothing of the Agent engine when the workspace has no Agents', async () => {
    mocks.get.mockReset();
    mocks.get.mockImplementation(() => Promise.resolve(overview([watch])));
    const state = component('', '', { watch: true, agents: false });
    await state.init();
    state.destroy();

    expect(mocks.get.mock.calls.map(([path]) => path)).not.toContain('/missions/triggers');
    expect(state.visibleAgentRoutines()).toEqual([]);
  });

  it('opens a chat-born routine in the form and sends what the form describes', async () => {
    mocks.get.mockReset();
    mocks.post.mockReset();
    mocks.get.mockImplementation((path) => Promise.resolve(
      path === '/missions/catalogue'
        ? { data: { agents: [
          { id: 'agent-watcher', name: 'Assistant attentif', modes: ['manual'] },
          { id: 'agent-alone', name: 'Rapports', modes: ['manual', 'bypass'] },
        ] } }
        : list([]),
    ));
    mocks.post.mockResolvedValue({ data: {} });
    const state = component('', '', { watch: false, agents: true });
    state.folders = [folder];
    const fromChat = {
      id: 'routine-9', status: 'active', next_at: Date.UTC(2030, 0, 7, 8) / 1000,
      payload: { type: 'schedule', interval_seconds: 604800, wall_time: '09:00:00', label: 'Rapport du lundi', notify: true,
        mission: { agent_id: 'agent-alone', prompt: 'Rapport IA.', credit_cap: 42.5, conversation_id: 'conv-1',
          sources: [{ type: 'work_folder', id: folder.id }] } },
    };

    await state.openRoutineForm(fromChat);

    // Only an Agent allowed to work alone can run a routine.
    expect(state.routineAgents.map((agent) => agent.id)).toEqual(['agent-alone']);
    expect(state.routineForm).toMatchObject({ id: 'routine-9', name: 'Rapport du lundi', task: 'Rapport IA.', agent_id: 'agent-alone',
      folder_id: folder.id, every: 'week', time: '09:00', credit_cap: 42, notify: true });
    expect(state.routineFormValid()).toBe(true);

    state.routineForm.every = 'weekdays';
    state.routineForm.time = '08:30';
    expect(state.routineFormSummary()).toBe('Weekdays at 08:30');
    state.routineForm.credit_cap = '';
    state.routineForm.notify = false;
    await state.saveRoutineForm();

    const [path, body, options] = mocks.post.mock.calls[0];
    expect(path).toBe('/missions/routines/routine-9');
    expect(body).toMatchObject({ name: 'Rapport du lundi', task: 'Rapport IA.', agent_id: 'agent-alone', folder_id: folder.id,
      schedule: { every: 'weekdays', time: '08:30' }, credit_cap: null, notify: false, notify_only_when: false });
    expect(options.headers['Idempotency-Key']).toBeTruthy();
    expect(state.routineForm).toBe(null);
  });

  it('starts a new routine on working days at nine with the first Agent allowed to work alone', async () => {
    mocks.get.mockReset();
    mocks.get.mockImplementation((path) => Promise.resolve(
      path === '/missions/catalogue' ? { data: { agents: [{ id: 'agent-alone', name: 'Rapports', modes: ['bypass'] }] } } : list([]),
    ));
    const state = component('', '', { watch: false, agents: true });
    state.folders = [folder];

    await state.openRoutineForm();

    expect(state.routineForm).toMatchObject({ id: null, every: 'weekdays', time: '09:00', agent_id: 'agent-alone', credit_cap: '', notify: true });
    expect(state.routineFormValid()).toBe(false);
    state.routineForm.name = 'Briefing';
    state.routineForm.task = 'Résume mes sujets.';
    expect(state.routineFormValid()).toBe(true);
  });

  it('shows what each run of an open routine really did, with its conversation', async () => {
    mocks.get.mockReset();
    mocks.get.mockImplementation((path) => Promise.resolve(
      path === '/missions/triggers/routine-3/runs' ? { data: { data: [
        { id: 'run-2', outcome: 'budget', created_at: 1_900_000_000, charged_credits: 30, conversation_id: 'conv-2' },
        { id: 'run-1', outcome: 'delivered', created_at: 1_899_900_000, charged_credits: 19.4, conversation_id: 'conv-1' },
      ] } }
        : path === '/missions/catalogue' ? { data: { agents: [] } } : list([]),
    ));
    const state = component('', '', { watch: false, agents: true });
    state.folders = [folder];

    await state.openRoutineForm({ id: 'routine-3', status: 'active', payload: { type: 'schedule', interval_seconds: 86400, label: 'Café', mission: { prompt: 'x' } } });
    await Promise.resolve();

    expect(state.routineRuns.map((run) => state.runOutcomeLabel(run))).toEqual(['Stopped at the cap', 'Delivered']);
    expect(state.runOutcomeClass(state.routineRuns[1])).toBe('badge-success');
    // A new routine has no history to load.
    await state.openRoutineForm();
    expect(state.routineRuns).toBe(null);
  });

  it('offers only the connectors the chosen Agent may use, and sends those kept', async () => {
    mocks.get.mockReset();
    mocks.post.mockReset();
    mocks.get.mockImplementation((path) => Promise.resolve(
      path === '/missions/catalogue' ? { data: { agents: [
        { id: 'agent-mail', name: 'Courrier', modes: ['bypass'], connectors: ['gmail', 'googlecalendar'] },
        { id: 'agent-video', name: 'Vidéo', modes: ['bypass'], connectors: [] },
      ] } }
        : path === '/missions/connectors' ? { data: { data: [
          { toolkit: 'gmail', label: 'Gmail', connected: true },
          { toolkit: 'googlecalendar', label: 'Googlecalendar', connected: false },
          { toolkit: 'slack', label: 'Slack', connected: true },
        ] } }
        : list([]),
    ));
    mocks.post.mockResolvedValue({ data: {} });
    const state = component('', '', { watch: false, agents: true });
    state.folders = [folder];

    await state.openRoutineForm();
    expect(state.routineFormTab).toBe('connectors');
    expect(state.connectorChoices().map((c) => c.toolkit)).toEqual(['gmail', 'googlecalendar']);
    expect(state.unconnectedConnectors().map((c) => c.toolkit)).toEqual(['googlecalendar']);

    state.routineForm.connectors = ['gmail']; // what the picker does
    expect(state.selectedConnectors().map((c) => c.toolkit)).toEqual(['gmail']);
    // Another Agent without connectors: nothing chosen is sent for it.
    state.routineForm.agent_id = 'agent-video';
    expect(state.selectedConnectors()).toEqual([]);
    state.routineForm.agent_id = 'agent-mail';
    state.routineForm.name = 'Tri';
    state.routineForm.task = 'Trie mes e-mails.';
    await state.saveRoutineForm();
    expect(mocks.post.mock.calls[0][1].connectors).toEqual(['gmail']);
  });

  it('adds a folder event only once a folder is chosen, and shows the API token once after saving', async () => {
    mocks.get.mockReset();
    mocks.post.mockReset();
    mocks.get.mockImplementation((path) => Promise.resolve(
      path === '/missions/catalogue' ? { data: { agents: [{ id: 'agent-alone', name: 'Rapports', modes: ['bypass'] }] } }
        : path === '/missions/connectors' ? { data: { data: [] } } : list([]),
    ));
    mocks.post.mockResolvedValue({ data: { id: 'routine-new', api_token: 'awr_secret' } });
    globalThis.modal = { open: vi.fn(), close: vi.fn() };
    const state = component('', '', { watch: false, agents: true });
    state.folders = [folder];

    await state.openRoutineForm();
    Object.assign(state.routineForm, { name: 'Relance', task: 'Prépare la relance.', every: 'none' });
    expect(state.routineFormValid()).toBe(false);

    const choice = (id) => state.triggerChoices().find((item) => item.id === id);
    const [added, api] = [choice('folder.document_added'), choice('api')];
    state.addTrigger(added);
    expect(state.routineForm.events).toEqual([]);
    state.routineForm.folder_id = folder.id;
    state.addTrigger(added);
    state.addTrigger(api);
    expect(state.routineForm.events).toEqual(['folder.document_added']);
    // Trou n°12: the folder's other events stay offered; the added one and the API are gone.
    expect(state.triggerChoices().map((item) => item.id)).toEqual(['sharepoint.document_ready', 'meeting.transcribed', 'presentation.approved', 'presentation.changes_requested', 'task.completed', 'folder.created']);
    expect(state.routineFormValid()).toBe(true);

    await state.saveRoutineForm();
    expect(mocks.post.mock.calls[0][1]).toMatchObject({ schedule: { every: 'none' }, events: ['folder.document_added'], api: true });
    expect(state.routineApiToken.token).toBe('awr_secret');
    expect(state.routineCurl()).toContain('Authorization: Bearer awr_secret');
    expect(globalThis.modal.open).toHaveBeenCalledWith('routine-token-modal');
    expect(state.routineRhythm({ payload: { schedule: { every: 'none' }, events: ['folder.document_added'], api: { token_hash: 'x' } } }))
      .toBe('Document added to the folder · API call');
  });

  it('opens a template in the form, ready to read and save', async () => {
    mocks.get.mockReset();
    mocks.get.mockImplementation((path) => Promise.resolve(
      path === '/missions/catalogue' ? { data: { agents: [
        { id: 'agent-other', name: 'Autre', automation: { enabled: true } },
        { id: 'agent-mail', name: 'Courrier', automation: { enabled: true }, connectors: ['gmail'] },
      ] } }
        : path === '/missions/connectors' ? { data: { data: [{ toolkit: 'gmail', label: 'Gmail', connected: true }] } } : list([]),
    ));
    const state = component('', '', { watch: false, agents: true });
    state.folders = [folder];
    const template = { id: 't1', name: 'Morning briefing', task: 'Résume ma matinée.', icon: 'sun', agent_id: 'agent-mail',
      schedule: { every: 'weekdays', time: '08:30' }, connectors: ['gmail'], notify_only_when: true };

    expect(state.templateScheduleLabel(template)).toBe('Weekdays at 08:30');
    await state.openRoutineForm(null, template);

    expect(state.routineForm).toMatchObject({ id: null, name: 'Morning briefing', task: 'Résume ma matinée.', agent_id: 'agent-mail',
      every: 'weekdays', time: '08:30', connectors: ['gmail'], notify_only_when: true });
    expect(state.selectedConnectors().map((c) => c.toolkit)).toEqual(['gmail']);
  });

  it('reopens a chat proposal in the form and sends it with the proposal', async () => {
    mocks.get.mockReset();
    mocks.post.mockReset();
    mocks.get.mockImplementation((path) => Promise.resolve(
      path === '/missions/schedules/prop-1' ? { data: { id: 'prop-1', status: 'active', label: 'Rapport du lundi', task: 'Rapport IA.',
        agent_id: 'agent-alone', every: 'week', first_run: '2030-01-07T09:00', credit_cap: 16.5 } }
        : path === '/missions/catalogue' ? { data: { agents: [{ id: 'agent-alone', name: 'Rapports', automation: { enabled: true } }] } }
          : path === '/missions/connectors' ? { data: { data: [] } } : list([]),
    ));
    mocks.post.mockResolvedValue({ data: { id: 'routine-1' } });
    const state = component('', '', { watch: false, agents: true });
    state.folders = [folder];

    await state.openProposal('prop-1');
    expect(state.routineForm).toMatchObject({ name: 'Rapport du lundi', task: 'Rapport IA.', agent_id: 'agent-alone', every: 'week',
      time: '09:00', weekday: 1, credit_cap: 16, proposal_id: 'prop-1' });
    await state.saveRoutineForm();
    expect(mocks.post.mock.calls[0][1]).toMatchObject({ proposal_id: 'prop-1', schedule: { every: 'week', time: '09:00', weekday: 1 } });
  });
});

describe('watch operational label', () => {
  // 24/09 : une veille qui livre malgré des sources perdues lisait « En erreur ».
  it('names a watch degraded by a partial run as Partial', async () => {
    const { watchOperationalLabel } = await import('../../resources/assets/js/app/watch-labels.js');

    expect(watchOperationalLabel({ status: 'active', operational_status: 'degraded', last_error: { code: 'partial_run' } })).toBe('Partial');
    expect(watchOperationalLabel({ status: 'active', operational_status: 'degraded', last_error: { code: 'provider_timeout' } })).toBe('Degraded');
    expect(watchOperationalLabel({ status: 'active', operational_status: 'error' })).toBe('Failing');
  });
});
