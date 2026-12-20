import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import {
  normalizeDomainPattern,
  isHostAllowed,
  sanitizeUrlForCopilot,
  isSensitiveElement,
  chromeCookiesToPlaywrightStorageState,
  buildOpenScreenCursorTrack,
  MAX_OPENSCREEN_CURSOR_SAMPLES,
} from '../src/policy.js';
import {
  AGENT_GROUP_COLOR,
  AGENT_GROUP_TITLE,
  isSensitiveElementDescriptor,
  normalizeGroupedTabs,
  sanitizeAgentTabUrl,
  validateAgentUrl,
} from '../src/chrome-agent.js';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const manifestPath = path.resolve(__dirname, '../manifest.json');

test('normalizeDomainPattern normalizes valid domains and rejects overly broad or invalid patterns', () => {
  assert.equal(normalizeDomainPattern('https://CRM.Acme.com/deals/42?secret=1'), 'crm.acme.com');
  assert.equal(normalizeDomainPattern('*.SalesForce.com'), '*.salesforce.com');
  assert.equal(normalizeDomainPattern('erp.entreprise.fr:8443/path'), 'erp.entreprise.fr');

  for (const bad of ['', '*', '*.com', 'localhost', '127.0.0.1', '192.168.1.10', 'not a domain', '-bad.com']) {
    assert.equal(normalizeDomainPattern(bad), null, `Expected null for ${bad}`);
  }
});

test('isHostAllowed enforces strict enterprise allowlist matching', () => {
  const allowlist = ['crm.acme.com', '*.salesforce.com'];

  assert.equal(isHostAllowed('crm.acme.com', allowlist), true);
  assert.equal(isHostAllowed('eu1.salesforce.com', allowlist), true);
  assert.equal(isHostAllowed('sub.eu1.salesforce.com', allowlist), true);

  assert.equal(isHostAllowed('salesforce.com', allowlist), false);
  assert.equal(isHostAllowed('evil-salesforce.com', allowlist), false);
  assert.equal(isHostAllowed('mail.google.com', allowlist), false);
  assert.equal(isHostAllowed('crm.acme.com', []), false);
  assert.equal(isHostAllowed('', allowlist), false);
});

test('sanitizeUrlForCopilot strips query strings, hashes, numeric IDs, UUIDs, and emails client-side', () => {
  const out = sanitizeUrlForCopilot(
    'https://CRM.Acme.com/clients/awa@corp.ci/invoices/98421/doc/550e8400-e29b-41d4-a716-446655440000?token=secret#section',
  );
  assert.deepEqual(out, {
    host: 'crm.acme.com',
    path: '/clients/:id/invoices/:id/doc/:id',
    sanitizedUrl: 'https://crm.acme.com/clients/:id/invoices/:id/doc/:id',
  });

  assert.equal(sanitizeUrlForCopilot('chrome://extensions'), null);
  assert.equal(sanitizeUrlForCopilot('file:///C:/secret.txt'), null);
});

test('isSensitiveElement blocks passwords, payment inputs, and data-pii elements', () => {
  assert.equal(isSensitiveElement({ tagName: 'INPUT', type: 'password' }), true);
  assert.equal(isSensitiveElement({ tagName: 'INPUT', type: 'hidden' }), true);
  assert.equal(isSensitiveElement({ tagName: 'INPUT', type: 'text', autocomplete: 'cc-number' }), true);
  assert.equal(isSensitiveElement({ tagName: 'INPUT', type: 'text', name: 'iban_client' }), true);
  assert.equal(isSensitiveElement({ tagName: 'DIV', dataset: { pii: 'true' } }), true);

  assert.equal(isSensitiveElement({ tagName: 'BUTTON', id: 'btn-new-quote', name: 'submit' }), false);
});

test('manifest.json is Manifest V3 and declares zero screenshot/capture permissions', () => {
  const manifest = JSON.parse(fs.readFileSync(manifestPath, 'utf8'));
  assert.equal(manifest.manifest_version, 3);
  assert.ok(Array.isArray(manifest.permissions));
  assert.equal(manifest.permissions.includes('desktopCapture'), false);
  assert.equal(manifest.permissions.includes('tabCapture'), false);
  assert.equal(manifest.permissions.includes('cookies'), false);
  assert.equal(manifest.side_panel?.default_path, 'src/sidepanel.html');
});

test('content.js enforces full sensitive-element protection (cc-number, iban, data-pii ancestors) and sidepanel.js tracks tab navigation', () => {
  const contentJs = fs.readFileSync(path.resolve(__dirname, '../src/content.js'), 'utf8');
  assert.ok(contentJs.includes('cc-number'), 'content.js must block cc-number');
  assert.ok(contentJs.includes('iban'), 'content.js must block iban');
  assert.ok(contentJs.includes('[data-pii],[data-sensitive]'), 'content.js must check [data-pii],[data-sensitive] ancestors');

  const sidepanelJs = fs.readFileSync(path.resolve(__dirname, '../src/sidepanel.js'), 'utf8');
  assert.ok(sidepanelJs.includes('tabs.onUpdated'), 'sidepanel.js must listen to chrome.tabs.onUpdated');
  assert.ok(sidepanelJs.includes('!state.tab?.allowed'), 'sidepanel.js must re-check state.tab.allowed before highlighting');

  const sidepanelHtml = fs.readFileSync(path.resolve(__dirname, '../src/sidepanel.html'), 'utf8');
  assert.ok(sidepanelHtml.includes('Mon compte'), 'sidepanel.html must direct all roles to Mon compte > Sécurité & accès');
});

