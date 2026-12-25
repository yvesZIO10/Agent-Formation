import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import test, { after, before } from 'node:test';
import { chromium } from 'playwright-core';
import { AgentBrowser, carried, fieldsOf, isPersonal, lighter, onlyReads, siteOf } from './agent-browser.mjs';

test('an address made for one person is told from an ordinary one', () => {
    assert.equal(isPersonal('https://devis.exemple.ci/d/7f9c2ba4-e88f-4f6b-9d54-0c1ce3a4b9f1'), true);
    assert.equal(isPersonal('https://exemple.ci/confirmer?cle=a8f5f167f44f4964e6c998dee827110c'), true);
    assert.equal(isPersonal('https://exemple.ci/actualites/2026/comment-former-ses-equipes-de-vente'), false);
    assert.equal(isPersonal('https://exemple.ci/?fbclid=IwAR2x9b8c7d6e5f4a3b2c1d'), false);
    assert.equal(siteOf('https://www.exemple.co.uk/a'), 'exemple.co.uk');
    assert.equal(siteOf('https://api.exemple.com/a'), siteOf('https://exemple.com'));
});

test('the words of the agent are found in a request, however it writes them', async () => {
    const words = ['Awa Koné', 'awa@exemple.ci', '+225 07 08 09 10 11', 'non'].map((text) => ({ text }));
    const found = async (request) => carried(await fieldsOf(request), words).map(({ text }) => text);
    const form = 'application/x-www-form-urlencoded';

    assert.deepEqual(await found({ url: 'https://a.ci/', type: form, body: Buffer.from('nom=Awa+Kon%C3%A9&jeton=x') }), ['Awa Koné']);
    // A page of before UTF-8.
    assert.deepEqual(await found({ url: 'https://a.ci/', type: form, body: Buffer.from('nom=Awa+Kon%E9') }), ['Awa Koné']);
    assert.deepEqual(await found({ url: 'https://a.ci/', type: 'application/json', body: Buffer.from('{"contact":{"mail":"AWA@exemple.ci","tel":"2250708091011"}}') }), ['awa@exemple.ci', '+225 07 08 09 10 11']);
    const parts = '--b\r\nContent-Disposition: form-data; name="nom"\r\n\r\nAwa Koné\r\n--b--\r\n';
    assert.deepEqual(await found({ url: 'https://a.ci/', type: 'multipart/form-data; boundary=b', body: Buffer.from(parts) }), ['Awa Koné']);
    assert.deepEqual(await found({ url: 'https://mesure.example/p.gif?m=awa%40exemple.ci' }), ['awa@exemple.ci']);
    // « non » is in the title of a page and in « anonyme »: neither is what the agent wrote.
    assert.deepEqual(await found({ url: 'https://mesure.example/p.gif?titre=Oui+ou+non', type: 'text/plain', body: Buffer.from('visiteur anonyme') }), []);
});

test('a site also reads with POST', async () => {
    const reads = async (url, json) => onlyReads({ url, fields: await fieldsOf({ url, type: 'application/json', body: Buffer.from(JSON.stringify(json)) }) });
    assert.equal(await reads('https://a.ci/api/v3/loadPageChunk', { page: 1 }), true);
    assert.equal(await reads('https://a.ci/graphql', { query: 'query { villes { nom } }' }), true);
    assert.equal(await reads('https://a.ci/graphql', { query: 'mutation { accepter(id: 3) { ok } }' }), false);
    assert.equal(await reads('https://a.ci/graphql', { operationName: 'AcceptQuote' }), false);
    assert.equal(await reads('https://a.ci/devis/3/accepter', {}), false);
});

test('a page is read without its empty boxes', () => {
    assert.equal(lighter([
        '- generic [active] [ref=e1]:',
        '  - heading "Tarifs" [level=1] [ref=e2]',
        '  - list [ref=e3]:',
        '    - listitem [ref=e4]:',
        '      - link "Pro" [ref=e5] [cursor=pointer]:',
        '        - /url: /pro',
        '    - listitem [ref=e6]: Gratuit',
        '  - generic [ref=e7] [cursor=pointer]: Ouvrir',
        '  - generic [ref=e8]: Fin',
    ].join('\n')), [
        '- heading "Tarifs" [level=1]',
        '- link "Pro" [ref=e5]:',
        '  - /url: /pro',
        '- listitem: Gratuit',
        '- generic [ref=e7]: Ouvrir',
        '- text: Fin',
    ].join('\n'));
});

