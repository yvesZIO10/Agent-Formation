'use strict';

export function getAlpineComponentName(expression) {
    const value = String(expression || '').trim();

    if (!value || value.startsWith('{') || value.startsWith('[')) {
        return null;
    }

    return value.match(/^([A-Za-z_$][\w$]*)\b/)?.[1] || null;
}

export function collectAlpineUsage(root = document) {
    const names = new Set();
    const templateNames = new Set();
    const roots = [];

    root.querySelectorAll('[x-data]').forEach((element) => {
        const name = getAlpineComponentName(element.getAttribute('x-data'));
        if (!name) {
            return;
        }

        names.add(name);
        roots.push({ element, name });
    });

    walkTemplateContents(root, (content) => {
        content.querySelectorAll?.('[x-data]').forEach((element) => {
            const name = getAlpineComponentName(element.getAttribute('x-data'));
            if (!name) {
                return;
            }

            names.add(name);
            templateNames.add(name);
        });
    });

    return { names, roots, templateNames };
}

export function selectAlpineIslandRoots(usageRoots, componentNames, body = document.body) {
    const candidates = usageRoots.filter(({ element, name }) => (
        element !== body && componentNames.has(name)
    ));
    const candidateElements = new Set(candidates.map(({ element }) => element));

    return candidates.filter(({ element }) => {
        let parent = element.parentElement;
        while (parent) {
            if (candidateElements.has(parent)) {
                return false;
            }
            parent = parent.parentElement;
        }
        return true;
    }).map(({ element }) => element);
}

export function componentNamesRequiredBeforeStart(usage, body = document.body) {
    const names = new Set(usage.templateNames);

    usage.roots
        .filter(({ element }) => element === body)
        .forEach(({ name }) => names.add(name));

    return names;
}

export function createComponentLoader(loaders) {
    const promises = new Map();

    return function loadComponents(names) {
        return Promise.all(loaders
            .filter(({ names: registered }) => registered.some((name) => names.has(name)))
            .map((loader) => {
                if (!promises.has(loader)) {
                    promises.set(loader, Promise.resolve().then(() => loader.load()));
                }

                return promises.get(loader);
            }));
    };
}

function walkTemplateContents(root, callback) {
    root.querySelectorAll?.('template').forEach((template) => {
        callback(template.content);
        walkTemplateContents(template.content, callback);
    });
}
