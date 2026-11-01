import { imageOutputCount } from '../image-outputs.js';
'use strict';

/**
 * Le graphe du Canva, sans navigateur : chemins, boucles, coût d'un nœud.
 * Fonctions pures, testées telles quelles ; le composant React les importe.
 */

/** Un chemin mène-t-il déjà de `from` à `to` ? Sert à refuser les boucles. */
export function hasPathBetween(from, to, edges = []) {
    const next = new Map();
    for (const edge of edges || []) {
        if (!next.has(edge.source)) {
            next.set(edge.source, []);
        }
        next.get(edge.source).push(edge.target);
    }

    const seen = new Set();
    const stack = [from];
    while (stack.length) {
        const id = stack.pop();
        if (id === to) {
            return true;
        }
        if (seen.has(id)) {
            continue;
        }
        seen.add(id);
        stack.push(...(next.get(id) || []));
    }

    return false;
}

/** Les nœuds pris dans une boucle, s'il y en a. */
export function findCycleNodeIds(nodes = [], edges = []) {
    const ids = new Set(nodes.map((node) => node.id));
    const next = new Map();
    for (const edge of edges || []) {
        if (ids.has(edge.source) && ids.has(edge.target)) {
            if (!next.has(edge.source)) {
                next.set(edge.source, []);
            }
            next.get(edge.source).push(edge.target);
        }
    }

    const state = new Map();
    const inCycle = new Set();
    const visit = (id, path) => {
        state.set(id, 'open');
        path.push(id);
        for (const target of next.get(id) || []) {
            if (state.get(target) === 'open') {
                path.slice(path.indexOf(target)).forEach((member) => inCycle.add(member));
            } else if (!state.has(target)) {
                visit(target, path);
            }
        }
        path.pop();
        state.set(id, 'done');
    };
    for (const id of ids) {
        if (!state.has(id)) {
            visit(id, []);
        }
    }

    return [...inCycle];
}


/**
 * Le coût d'un nœud selon ses réglages : le palier de résolution vient du
 * serveur (`estimations`), la durée multiplie les modèles facturés à la
 * seconde. Sans réglage connu, l'estimation de base du modèle.
 */
export function createAdapterCostEstimate(adapter, kind, params = {}) {
    const model = adapter?.model || null;
    const tier = String(params?.resolution || params?.size || params?.image_size || params?.quality || '').toLowerCase();
    const tiered = tier ? model?.estimations?.[tier] : undefined;
    let cost = Number(tiered ?? model?.estimation ?? 0);

    const declaredParams = model?.config?.params;
    const acceptsDuration = !Array.isArray(declaredParams) || declaredParams.some((param) => param.key === 'duration');
    const duration = acceptsDuration ? Number(params?.duration) : NaN;
    const baseDuration = Number(model?.multiplier);
    if (model?.unit === 'seconds' && Number.isFinite(duration) && duration > 0 && Number.isFinite(baseDuration) && baseDuration > 0) {
        cost = cost * duration / baseDuration;
    }

    if (kind === 'image') cost *= imageOutputCount(model?.config, params);

    return {
        available: Boolean(model?.granted),
        cost: Number.isFinite(cost) ? cost : 0,
        kind,
        modelName: model?.name || model?.key || null,
    };
}
