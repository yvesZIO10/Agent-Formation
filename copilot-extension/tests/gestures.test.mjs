/**
 * The agent in a real Chromium, with the real extension: a small server plays DemoBox and gives it its gestures one by
 * one. What needs a yes is judged by the platform (ChromeBrowserTool); here, what a gesture is on, what it does, and that
 * it does nothing on a page that says something else.
 *
 * Runs in the image of the cloud browser, which has a Chromium (.github/workflows/ci.yml).
 */
import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import test, { after, before, beforeEach } from 'node:test';
import { fileURLToPath } from 'node:url';

const CHROMIUM = process.env.CHROMIUM_PATH;
const skip = CHROMIUM ? false : 'needs a Chromium (CHROMIUM_PATH)';

const PAGES = {
  '/contact': `<title>Contact</title><header>Mon compte</header><h1>Nous écrire</h1>
    <form action="/envoye" method="post">
      <label>Nom <input name="nom" value="Ancien nom"></label>
      <label>Message <textarea name="message"></textarea></label>
      <label>Ville <select name="ville"><option value="abj">Abidjan</option><option value="dkr">Dakar</option></select></label>
      <label>Jour <input type="date" name="jour"></label>
      <label>Mot de passe <input name="cle" value="tres-secret"></label>
      <fieldset><legend>Réponse</legend><label class="drawn"><input type="checkbox" name="mail" style="opacity:0;position:absolute">Par courriel</label></fieldset>
      <button>Envoyer</button>
    </form>
    <form action="/trouve"><input name="q" placeholder="Rechercher"><button>Chercher</button></form>`,
  '/envoye': '<title>Reçu</title><h1>Merci</h1>',
  '/trouve': '<title>Trouvé</title><h1>Résultats</h1>',
  '/client': `<title>Clients</title><section><h2>Factures</h2><table>
      <tr><td>Facture 1201</td><td>Dupont</td><td><button id="a" onclick="log('supprimé')">Supprimer</button></td></tr>
      <tr><td>Facture 1202</td><td id="who">Durand</td><td>il y a <span id="ago">5</span> minutes</td><td><button id="b" onclick="log('supprimé')"><svg width="20" height="20"><title>Supprimer</title></svg></button></td></tr>
    </table></section>
    <a href="/contact">Écrire</a> <a href="#" id="hash">Tout supprimer</a> <button id="mute" onclick="log('muet')"><svg width="20" height="20"></svg></button>
    <button id="menu" aria-haspopup="menu">Supprimer…</button>
    <div style="position:relative"><button id="under">Voir</button><div id="veil" style="position:absolute;inset:0;background:#0001"></div></div>
    <div role="dialog" aria-label="Nouveau message"><h2>Nouveau message</h2><span>Awa Koné &lt;awa@exemple.ci&gt;</span><div id="ed" contenteditable="true" aria-label="Corps du message">Bonjour Awa</div><div id="send" role="button" tabindex="0" onclick="log('envoyé')">Envoyer</div></div>
    <button id="ask" onclick="if (confirm('Tout effacer ?')) log('effacé')">Effacer</button> <a href="/envoye" target="_blank" id="other">Guide</a>
    <div role="textbox" contenteditable="true" id="room" aria-label="Message à #recherche" aria-autocomplete="list"></div>
    <form onsubmit="log('parti'); return false"><input id="chat" placeholder="Écrivez à l’équipe"><button id="go">Continuer</button></form>
    <own-button></own-button><iframe srcdoc="<button>Payer</button>" width="200" height="60"></iframe><p id="log"></p>
    <script>
      function log(what) { document.getElementById('log').textContent += what + ' '; }
      customElements.define('own-button', class extends HTMLElement { connectedCallback() { this.attachShadow({ mode: 'open' }).innerHTML = '<button aria-label="Publier"><i>⬆</i></button>'; } });
      addEventListener('keydown', (e) => log(e.key));
    </script>`,
  '/cookies': `<title>Accueil</title><body class="cookie-consent-open"><main><h1>Accueil</h1><button id="pay">Accepter le devis</button></main>
    <div id="cookie-banner">Ce site utilise des cookies. <button id="yes">Tout accepter</button></div></body>`,
};

let context;
let server;
let base;
let tab;
const queue = [];
const waiting = new Map();
const received = [];

