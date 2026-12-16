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
} from '../src/policy.js';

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