test('chromeCookiesToPlaywrightStorageState scopes cookies strictly to target domain and normalizes sameSite', () => {
  const state = chromeCookiesToPlaywrightStorageState(
    [
      { name: 'sid', value: 'abc', domain: '.app.acme.com', path: '/', httpOnly: true, secure: true, sameSite: 'no_restriction', expirationDate: 1900000000 },
      { name: 'root', value: 'xyz', domain: 'acme.com', path: '/', httpOnly: false, secure: true, sameSite: 'strict' },
      { name: 'other', value: 'steal', domain: 'demobox.yves-sieni.com', path: '/' },
      { name: 'tld', value: 'bad', domain: '.com', path: '/' },
    ],
    'https://app.acme.com/dashboard?secret=1',
    [{ name: 'theme', value: 'dark' }],
  );

  assert.equal(state.cookies.length, 2);
  assert.equal(state.cookies[0].name, 'sid');
  assert.equal(state.cookies[0].sameSite, 'None');
  assert.equal(state.cookies[1].name, 'root');
  assert.equal(state.cookies[1].sameSite, 'Strict');
  assert.equal(state.origins.length, 1);
  assert.equal(state.origins[0].origin, 'https://app.acme.com');
  assert.equal(state.origins[0].localStorage[0].name, 'theme');
});

test('manifest.json keeps sensitive Chrome Agent & cookie permissions strictly inside optional_permissions', () => {
  const manifest = JSON.parse(fs.readFileSync(manifestPath, 'utf8'));
  assert.deepEqual(manifest.permissions, ['storage', 'activeTab', 'sidePanel', 'tabs', 'scripting']);
  assert.ok(Array.isArray(manifest.optional_permissions));
  for (const perm of ['cookies', 'tabGroups', 'debugger']) {
    assert.ok(manifest.optional_permissions.includes(perm), `optional_permissions must include ${perm}`);
    assert.equal(manifest.permissions.includes(perm), false, `${perm} must NEVER be mandatory`);
  }
});

test('chrome-agent validates target URLs and strictly blocks dangerous browser schemes', () => {
  assert.equal(AGENT_GROUP_TITLE, 'DemoBox');
  assert.equal(AGENT_GROUP_COLOR, 'orange');

  assert.equal(validateAgentUrl('https://claude.ai/new'), 'https://claude.ai/new');
  assert.equal(validateAgentUrl('http://localhost:3000/app'), 'http://localhost:3000/app');

  for (const bad of [
    '',
    'chrome://settings',
    'edge://extensions',
    'file:///etc/passwd',
    'javascript:alert(1)',
    'data:text/html,<script>alert(1)</script>',
    'about:blank',
    'chrome-extension://abcdef/popup.html',
  ]) {
    assert.throws(() => validateAgentUrl(bad), `Expected rejection for ${bad}`);
  }
});

test('chrome-agent sanitizes sensitive query params and isolates tabs to DemoBox group only', () => {
  assert.equal(
    sanitizeAgentTabUrl('https://recette.avatawork.com/app/chat/123?tab=work&access_token=SECRET&code=999'),
    'https://recette.avatawork.com/app/chat/123?tab=work',
  );
  assert.equal(sanitizeAgentTabUrl('chrome://settings'), '');

  const tabs = normalizeGroupedTabs(
    [
      { id: 10, groupId: 77, title: 'Claude', url: 'https://claude.ai/chat?token=abc', active: false },
      { id: 11, groupId: 77, title: 'Portia', url: 'https://recette.avatawork.com/app/chat/1', active: true },
      { id: 12, groupId: 77, title: 'DemoBox', url: 'https://demobox.yves-sieni.com/app', active: false },
      { id: 99, groupId: -1, title: 'Banque personnelle', url: 'https://bank.example.fr', active: false },
      { id: 100, groupId: 55, title: 'Autre groupe', url: 'https://mail.google.com', active: false },
    ],
    77,
  );

  assert.equal(tabs.length, 3);
  assert.deepEqual(tabs.map((t) => t.tab_id), [10, 11, 12]);
  assert.equal(tabs[0].url, 'https://claude.ai/chat');
  assert.equal(tabs[1].active, true);
  assert.equal(tabs[1].host, 'recette.avatawork.com');
});

