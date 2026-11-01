import { describe, expect, it, vi } from 'vitest';
import { canvasCallback } from './helpers/canva-callback.js';
const deferred = () => { let resolve; const promise = new Promise(r => { resolve = r; }); return { promise, resolve }; };
function context() {
    const env = {
        projectIdRef: { current: 'a' }, projectActionVersionRef: { current: 1 }, activeRunRef: { current: null },
        actionAccessRef: { current: { edit: true, trash: true, share: true, userTemplates: [], templates: [] } },
        flowInstanceRef: { current: { getNodes: () => [{ id: 'node' }] } },
        isTemplateEditable: () => true, toast: { error: vi.fn(), success: vi.fn() }, S: { confirmChanged: 'Contexte modifié' },
    };
    env.captureActionContext = () => ({ projectId: env.projectIdRef.current, version: env.projectActionVersionRef.current });
    env.actionContextValid = canvasCallback('actionContextValid', env);
    return env;
}
describe('actions Canva après confirmation', () => {
    it.each(['projet', 'droits', 'exécution', 'cible'])('abandonne si %s change pendant la confirmation', async (change) => {
        const env = context(); const decision = deferred();
        env.requestConfirmation = () => decision.promise;
        const confirm = canvasCallback('confirmAction', env);
        const pending = confirm({}, 'edit', { nodeId: 'node' });
        if (change === 'projet') env.projectIdRef.current = 'b';
        if (change === 'droits') env.actionAccessRef.current.edit = false;
        if (change === 'exécution') env.activeRunRef.current = {};
        if (change === 'cible') env.flowInstanceRef.current.getNodes = () => [];
        decision.resolve(true);
        expect(await pending).toBe(false);
        expect(env.toast.error).toHaveBeenCalledWith('Contexte modifié');
    });
    it('une révocation annulée ne fait aucune requête', async () => {
        const env = context(); Object.assign(env, {
            actionLocksRef: { current: new Set() }, readOnlyShareUrl: '/shared/test',
            confirmAction: async () => false, api: { delete: vi.fn() },
        });
        await canvasCallback('revokeReadOnlyShare', env)();
        expect(env.api.delete).not.toHaveBeenCalled();
    });
    it('un échec serveur de révocation ne modifie pas le partage et ne signale pas de succès', async () => {
        const env = context(); Object.assign(env, {
            actionLocksRef: { current: new Set() }, readOnlyShareUrl: '/shared/test',
            confirmAction: async () => true, api: { delete: vi.fn().mockRejectedValue(new Error('500')) },
            setShareState: vi.fn(), setProjectMetadata: vi.fn(), saveFlow: vi.fn(), VS_LOCALE: 'fr',
        });
        await canvasCallback('revokeReadOnlyShare', env)();
        expect(env.api.delete).toHaveBeenCalledOnce();
        expect(env.setProjectMetadata).not.toHaveBeenCalled();
        expect(env.saveFlow).not.toHaveBeenCalled();
        expect(env.toast.success).not.toHaveBeenCalled();
        expect(env.toast.error).toHaveBeenCalledWith('Impossible de révoquer le lien en lecture seule.');
        expect(env.actionLocksRef.current.size).toBe(0);
    });
});

it.each(['revokeReadOnlyShare', 'shareCurrentProjectReadOnly'])('%s reprend la version serveur pour la sauvegarde suivante', async (handler) => {
    const env = context(); Object.assign(env, {
        actionLocksRef: { current: new Set() }, readOnlyShareUrl: '/shared/test',
        confirmAction: async () => true, leaveCurrentProject: async () => true,
        api: { delete: vi.fn().mockResolvedValue({data:{id:'a',updated_at:42,metadata:{}}}), post:vi.fn().mockResolvedValue({data:{id:'a',updated_at:42,metadata:{}}}) },
        projectUpdatedAtRef:{current:41}, projectMetadataRef:{current:{}}, projectTitleRef:{current:'Recette'},
        normalizeProjectMetadata:x=>x, getFlowSnapshot:()=>({nodes:[],edges:[]}),
        setShareState:vi.fn(), setProjectMetadata:vi.fn(), rememberProject:vi.fn(), saveFlow:vi.fn(), copyReadOnlyShareLink:vi.fn(),
        imageModel:'image',videoModel:'video',ttsModel:'audio',defaultViewport:{},VS_LOCALE:'fr',
    });
    await canvasCallback(handler,env)();
    expect(env.projectUpdatedAtRef.current).toBe(42);
    expect(env.setProjectMetadata).toHaveBeenCalledOnce();
    expect(env.toast.error).not.toHaveBeenCalled();
});