/** One gesture, as the platform sends it. */
const run = (action, payload = {}) => new Promise((done) => {
  const id = randomUUID();
  waiting.set(id, done);
  queue.push({ id, action, payload });
});
const ok = async (action, payload) => {
  const answer = await run(action, payload);
  assert.equal(answer.ok, true, `${action}: ${answer.error}`);
  return answer.result;
};
const inspect = (gesture, payload = {}) => ok('inspect', { gesture, ...payload });
/** The two halves of a gesture: what it is on, then the gesture itself. */
const act = async (gesture, payload = {}) => {
  const { target, seen } = await inspect(gesture, payload);
  return run(gesture, { ...payload, target, seen });
};
const open = async (where) => {
  await ok('navigate', { url: base + where });
  received.length = 0;
};
const log = () => tab.locator('#log').textContent();

before(async () => {
  if (skip) return;
  const { chromium } = await import('playwright-core');
  server = http.createServer(async (request, response) => {
    let body = '';
    for await (const part of request) body += part;
    const cors = { 'Access-Control-Allow-Origin': '*', 'Access-Control-Allow-Headers': '*' };
    const json = (data) => response.writeHead(200, { ...cors, 'Content-Type': 'application/json' }).end(JSON.stringify({ data }));
    const { pathname, search } = new URL(request.url, 'http://x');
    const answered = pathname.match(/\/agent\/commands\/([^/]+)\/result$/)?.[1];
    if (request.method === 'OPTIONS') return response.writeHead(204, cors).end();
    if (pathname.endsWith('/agent/heartbeat')) return json({ command: queue.shift() ?? null });
    if (answered) {
      waiting.get(answered)?.(JSON.parse(body));
      return json({});
    }
    if (request.method === 'POST' || search) received.push(`${request.method} ${pathname}${search} ${body}`.trim());
    return response.writeHead(PAGES[pathname] ? 200 : 404, { 'Content-Type': 'text/html; charset=utf-8' }).end(PAGES[pathname] ?? '');
  });
  await new Promise((done) => server.listen(0, '127.0.0.1', done));
  base = `http://127.0.0.1:${server.address().port}`;

  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'extension-'));
  fs.cpSync(fileURLToPath(new URL('..', import.meta.url)), dir, { recursive: true, filter: (file) => !/tests|node_modules/.test(path.relative(fileURLToPath(new URL('..', import.meta.url)), file)) });
  const manifest = JSON.parse(fs.readFileSync(path.join(dir, 'manifest.json'), 'utf8'));
  // What the creator grants with a click in the panel, which no test can press.
  Object.assign(manifest, { permissions: [...manifest.permissions, 'tabGroups', 'debugger'], host_permissions: manifest.optional_host_permissions });
  delete manifest.optional_permissions;
  delete manifest.optional_host_permissions;
  fs.writeFileSync(path.join(dir, 'manifest.json'), JSON.stringify(manifest));
  context = await chromium.launchPersistentContext('', {
    executablePath: CHROMIUM, headless: false, viewport: { width: 1280, height: 900 },
    args: ['--headless=new', '--no-sandbox', `--disable-extensions-except=${dir}`, `--load-extension=${dir}`],
  });
  const worker = context.serviceWorkers()[0] ?? await context.waitForEvent('serviceworker');
  const panel = await context.newPage();
  await panel.goto(`chrome-extension://${new URL(worker.url()).host}/src/sidepanel.html`);
  await panel.evaluate(async (serverUrl) => {
    await chrome.storage.local.set({ demobox_copilot_config_v1: { serverUrl, token: 'dbx_cop_essai' } });
    await chrome.runtime.sendMessage({ type: 'CHROME_AGENT_START' });
  }, base);
  await ok('open_tab', { url: `${base}/envoye` });
  tab = context.pages().find((page) => page.url().endsWith('/envoye'));
});

after(async () => {
  await context?.close();
  server?.close();
});

beforeEach(() => {
  received.length = 0;
});

test('a page is read with its elements, its secrets hidden', { skip }, async () => {
  await open('/contact');
  const page = await ok('read_page');
  assert.equal(page.title, 'Contact');
  assert.deepEqual(page.elements.slice(0, 5).map(({ role, label, value }) => [role, label, value]), [
    ['input', 'Nom', 'Ancien nom'], ['textarea', 'Message', undefined], ['select', 'Ville', 'Abidjan'], ['input', 'Jour', undefined], ['input', 'Mot de passe', '••••••'],
  ]);
  assert.deepEqual(page.elements[5], { ...page.elements[5], label: 'Par courriel', checked: false }, 'a box drawn by its label');
  assert.match(page.text_excerpt, /Nous écrire/);
  const further = await ok('scroll', { direction: 'down' });
  assert.deepEqual([further.same_text, further.text_excerpt], [true, undefined], 'the same text is not said again');
});

