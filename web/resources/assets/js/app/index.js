`use strict`;

import Alpine from 'alpinejs';
import Tooltip from '@ryangjchandler/alpine-tooltip';
import { initState } from './state.js';
const alpineComponentLoaders = [
    {
        names: ['lc', 'list', 'masonry'],
        load: () => import('./list.js').then(({ listView }) => listView()),
    },
    {
        names: ['billing', 'plans'],
        load: () => import('./billing.js').then(({ billingView }) => billingView()),
    },
    {
        names: ['account'],
        load: () => import('./account.js').then(({ accountView }) => accountView()),
    },
    {
        names: ['workspace'],
        load: () => import('./workspace.js').then(({ workspace }) => workspace()),
    },
    {
        names: ['cardForm', 'checkout'],
        load: () => import('./checkout.js').then(({ checkoutView }) => checkoutView()),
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