function nodeActions(nodes) {
    const env=context(); let edges=[{source:'a',target:'out'}];
    const instance={getNodes:()=>nodes,getEdges:()=>edges,setNodes:vi.fn(n=>{nodes=n;}),setEdges:vi.fn(e=>{edges=e;})};
    Object.assign(env,{flowInstanceRef:{current:instance},getNodeRole:n=>n.data.role,VS_LOCALE:'fr',
        setSelectedNode:vi.fn(),setSelectedNodeIds:vi.fn(),refreshFlowMeta:vi.fn(),persistFlow:vi.fn(),
        confirmAction:vi.fn().mockResolvedValue(false),selectedNodeIds:nodes.map(n=>n.id),selectedNode:nodes[0]});
    env.actionContextValid=canvasCallback('actionContextValid',env);
    env.deleteNode=canvasCallback('deleteNode',env);
    return {env,instance,get nodes(){return nodes;}};
}
it('la suppression multiple protège uniquement la dernière sortie annulée et poursuit la sélection',async()=>{
    const x=nodeActions([{id:'a',data:{role:'prompt'}},{id:'out',data:{role:'finalOutput'}},{id:'b',data:{role:'prompt'}}]);
    await canvasCallback('deleteSelectedNodes',x.env)();
    expect(x.nodes.map(n=>n.id)).toEqual(['out']);expect(x.env.confirmAction).toHaveBeenCalledOnce();
    expect(x.instance.getEdges()).toEqual([]);
});
it('une suppression multiple attend chaque décision et s’arrête au changement de projet',async()=>{
    const env=context(),decision=deferred();Object.assign(env,{selectedNodeIds:['a','b'],selectedNode:{id:'a'},deleteNode:vi.fn().mockReturnValue(decision.promise)});
    const pending=canvasCallback('deleteSelectedNodes',env)();expect(env.deleteNode).toHaveBeenCalledTimes(1);
    env.projectIdRef.current='b';decision.resolve();await pending;expect(env.deleteNode).toHaveBeenCalledTimes(1);
});
it('supprimer la dernière sortie relit les nœuds ajoutés pendant la confirmation',async()=>{
    const x=nodeActions([{id:'out',data:{role:'finalOutput'}}]),decision=deferred();
    x.env.confirmAction=()=>decision.promise;const pending=canvasCallback('deleteNode',x.env)('out');
    x.instance.setNodes([...x.nodes,{id:'new',data:{role:'prompt'}}]);decision.resolve(true);await pending;
    expect(x.nodes.map(n=>n.id)).toEqual(['new']);
});
it('un échec de sauvegarde demande explicitement la décision avant de quitter',async()=>{
    const env=context(),decision=deferred();Object.assign(env,{saveCurrentProjectNow:vi.fn().mockResolvedValue(false),confirmAction:vi.fn().mockReturnValue(decision.promise)});
    const pending=canvasCallback('leaveCurrentProject',env)();await Promise.resolve();expect(env.confirmAction).toHaveBeenCalledOnce();
    decision.resolve(false);expect(await pending).toBe(false);
});
it('la première sauvegarde peut attribuer un identifiant sans bloquer la navigation',async()=>{
    const env=context();env.projectIdRef.current=null;Object.assign(env,{saveCurrentProjectNow:async()=>{env.projectIdRef.current='created';return true;},confirmAction:vi.fn()});
    expect(await canvasCallback('leaveCurrentProject',env)()).toBe(true);expect(env.confirmAction).not.toHaveBeenCalled();
});

it.each([false,true])('le remplacement par modèle respecte la décision %s et sauvegarde les réglages',async accepted=>{
    const env=context(),template={id:'t',title:'Flux synthétique'};
    const flow={nodes:[{id:'image',data:{role:'imageGeneration'}}],edges:[],models:{image:'raster',video:'video'},viewport:{zoom:1}};
    const instance={setNodes:vi.fn(),setEdges:vi.fn(),getNodes:()=>[{id:'old'}]};
    Object.assign(env,{templates:[template],flowInstanceRef:{current:instance},capabilities:{},templateHasAvailableRoles:()=>true,
        getFlowSnapshot:()=>({nodes:[{id:'old'}],edges:[]}),hasMeaningfulFlow:()=>true,confirmAction:async()=>accepted,
        materializeTemplate:()=>flow,setSelectedNodeIds:vi.fn(),setSelectedNode:vi.fn(),setProjectTitle:vi.fn(),
        setImageModel:vi.fn(),setVideoModel:vi.fn(),setTtsModel:vi.fn(),refreshFlowMeta:vi.fn(),saveFlow:vi.fn(),
        createOnNextPersistRef:{current:false},scheduleServerSave:vi.fn(),setSaveState:vi.fn(),defaultViewport:{},VS_LOCALE:'fr',DEFAULT_PROJECT_TITLE:'Canva'});
    env.actionAccessRef.current.templates=[template];
    const result=await canvasCallback('applyTemplate',env)('t');
    if(!accepted){expect(instance.setNodes).not.toHaveBeenCalled();expect(env.scheduleServerSave).not.toHaveBeenCalled();return;}
    expect(result).toBe(true);expect(instance.setNodes).toHaveBeenCalledWith(flow.nodes);expect(env.setImageModel).toHaveBeenCalledWith('raster');
    expect(env.saveFlow).toHaveBeenCalledWith(flow.nodes,flow.edges,expect.objectContaining({models:flow.models,projectId:'a'}));
    expect(env.scheduleServerSave).toHaveBeenCalledOnce();
});
