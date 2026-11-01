`use strict`;

import Alpine from 'alpinejs';
import Tooltip from '@ryangjchandler/alpine-tooltip';
import { initState } from './state.js';
import { initItemState } from './item-state.js';
import { initStudioHandoff } from './studio-handoff.js';
import { initInsights } from './insights.js';
import mask from '@alpinejs/mask';
import sort from '@alpinejs/sort';
import api from './api.js';
import { navSectionView } from '../base/nav-section.js';
import { registerAnchored } from '../base/anchored.js';
import { initPerformanceMonitoring } from './performance.js';
import { __, loadLocaleCatalog } from '../base/translate.js';
import { missionPrivacyReviews } from './mission-privacy-reviews.js';
import { workspaceKnowledgeCard, workspaceKnowledgePresentation } from './workspace-knowledge.js';
import { agentAccess, adminAccessLog } from './agent-access.js';
import { montageFrom, montagePick } from './montage.js';
import { sharePointSources, sharePointSourcePicker } from './sharepoint-sources.js';
import {
    collectAlpineUsage,
    componentNamesRequiredBeforeStart,
    createComponentLoader,
    selectAlpineIslandRoots,
} from '../base/alpine-islands.js';

window.api = api;

// Templates across PromptKit, the Writer library and the preset cards link to
// the Writer through this helper, and Alpine components load as islands — so it
// belongs to the always-loaded entry, not to any one of those bundles.
window.writerUrl = function writerUrl(path = '/app/writer') {
    const target = new URL(path, window.location.origin);

    return target.pathname + target.search;
};

window.missionPrivacyReviews = missionPrivacyReviews;
window.workspaceKnowledgeCard = workspaceKnowledgeCard;
window.adminAccessLog = adminAccessLog;
window.montageFrom = montageFrom;
window.workspaceKnowledgePresentation = workspaceKnowledgePresentation;
window.sharePointSources = sharePointSources;
window.sharePointSourcePicker = sharePointSourcePicker;

initPerformanceMonitoring();

initState();
initItemState();
initStudioHandoff();
initInsights();
navSectionView();

// The canvas store is read by chat as well as by the canvas pane, so both
// loaders share one registration: a second canvasView() would reset the store.
let canvasLoad = null;
const loadCanvas = () => canvasLoad ??= import('./canvas.js').then(({ canvasView }) => canvasView());