test('manifest.json references only existing files on disk (scripts, styles, side panel, icons)', () => {
  const extRoot = path.resolve(__dirname, '..');
  const manifest = JSON.parse(fs.readFileSync(manifestPath, 'utf8'));
  const refs = [];
  if (manifest.background?.service_worker) refs.push(manifest.background.service_worker);
  if (manifest.side_panel?.default_path) refs.push(manifest.side_panel.default_path);
  if (manifest.icons) refs.push(...Object.values(manifest.icons));
  if (manifest.action?.default_icon) {
    refs.push(...(typeof manifest.action.default_icon === 'string'
      ? [manifest.action.default_icon]
      : Object.values(manifest.action.default_icon)));
  }
  for (const cs of manifest.content_scripts || []) {
    for (const f of cs.js || []) refs.push(f);
    for (const f of cs.css || []) refs.push(f);
  }
  assert.ok(refs.length >= 4, 'manifest must declare extension entry files');
  for (const rel of refs) {
    assert.equal(fs.existsSync(path.join(extRoot, rel)), true, `Manifest references missing file: ${rel}`);
  }
});

test('chrome-agent masks sensitive/PII/payment input descriptors', () => {
  assert.equal(isSensitiveElementDescriptor({ type: 'password' }), true);
  assert.equal(isSensitiveElementDescriptor({ type: 'text', autocomplete: 'cc-number' }), true);
  assert.equal(isSensitiveElementDescriptor({ type: 'text', name: 'iban_client' }), true);
  assert.equal(isSensitiveElementDescriptor({ type: 'text', isPii: true }), true);
  assert.equal(isSensitiveElementDescriptor({ type: 'text', name: 'search_query', placeholder: 'Rechercher' }), false);
});

test('buildOpenScreenCursorTrack emits canonical OpenScreen v2 schema, clamps coords, and strips unknown/PII fields', () => {
  const track = buildOpenScreenCursorTrack([
    { timeMs: 1200, cx: 0.425678, cy: 1.4, visible: true, cursorType: 'pointer', interactionType: 'click', label: 'SECRET_PII' },
    { timeMs: 250, cx: -0.5, cy: 0.25, visible: true, cursorType: 'evil-type', interactionType: 'weird' },
    { timeMs: 1290, cx: 0.425678, cy: 0.99, visible: true, cursorType: 'pointer', interactionType: 'mouseup' },
    { timeMs: 1800, cx: 0.5, cy: 0.5, visible: false, cursorType: 'arrow', interactionType: 'move' },
  ], 2000);

  assert.equal(track.version, 2);
  assert.equal(track.provider, 'native');
  assert.deepEqual(track.assets, []);
  assert.equal(track.samples.length, 4);

  // Sorted chronologically with clamped coordinates & allowlisted enums
  assert.deepEqual(track.samples[0], {
    timeMs: 250,
    cx: 0,
    cy: 0.25,
    visible: true,
    assetId: null,
    cursorType: 'arrow',
    interactionType: 'move',
  });
  assert.deepEqual(track.samples[1], {
    timeMs: 1200,
    cx: 0.42568,
    cy: 1,
    visible: true,
    assetId: null,
    cursorType: 'pointer',
    interactionType: 'click',
  });
  assert.equal('label' in track.samples[1], false);
  assert.equal(track.samples[2].interactionType, 'mouseup');
  assert.equal(track.samples[3].visible, false);
});

test('buildOpenScreenCursorTrack downsamples dense moves while preserving all clicks', () => {
  const raw = [];
  for (let i = 0; i < MAX_OPENSCREEN_CURSOR_SAMPLES + 500; i += 1) {
    raw.push({
      timeMs: i * 10,
      cx: (i % 100) / 100,
      cy: 0.5,
      visible: true,
      cursorType: 'arrow',
      interactionType: 'move',
    });
  }
  raw.push({ timeMs: 5000, cx: 0.33, cy: 0.44, visible: true, cursorType: 'pointer', interactionType: 'click' });
  raw.push({ timeMs: 5080, cx: 0.33, cy: 0.44, visible: true, cursorType: 'pointer', interactionType: 'mouseup' });

  const track = buildOpenScreenCursorTrack(raw, 500_000);
  assert.ok(track.samples.length <= MAX_OPENSCREEN_CURSOR_SAMPLES);
  assert.ok(track.samples.some((s) => s.timeMs === 5000 && s.interactionType === 'click'));
  assert.ok(track.samples.some((s) => s.timeMs === 5080 && s.interactionType === 'mouseup'));
});

test('content.js and sidepanel.js wire OpenScreen cursor capture without double OS cursor', () => {
  const contentJs = fs.readFileSync(path.resolve(__dirname, '../src/content.js'), 'utf8');
  assert.ok(contentJs.includes('CAPTURE_CURSOR_BATCH'), 'content.js must batch cursor samples');
  assert.ok(contentJs.includes('mousemove'), 'content.js must track mousemove');
  assert.ok(contentJs.includes('mousedown'), 'content.js must track mousedown');
  assert.ok(contentJs.includes('mouseup'), 'content.js must track mouseup');

  const sidepanelJs = fs.readFileSync(path.resolve(__dirname, '../src/sidepanel.js'), 'utf8');
  assert.ok(sidepanelJs.includes("cursor: 'never'"), 'sidepanel.js must hide OS cursor to avoid double cursor');
  assert.ok(sidepanelJs.includes("fd.append(\n            'cursor_track'") || sidepanelJs.includes("'cursor_track'"), 'sidepanel.js must upload cursor_track');
});
