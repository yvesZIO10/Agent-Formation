/*
 * Chargement paresseux du dictionnaire.
 *
 * Le dictionnaire V5 (`app:locale:build`, balise <script> dans base.twig) n'est
 * produit que si le catalogue .po porte des références .js, ce qui suppose
 * `app:locale:extract` — commande qui perd des traductions. En
 * attendant, les chaînes JS viennent des JSON de `npm run assets:locales`
 * (resources/assets/locales/generated), chargés à la demande et fusionnés dans
 * `window.locale.messages`. Le moteur V5 ci-dessous lit les deux formes.
 */
const catalogUrls = import.meta.glob('../../locales/generated/*.json', {
    eager: true,
    import: 'default',
    query: '?url',
});

let activeLocale = null;
const loadedScopes = new Set();
const inflightScopes = new Map();

export function isLocaleScopeLoaded(locale = globalThis.document?.documentElement.lang || 'en-US', scope = 'app') {
    if (activeLocale !== locale || !window.locale?.messages) {
        return false;
    }
    return loadedScopes.has('app') || loadedScopes.has(scope);
}

export async function loadLocaleCatalog(locale = globalThis.document?.documentElement.lang || 'en-US', scope = 'app') {
    if (activeLocale !== locale) {
        loadedScopes.clear();
        inflightScopes.clear();
    }

    if (isLocaleScopeLoaded(locale, scope)) {
        return window.locale.messages;
    }

    const inflightKey = `${locale}:${scope}`;
    if (inflightScopes.has(inflightKey)) {
        return inflightScopes.get(inflightKey);
    }

    const wantedSuffix = scope === 'public' ? `/${locale}.public.json` : `/${locale}.json`;
    const entry = Object.entries(catalogUrls).find(([path]) => path.endsWith(wantedSuffix))
        || Object.entries(catalogUrls).find(([path]) => path.endsWith(`/${locale}.json`));

    if (!entry) {
        window.locale = { ...(window.locale || {}), code: locale, messages: window.locale?.messages || {} };
        activeLocale = locale;
        loadedScopes.add(scope);
        return window.locale.messages;
    }

    const promise = fetch(entry[1], { credentials: 'same-origin', cache: 'force-cache' })
        .then((response) => (response.ok ? response.json() : {}))
        .catch(() => ({}))
        .then((messages) => {
            window.locale = {
                ...(window.locale || {}),
                code: locale,
                messages: { ...(window.locale?.messages || {}), ...messages },
            };
            activeLocale = locale;
            loadedScopes.add(scope);
            if (scope === 'app') {
                loadedScopes.add('public');
            }
            return window.locale.messages;
        })
        .finally(() => {
            inflightScopes.delete(inflightKey);
        });

    inflightScopes.set(inflightKey, promise);
    return promise;
}