const alpineComponentLoaders = [
    {
        names: ['recents'],
        load: () => import('./recents.js').then(({ recentsView }) => recentsView()),
    },
    {
        names: ['itemHead'],
        load: () => import('./item-head.js').then(({ itemHeadView }) => itemHeadView()),
    },
    {
        names: ['notificationBell'],
        load: () => import('./notification-bell.js').then(({ notificationBellView }) => notificationBellView()),
    },
    {
        names: ['canvas', 'artifactCard', 'canvasCommentBox'],
        load: loadCanvas,
    },
    {
        names: ['mediaCard'],
        load: () => import('./media-card.js').then(({ mediaCardView }) => mediaCardView()),
    },
    {
        names: ['presetWizard'],
        load: () => import('./preset-wizard.js').then(({ presetWizard }) => presetWizard()),
    },
    {
        names: ['questions'],
        load: () => import('./questions.js').then(({ questions }) => questions()),
    },
    {
        names: ['connectorApproval'],
        load: () => import('./connector-approval.js').then(({ connectorApproval }) => connectorApproval()),
    },
    {
        names: ['connectorList', 'connectorRelated', 'connectorForm', 'connectorView'],
        load: () => import('./connectors.js').then(({ connectorsView }) => connectorsView()),
    },
    {
        names: ['shortcutsSettings'],
        load: () => import('./shortcuts-settings.js').then(({ shortcutsSettings }) => shortcutsSettings()),
    },
    {
        names: ['voicePicker'],
        load: () => import('./voice-picker.js').then(({ voicePicker }) => voicePicker()),
    },
    { names: ['missions'], load: () => import('./missions.js').then(({ missionsView }) => missionsView()) },
    { names: ['timelineEditor'], load: () => import('./timeline-editor.js').then(({ timelineEditorView }) => timelineEditorView()) },
    { names: ['agentThread', 'agentCall', 'agentSchedule'], load: () => import('./agent-thread.js').then(({ agentThread }) => agentThread()) },
    { names: ['agentDelegations'], load: () => import('./agent-delegations.js').then(({ agentDelegations }) => agentDelegations()) },
    {
        names: ['dashboard', 'quickAccess'],
        load: () => import('./dashboard.js').then(({ dashboardView }) => dashboardView()),
    },
    {
        names: ['lc', 'list', 'masonry'],
        load: () => import('./list.js').then(({ listView }) => listView()),
    },
    {
        names: ['writerPresetLibrary'],
        load: () => import('./preset-library.js').then(({ writerPresetLibraryView }) => writerPresetLibraryView()),
    },
    {
        names: ['imagine'],
        load: () => import('./imagine.js').then(({ imagineView }) => imagineView()),
    },
    {
        names: ['transcriber'],
        load: () => import('./transcriber.js').then(({ transcriberView }) => transcriberView()),
    },
    {
        names: ['billing', 'plans', 'packs', 'customCredits', 'usageCredits'],
        load: () => import('./billing.js').then(({ billingView }) => billingView()),
    },
    {
        names: ['account'],
        load: () => import('./account.js').then(({ accountView }) => accountView()),
    },
    {
        names: ['voiceover', 'clone', 'voice'],
        load: () => import('./voiceover.js').then(({ voiceover }) => voiceover()),
    },
    {
        names: ['audience'],
        load: () => import('./audience.js').then(({ audienceView }) => audienceView()),
    },
    {
        names: ['memoryEditor'],
        load: () => import('./memories.js').then(({ memoriesView }) => memoriesView()),
    },
    {
        names: ['brainstormWidget'],
        load: () => import('./brainstorm.js').then(({ brainstormView }) => brainstormView()),
    },
    {
        names: ['workspace'],
        load: () => import('./workspace.js').then(({ workspace }) => workspace()),
    },
    {
        names: ['composioCatalogue'],
        load: () => import('./composio-catalogue.js').then(({ composioCatalogueView }) => composioCatalogueView()),
    },
    {
        names: ['cardForm', 'stripe', 'checkout'],
        load: () => import('./checkout.js').then(({ checkoutView }) => checkoutView()),
    },
    {
        names: ['chat'],
        load: () => Promise.all([
            loadCanvas(),
            import('./chat.js').then(({ chat }) => chat()),
        ]),
    },
    {
        names: ['voiceIsolator'],
        load: () => import('./voice-isolator.js').then(({ voiceIsolator }) => voiceIsolator()),
    },
    {
        names: ['classifier'],
        load: () => import('./classifier.js').then(({ classifier }) => classifier()),
    },
    {
        names: ['affiliates'],
        load: () => import('./affiliates.js').then(({ affiliatesView }) => affiliatesView()),
    },
    {
        names: ['composer'],
        load: () => import('./composer.js').then(({ composerView }) => composerView()),
    },
    {
        names: ['video'],
        load: () => import('./video.js').then(({ videoView }) => videoView()),
    },
    {
        names: ['processes'],
        load: () => import('./processes.jsx').then(({ processesView }) => processesView()),
    },
    {
        names: ['visualStudio'],
        load: () => import('./visual-studio.jsx').then(({ visualStudioView }) => visualStudioView()),
    },
    {
        names: ['models'],
        load: () => import('./models.js').then(({ modelsView }) => modelsView()),
    },
    {
        names: ['assistant', 'assistants'],
        load: () => import('./assistant.js').then(({ assistantView }) => assistantView()),
    },
    {
        names: ['source'],
        load: () => import('./source.js').then(({ source }) => source()),
    },
    {
        names: ['supercharged'],
        load: () => import('./supercharged.js').then(({ superchargedView }) => superchargedView()),
    },
    {
        names: ['promptkitTemplates', 'promptkitTemplate'],
        load: () => import('./promptkit.js').then(({ promptKitView }) => promptKitView()),
    },
    {
        names: ['promptkitTemplateCreate'],
        load: () => import('./promptkit-template-create.js').then(({ promptKitTemplateCreateView }) => promptKitTemplateCreateView()),
    },
    {
        names: ['editorView'],
        load: () => import('./editor.js').then(({ editorView }) => editorView()),
    },
    {
        names: ['workFolders', 'workFolderDetail', 'myTasks', 'alertStop', 'folderTracking', 'folderProcesses', 'teamMembers'],
        load: () => import('./work-folder.js').then(({ workFolderView }) => workFolderView()),
    },
    {
        names: ['montageDrafts'],
        load: () => import('./montage-drafts.js').then(({ montageDraftsView }) => montageDraftsView()),
    },
    {
        names: ['consumptionReport'],
        load: () => import('./consumption.js').then(({ consumptionView }) => consumptionView()),
    },
    {
        names: ['watchApp'],
        load: () => import('./veille.js').then(({ watchView }) => watchView()),
    },
    {
        names: ['resourceAccessPanel'],
        load: () => import('./access.js').then(({ accessView }) => accessView()),
    },
    {
        names: ['clientPresentationView'],
        load: () => import('./client-presentation.js').then(({ clientPresentationView }) => clientPresentationView()),
    },
    {
        names: ['coachApp'],
        load: () => import('./coach.js').then(({ coachView }) => coachView()),
    },
];

