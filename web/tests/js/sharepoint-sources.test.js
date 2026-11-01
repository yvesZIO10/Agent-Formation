import {afterEach, describe, expect, it, vi} from 'vitest';
import {readFileSync} from 'node:fs';
import {runInNewContext} from 'node:vm';
import {sharePointSources, sharePointSourcePicker} from '../../resources/assets/js/app/sharepoint-sources.js';

const store = () => ({workspace:{id:'workspace-a'}});
const response = payload => ({ok:true,json:async () => payload});

describe('SharePoint source workflow', () => {
    it.each(['folder', 'library'])('resolves a legacy library root before selecting %s scope', async mode => {
        const fetch = vi.fn().mockResolvedValue(response({data:[],breadcrumbs:[{id:'real-root',name:'Documents'}],continuation:null}));
        vi.stubGlobal('fetch', fetch);
        const view = Object.assign(sharePointSourcePicker(), {$store:store()});
        const site = {id:'site-a',drive:{id:'drive-a',root_item_id:null,name:'Docs'}};
        await view.chooseScope(site, mode);
        expect(fetch.mock.calls[0][0]).toContain('parent_id=root');
        expect(fetch.mock.calls[0][0]).not.toContain('parent_id=null');
        expect(site.drive.root_item_id).toBe('real-root');
        expect(view.folderBrowsers[site.id].currentId).toBe('real-root');
        expect(view.canSelectCurrentFolder(site)).toBe(false);
        if (mode === 'library') expect(view.selectedScope(site).id).toBe('real-root');
    });
    afterEach(() => {vi.useRealTimers(); vi.unstubAllGlobals();});

    it('shows a retryable error instead of pretending a failed listing is empty', async () => {
        vi.useFakeTimers();
        const fetch = vi.fn().mockResolvedValueOnce({ok:false,status:503}).mockResolvedValue(response({sources:[{id:'source-a',state:'available'}]}));
        vi.stubGlobal('fetch',fetch);
        const view = Object.assign(sharePointSources(),{$store:store()});
        await view.load();
        expect(view.error).toContain('can’t be checked');
        expect(view.loading).toBe(false);
        await vi.advanceTimersByTimeAsync(5000);
        expect(view.error).toBe('');
        expect(view.sources).toHaveLength(1);
        view.destroy();
        expect(vi.getTimerCount()).toBe(0);
    });

    it('ignores a stale listing after the workspace changes', async () => {
        vi.useFakeTimers();
        const pendingFetches = [];
        vi.stubGlobal('fetch', () => new Promise(done => {pendingFetches.push(done);}));
        const view = Object.assign(sharePointSources(),{$store:store()});
        const pending = view.load();
        view.$store.workspace.id = 'workspace-b';
        pendingFetches.forEach(done => done(response({sources:[{id:'private-a'}], status:'ready'})));
        await pending;
        expect(view.sources).toEqual([]);
        view.destroy();
    });

    it('stops polling a suspended source even when its previous scan was incomplete', () => {
        vi.useFakeTimers();
        const view=sharePointSources();
        view.sources=[{id:'source-a',state:'suspended',is_syncing:true}];
        view.schedule();
        expect(vi.getTimerCount()).toBe(0);
    });

    it('offers the right next step and distinguishes indexed from available documents', () => {
        const view=Object.assign(sharePointSources(),{$store:store()});
        const source={state:'action_required',reason:'KNOWLEDGE_SERVICE_CONFIGURATION_REQUIRED',action:'contact_admin',progress:{ready:109}};
        expect(view.detail(source)).toContain('109 documents ready');
        expect(view.detail(source)).not.toContain('available');
        expect(view.actionLink(source).href).toBe('/app/workspace#microsoft-365');
        expect(view.actionLink({action:'reconnect_microsoft'}).href).toContain('workspace-a/microsoft/link/start');
    });

    it('preserves a binding on retry when creating the source failed after binding creation', async () => {
        const post=vi.fn().mockResolvedValue({data:{}});
        vi.stubGlobal('api',{post});
        vi.stubGlobal('window',{toast:{success:vi.fn()},location:{href:''}});
        const view=Object.assign(sharePointSourcePicker(),{$store:store()});
        view.folderChoices={'site-a':'folder-a'};
        view.scopeChoices={'site-a':{id:'root-a',drive_id:'drive-a',name:'Docs',path:'/'}};
        await view.addSource({id:'site-a',drive:{id:'drive-a',root_item_id:'root-a',name:'Docs'},bindings:[{id:'binding-a',work_folder_id:'folder-a',drive_id:'drive-a',root_item_id:'root-a'}]});
        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0][0]).toContain('/sources/sharepoint');
        expect(post.mock.calls[0][1].binding_id).toBe('binding-a');
    });
});

