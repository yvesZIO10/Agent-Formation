import assert from 'node:assert/strict';
import { chromium } from '@playwright/test';
import { startServer } from './visual-design-system.mjs';
import { buildSopDetail, CONVERSATION_DETAIL } from './app-fixtures.mjs';

const {server, baseUrl} = await startServer();
let browser;
try {
    browser = await chromium.launch({executablePath: process.env.CHROME_PATH || 'C:/Program Files/Google/Chrome/Application/chrome.exe'});
    const page = await browser.newPage({viewport:{width:1440,height:950}});
    page.setDefaultTimeout(8500);
    const stamp = 'Orion ' + Date.now();
    const errors=[];
    page.on('pageerror', e => errors.push(e.message.slice(0,120)));
    await page.addInitScript(() => {
        window.print = () => { window.printReady = true; };
    });
    await page.route('**/api/workspaces/ws-1/knowledge/sop/k-2', route => route.fulfill({json:{data:{
        ...buildSopDetail('k-2'), title:stamp, draft_markdown:'# '+stamp+'\n\nRéception\n\n---\n\n## Contrôle\n\nVérifier les trois colis.'
    }}}));
    await page.goto(baseUrl+'/app/knowledge/sop/k-2');
    const decks = [];
    let report;
    for (const title of [true,false]) {
        await page.getByTestId(title ? 'sop-title-menu' : 'slides-present-menu').click();
        await (title ? page.getByTestId('sop-export-slides-pdf') : page.getByRole('menuitem',{name:/PDF.*16/})).click();
        await page.waitForFunction(()=>window.printReady);
        const deck = page.locator('.slides-print');
        const html = await deck.innerHTML();
        assert.ok(html.includes(stamp) && html.includes('trois colis') && !html.includes('CustomEvent'));
        decks.push(html);
        const pdf = await page.pdf({printBackground:true,preferCSSPageSize:true});
        report = pdf;
        assert.equal(pdf.subarray(0,4).toString(), '%PDF');
        console.log('PDF', title ? 'titre':'présentation', pdf.length);
        await page.evaluate(()=>{window.printReady=false; window.dispatchEvent(new Event('afterprint'));});
    }
    assert.equal(decks[0]===decks[1],true);
    const shot = await page.screenshot();
    await page.goto(baseUrl+'/app/brand-kit');
    await page.getByRole('button',{name:/^Couleurs 3/}).click();
    const input = page.locator('input[type=file][accept*="application/pdf"]');
    const samples = [
        [{name:'capture.png',mimeType:'image/png',buffer:shot},/Image ·/],
        [{name:'support.pdf',mimeType:'application/pdf',buffer:report},/Page 1 sur/],
    ];
    if (process.env.ORION_MP4) samples.push([process.env.ORION_MP4,/Image à/]);
    for (const [file, label] of samples) {
        await input.setInputFiles(file);
        const frames = page.locator('summary').filter({hasText:label});
        await frames.first().or(page.getByText(/Lecture impossible/)).first().waitFor({timeout:18000});
        assert.ok(await frames.count(), 'Lecture impossible '+label);
        console.log('Palette', await frames.allTextContents());
    }
    const attempts = [];
    await page.route('**/admin/api/workspaces/ws-1/credits', async route => {
        attempts.push(route.request().postDataJSON());
        if (attempts.length===1) return route.abort('connectionreset');
        return route.fulfill({json:{data:{available:4700}}});
    });
    await page.goto(baseUrl+'/admin/workspaces/ws-1');
    const form = page.getByTestId('admin-adjust-credits').first();
    await form.locator('[name=reason]').fill(stamp);
    await form.locator('button[type=submit]').click();
    await form.getByRole('status').waitFor();
    await page.reload();
    assert.equal(await form.locator('[name=reason]').inputValue(),stamp);
    await form.locator('button[type=submit]').click();
    await page.waitForResponse('**/admin/api/workspaces/ws-1/credits',{timeout:1500}).catch(()=>{});
    assert.equal(attempts.length,2);
    assert.deepEqual(attempts[0],attempts[1]);
    console.log('OK reçu après rupture et rechargement');
    await page.goto(baseUrl+'/app/chat/conv-1');
    await page.getByTestId('composer-toolbar').waitFor();
    await page.context().setOffline(true);
    const sync = page.waitForResponse(r=>r.url().endsWith('/conv-1/video-jobs') && r.ok());
    await page.context().setOffline(false);
    await sync;
    console.log('OK reconnexion chat');
    for (const kind of ['document','scenario','video']) {
        const id = 'orion-'+kind;
        const root = '**/conversations/'+id;
        const detail = structuredClone(CONVERSATION_DETAIL);
        detail.id = id;
        const title = stamp+' '+kind;
        const doc = {id:'01a29228-6be7-70a1-8063-5d4767255457', title, version:1, latest:1, versions:[{number:1,source:'user'}], content:'# '+title};
        if (kind==='document') detail.messages[1].tool_calls = [{name:'write_document', status:'done', id:'new', input:{title}, result:doc}];
        const result = kind==='document' ? null : {id, version:1, status:'completed', prompt:title, video:kind==='video'?{id,status:'ready',title}:null};
        await page.route(root, r=>r.fulfill({json:detail}));
        await page.route(root+'/request',r=>r.fulfill({json:{data:result}}));
        const endpoint = kind==='document' ? '/documents/'+doc.id : kind==='scenario' ? '/request/versions' : '/media/'+id;
        const content = kind==='document'? doc : kind==='scenario' ? [{number:1,current:true,source:'user',introduction:title,etapes:[]}] : {title,id,status:'ready',chapters:[],montage_version:2,film_credits:15};
        let reads = 0;
        let complete = false;
        await page.route('**'+endpoint, r=>{
            reads++;
            if (kind==='video') content.presentation = {version:complete?1:null,render:complete ? 'ready':'pending', exports:{guide:'/guide', slides:complete?'/slides':null, steps:complete?'/steps':null, clips:complete?'/clips':null}};
            return r.fulfill({json:{data:content}});
        });
        await page.goto(baseUrl+'/app/chat/'+id);
        await page.getByTestId('composer-toolbar').waitFor();
        if (kind==='document') await page.getByTestId('document-card').first().click();
        await page.waitForResponse(r=>r.url().endsWith(endpoint),{timeout:1500}).catch(()=>{});
        assert.ok(reads>0,kind+' initial');
        if (kind==='video') {
            await page.getByTestId('canvas-export').click();
            const slides = page.getByRole('menuitem',{name:/Diaporama|Slide/i});
            assert.ok(await slides.isDisabled());
            complete=true;
            await page.locator('a[href="/slides"]').waitFor({timeout:8000});
            assert.ok(await slides.isEnabled());
            await page.keyboard.press('Escape');
            await page.getByText(/Documents v1/).first().waitFor();
            console.log('OK livraison asynchrone et version');
        }
        await page.context().setOffline(true);
        const reloaded = page.waitForResponse(r=>r.url().endsWith(endpoint) && r.ok());
        await page.context().setOffline(false);
        await reloaded;
        console.log('OK restauration',kind,reads);
    }
    const asked = {id:'orion', ids:['orion'],people:1,count:1, phrasings:[],question:stamp+' comment réceptionner ?',last_at:Math.floor(Date.now()/1000)};
    const calls=[];
    await page.route('**/assistant/unanswered',r=>r.fulfill({json:{data:{open:[asked],requested:[]}}}));
    await page.route('**/assistant/unanswered/request',r=>{
        calls.push('requested');
        return r.fulfill({json:{data:{open:[],requested:[asked]}}});
    });
    page.on('response', r=>{if (r.url().endsWith('/conversations') && r.request().method()==='POST' && r.ok()) calls.push('created');});
    await page.goto(baseUrl+'/app/inspiration?tab=asked');
    await page.getByRole('button',{name:asked.question,exact:true}).click();
    await page.waitForURL('**/app/chat/conv-new-*');
    await page.getByTestId('composer-toolbar').waitFor();
    await page.getByText(asked.question,{exact:false}).first().waitFor();
    assert.deepEqual(calls,['created','requested']);
    console.log('OK salarié',calls);
    assert.deepEqual(errors,[]);
} finally {
    await browser?.close();
    server.closeAllConnections();
    server.close();
}