const loadAlpineComponents = createComponentLoader(alpineComponentLoaders);

function prepareAlpineIslands() {
    const usage = collectAlpineUsage();
    const lazyNames = new Set(alpineComponentLoaders.flatMap(({ names }) => names));
    const roots = selectAlpineIslandRoots(usage.roots, lazyNames);

    roots.forEach((root) => {
        root.setAttribute('x-ignore', '');
        root.dataset.alpineIsland = 'pending';
        root.setAttribute('aria-busy', 'true');
    });

    const blockingNames = componentNamesRequiredBeforeStart(usage);

    return { names: usage.names, blockingNames, roots };
}

function hydrateAlpineIslands(roots) {
    roots.forEach((root) => {
        Alpine.mutateDom(() => {
            root.removeAttribute('x-ignore');
            delete root._x_ignore;
            delete root._x_ignoreSelf;
            root.dataset.alpineIsland = 'ready';
            root.removeAttribute('aria-busy');
            Alpine.initTree(root);
        });
    });
}

async function bootstrap() {
    await (window.avataworkBaseReady || Promise.resolve());
    const islands = prepareAlpineIslands();
    // Source strings are English: the catalogue must be there before any
    // component module builds its labels, and before the first render.
    await loadLocaleCatalog();
    await loadAlpineComponents(islands.blockingNames);

    // Popovers inside a clipping panel position themselves against the
    // viewport instead of being cut at its edge.
    registerAnchored(Alpine);

    Alpine.plugin(mask);
    Alpine.plugin(sort);
    Alpine.plugin(Tooltip.defaultProps({ arrow: false }));
    // Text stored in English (run errors, failure reasons) is translated where it is shown: x-text="$__(value)".
    Alpine.magic('__', () => (value) => __(value || ''));
    // Le fil d'agent courant, lu par le panneau « Activité » du chat.
    Alpine.store('agentThreads', { threads: {} });
    // Positions and who sees which Agent, read by the workspace page (trou n°3).
    Alpine.store('agentAccess', agentAccess());
    montagePick();
    Alpine.start();
    window.Alpine = Alpine;

    await Promise.all([
        loadLocaleCatalog(),
        loadAlpineComponents(islands.names),
    ]);
    hydrateAlpineIslands(islands.roots);
}

bootstrap().catch((error) => {
    console.error('Unable to bootstrap app scripts.', error);
});
