`use strict`;

import Alpine from 'alpinejs';
import mask from '@alpinejs/mask';
import sort from '@alpinejs/sort';
import Tooltip from '@ryangjchandler/alpine-tooltip';
import { navSectionView } from '../base/nav-section.js';
import { loadLocaleCatalog } from '../base/translate.js';
import {
    collectAlpineUsage,
    componentNamesRequiredBeforeStart,
    createComponentLoader,
    selectAlpineIslandRoots,
} from '../base/alpine-islands.js';

navSectionView();

const componentLoaders = [
    { names: ['agentAdministration'], load: () => import('./agent-administration.js').then(({ agentAdministrationView }) => agentAdministrationView()) },
    { names: ['agentDefinitions', 'agentDefinition'], load: () => import('./agents.js').then(({ agentsView }) => agentsView()) },
    { names: ['routineTemplates'], load: () => import('./routine-templates.js').then(({ routineTemplatesView }) => routineTemplatesView()) },
    { names: ['composioToolkits'], load: () => import('./composio-toolkits.js').then(({ composioToolkitsView }) => composioToolkitsView()) },
    { names: ['agentResources', 'agentResource'], load: () => import('./agent-resources.js').then(({ agentResourcesView }) => agentResourcesView()) },
    { names: ['source'], load: () => import('../app/source.js').then(({ source }) => source()) },
    { names: ['missionAdministration'], load: () => import('./missions.js').then(({ missionAdministrationView }) => missionAdministrationView()) },
    { names: ['lc', 'list'], load: () => import('./list.js').then(({ listView }) => listView()) },
    { names: ['dashboard', 'stats'], load: () => import('./dashboard.js').then(({ dashboardView }) => dashboardView()) },
    { names: ['analytics'], load: () => import('./analytics.js').then(({ analyticsView }) => analyticsView()) },
    { names: ['preset'], load: () => import('./preset.js').then(({ presetView }) => presetView()) },
    { names: ['user'], load: () => import('./user.js').then(({ userView }) => userView()) },
    { names: ['workspace'], load: () => import('./workspace.js').then(({ workspaceView }) => workspaceView()) },
    { names: ['category'], load: () => import('./category.js').then(({ categoryView }) => categoryView()) },
    { names: ['plan'], load: () => import('./plan.js').then(({ planView }) => planView()) },
    { names: ['plugins'], load: () => import('./plugins.js').then(({ pluginsView }) => pluginsView()) },
    { names: ['plugin'], load: () => import('./plugin.js').then(({ pluginView }) => pluginView()) },
    { names: ['subscription'], load: () => import('./subscription.js').then(({ subscriptionView }) => subscriptionView()) },
    { names: ['plansnapshot'], load: () => import('./plan-snapshot.js').then(({ planSnapshowView }) => planSnapshowView()) },
    { names: ['settings', 'models', 'llm', 'colorSchemes'], load: () => import('./settings.js').then(({ settingsView }) => settingsView()) },
    { names: ['update'], load: () => import('./update.js').then(({ updateView }) => updateView()) },
    { names: ['assistant'], load: () => import('./assistant.js').then(({ assistantView }) => assistantView()) },
    { names: ['voice'], load: () => import('./voice.js').then(({ voiceView }) => voiceView()) },
    { names: ['payout'], load: () => import('./payout.js').then(({ payoutView }) => payoutView()) },
    { names: ['coupon'], load: () => import('./coupon.js').then(({ couponView }) => couponView()) },
    { names: ['order'], load: () => import('./order.js').then(({ orderView }) => orderView()) },
    { names: ['generationFeedback'], load: () => import('./generation-feedback.js').then(({ generationFeedbackView }) => generationFeedbackView()) },
    { names: ['languages'], load: () => import('./languages.js').then(({ languagesView }) => languagesView()) },
    { names: ['seeds', 'seed'], load: () => import('./seeds.js').then(({ seedsView }) => seedsView()) },
    { names: ['connector'], load: () => import('./connectors.js').then(({ connectorsView }) => connectorsView()) },
];

const loadComponents = createComponentLoader(componentLoaders);

function prepareIslands(active) {
    const registered = new Set(componentLoaders.flatMap(({ names }) => names));
    const roots = selectAlpineIslandRoots(active.roots, registered);

    roots.forEach((root) => {
        root.setAttribute('x-ignore', '');
        root.dataset.alpineIsland = 'pending';
        root.setAttribute('aria-busy', 'true');
    });

    return roots;
}

async function bootstrap() {
    await (window.avataworkBaseReady || Promise.resolve());
    const active = collectAlpineUsage();
    const islands = prepareIslands(active);
    const blocking = componentNamesRequiredBeforeStart(active);

    // Source strings are English: the catalogue must be there before any
    // component module builds its labels, and before the first render.
    await loadLocaleCatalog();
    await loadComponents(blocking);
    Alpine.plugin(mask);
    Alpine.plugin(sort);
    Alpine.plugin(Tooltip.defaultProps({ arrow: false }));
    Alpine.start();
    window.Alpine = Alpine;

    await Promise.all([loadLocaleCatalog(), loadComponents(active.names)]);
    islands.forEach((root) => {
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

bootstrap().catch((error) => {
    console.error('Unable to bootstrap admin scripts.', error);
});