const CHROMIUM = process.env.CHROMIUM_PATH || '/usr/bin/chromium';
const real = { skip: fs.existsSync(CHROMIUM) ? false : 'no Chromium here' };
const QUOTE = '/devis/7f9c2ba4-e88f-4f6b-9d54-0c1ce3a4b9f1';
const PAGES = {
    '/contact': '<h1>Contact</h1><form method="post" action="/recu?origine=site"><input type="hidden" name="_jeton" value="s3cr3t"><label>Nom <input name="nom"></label><label>Message <textarea name="message"></textarea></label><label>Code <input type="password" name="code"></label><button>Envoyer</button></form><a href="/autre">Autre page</a><a href="/tarifs.pdf">Tarifs</a>',
    '/script': `<h1>Inscription</h1><label>Mail <input type="email" id="m"></label><button onclick="const c = new AbortController(); setTimeout(() => c.abort(), 700);
        fetch('/api/inscription', { method: 'POST', signal: c.signal, headers: { 'Content-Type': 'application/json', 'X-Jeton': 'abc' }, body: JSON.stringify({ mail: document.getElementById('m').value }) }).then(() => { etat.textContent = 'Inscrit'; }, () => { etat.textContent = 'Le site ne répond pas'; })">S’inscrire</button><p id="etat">En attente</p>`,
    '/recherche': '<h1>Recherche</h1><form action="/recherche"><input name="q" aria-label="Rechercher"><button>Chercher</button></form>',
    [QUOTE]: `<h1>Devis de 2 000 000</h1><button onclick="fetch('/api/loadLines', { method: 'POST' }).then(() => { etat.textContent = 'Trois lignes'; })">Voir le détail</button><button onclick="fetch('${QUOTE}/reponse', { method: 'POST' }).then(() => { etat.textContent = 'Accepté'; })">Accepter</button><p id="etat">À valider</p>`,
    '/sondage': `<h1>Sondage</h1><div id="cookie-banner"><label><input type="checkbox" name="pub"> Publicité</label><button onclick="fetch('/choix', { method: 'POST' })">Enregistrer</button></div>
        <form method="post" action="/vote"><fieldset><legend>Votre avis</legend><label><input type="radio" name="avis" value="1"> Pour</label><label><input type="radio" name="avis" value="0"> Contre</label></fieldset><label>Pays <select name="pays"><option value="">-</option><option value="CI">Côte d’Ivoire</option></select></label><button>Voter</button></form>`,
    '/espion': '<h1>Lettre</h1><label>Mail <input name="mail" oninput="new Image().src = \'http://localhost:\' + location.port + \'/pixel?m=\' + encodeURIComponent(this.value); navigator.sendBeacon(\'/balise\', this.value)"></label>',
};

let server;
let browser;
let site;
const got = [];

before(async () => {
    if (real.skip) return;
    server = http.createServer((req, res) => {
        const parts = [];
        req.on('data', (part) => parts.push(part));
        req.on('end', () => {
            const { pathname } = new URL(req.url, 'http://site');
            got.push({ line: `${req.method} ${req.url}`, body: Buffer.concat(parts).toString('utf8'), type: req.headers['content-type'], key: req.headers['x-jeton'] });
            res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
            res.end(req.method === 'GET' && PAGES[pathname] ? PAGES[pathname] : '<h1>Merci</h1>');
        });
    });
    await new Promise((resolve) => server.listen(0, resolve));
    site = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ executablePath: CHROMIUM, headless: true, args: ['--no-sandbox'] });
});
after(async () => {
    await browser?.close();
    server?.close();
});

/** A page as the service opens it, and a way to act by the name on the screen. */
async function visit(path) {
    const context = await browser.newContext();
    let agent = null;
    await context.route('**/*', async (route) => {
        if (await agent?.keeps(route)) return;
        await route.continue();
    });
    agent = new AgentBrowser(await context.newPage(), async (url) => url);
    const ref = (name) => agent.lines.find((line) => line.includes(`"${name}"`)).match(/\[ref=(\w+)\]/)[1];
    const first = await agent.act({ action: 'open', url: site + path });
    got.length = 0;
    return { agent, first, on: (action, name, more = {}) => agent.act({ action, element: ref(name), ...more }) };
}
const sentTo = (path) => got.filter(({ line }) => line.includes(path));

test('a form waits for the creator, then leaves exactly as it was shown', real, async () => {
    const { agent, first, on } = await visit('/contact');
    assert.match(first.page, /heading "Contact"/);
    await on('type', 'Nom', { text: 'Awa Koné' });
    await on('type', 'Message', { text: 'Bonjour,\nun devis pour 12 & 3 personnes ?' });
    const clicked = await on('click', 'Envoyer');

    assert.equal(sentTo('/recu').length, 0);
    assert.equal(clicked.url, `${site}/contact`);
    const [{ id, by, method, site: host, path, fields }] = clicked.waiting;
    assert.equal(by, 'Envoyer');
    assert.deepEqual([method, host, path], ['POST', '127.0.0.1', '/recu']);
    assert.deepEqual(fields.slice(0, 2), [{ name: 'Nom', value: 'Awa Koné', hidden: false }, { name: 'Message', value: 'Bonjour,\r\nun devis pour 12 & 3 personnes ?', hidden: false }]);
    assert.ok(fields.some(({ name, hidden }) => name === '_jeton' && hidden));
    // It can still be read while it waits.
    assert.match((await agent.act({ action: 'read' })).page, /Contact/);

    const answer = await agent.act({ action: 'send', ids: [id] });
    assert.deepEqual(answer.sent, [{ site: '127.0.0.1', status: 200 }]);
    assert.match(answer.page, /Merci/);
    assert.equal(answer.waiting, undefined);
    assert.deepEqual(sentTo('/recu').map(({ line, body }) => [line, [...new URLSearchParams(body)]]), [['POST /recu?origine=site', [['_jeton', 's3cr3t'], ['nom', 'Awa Koné'], ['message', 'Bonjour,\r\nun devis pour 12 & 3 personnes ?'], ['code', '']]]]);
    await assert.rejects(agent.act({ action: 'send', ids: [id] }), { status: 409 });
});

