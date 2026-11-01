import { updateRunProgress, countRunProgress } from '../../resources/assets/js/app/visual-studio/run-progress.js';
import { describe, expect, it } from 'vitest';
import { createAdapterCostEstimate, findCycleNodeIds, hasPathBetween } from '../../resources/assets/js/app/visual-studio/graph.js';

/**
 * Exécution des flux Canva, ce qui se vérifie sans navigateur : les boucles
 * sont détectées, et l'estimation suit les réglages du nœud.
 */
describe('un flux ne revient jamais sur lui-même', () => {
    const node = (id, role) => ({ id, type: 'mediaNode', data: { role } });
    const nodes = [node('a', 'imageEdit'), node('b', 'removeBackground'), node('c', 'imageEdit')];
    const edges = [{ id: 'e1', source: 'a', target: 'b' }, { id: 'e2', source: 'b', target: 'c' }];

    it('sait si une connexion fermerait la boucle', () => {
        expect(hasPathBetween('a', 'c', edges)).toBe(true); // c → a fermerait la boucle
        expect(hasPathBetween('c', 'a', edges)).toBe(false); // a → c est un simple raccourci
    });

    it('nomme les nœuds pris dans une boucle déjà enregistrée', () => {
        const looped = [...edges, { id: 'e3', source: 'c', target: 'a' }];
        expect(findCycleNodeIds(nodes, looped).sort()).toEqual(['a', 'b', 'c']);
        expect(findCycleNodeIds(nodes, edges)).toEqual([]);
    });
});

describe('l’estimation suit les réglages du nœud', () => {
    const adapter = { model: { granted: true, name: 'Seedance', estimation: 15, multiplier: 5, unit: 'seconds', estimations: { '4k': 60 } } };

    it('prend le palier de résolution et la durée', () => {
        expect(createAdapterCostEstimate(adapter, 'video').cost).toBe(15);
        expect(createAdapterCostEstimate(adapter, 'video', { duration: '10' }).cost).toBe(30);
        expect(createAdapterCostEstimate(adapter, 'video', { resolution: '4K', duration: 10 }).cost).toBe(120);
        expect(createAdapterCostEstimate(adapter, 'video', { resolution: '' }).cost).toBe(15);
    });
});


describe('le suivi global reste propre à chaque lancement', () => {
    it('actualise les résultats parallèles sans perdre ceux déjà reçus', () => {
        let state = { sessionId: 'current', wave: 1, statuses: { a: 'running', b: 'running', c: 'queued' } };
        state = updateRunProgress(state, 'current', { nodeId: 'a', status: 'completed' });
        state = updateRunProgress(state, 'current', { nodeId: 'b', status: 'failed' });
        expect(countRunProgress(state.statuses)).toEqual({ completed: 1, running: 0, failed: 1, queued: 1 });
        state = updateRunProgress(state, 'current', { wave: 2 });
        expect(state.wave).toBe(2);
        expect(state.statuses.c).toBe('queued');
    });

    it('ignore un résultat tardif du lancement annulé précédent', () => {
        const state = { sessionId: 'new', statuses: { a: 'running' } };
        expect(updateRunProgress(state, 'old', { nodeId: 'a', status: 'completed' })).toBe(state);
        expect(updateRunProgress(null, 'old', { wave: 2 })).toBeNull();
    });
});

it('ne réduit pas le prix d’un modèle à durée fixe avec un ancien réglage incompatible',()=>{
    const model={granted:true,unit:'seconds',multiplier:5,estimation:440,config:{params:[{key:'aspect_ratio'}]}};
    expect(createAdapterCostEstimate({model},'video',{duration:'3'}).cost).toBe(440);
});


it('l’en-tête conserve les paramètres du nœud pour estimer sa durée réelle', async () => {
    const { canvasFunction } = await import('./helpers/canva-callback.js');
    const snapshot = canvasFunction('createMiniMapNodeData', {getNodeRole:n=>n.data.role});
    const estimate = canvasFunction('createExecutableCostEstimate', {
        getNodeRole:n=>n.data.role, IMAGE_PRODUCER_ROLES:[], AUDIO_ROLES:[],
        pickAdapterByKey:(_list,adapter)=>adapter, createAdapterCostEstimate,
    });
    const adapter = {model:{granted:true,unit:'seconds',multiplier:8,estimation:739.2,config:{params:[{key:'duration'}]}}};
    const node = {data:{role:'videoGeneration',params:{duration:'5'}}};
    expect(estimate({data:snapshot(node)},null,adapter,null).cost).toBeCloseTo(462);
    expect(snapshot(node).params).not.toBe(node.data.params);
});
