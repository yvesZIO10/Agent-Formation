import {describe,it,expect,vi} from 'vitest';
import {canvasCallback} from './helpers/canva-callback.js';
const deferred=()=>{let resolve;const promise=new Promise(r=>{resolve=r;});return {promise,resolve};};
function saving() {
    const env={projectIdRef:{current:'a'},projectTitleRef:{current:'Recette A'},projectMetadataRef:{current:{}},runLogRef:{current:[]},
        projectUpdatedAtRef:{current:1},serverHydrationDoneRef:{current:true},saveSequenceRef:{current:0},lastSaveErrorRef:{current:null},
        imageModel:'image',videoModel:'video',ttsModel:'audio',DEFAULT_PROJECT_TITLE:'Canva',FLOW_STORAGE_VERSION:3,
        createStoredFlow:(nodes,edges,options)=>({nodes,edges,...options}),normalizeProjectMetadata:x=>x,normalizeRunLogEntries:x=>x,
        setSaveState:vi.fn(),setActiveProjectId:vi.fn(),rememberProject:vi.fn(),saveFlow:vi.fn(),toast:{error:vi.fn()},addRunLog:vi.fn(),
        S:{saveConflict:'Modifié ailleurs',saveFailed:'Échec'},api:{patch:vi.fn().mockResolvedValue({data:{id:'a',updated_at:2}})}};
    return {env,send:canvasCallback('sendProjectToServer',env)};
}
describe('sauvegardes Canva',()=>{
    it('transmet le contenu, le titre et la version puis reprend la version retournée',async()=>{
        const x=saving();expect(await x.send({nodes:[{id:'prompt'}],edges:[]})).toBe(true);
        expect(x.env.api.patch).toHaveBeenCalledWith('/visual-studio/projects/a',expect.objectContaining({title:'Recette A',expected_updated_at:1,flow:expect.objectContaining({nodes:[{id:'prompt'}]})}),{errorHandler:false});
        expect(x.env.projectUpdatedAtRef.current).toBe(2);
    });
    it('un 409 garde la version locale sans annoncer de sauvegarde réussie',async()=>{
        const x=saving();x.env.api.patch.mockRejectedValue({response:{status:409}});expect(await x.send({nodes:[],edges:[]})).toBe(false);
        expect(x.env.setSaveState).toHaveBeenLastCalledWith('conflict');expect(x.env.projectUpdatedAtRef.current).toBe(1);
        expect(x.env.saveFlow).not.toHaveBeenCalled();expect(x.env.toast.error).toHaveBeenCalledWith('Modifié ailleurs');
    });
    it('le retour tardif du projet précédent ne réactive pas ce projet',async()=>{
        const x=saving(),old=deferred();x.env.api.patch.mockReturnValue(old.promise);const pending=x.send({nodes:[{id:'a'}],edges:[]});
        x.env.projectIdRef.current='b';x.env.saveSequenceRef.current++;old.resolve({data:{id:'a',updated_at:2}});await pending;
        expect(x.env.projectIdRef.current).toBe('b');expect(x.env.setActiveProjectId).not.toHaveBeenCalled();expect(x.env.saveFlow).not.toHaveBeenCalled();
    });
    it('sérialise les sauvegardes et conserve la dernière édition en attente',async()=>{
        const first=deferred();const send=vi.fn().mockReturnValueOnce(first.promise).mockResolvedValue(true);
        const env={saveInFlightRef:{current:null},pendingSaveRef:{current:null},sendProjectToServer:send};
        let persist;env.persistProjectToServer=(...args)=>persist(...args);persist=canvasCallback('persistProjectToServer',env);
        const pending=persist({revision:1});persist({revision:2});persist({revision:3});expect(send).toHaveBeenCalledTimes(1);
        first.resolve(true);await pending;expect(send).toHaveBeenCalledTimes(2);expect(send).toHaveBeenLastCalledWith({revision:3},{});
    });
});

it('ne considère pas le départ comme sauvegardé avant la dernière édition en file',async()=>{
    const first=deferred(),last=deferred();let settled=false;
    const env={saveInFlightRef:{current:null},pendingSaveRef:{current:null},sendProjectToServer:vi.fn().mockReturnValueOnce(first.promise).mockReturnValueOnce(last.promise)};
    let persist;env.persistProjectToServer=(...args)=>persist(...args);persist=canvasCallback('persistProjectToServer',env);
    const pending=persist({revision:1}).then(result=>{settled=true;return result;});persist({revision:2});first.resolve(true);
    for(let i=0;i<8;i++)await Promise.resolve();expect(settled).toBe(false);
    last.resolve(false);expect(await pending).toBe(false);
});