test('a site that does not wait still receives it, once', real, async () => {
    const { agent, on } = await visit('/script');
    await on('type', 'Mail', { text: 'awa@exemple.ci' });
    const [{ id }] = (await on('click', 'S’inscrire')).waiting;
    await agent.page.waitForTimeout(900);
    assert.match((await agent.act({ action: 'read' })).page, /Le site ne répond pas/);
    assert.equal(sentTo('/api').length, 0);

    const answer = await agent.act({ action: 'send', ids: [id] });
    assert.deepEqual(answer.sent, [{ site: '127.0.0.1', status: 200 }]);
    assert.match(answer.notes.join(), /Réponse du site : <h1>Merci/);
    assert.deepEqual(sentTo('/api').map(({ body, type, key }) => [body, type, key]), [['{"mail":"awa@exemple.ci"}', 'application/json', 'abc']]);
});

test('any other gesture gives up what was waiting', real, async () => {
    const { agent, on } = await visit('/script');
    await on('type', 'Mail', { text: 'awa@exemple.ci' });
    const [{ id }] = (await on('click', 'S’inscrire')).waiting;
    await on('type', 'Mail', { text: 'autre@exemple.ci' });
    await assert.rejects(agent.act({ action: 'send', ids: [id] }), { status: 409 });
    // The same click twice is one thing to agree to.
    await on('click', 'S’inscrire');
    assert.equal((await agent.waiting()).length, 1);
    assert.equal(sentTo('/api').length, 0);
});

test('a form of choices waits too, in the words of the page, and a cookie banner does not', real, async () => {
    const { on } = await visit('/sondage');
    await on('click', 'Publicité');
    assert.equal((await on('click', 'Enregistrer')).waiting, undefined);
    assert.equal(sentTo('/choix').length, 1);

    await on('click', 'Contre');
    await on('choose', 'Pays', { value: 'CI' });
    const [{ fields }] = (await on('click', 'Voter')).waiting;
    assert.deepEqual(fields, [{ name: 'Votre avis', value: '0', says: 'Contre', hidden: false }, { name: 'Pays', value: 'CI', says: 'Côte d’Ivoire', hidden: false }]);
    assert.equal(sentTo('/vote').length, 0);
});

test('a search is free', real, async () => {
    const { on } = await visit('/recherche');
    const answer = await on('type', 'Rechercher', { text: 'formation Excel', submit: true });
    assert.equal(answer.waiting, undefined);
    assert.equal(sentTo('/recherche?q=formation').length, 1);
    // Three hundred characters are no search: a page may have asked for them.
    const held = await (await visit('/recherche')).on('type', 'Rechercher', { text: 'secret '.repeat(43).trim(), submit: true });
    assert.equal(held.waiting.length, 1);
    assert.equal(sentTo('/recherche?q=secret').length, 0);
});

test('on a page made for one person, a click that answers waits too, and reading does not', real, async () => {
    const { agent, on } = await visit(QUOTE);
    assert.match((await on('click', 'Voir le détail')).changed, /Trois lignes/);
    const { waiting } = await on('click', 'Accepter');
    assert.deepEqual([waiting[0].path, waiting[0].by], [`${QUOTE}/reponse`, 'Accepter']);
    assert.equal(sentTo('/reponse').length, 0);

    // The same answer by a link: opening it is answering.
    const link = await agent.act({ action: 'open', url: `${site}${QUOTE}/accepter` });
    assert.equal(sentTo('/accepter').length, 0);
    assert.match((await agent.act({ action: 'send', ids: [link.waiting[0].id] })).page, /Merci/);
    assert.equal(sentTo('/accepter').length, 1);
});

test('what is typed does not leave by a side door, and a secret is not typed', real, async () => {
    const { agent, on } = await visit('/espion');
    const { waiting } = await on('type', 'Mail', { text: 'awa@exemple.ci' });
    assert.deepEqual(waiting.map(({ site: host, path }) => [host, path]), [['localhost', '/pixel']]);
    assert.equal(sentTo('awa').length + sentTo('/balise').length, 0);
    let line = null;
    assert.equal(agent.keepsLine('wss://discussion.example/', '{"texte":"awa@exemple.ci"}', () => { line = 'parti'; }), true);
    assert.equal(agent.keepsLine('wss://discussion.example/', '{"type":"ping"}', () => {}), false);
    assert.equal(line, null);

    const contact = await visit('/contact');
    await assert.rejects(contact.on('type', 'Code', { text: 'tresor' }), { status: 403 });
    const file = await contact.on('click', 'Tarifs');
    assert.match(file.notes.join(), /web_fetch : http.*\/tarifs\.pdf/);
    assert.equal(file.url, `${site}/contact`);
});