describe('Microsoft setup state', () => {
    const template=readFileSync(new URL('../../resources/views/templates/app/workspace/microsoft-setup.twig',import.meta.url),'utf8');
    // Twig renders each text server-side; run the script with its English source.
    const script=template.match(/<script>([\s\S]*?)<\/script>/)[1]
        .replace(/\{\{ __\('((?:[^'\\]|\\.)*)'\)\|e\('js'\) \}\}/g, '$1');
    const setup=connections=>Object.assign(runInNewContext(`${script}; microsoftWorkspaceSetup();`,{fetch:async()=>response({connections})}),{$store:store()});

    it('never presents a suspended connection with cached consent as connected', async () => {
        const view=setup([{state:'suspended',delegated_identity_ready:true,delegated_consent_active:true}]);
        await view.load();
        expect(view.status).toBe('unavailable');
    });

    it('selects the active connection instead of a historical first record', async () => {
        const view=setup([{state:'revoked'},{state:'active',delegated_identity_ready:true,delegated_consent_active:true}]);
        await view.load();
        expect(view.status).toBe('connected');
    });

    it('asks for authorization when the active identity is missing', async () => {
        const view=setup([{state:'active',delegated_identity_ready:false,delegated_consent_active:true}]);
        await view.load();
        expect(view.status).toBe('action_required');
        view.connectionError='consent_cancelled';
        expect(view.connectionErrorMessage).toContain('canceled');
    });
});

describe('SharePoint folder scope selection', () => {
    const site = () => ({id:'site-a', drive:{id:'drive-a', root_item_id:'root-a', name:'Documents'}, bindings:[]});
    const picker = () => Object.assign(sharePointSourcePicker(), {$store:store()});
    const page = (data, breadcrumbs = [{id:'root-a',name:'Documents'}], continuation = null) => response({data,breadcrumbs,continuation});
    afterEach(() => {vi.useRealTimers(); vi.unstubAllGlobals();});

    it('never creates a source until its SharePoint scope is explicitly selected', async () => {
        const post = vi.fn();
        vi.stubGlobal('api', {post});
        const view = picker();
        view.folderChoices['site-a'] = 'avatawork-folder';
        await view.addSource(site());
        expect(post).not.toHaveBeenCalled();
    });

    it('browses only folders, follows continuation and selects the exact breadcrumb path', async () => {
        const fetch = vi.fn()
            .mockResolvedValueOnce(page([{id:'a',name:'Equipe',type:'folder'}, {id:'file',name:'notes.pdf',type:'file'}], undefined, 'next+page=2'))
            .mockResolvedValueOnce(page([{id:'b',name:'Archives',type:'folder'}]))
            .mockResolvedValueOnce(page([], [{id:'root-a',name:'Documents'},{id:'a',name:'Equipe'},{id:'child',name:'Contrats'}]));
        vi.stubGlobal('fetch', fetch);
        const view = picker();
        const sourceSite = site();
        await view.chooseScope(sourceSite, 'folder');
        expect(view.folderBrowsers['site-a'].items.map(item => item.id)).toEqual(['a']);
        expect(view.canSelectCurrentFolder(sourceSite)).toBe(false);
        await view.browseFolder(sourceSite, 'root-a', view.folderBrowsers['site-a'].continuation);
        expect(new URL(fetch.mock.calls[1][0], 'https://app.test').searchParams.get('continuation')).toBe('next+page=2');
        expect(view.folderBrowsers['site-a'].items.map(item => item.id)).toEqual(['a','b']);
        await view.browseFolder(sourceSite, 'child');
        view.selectCurrentFolder(sourceSite);
        expect(view.selectedScope(sourceSite)).toMatchObject({id:'child',path:'/Equipe/Contrats',drive_id:'drive-a'});
        expect(fetch.mock.calls[2][0]).toContain('parent_id=child');
    });

    it('creates a subfolder binding instead of reusing a library binding with a misleading display path', async () => {
        const post = vi.fn().mockResolvedValueOnce({data:{id:'new-binding'}}).mockResolvedValueOnce({data:{}});
        vi.stubGlobal('api', {post});
        vi.stubGlobal('window',{toast:{success:vi.fn()},location:{href:''}});
        const view = picker();
        view.folderChoices['site-a'] = 'avatawork-folder';
        view.scopeChoices['site-a'] = {id:'child',name:'Contrats',path:'/Equipe/Contrats',drive_id:'drive-a'};
        const sourceSite = site();
        sourceSite.bindings = [{id:'wrong',work_folder_id:'avatawork-folder',drive_id:'drive-a',root_item_id:'root-a',display_path:'/'}];
        await view.addSource(sourceSite);
        expect(post).toHaveBeenCalledTimes(2);
        expect(post.mock.calls[0][1]).toEqual({work_folder_id:'avatawork-folder',folder_item_id:'child',display_path:'/Equipe/Contrats',include_subfolders:true});
        expect(post.mock.calls[1][1]).toEqual({binding_id:'new-binding',name:'Contrats'});
    });

    it('can bind a folder without its SharePoint subfolders', async () => {
        const post = vi.fn().mockResolvedValueOnce({data:{id:'new-binding'}}).mockResolvedValueOnce({data:{}});
        vi.stubGlobal('api', {post});
        vi.stubGlobal('window',{toast:{success:vi.fn()},location:{href:''}});
        const view = picker();
        view.folderChoices['site-a'] = 'avatawork-folder';
        view.scopeChoices['site-a'] = {id:'child',name:'Contrats',path:'/Equipe/Contrats',drive_id:'drive-a'};
        view.subfolderChoices['site-a'] = false;
        await view.addSource(site());
        expect(post.mock.calls[0][1]).toMatchObject({work_folder_id:'avatawork-folder',include_subfolders:false});
    });

    it('retains a newly created binding when source creation must be retried', async () => {
        const post = vi.fn().mockResolvedValueOnce({data:{id:'new-binding'}})
            .mockRejectedValueOnce(new Error('temporary outage')).mockResolvedValueOnce({data:{}});
        vi.stubGlobal('api', {post});
        vi.stubGlobal('window',{toast:{success:vi.fn(),error:vi.fn()},location:{href:''}});
        const view = picker();
        const sourceSite = site();
        view.folderChoices['site-a'] = 'avatawork-folder';
        await view.chooseScope(sourceSite,'library');
        await view.addSource(sourceSite);
        await view.addSource(sourceSite);
        expect(post).toHaveBeenCalledTimes(3);
        expect(post.mock.calls[2][0]).toContain('/sources/sharepoint');
        expect(post.mock.calls[2][1].binding_id).toBe('new-binding');
    });

    it('takes the whole library at its root and the open folder below it', async () => {
        vi.stubGlobal('fetch', vi.fn()
            .mockResolvedValueOnce(page([{id:'a',name:'Equipe',type:'folder'}]))
            .mockResolvedValueOnce(page([], [{id:'root-a',name:'Documents'},{id:'a',name:'Equipe'}])));
        const view = picker();
        view.sites = [site()];
        view.chooseSite(view.sites[0]);
        await view.openDocuments();
        expect(view.step).toBe('documents');
        expect(view.hereLabel(view.site)).toBe('Use the whole library');
        view.useHere();
        expect(view.selectedScope(view.site)).toMatchObject({id:'root-a',path:'/'});
        expect(view.step).toBe('folder');
        view.back();
        await view.browseFolder(view.site, 'a');
        expect(view.hereLabel(view.site)).toBe('Use “Equipe”');
        view.useHere();
        expect(view.selectedScope(view.site)).toMatchObject({id:'a',path:'/Equipe'});
        expect(view.scopeSummary(view.site)).toBe('Documents › Equipe');
    });

    it('carries on with a site that is already open instead of adding it again', async () => {
        const post = vi.fn();
        vi.stubGlobal('api', {post});
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(page([])));
        const view = picker();
        view.connection = {id:'connection'};
        view.sites = [{...site(), web_url:'https://tenant.sharepoint.com/sites/Team', hostname:'tenant.sharepoint.com'}];
        view.siteUrl = 'https://tenant.sharepoint.com/sites/team/';
        await view.connectSite();
        expect(post).not.toHaveBeenCalled();
        expect(view.siteId).toBe('site-a');
        expect(view.step).toBe('documents');
        expect(view.siteLabel(view.site)).toBe('Team');
    });

    it('clears a selected scope when switching from entire library to folder browsing', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(page([])));
        const view = picker();
        const sourceSite = site();
        await view.chooseScope(sourceSite, 'library');
        expect(view.selectedScope(sourceSite).id).toBe('root-a');
        await view.chooseScope(sourceSite, 'folder');
        expect(view.selectedScope(sourceSite)).toBeNull();
    });

    it('distinguishes an options outage from missing Microsoft configuration and retries', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce({ok:false})
            .mockResolvedValueOnce(response({status:'connected',connection:{id:'connection'},sites:[]})));
        vi.stubGlobal('api', {get:vi.fn().mockResolvedValue({data:{data:[]}})});
        const view = picker();
        await view.load();
        expect(view.status).toBe('unavailable');
        await view.load();
        expect(view.status).toBe('connected');
    });

    it('ends a hanging options request after fifteen seconds', async () => {
        vi.useFakeTimers();
        vi.stubGlobal('fetch', vi.fn((url, options) => new Promise((resolve,reject) => {
            options.signal.addEventListener('abort', () => reject(new Error('aborted')));
        })));
        const view = picker();
        const pending = view.load();
        await vi.advanceTimersByTimeAsync(15000);
        await pending;
        expect(view.loading).toBe(false);
        expect(view.status).toBe('unavailable');
        expect(vi.getTimerCount()).toBe(0);
    });

    it('ignores an old folder page after another folder is opened', async () => {
        let resolveFirst;
        const fetch = vi.fn().mockImplementationOnce(() => new Promise(resolve => {resolveFirst=resolve;}))
            .mockResolvedValueOnce(page([{id:'new',name:'Current',type:'folder'}], [{id:'root-a',name:'Documents'},{id:'current',name:'Current'}]));
        vi.stubGlobal('fetch',fetch);
        const view = picker();
        const sourceSite = site();
        view.scopeModes['site-a'] = 'folder';
        const first = view.browseFolder(sourceSite,'old');
        await view.browseFolder(sourceSite,'current');
        resolveFirst(page([{id:'stale',name:'Stale',type:'folder'}]));
        await first;
        expect(view.folderBrowsers['site-a'].currentId).toBe('current');
        expect(view.folderBrowsers['site-a'].items.map(item => item.id)).toEqual(['new']);
    });
});

it.each([false, true])('keeps the source line short while syncing is %s: failures are listed by file', is_syncing => {
    const view = sharePointSources();
    const detail = view.detail({state:'available',is_syncing,progress:{ready:12,failed:2,queued:1}});
    expect(detail).toContain('12 documents ready');
    expect(detail).not.toContain('error');
});

it('lists the files left out by plain reason, what can be retried first', () => {
    const view = sharePointSources();
    view.files = {'source-a':[
        {name:'Deck.pptx', reason:'UNSUPPORTED_TYPE', retry_id:null},
        {name:'Scan.pdf', reason:'IMPORT_NO_EXTRACTABLE_TEXT', retry_id:null},
        {name:'Report.docx', reason:'PINECONE_PERMISSION_DENIED', retry_id:'job-1'},
        {name:'Odd.bin', reason:'SOMETHING_NEW', retry_id:null},
    ]};
    const groups = view.fileGroups({id:'source-a'});
    expect(groups.map(group => group.key)).toEqual(['retry', 'text', 'format', 'other']);
    expect(groups[0].files[0].name).toBe('Report.docx');
    expect(groups[2].label()).toBe('Format not read');
});