test('a text takes the place of the old one, wherever it is written', { skip }, async () => {
  await open('/contact');
  const { elements } = await ok('read_page');
  const id = (label) => elements.find((one) => one.label === label).id;
  for (const [label, text] of [['Nom', 'Awa Koné'], ['Message', 'Bonjour,\nà lundi.'], ['Ville', 'Dakar'], ['Jour', '2026-12-31']]) {
    assert.equal((await act('type', { element_id: id(label), text })).ok, true, label);
  }
  await act('type', { element_id: id('Nom'), text: ' (bis)', clear: false });
  assert.deepEqual(await tab.evaluate(() => ['nom', 'message', 'ville', 'jour'].map((name) => document.getElementsByName(name)[0].value)), ['Awa Koné (bis)', 'Bonjour,\nà lundi.', 'dkr', '2026-12-31']);
  assert.match((await act('type', { element_id: id('Ville'), text: 'Lomé' })).error, /Abidjan, Dakar/);
  await open('/client');
  await act('type', { selector: '#ed', text: 'Bonjour Koffi' });
  assert.equal(await tab.locator('#ed').innerText(), 'Bonjour Koffi');
});

test('a button that sends says what it sends, and sends that', { skip }, async () => {
  await open('/contact');
  await tab.locator('.drawn input').check({ force: true });
  const on = await inspect('click', { text: 'Envoyer' });
  assert.deepEqual([on.on, on.submits, on.searches, on.sends.method, on.sends.path, on.sends.by, on.sends.title], ['button', true, false, 'POST', '/contact', 'Envoyer', 'Nous écrire']);
  assert.deepEqual(on.sends.fields, [
    { name: 'Nom', value: 'Ancien nom' }, { name: 'Ville', value: 'Abidjan' }, { name: 'Mot de passe', value: '••••••' }, { name: 'Réponse · Par courriel', value: 'coché' },
  ]);
  assert.deepEqual(received, [], 'nothing leaves while it is looked at');
  const done = await ok('click', { text: 'Envoyer', target: on.target, seen: on.seen });
  assert.equal(done.title, 'Reçu');
  assert.match(received[0], /^POST \/envoye nom=Ancien/);
});

test('Enter sends the form of its field, with the text being written; a search is one', { skip }, async () => {
  await open('/contact');
  const text = { selector: '[name=nom]', text: 'Koffi', submit: true };
  const on = await inspect('type', text);
  assert.deepEqual([on.on, on.submits, on.searches, on.sends.fields[0]], ['text', true, false, { name: 'Nom', value: 'Koffi' }]);
  assert.equal(await tab.locator('[name=nom]').inputValue(), 'Ancien nom');
  await ok('type', { ...text, target: on.target, seen: on.seen });
  assert.match(received[0], /^POST \/envoye nom=Koffi/);

  await open('/contact');
  assert.equal((await inspect('click', { text: 'Chercher' })).searches, true);
  const search = await inspect('type', { selector: '[name=q]', text: 'tarifs', submit: true });
  assert.deepEqual([search.submits, search.searches], [true, true]);
  assert.equal((await inspect('type', { selector: '[name=message]', text: 'x', submit: true })).submits, false, 'Enter in a long text goes to the line');
  assert.equal((await inspect('type', { selector: '[name=cle]', text: 'x' })).sensitive, true);
  await open('/client');
  assert.equal((await inspect('type', { selector: '#room', text: 'Bonjour', submit: true })).searches, false, 'a message box that suggests names');
  assert.equal((await inspect('type', { selector: '#chat', text: 'Bonjour', submit: true })).searches, false, 'a form that a script sends');
  assert.deepEqual([(await inspect('click', { selector: '#go' })).submits, (await inspect('click', { selector: '#go' })).searches], [true, false]);
});

test('a key is really pressed, on what has the focus', { skip }, async () => {
  await open('/client');
  assert.equal((await inspect('press_key', { key: 'Enter' })).on, 'page', 'nothing has the focus');
  await tab.locator('#send').focus();
  for (const key of ['Tab', 'Escape', 'ArrowDown']) await ok('press_key', { key });
  assert.equal(await log(), 'Tab Escape ArrowDown ');
  await tab.locator('#a').focus();
  const on = await inspect('press_key', { key: 'Enter' });
  assert.deepEqual([on.on, on.label], ['button', 'Supprimer']);
  await ok('press_key', { key: 'Enter', target: on.target, seen: on.seen });
  assert.match(await log(), /Enter supprimé/);
});

