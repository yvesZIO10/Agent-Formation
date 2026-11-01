import { describe, it, expect, vi } from 'vitest';
import { canvasCallback, canvasFunction } from './helpers/canva-callback.js';
import { updateRunProgress } from '../../resources/assets/js/app/visual-studio/run-progress.js';
const deferred=()=>{let resolve;const promise=new Promise(r=>{resolve=r;});return {promise,resolve};};
const tick=async()=>{for(let i=0;i<12;i++)await Promise.resolve();};
const node=(id,role='imageGeneration')=>({id,data:{role,status:'idle'}});
function execution() {
    let nodes=[node('a'),node('b'),node('c','videoGeneration')];
    const edges=[{source:'a',target:'c'},{source:'b',target:'c'}];
    const session={id:'old',controller:new AbortController()};
    let progress=null;
    const env={canEditActiveProject:true,activeRunRef:{current:session},VS_LOCALE:'fr',validationModelContext:{},
        getFlowSnapshot:()=>({nodes,edges}),validateFlow:()=>({isValid:true,issues:[]}),refreshFlowMeta:vi.fn(),
        getExecutableNodes:n=>n,createRunSession:()=>session,finishRunSession:vi.fn(),
        updateFlowNodes:fn=>{nodes=fn(nodes);},setFlowProgress:p=>{progress=typeof p==='function'?p(progress):p;},
        buildExecutionWaves:canvasFunction('buildExecutionWaves'), updateRunProgress,
        getNodeRole:n=>n.data.role,IMAGE_PRODUCER_ROLES:['imageGeneration'],AUDIO_ROLES:[],
        toast:{error:vi.fn()},addRunLog:vi.fn(),createValidationIssueLogItem:x=>x,
        runImage:vi.fn().mockResolvedValue({id:'image'}),runVideo:vi.fn().mockResolvedValue({id:'video'}),
        isRunSessionCancelled:s=>s.cancelled||s.controller.signal.aborted,
        isAbortError:e=>e.name==='AbortError',throwIfRunCancelled:s=>{if(s.cancelled)throw new DOMException('Annulé','AbortError');},
        wait:vi.fn().mockResolvedValue(),
    };
    const run=canvasCallback('runFlow',env);
    env.activeRunRef.current=null;
    env.createRunSession=()=>session; // dependency captured above: activate before first asynchronous provider response.
    const start=()=>{const p=run();env.activeRunRef.current=session;return p;};
    return {env,session,start,get progress(){return progress;},get nodes(){return nodes;},setNodes:n=>{nodes=n;}};
}
describe('moteur Canva avec fournisseurs simulés',()=>{
    it('attend toutes les branches avant la deuxième vague et compte chaque résultat',async()=>{
        const x=execution(),a=deferred(),b=deferred();x.env.runImage.mockImplementation(id=>id==='a'?a.promise:b.promise);
        const pending=x.start();expect(x.env.runImage).toHaveBeenCalledTimes(2);expect(x.env.runVideo).not.toHaveBeenCalled();
        a.resolve({id:'a'});await tick();expect(x.env.runVideo).not.toHaveBeenCalled();expect(x.progress.statuses.a).toBe('completed');
        b.resolve({id:'b'});await pending;
        expect(x.env.runVideo).toHaveBeenCalledOnce();expect(x.progress.wave).toBe(2);
        expect(x.progress.statuses).toEqual({a:'completed',b:'completed',c:'completed'});
    });
    it('arrête les dépendances après une erreur de nœud',async()=>{
        const x=execution();x.env.runImage.mockImplementation(async id=>id==='a'?null:{id});await x.start();
        expect(x.progress.statuses.a).toBe('failed');expect(x.env.runVideo).not.toHaveBeenCalled();
        expect(x.nodes.find(n=>n.id==='c').data.status).toBe('idle');
    });
    it('une réponse tardive annulée ne réinitialise pas les nœuds du lancement suivant',async()=>{
        const x=execution(),a=deferred();x.env.runImage.mockReturnValue(a.promise);const pending=x.start();
        x.session.cancelled=true;x.env.activeRunRef.current={id:'new'};
        x.setNodes([node('a'),node('b'),{...node('c'),data:{role:'videoGeneration',status:'queued'}}]);
        a.resolve({id:'late'});await pending;
        expect(x.env.runVideo).not.toHaveBeenCalled();expect(x.nodes.find(n=>n.id==='c').data.status).toBe('queued');
    });
    it.each(['missing-input','cycle'])('ne lance aucun fournisseur si la validation signale %s',async type=>{
        const x=execution();x.env.validateFlow=()=>({isValid:false,issues:[{type}]});
        await canvasCallback('runFlow',x.env)();expect(x.env.runImage).not.toHaveBeenCalled();expect(x.env.runVideo).not.toHaveBeenCalled();
        expect(x.env.toast.error).toHaveBeenCalled();
    });
    it('termine le sondage au bout de 120 tentatives sans attente réelle',async()=>{
        const api={get:vi.fn().mockResolvedValue({data:{state:1}})},wait=vi.fn().mockResolvedValue();
        const poll=canvasFunction('pollLibraryItem',{api,wait,throwIfAborted:()=>{},isFailedResource:()=>false,VS_LOCALE:'fr'});
        await expect(poll('images','synthetic')).rejects.toThrow('10 minutes');expect(api.get).toHaveBeenCalledTimes(120);expect(wait).toHaveBeenCalledTimes(120);
    });
});

function imageExecution() {
    const session={id:'image-run',controller:new AbortController()};
    const adapter={model:{key:'synthetic',granted:true,config:{}}};
    const env={getFlowNodes:()=>[node('a')],getFlowEdges:()=>[],getNodeRole:n=>n.data.role,
        resolveImagePromptForNode:()=> 'Sphère bleue',resolveNegativePromptForNode:()=>'',resolveImageInputsForNode:()=>[],
        UPSCALE_ROLES:[],imageAdapters:[],imageAdapter:adapter,pickImageAdapterForRole:()=>adapter,
        activeRunRef:{current:session},isCapabilityEnabled:()=>true,capabilities:{},
        toast:{error:vi.fn()},addRunLog:vi.fn(),VS_LOCALE:'fr',S:{},
        findMissingRequiredConnectedMediaInput:()=>null,projectMetadataRef:{current:{}},setNodeStatus:vi.fn(),
        getGenerationEndpoint:()=>'/synthetic',resolveLiveProjectContextPrompt:async()=>'',enrichPromptWithProjectContext:p=>p,
        FormData,appendNodeModelParams:()=>{},IMAGE_LEGACY_MODEL_PARAM_KEYS:[],appendModelParam:()=>{},appendConnectedMediaInputs:async()=>{},
        throwIfRunCancelled:s=>{if(s.cancelled)throw new DOMException('Annulé','AbortError');},summarizeText:x=>x,
        api:{post:vi.fn().mockResolvedValue({data:{id:'synthetic'}})},pollLibraryItem:vi.fn().mockResolvedValue({id:'done'}),
        isAbortError:e=>e.name==='AbortError',isRunSessionCancelled:s=>s.cancelled,setMediaResult:vi.fn(),
    };
    return {env,session,adapter,run:()=>canvasCallback('runImage',env)('a',{session})};
}
it('une image obligatoire absente bloque le vrai gestionnaire avant toute requête',async()=>{
    const x=imageExecution();x.adapter.model.config.images={required:true};expect(await x.run()).toBeNull();
    expect(x.env.api.post).not.toHaveBeenCalled();expect(x.env.toast.error).toHaveBeenCalledWith('Connectez une image source avant de lancer ce modèle image.');
});
it('une réponse image tardive ne remplace ni résultat ni statut du nouveau lancement',async()=>{
    const x=imageExecution(),late=deferred();x.env.api.post.mockReturnValue(late.promise);const pending=x.run();await tick();
    expect(x.env.api.post).toHaveBeenCalledOnce();x.env.setNodeStatus.mockClear();x.env.addRunLog.mockClear();
    x.session.cancelled=true;x.env.activeRunRef.current={id:'new'};late.resolve({data:{id:'old-result'}});await pending;
    expect(x.env.setMediaResult).not.toHaveBeenCalled();expect(x.env.setNodeStatus).not.toHaveBeenCalled();expect(x.env.addRunLog).not.toHaveBeenCalled();
});


it('le lancement direct vidéo refuse une durée périmée avant tout appel fournisseur', async () => {
    const session={id:'duration',controller:new AbortController()};
    const env={ getFlowNodes:()=>[{id:'video',data:{params:{duration:'3'}}}], getFlowEdges:()=>[],
        resolveVideoPromptForNode:()=> 'Sphère bleue', resolveNegativePromptForNode:()=>'',
        resolveVideoFramesForNode:()=>({frames:[{}]}), videoAdapters:[], videoAdapter:{}, config:{},
        pickVideoAdapterForNode:()=>({model:{config:{}}}), capabilities:{}, isCapabilityEnabled:()=>true,
        videoDurationValidationMessage:()=> 'Choisissez 5 ou 10 secondes.', toast:{error:vi.fn()},
        addRunLog:vi.fn(), finishRunSession:vi.fn(), api:{post:vi.fn()},
    };
    expect(await canvasCallback('runVideo',env)('video',{session})).toBeNull();
    expect(env.api.post).not.toHaveBeenCalled();
    expect(env.toast.error).toHaveBeenCalledWith('Choisissez 5 ou 10 secondes.');
});