test('what is around a button says what it is about', { skip }, async () => {
  await open('/client');
  const row = await inspect('click', { selector: '#b' });
  assert.deepEqual([row.label, row.sends.title, row.sends.about, row.sends.fields], ['Supprimer', 'Factures', 'Facture 1202 Durand il y a 5 minutes', []]);
  const message = await inspect('click', { selector: '#send' });
  assert.deepEqual(message.sends.fields, [{ name: 'Corps du message', value: 'Bonjour Awa' }]);
  assert.equal(message.sends.about, 'Awa Koné <awa@exemple.ci>', 'whom it goes to, which is no field; nothing that the card says already');
  await open('/contact');
  assert.equal((await inspect('click', { text: 'Envoyer' })).sends.about, '');
  assert.equal(message.sends.title, 'Nouveau message');
});

test('what each thing is', { skip }, async () => {
  await open('/client');
  const link = await inspect('click', { text: 'Écrire' });
  assert.deepEqual([link.on, link.href, link.submits], ['link', `${base}/contact`, false]);
  assert.deepEqual([(await inspect('click', { selector: '#hash' })).href, (await inspect('click', { selector: '#hash' })).label], ['', 'Tout supprimer']);
  assert.deepEqual((await inspect('click', { selector: '#mute' })).says, [], 'a button that says nothing');
  assert.equal((await inspect('click', { selector: '#menu' })).opens, true);
  const other = await inspect('click', { selector: 'iframe' });
  assert.deepEqual([other.on, other.says], ['closed', []], 'the page of another');
  const box = await tab.locator('own-button').boundingBox();
  assert.equal((await inspect('click', { x: Math.round(box.x + box.width / 2), y: Math.round(box.y + box.height / 2) })).label, 'Publier', 'inside a component');
  await open('/contact');
  assert.deepEqual([(await inspect('click', { text: 'Par courriel' })).on, (await inspect('click', { selector: '.drawn' })).on], ['box', 'box']);
  await open('/cookies');
  assert.deepEqual([(await inspect('click', { selector: '#yes' })).cookies, (await inspect('click', { selector: '#pay' })).cookies], [true, false]);
});

test('nothing is done on a page that says something else, nor without having been looked at', { skip }, async () => {
  await open('/client');
  const looked = await inspect('click', { selector: '#b' });
  const go = { selector: '#b', target: looked.target, seen: looked.seen };
  assert.match((await run('click', { selector: '#b' })).error, /refusé/);
  await tab.evaluate(() => { document.getElementById('who').textContent = 'Diallo'; });
  assert.match((await run('click', go)).error, /a changé/, 'the same button, on the line of someone else');
  assert.equal(await log(), '');

  // The minutes go by: it is still the same line.
  await tab.evaluate(() => { document.getElementById('who').textContent = 'Durand'; document.getElementById('ago').textContent = '6'; });
  assert.equal((await run('click', go)).ok, true);
  assert.equal(await log(), 'supprimé ');

  assert.match((await run('inspect', { gesture: 'click', selector: '#under' })).error, /recouvert/);
  await open('/client');
  assert.match((await run('click', go)).error, /a changé/, 'another page');
});

test('a question of the page is told, and left to the creator', { skip }, async () => {
  await open('/client');
  const asked = new Promise((done) => { tab.once('dialog', done); });
  const done = await act('click', { selector: '#ask' });
  assert.deepEqual([done.ok, done.result.question], [true, 'Tout effacer ?']);
  assert.match((await run('read_page')).error, /Tout effacer/);
  await (await asked).accept();
  assert.equal((await run('read_page')).ok, true);
  assert.equal(await log(), 'effacé ');
});

test('a link that opens another tab keeps it in the group', { skip }, async () => {
  await open('/client');
  const { tabs } = await ok('list_tabs');
  const opened = (await act('click', { selector: '#other' })).result.tabs;
  assert.equal(opened.length, tabs.length + 1);
  await context.pages().at(-1).close();
});

test('several looks can wait for their yes together', { skip }, async () => {
  await open('/client');
  const [first, second] = [await inspect('click', { selector: '#a' }), await inspect('click', { selector: '#mute' })];
  assert.equal((await run('click', { selector: '#a', target: first.target, seen: first.seen })).ok, true);
  assert.equal((await run('click', { selector: '#mute', target: second.target, seen: second.seen })).ok, true);
  assert.equal(await log(), 'supprimé muet ');
});

test('a page that did not load is told as such', { skip }, async () => {
  assert.match((await ok('navigate', { url: 'http://127.0.0.1:65001/' })).note, /ne s’est pas affichée/);
});

test('a picture is whole', { skip }, async () => {
  await open('/client');
  const picture = Buffer.from((await ok('screenshot')).screenshot_base64, 'base64');
  assert.deepEqual([picture.readUInt16BE(0), picture.readUInt16BE(picture.length - 2)], [0xffd8, 0xffd9]);
});
