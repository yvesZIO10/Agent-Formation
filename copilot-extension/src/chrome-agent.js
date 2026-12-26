/**
 * DemoBox Chrome Agent — Claude-in-Chrome style grouped-tab pilotage.
 *
 * Security invariants:
 * - Operates ONLY on tabs belonging to the dedicated orange "DemoBox" tab group.
 * - Never reads or modifies any personal/ungrouped tab outside the DemoBox group.
 * - Rejects chrome://, edge://, file://, javascript:, data:, about:, chrome-extension:// URLs.
 * - Masks password, payment (cc-number/iban/cvv), and [data-pii]/[data-sensitive] DOM fields.
 * - Says to the server what a click, a text or a key is about to touch (`inspect`), then makes that gesture on that very
 *   element: if the page says something else meanwhile, it stops. The server is the one that judges what needs a yes.
 * - Detaches all chrome.debugger sessions immediately on stop or group close.
 */

export const AGENT_GROUP_TITLE = 'DemoBox';
export const AGENT_GROUP_COLOR = 'orange';
const AGENT_STATE_KEY = 'demobox_chrome_agent_enabled_v1';

const SENSITIVE_QUERY_KEYS = new Set([
  'token',
  'access_token',
  'id_token',
  'refresh_token',
  'code',
  'key',
  'api_key',
  'apikey',
  'secret',
  'password',
  'passwd',
  'auth',
  'session',
  'sig',
  'signature',
]);

/** As a keyboard sends them: without its code a key is announced to the page, but does nothing. */
const KEYS = {
  Enter: { code: 'Enter', windowsVirtualKeyCode: 13, text: '\r' },
  Space: { key: ' ', code: 'Space', windowsVirtualKeyCode: 32, text: ' ' },
  ' ': { code: 'Space', windowsVirtualKeyCode: 32, text: ' ' },
  Escape: { code: 'Escape', windowsVirtualKeyCode: 27 },
  Tab: { code: 'Tab', windowsVirtualKeyCode: 9 },
  Backspace: { code: 'Backspace', windowsVirtualKeyCode: 8 },
  Delete: { code: 'Delete', windowsVirtualKeyCode: 46 },
  ArrowLeft: { code: 'ArrowLeft', windowsVirtualKeyCode: 37 },
  ArrowUp: { code: 'ArrowUp', windowsVirtualKeyCode: 38 },
  ArrowRight: { code: 'ArrowRight', windowsVirtualKeyCode: 39 },
  ArrowDown: { code: 'ArrowDown', windowsVirtualKeyCode: 40 },
  Home: { code: 'Home', windowsVirtualKeyCode: 36 },
  End: { code: 'End', windowsVirtualKeyCode: 35 },
  PageUp: { code: 'PageUp', windowsVirtualKeyCode: 33 },
  PageDown: { code: 'PageDown', windowsVirtualKeyCode: 34 },
};
/** They only move about in a page. The others may send, tick or delete: the server hears first what they are on. */
export const MOVES = new Set(['Escape', 'Tab', 'ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Home', 'End', 'PageUp', 'PageDown']);

const CHANGED = 'La page a changé entre-temps : rien n’a été fait.';
/** « il y a 5 minutes », near a button, says something else a minute later, and is still about the same thing. */
const PASSING = /(il y a )?\d+\s*(s|sec|secondes?|seconds?|min|mins|minutes?|h|hours?|heures?)\b( ago)?|à l[’']instant|just now|maintenant/gi;

/**
 * Validates that a target URL is strictly http:// or https:// with a valid host.
 */
export function validateAgentUrl(rawUrl) {
  const trimmed = String(rawUrl || '').trim();
  if (!trimmed || trimmed.length > 2048) {
    throw new Error('Adresse web invalide (http:// ou https:// requis).');
  }
  let parsed;
  try {
    parsed = new URL(trimmed);
  } catch {
    throw new Error('Adresse web malformée.');
  }
  if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
    throw new Error(`Protocole refusé (${parsed.protocol}) : seules les adresses http:// et https:// sont autorisées.`);
  }
  if (!parsed.hostname) {
    throw new Error('Nom de domaine manquant.');
  }
  return parsed.href;
}

/**
 * Strips sensitive query parameters before reporting a tab URL back to DemoBox.
 */
export function sanitizeAgentTabUrl(rawUrl) {
  const trimmed = String(rawUrl || '').trim();
  if (!trimmed) return '';
  try {
    const parsed = new URL(trimmed);
    if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') return '';
    const clean = new URL(`${parsed.protocol}//${parsed.host}${parsed.pathname}`);
    for (const [k, v] of parsed.searchParams.entries()) {
      if (!SENSITIVE_QUERY_KEYS.has(String(k).toLowerCase())) {
        clean.searchParams.append(k, v);
      }
    }
    return clean.href.slice(0, 1024);
  } catch {
    return '';
  }
}

/**
 * Filters and normalizes raw Chrome tabs to ONLY those inside `targetGroupId`.
 */
export function normalizeGroupedTabs(rawTabs, targetGroupId) {
  if (!Array.isArray(rawTabs) || targetGroupId === null || targetGroupId === undefined || targetGroupId < 0) {
    return [];
  }
  const out = [];
  for (const tab of rawTabs) {
    if (!tab || tab.groupId !== targetGroupId || typeof tab.id !== 'number') continue;
    if (out.length >= 20) break;
    const cleanUrl = sanitizeAgentTabUrl(tab.url || tab.pendingUrl || '');
    let host = '';
    try {
      host = cleanUrl ? new URL(cleanUrl).hostname.toLowerCase() : '';
    } catch {
      host = '';
    }
    out.push({
      tab_id: tab.id,
      title: String(tab.title || host || 'Onglet').trim().slice(0, 140),
      url: cleanUrl,
      host,
      active: Boolean(tab.active),
      group_id: targetGroupId,
    });
  }
  return out;
}

/**
 * All that is done inside a page, in the world of the extension, which the scripts of the page neither see nor change. It
 * is sent there alone: it uses nothing else of this file.
 *
 * - `read`: the page, and its elements by number.
 * - `aim`: what a gesture is about to touch and what it would send, before it is made.
 * - `again`: the same element, for the gesture itself, which `press` makes when the mouse of the browser cannot.
 * - `write`: the text, when the keyboard of the browser did not get it in.
 */
export function inPage({ job, payload = {}, stamp = null }) {
  const EDITED = '[contenteditable=""], [contenteditable="true"], [contenteditable="plaintext-only"]';
  const TEXT = `textarea, ${EDITED}, [role="textbox"], [role="searchbox"], input:not([type="checkbox"], [type="radio"], [type="button"], [type="submit"], [type="reset"], [type="image"], [type="file"], [type="range"], [type="color"], [type="hidden"])`;
  const FIELDS = `${TEXT}, select, input[type="checkbox"], input[type="radio"], input[type="file"]`;
  const ROLES = ['button', 'link', 'tab', 'menuitem', 'menuitemcheckbox', 'menuitemradio', 'option', 'checkbox', 'switch', 'radio', 'combobox', 'treeitem'].map((role) => `[role="${role}"]`).join(', ');
  const CONTROLS = `a[href], button, summary, select, input:not([type="hidden"]), ${TEXT}, ${ROLES}`;
  // What a button is about: the window, the line or the form it belongs to.
  const BOXES = 'dialog, [role="dialog"], [role="alertdialog"], form, fieldset, tr, [role="row"], li, [role="listitem"], article, section, footer, [role="region"]';
  const HEADS = 'h1, h2, h3, h4, [role="heading"], header, legend, caption';
  const SEARCH = /search|recherch|cherch|query|keyword|mots?.?cl|filtr|^[qs]$/i;
  // A message box may bear the name of its room (« Message à recherche »), and suggest names as one types.
  const SEARCHES = /^(search|recherch|cherch|mots?.?cl|filtr|[qs]$)/i;
  const PERSON = /mail|phone|\bt[eé]l|nom\b|name\b|adresse|address/i;
  const SECRET = /password|passwd|mot.?de.?passe|card.?(number|no\b)|num[eé]ro.{0,6}carte|carte.{0,6}(bancaire|bleue|cr[eé]dit)|cc-number|cvv|cvc|cryptogramme|\biban\b|ssn|social.?security|code (pin|secret|re[cç]u|de s[eé]curit[eé])/i;

  const clean = (text, max = 120) => String(text ?? '').replace(/\s+/g, ' ').trim().slice(0, max);
  const words = (el, max) => clean(el.innerText ?? el.textContent, max);
  const over = (el) => el.parentElement ?? el.getRootNode().host;
  /** The first that fits, from an element to the page, out of the components too. */
  const up = (from, fits) => {
    for (let at = from; at instanceof Element; at = over(at)) if (fits(at)) return at;
    return null;
  };
  const deepest = (x, y) => {
    let el = document.elementFromPoint(x, y);
    for (let inner = el; (inner = el?.shadowRoot?.elementFromPoint(x, y)) && inner !== el;) el = inner;
    return el;
  };
  const focused = () => {
    let el = document.activeElement;
    while (el?.shadowRoot?.activeElement) el = el.shadowRoot.activeElement;
    return el ?? document.body;
  };
  const labelOf = (el) => clean([...(el.labels ?? [])].map((label) => {
    const own = label.cloneNode(true);
    own.querySelectorAll('select, textarea, input, button').forEach((inner) => inner.remove());
    return own.textContent;
  }).join(' '));
  const nameOf = (el) => clean(el.getAttribute('aria-label')
    || (el.getAttribute('aria-labelledby') ?? '').split(/\s+/).map((id) => (id && document.getElementById(id)?.textContent) || '').join(' ').trim()
    || labelOf(el) || el.getAttribute('placeholder') || el.getAttribute('title') || (el.matches(FIELDS) && el.getAttribute('name')) || '').replace(/[\s:*]+$/, '');
  /** What a button says to the eye, then to whoever cannot see it; a drawing alone (« × ») comes last. */
  const saysOf = (el) => [...new Set([
    el.tagName === 'INPUT' ? ({ submit: el.value || 'Envoyer', image: el.alt || 'Envoyer', button: el.value, reset: el.value || 'Effacer' }[el.type] ?? '') : el.matches(`select, ${TEXT}`) ? '' : words(el, 200),
    nameOf(el),
    ...[...el.querySelectorAll('img[alt], [aria-label], [title]')].slice(0, 3).map((one) => one.getAttribute('alt') || one.getAttribute('aria-label') || one.getAttribute('title')),
    el.querySelector('svg title')?.textContent,
  ].map((one) => clean(one, 200)).filter(Boolean))].sort((a, b) => /[\p{L}\p{N}]/u.test(b) - /[\p{L}\p{N}]/u.test(a));
  const sensitive = (el) => el.type === 'password'
    || Boolean(el.closest('[data-pii], [data-sensitive]'))
    || /cc-|password|one-time-code/.test((el.getAttribute('autocomplete') ?? '').toLowerCase())
    || SECRET.test(`${el.getAttribute('name') ?? ''} ${el.id} ${el.getAttribute('placeholder') ?? ''} ${nameOf(el)}`);
  const held = (el) => String((el.isContentEditable ? el.innerText : el.value) ?? '');
  const seenBy = (el) => {
    const r = el.getBoundingClientRect();
    return el.checkVisibility({ visibilityProperty: true, opacityProperty: true }) && r.width >= 6 && r.height >= 6
      && r.bottom >= 0 && r.right >= 0 && r.top <= innerHeight && r.left <= innerWidth;
  };

  if (job === 'read') {
    const known = [];
    const places = new Set();
    const elements = [];
    for (const el of document.querySelectorAll(CONTROLS)) {
      if (elements.length >= 100) break;
      // A box drawn by its label keeps the real one out of sight.
      const drawn = seenBy(el) ? el : [...(el.labels ?? [])].find(seenBy);
      if (!drawn) continue;
      const r = drawn.getBoundingClientRect();
      const place = [r.left, r.top, r.width].map((n) => Math.round(n / 8)).join(':');
      if (places.has(place)) continue;
      const field = el.matches(FIELDS);
      const label = clean(field ? nameOf(el) : saysOf(el)[0], 96);
      if (!label && !field && !el.matches('a[href]')) continue;
      places.add(place);
      known.push(el);
      const tag = el.tagName.toLowerCase();
      const value = el.tagName === 'SELECT' ? el.selectedOptions[0]?.text : field ? held(el) : '';
      elements.push({
        id: known.length,
        role: el.getAttribute('role') || (tag === 'a' ? 'link' : tag),
        ...(tag === 'input' ? { type: el.type } : {}),
        label: label || `${tag} ${known.length}`,
        ...(['checkbox', 'radio'].includes(el.type) ? { checked: el.checked } : value ? { value: sensitive(el) ? '••••••' : clean(value, 60) } : {}),
        ...(tag === 'select' ? { options: [...el.options].slice(0, 30).map((one) => clean(one.text, 40)) } : {}),
        ...(field && sensitive(el) ? { sensitive: true } : {}),
        cx: Math.round(r.left + r.width / 2),
        cy: Math.round(r.top + r.height / 2),
      });
    }
    globalThis.__dbxElements = known;
    // After a gesture, the text of the page is said again only if it is another one.
    const text = words(document.body, 6000);
    const same = payload.brief && text === globalThis.__dbxText;
    globalThis.__dbxText = text;
    const scrolls = Math.max(1, document.documentElement.scrollHeight - innerHeight);
    return {
      url: location.href,
      title: clean(document.title, 140),
      headings: [...document.querySelectorAll('h1, h2, h3')].filter(seenBy).slice(0, 10).map((h) => words(h)).filter(Boolean),
      scroll_pct: Math.min(100, Math.max(0, Math.round((scrollY / scrolls) * 100))),
      ...(same ? { same_text: true } : { text_excerpt: text }),
      elements,
    };
  }

  const { gesture, x, y } = payload;
  const pointed = Number.isFinite(x) && Number.isFinite(y);
  const aims = globalThis.__dbxAims ??= new Map();
  const kept = aims.get(stamp);
  const find = () => {
    if (pointed) return deepest(x, y);
    if (payload.element_id) return globalThis.__dbxElements?.[payload.element_id - 1] ?? null;
    if (payload.selector) {
      try {
        return document.querySelector(payload.selector);
      } catch {
        return null;
      }
    }
    if (gesture !== 'click') return focused();
    const wanted = clean(payload.text, 200).toLowerCase();
    const drawn = (el) => el.checkVisibility({ visibilityProperty: true, opacityProperty: true });
    const named = [...document.querySelectorAll(CONTROLS)].filter(drawn).map((el) => [el, saysOf(el).map((one) => one.toLowerCase())]);
    return (named.find(([, says]) => says.includes(wanted)) ?? named.find(([, says]) => says.some((one) => one.includes(wanted))))?.[0]
      ?? [...document.querySelectorAll('body *')].filter((el) => drawn(el) && words(el, 5000).toLowerCase().includes(wanted)).at(-1) ?? null;
  };
  const hit = job === 'aim' ? find() : kept?.hit;
  if (!hit?.isConnected) return null;
  const own = up(hit, (el) => el.tagName === 'LABEL' || el.matches(CONTROLS)) ?? hit;
  const on = own.control ?? own;
  const writes = on.matches(TEXT);

  if (job === 'press') {
    on.click();
    return true;
  }

  if (job === 'write') {
    const bare = (text) => text.replace(/[^\p{L}\p{N}]/gu, '').toLowerCase();
    const took = () => bare(held(on)) === bare(kept.wanted);
    if (!took()) {
      kept.select();
      document.execCommand('insertText', false, payload.text);
    }
    if (!took() && ['date', 'time', 'datetime-local', 'month', 'week', 'number'].includes(on.type)) {
      // These take a whole value only.
      on.value = kept.wanted;
      on.dispatchEvent(new Event('input', { bubbles: true }));
      on.dispatchEvent(new Event('change', { bubbles: true }));
    }
    return { took: took(), value: held(on).slice(0, 200) };
  }

  // ------------------------------------------------ what the gesture is on, as the creator will read it
  const typed = gesture === 'type' ? (payload.clear === false ? held(on) : '') + payload.text : null;
  const valueOf = (el) => {
    const now = el === on && typed !== null ? typed : held(el);
    if (sensitive(el)) return now ? '••••••' : '';
    if (el.tagName === 'SELECT') return typed !== null && el === on ? typed : clean([...el.selectedOptions].map((one) => one.text).join(', '), 200);
    if (el.type === 'checkbox' || el.type === 'radio') return el.checked ? 'coché' : '';
    if (el.type === 'file') return [...el.files].map((one) => one.name).join(', ');
    return now.trim();
  };
  const filled = (box) => [...box.querySelectorAll(FIELDS)].filter((el) => (el.checkVisibility() || el.labels?.length > 0) && valueOf(el) !== '');
  const form = on.form ?? up(on, (el) => el.tagName === 'FORM');
  const holder = form ?? up(on, (el) => el.matches(BOXES) && filled(el).length > 0);
  const inside = holder ? filled(holder) : on !== document.body && writes ? [on] : [];
  const fields = inside.slice(0, 40).map((el) => {
    const value = valueOf(el);
    const group = el.type === 'radio' || el.type === 'checkbox' ? clean(el.closest('fieldset')?.querySelector('legend')?.textContent, 80) : '';
    return { name: [group, nameOf(el)].filter(Boolean).join(' · ') || 'Champ', value: value.slice(0, 2000), ...(value.length > 2000 ? { cut: value.length } : {}) };
  });

  const key = gesture === 'type' ? (payload.submit ? 'Enter' : null) : gesture === 'press_key' ? payload.key : null;
  // The page of another inside this one, a drawing: nothing to read there.
  const closed = on.matches('iframe, frame, object, embed, canvas');
  const says = on === document.body || closed ? [] : writes ? [nameOf(on)].filter(Boolean) : saysOf(on);
  const pressed = gesture === 'click' || (key !== null && !writes);
  const submits = Boolean(form) && ((pressed && on.matches('button, input') && ['submit', 'image'].includes(on.type))
    || (key === 'Enter' && on.tagName === 'INPUT' && !['button', 'reset', 'file'].includes(on.type)));
  const asks = (el) => {
    const about = [el.getAttribute('name') ?? '', el.id, nameOf(el)];
    return !['email', 'tel'].includes(el.type) && !about.some((one) => PERSON.test(one))
      && (el.matches('[type="search"], [role="searchbox"], input[role="combobox"], input[list], input[aria-autocomplete="list"], input[aria-autocomplete="both"]')
        || Boolean(el.closest('[role="search"], search')) || about.some((one) => (el.tagName === 'INPUT' ? SEARCH : SEARCHES).test(one)));
  };
  // Without an address nor a method, a script sends it: a message box looks just like a search then.
  const method = (form?.getAttribute('method') ?? '').toLowerCase();
  const reads = method === 'get' || (method === '' && /^(?!#|javascript:)\S/i.test(form?.getAttribute('action') ?? ''));
  const texts = form ? [...form.querySelectorAll(TEXT)].filter((el) => el.checkVisibility()) : writes ? [on] : [];
  const searches = texts.length === 0 ? Boolean(form) && reads : texts.every(asks) || (Boolean(form) && reads && texts.length === 1 && !PERSON.test(nameOf(texts[0])));

  // The heading it stands under: the last one before it, in the smallest part of the page that has one.
  let head = null;
  up(over(on), (el) => {
    head = [...el.querySelectorAll(HEADS)]
      .filter((one) => !one.contains(on) && one.checkVisibility() && words(one) && (one.tagName !== 'LEGEND' || one.parentElement.contains(on)) && one.compareDocumentPosition(on) & Node.DOCUMENT_POSITION_FOLLOWING)
      .at(-1) ?? null;
    return head !== null;
  });
  // What is written around it, but for what is told already: that heading, the fields, the other buttons.
  let about = '';
  up(over(on), (el) => {
    if (!el.matches(BOXES)) return false;
    const around = [];
    const lines = document.createTreeWalker(el, NodeFilter.SHOW_TEXT);
    while (lines.nextNode()) {
      const at = lines.currentNode.parentElement;
      const told = at.closest(`button, [role="button"], input, select, label, legend, script, style, ${TEXT}`);
      if (!head?.contains(at) && !on.contains(at) && !(told && el.contains(told) && told !== el) && at.checkVisibility()) around.push(lines.currentNode.data);
    }
    about = clean(around.join(' '), 400);
    return about.length > 3 || el.matches('dialog, [role="dialog"], [role="alertdialog"], form');
  });

  const to = on.matches('a[href]') ? String(on.href?.baseVal ?? on.href) : submits && reads ? String(new URL(on.getAttribute('formaction') || form.getAttribute('action') || '', location.href)) : '';
  const shape = on.checkVisibility({ opacityProperty: true }) ? on : [...(on.labels ?? [])].find((one) => one.checkVisibility()) ?? on;
  if (!pointed && on !== document.body) shape.scrollIntoView({ behavior: 'instant', block: 'center', inline: 'nearest' });
  const drawn = pointed ? null : [...shape.getClientRects()].find((r) => r.width > 2 && r.height > 2);
  const at = pointed ? { x, y } : drawn ? { x: Math.round(drawn.left + drawn.width / 2), y: Math.round(drawn.top + drawn.height / 2) } : null;
  const top = at && deepest(at.x, at.y);

  if (job === 'aim') {
    aims.set(stamp, { hit });
    // Several questions may wait for their yes at the same time, not without end.
    if (aims.size > 30) aims.delete(aims.keys().next().value);
  }
  if (job === 'again' && gesture === 'press_key' && on !== document.body && focused() !== hit) hit.focus?.();
  if (job === 'again' && gesture === 'type') {
    const edited = on.isContentEditable;
    kept.wanted = typed;
    kept.select = () => {
      on.focus();
      if (edited) {
        getSelection().selectAllChildren(on);
        if (payload.clear === false) getSelection().collapseToEnd();
      } else if (payload.clear !== false) {
        on.select?.();
      } else {
        try {
          on.setSelectionRange(on.value.length, on.value.length);
        } catch { /* A field without a caret: a date, a number. */ }
      }
    };
    if (on.tagName === 'SELECT') {
      const wanted = clean(payload.text, 200).toLowerCase();
      const option = [...on.options].find((one) => clean(one.text, 200).toLowerCase() === wanted || one.value.toLowerCase() === wanted);
      if (!option) return { missing: [...on.options].slice(0, 30).map((one) => clean(one.text, 40)) };
      on.value = option.value;
      on.dispatchEvent(new Event('input', { bubbles: true }));
      on.dispatchEvent(new Event('change', { bubbles: true }));
      kept.wanted = option.value;
    } else {
      kept.select();
    }
  }
  return {
    ...at,
    label: says[0] ?? '',
    says,
    role: on.getAttribute('role') || on.tagName.toLowerCase(),
    on: on === document.body ? 'page' : closed ? 'closed' : on.tagName === 'SELECT' ? 'list' : writes ? 'text'
      // A box of a form waits for its button. A switch alone acts at once, as a button.
      : form && on.matches('input[type="checkbox"], input[type="radio"], [role="checkbox"], [role="radio"], [role="switch"], [role="option"]') ? 'box'
      // A link that only opens a page; one that a script takes over acts as a button.
      : /^https?:/i.test(to) && !on.matches('[role="button"], [onclick], [data-method], [data-confirm], [data-turbo-method], [data-turbo-confirm]') ? 'link' : 'button',
    submits,
    searches,
    opens: on.matches('[aria-haspopup]:not([aria-haspopup="false"]), summary, select'),
    // Its own window only: a page can wear the word on its body.
    cookies: up(on, (el) => el !== document.body && /cookie|consent|onetrust|didomi|axeptio|tarteaucitron|\bcmp\b|gdpr|rgpd/i.test(`${el.id} ${el.getAttribute('class') ?? ''}`)
      && !el.querySelector('main, [role="main"], nav') && words(el, 4000).length < 3000 && /cookie|traceur/i.test(words(el, 3000))) !== null,
    href: /^https?:/i.test(to) && to.split('#')[0] !== location.href.split('#')[0] ? to : '',
    sensitive: on.matches(FIELDS) && sensitive(on),
    // Something else would get the click.
    covered: gesture === 'click' && (!at || !top || !(up(top, (el) => el === on || el === hit || (el.tagName === 'LABEL' && el.control === on)) || on.contains(top))),
    sends: {
      site: location.host,
      path: location.pathname,
      method: submits && method === 'post' ? 'POST' : '',
      by: says[0] ?? '',
      title: head ? words(head) : '',
      about: about.length > 3 ? about : '',
      fields,
      ...(inside.length > 40 ? { more: inside.length - 40 } : {}),
    },
  };
}

/**
 * Creates the live Chrome Agent controller running inside the Manifest V3 background worker.
 */
export function createChromeAgentController({ loadConfig, notifyUi }) {
  let enabled = false;
  let runningLoop = false;
  let loopTimer = null;
  let trackedGroupId = null;
  let lastAction = null;
  let lastError = null;
  let recentLogs = [];
  const attachedTabs = new Set();
  /** What a page asks in a window of the browser (« Supprimer ? OK, Annuler »): it stands still until it is answered. */
  const questions = new Map();
  let interrupted = () => {};

  /** A command to a tab, which does not wait for a page that has just asked its question. */
  const send = (tabId, method, params = {}) => Promise.race([
    chrome.debugger.sendCommand({ tabId }, method, params),
    new Promise((done) => { interrupted = done; }),
  ]);

  function pushLog(entry) {
    recentLogs = [{ ts: Date.now(), ...entry }, ...recentLogs].slice(0, 10);
    notifyUi?.({ type: 'CHROME_AGENT_UPDATE', status: getSnapshot() });
  }

  function getSnapshot() {
    return {
      enabled,
      groupId: trackedGroupId,
      groupTitle: AGENT_GROUP_TITLE,
      lastAction,
      lastError,
      recentLogs,
    };
  }

  async function findDemoBoxGroupId() {
    if (!chrome?.tabGroups?.query) return null;
    try {
      const groups = await chrome.tabGroups.query({ title: AGENT_GROUP_TITLE });
      if (Array.isArray(groups) && groups.length > 0) {
        // Prefer previously tracked group if it still exists
        const existing = groups.find((g) => g.id === trackedGroupId);
        trackedGroupId = existing ? existing.id : groups[0].id;
        return trackedGroupId;
      }
    } catch {
      // tabGroups permission might not be granted yet.
    }
    trackedGroupId = null;
    return null;
  }

  async function listGroupedTabs() {
    const groupId = await findDemoBoxGroupId();
    if (groupId === null || !chrome?.tabs?.query) return [];
    try {
      const all = await chrome.tabs.query({ groupId });
      return normalizeGroupedTabs(all, groupId);
    } catch {
      return [];
    }
  }

  async function ensureTabInDemoBoxGroup(tabId) {
    const existingGroupId = await findDemoBoxGroupId();
    const opts = existingGroupId !== null
      ? { groupId: existingGroupId, tabIds: [tabId] }
      : { tabIds: [tabId] };
    const groupId = await chrome.tabs.group(opts);
    trackedGroupId = groupId;
    if (chrome?.tabGroups?.update) {
      await chrome.tabGroups.update(groupId, {
        title: AGENT_GROUP_TITLE,
        color: AGENT_GROUP_COLOR,
        collapsed: false,
      }).catch(() => {});
    }
    return groupId;
  }

  async function assertTabInDemoBoxGroup(tabId) {
    const groupId = await findDemoBoxGroupId();
    if (groupId === null) {
      throw new Error('Aucun groupe d’onglets « DemoBox » n’est encore ouvert. Utilisez open_tab ou ajoutez un onglet au groupe.');
    }
    const tab = await chrome.tabs.get(tabId).catch(() => null);
    if (!tab || tab.groupId !== groupId) {
      throw new Error('Sécurité : cet onglet n’appartient pas au groupe orange « DemoBox ».');
    }
    return tab;
  }

  async function resolveTargetTab(payload) {
    const tabs = await listGroupedTabs();
    if (tabs.length === 0) {
      throw new Error('Aucun onglet dans le groupe « DemoBox ». Ouvrez d’abord un onglet avec open_tab.');
    }
    if (payload?.tab_id) {
      const match = tabs.find((t) => t.tab_id === Number(payload.tab_id));
      if (!match) {
        throw new Error(`Onglet #${payload.tab_id} introuvable dans le groupe orange « DemoBox ».`);
      }
      return assertTabInDemoBoxGroup(match.tab_id);
    }
    const active = tabs.find((t) => t.active) || tabs[tabs.length - 1];
    return assertTabInDemoBoxGroup(active.tab_id);
  }

  async function waitForTabLoad(tabId, timeoutMs = 8000) {
    const start = Date.now();
    while (Date.now() - start < timeoutMs) {
      const t = await chrome.tabs.get(tabId).catch(() => null);
      if (!t) return null;
      if (t.status === 'complete') return t;
      await new Promise((r) => setTimeout(r, 180));
    }
    return chrome.tabs.get(tabId).catch(() => null);
  }

  async function ensureDebuggerAttached(tabId) {
    if (!chrome?.debugger?.attach) return false;
    if (attachedTabs.has(tabId)) return true;
    try {
      await chrome.debugger.attach({ tabId }, '1.3');
      attachedTabs.add(tabId);
      await chrome.debugger.sendCommand({ tabId }, 'Page.enable').catch(() => {});
      return true;
    } catch (err) {
      if (String(err?.message || '').toLowerCase().includes('already attached')) {
        attachedTabs.add(tabId);
        return true;
      }
      return false;
    }
  }

  async function detachAllDebuggers() {
    if (!chrome?.debugger?.detach) {
      attachedTabs.clear();
      return;
    }
    for (const tabId of Array.from(attachedTabs)) {
      await chrome.debugger.detach({ tabId }).catch(() => {});
      attachedTabs.delete(tabId);
    }
  }

  /** Runs a job of inPage in a tab. Null: what it looks for is no longer there. */
  async function inTab(tabId, ask) {
    try {
      const [{ result } = {}] = await chrome.scripting.executeScript({ target: { tabId }, func: inPage, args: [ask] });
      return result ?? null;
    } catch (err) {
      if (/permission|cannot access/i.test(String(err?.message))) {
        throw new Error('L’extension DemoBox n’a pas le droit de lire cette page. Le créateur l’accorde dans le panneau de l’extension : il arrête l’agent, puis clique sur « Activer l’agent Chrome » et accepte.');
      }
      if (/error page/i.test(String(err?.message))) {
        throw new Error('Cette page ne s’est pas affichée : Chrome montre une page d’erreur à la place (site injoignable, ou adresse fausse).');
      }
      throw err;
    }
  }

  async function readPageDom(tabId, brief = false) {
    return (await inTab(tabId, { job: 'read', payload: { brief } })) || {};
  }

  /** What a gesture is on, and its mark: the same words, the same fields, the same line of the page. */
  async function aim(tabId, payload, stamp, again = false) {
    const found = await inTab(tabId, { job: again ? 'again' : 'aim', payload, stamp });
    if (!found) {
      throw new Error(again ? CHANGED : 'Cet élément n’est pas sur la page.');
    }
    if (found.missing) {
      throw new Error(`Cette liste n’a pas ce choix. Elle propose : ${found.missing.join(', ')}.`);
    }
    if (found.covered) {
      throw new Error('Cet élément est caché ou recouvert par autre chose sur la page : rien n’a été cliqué.');
    }
    const says = JSON.stringify([found.says, found.submits, { ...found.sends, about: found.sends.about.replace(PASSING, '') }]);
    const bytes = new Uint8Array(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(says)));
    const seen = [...bytes].map((byte) => byte.toString(16).padStart(2, '0')).join('');
    if (again && seen !== payload.seen) {
      throw new Error(CHANGED);
    }
    return { ...found, seen };
  }

  async function pressKey(tabId, key) {
    if (!(await ensureDebuggerAttached(tabId))) {
      throw new Error('Chrome n’a pas laissé l’extension appuyer sur cette touche : rien n’a été fait.');
    }
    const { text, ...own } = { key, ...KEYS[key] };
    await send(tabId, 'Input.dispatchKeyEvent', { type: text ? 'keyDown' : 'rawKeyDown', ...own, ...(text ? { text } : {}) });
    await send(tabId, 'Input.dispatchKeyEvent', { type: 'keyUp', ...own });
  }

  /** The page once it has followed: where it went, what it shows. */
  async function after(tabId, did) {
    await new Promise((r) => setTimeout(r, 450));
    if (questions.has(tabId)) {
      return { tab_id: tabId, ...did, question: questions.get(tabId), note: 'La page attend la réponse à cette question dans une fenêtre de Chrome : c’est au créateur d’y répondre, sur son écran.', tabs: await listGroupedTabs() };
    }
    await waitForTabLoad(tabId, 8000);
    const dom = await readPageDom(tabId, true).catch((err) => ({ note: err.message }));
    const tab = await chrome.tabs.get(tabId).catch(() => null);
    return { tab_id: tabId, ...did, ...dom, url: sanitizeAgentTabUrl(dom.url || tab?.url || ''), title: dom.title || String(tab?.title || '').slice(0, 140), tabs: await listGroupedTabs() };
  }

  async function executeCommand(cmd) {
    const action = String(cmd.action || '').toLowerCase();
    const payload = cmd.payload || {};
    lastAction = action;
    lastError = null;
    pushLog({ action, status: 'running' });

    if (action === 'list_tabs') {
      const tabs = await listGroupedTabs();
      return { tabs, tabs_count: tabs.length };
    }

    if (action === 'open_tab') {
      const safeUrl = validateAgentUrl(payload.url);
      const tab = await chrome.tabs.create({ url: safeUrl, active: payload.active !== false });
      await ensureTabInDemoBoxGroup(tab.id);
      return after(tab.id, { group_title: AGENT_GROUP_TITLE });
    }

    if (action === 'close_group') {
      const tabs = await listGroupedTabs();
      await detachAllDebuggers();
      const ids = tabs.map((t) => t.tab_id);
      if (ids.length > 0) {
        await chrome.tabs.remove(ids).catch(() => {});
      }
      trackedGroupId = null;
      return { closed_count: ids.length, tabs: [] };
    }

    const tab = await resolveTargetTab(payload);
    const tabId = tab.id;
    if (questions.has(tabId) && action !== 'switch_tab') {
      throw new Error(`La page attend une réponse à « ${questions.get(tabId)} » dans une fenêtre de Chrome : c’est au créateur d’y répondre, sur son écran.`);
    }

    if (action === 'switch_tab') {
      await chrome.tabs.update(tabId, { active: true });
      if (tab.windowId) {
        await chrome.windows.update(tab.windowId, { focused: true }).catch(() => {});
      }
      const tabs = await listGroupedTabs();
      return { tab_id: tabId, url: sanitizeAgentTabUrl(tab.url || ''), title: tab.title || '', tabs };
    }

    if (action === 'navigate') {
      const safeUrl = validateAgentUrl(payload.url);
      await chrome.tabs.update(tabId, { url: safeUrl, active: true });
      return after(tabId, {});
    }

    if (action === 'read_page') {
      const dom = await readPageDom(tabId);
      const tabs = await listGroupedTabs();
      return { tab_id: tabId, ...dom, url: sanitizeAgentTabUrl(dom.url || tab.url || ''), tabs };
    }

    if (action === 'scroll') {
      await chrome.scripting.executeScript({
        target: { tabId },
        args: [payload.direction || '', Number(payload.delta_x || 0), Number(payload.delta_y || 520)],
        func: (dir, dx, dy) => {
          if (dir === 'top') window.scrollTo({ top: 0, behavior: 'smooth' });
          else if (dir === 'bottom') window.scrollTo({ top: document.body.scrollHeight, behavior: 'smooth' });
          else if (dir === 'up') window.scrollBy({ top: -Math.abs(dy || 520), behavior: 'smooth' });
          else if (dir === 'down') window.scrollBy({ top: Math.abs(dy || 520), behavior: 'smooth' });
          else window.scrollBy({ left: dx, top: dy, behavior: 'smooth' });
        },
      });
      await new Promise((r) => setTimeout(r, 350));
      const dom = await readPageDom(tabId, true);
      return { tab_id: tabId, scrolled: true, ...dom, url: sanitizeAgentTabUrl(dom.url || '') };
    }

    if (action === 'inspect') {
      const target = crypto.randomUUID();
      const { x, y, ...found } = await aim(tabId, payload, target);
      return { tab_id: tabId, target, ...found };
    }

    if (action === 'press_key' && MOVES.has(payload.key)) {
      await pressKey(tabId, payload.key);
      return after(tabId, { key: payload.key });
    }

    // From here on, a gesture is made on what the server was told of, and nowhere else.
    if (['click', 'type', 'press_key'].includes(action)) {
      if (!payload.target || !payload.seen) {
        throw new Error('Geste refusé : la plateforme n’a pas demandé avant ce qu’il touche.');
      }
      const on = await aim(tabId, { ...payload, gesture: action }, payload.target, true);
      if (action === 'press_key') {
        await pressKey(tabId, payload.key);
        return after(tabId, { key: payload.key });
      }
      if (action === 'click') {
        if (await ensureDebuggerAttached(tabId)) {
          for (const type of ['mouseMoved', 'mousePressed', 'mouseReleased']) {
            await send(tabId, 'Input.dispatchMouseEvent', { type, x: on.x, y: on.y, ...(type === 'mouseMoved' ? {} : { button: 'left', clickCount: 1 }) });
          }
        } else {
          await inTab(tabId, { job: 'press', stamp: payload.target });
        }
        return after(tabId, { clicked: on.label });
      }
      if (on.on !== 'list' && await ensureDebuggerAttached(tabId)) {
        await send(tabId, 'Input.insertText', { text: payload.text });
      }
      // In a frame of another site, what was written cannot be read again.
      const wrote = on.on === 'button' ? { took: false } : await inTab(tabId, { job: 'write', payload, stamp: payload.target });
      if (!payload.submit) {
        return { tab_id: tabId, typed: true, field: on.label, ...(on.sensitive || !wrote ? {} : { value: wrote.value, ...(wrote.took ? {} : { note: 'Le champ ne contient pas exactement ce texte : vérifie-le.' }) }), tabs: await listGroupedTabs() };
      }
      if (!wrote?.took) {
        throw new Error('Le champ n’a pas gardé le texte prévu : rien n’a été envoyé.');
      }
      await pressKey(tabId, 'Enter');
      return after(tabId, { typed: true, field: on.label, submitted: true });
    }

    if (action === 'screenshot') {
      if (!(await ensureDebuggerAttached(tabId))) {
        throw new Error('Chrome n’a pas laissé l’extension prendre une image de cette page.');
      }
      let picture = '';
      // Sharp when it fits in an answer, lighter when it does not: never cut, a cut picture cannot be opened.
      for (const quality of [70, 45, 25, 10]) {
        picture = (await send(tabId, 'Page.captureScreenshot', { format: 'jpeg', quality }))?.data ?? '';
        if (picture.length <= 240_000) break;
      }
      if (picture === '' || picture.length > 240_000) {
        throw new Error('L’image de cette page est trop lourde.');
      }
      return { tab_id: tabId, url: sanitizeAgentTabUrl(tab.url || ''), title: tab.title || '', screenshot_base64: picture };
    }

    throw new Error(`Action inconnue : ${action}`);
  }

  async function heartbeatOnce() {
    if (!enabled) return false;
    const cfg = await loadConfig();
    if (!cfg?.token || !cfg?.serverUrl) {
      return false;
    }

    const tabs = await listGroupedTabs();
    const extVersion = chrome?.runtime?.getManifest?.()?.version || '1.3.0';
    const resp = await fetch(`${cfg.serverUrl}/api/copilot/ext/agent/heartbeat`, {
      method: 'POST',
      headers: {
        Authorization: `Bearer ${cfg.token}`,
        'Content-Type': 'application/json',
        Accept: 'application/json',
      },
      body: JSON.stringify({
        status: 'online',
        label: 'Chrome',
        tab_group_title: AGENT_GROUP_TITLE,
        extension_version: extVersion,
        tabs,
      }),
    });

    if (resp.status === 401 || resp.status === 403) {
      const body = await resp.json().catch(() => ({}));
      lastError = body?.message || 'Clé invalide ou accès refusé.';
      await stop();
      return false;
    }
    if (!resp.ok) {
      return false;
    }

    const body = await resp.json().catch(() => ({}));
    const cmd = body?.data?.command || null;
    if (!cmd || !cmd.id) {
      return false;
    }

    let ok = true;
    let result = {};
    let errorMsg = null;
    try {
      result = await executeCommand(cmd);
      pushLog({ action: cmd.action, status: 'completed' });
    } catch (err) {
      ok = false;
      errorMsg = err?.message || 'Erreur lors de l’exécution dans Chrome.';
      lastError = errorMsg;
      pushLog({ action: cmd.action, status: 'failed', error: errorMsg });
    }

    await fetch(`${cfg.serverUrl}/api/copilot/ext/agent/commands/${encodeURIComponent(cmd.id)}/result`, {
      method: 'POST',
      headers: {
        Authorization: `Bearer ${cfg.token}`,
        'Content-Type': 'application/json',
        Accept: 'application/json',
      },
      body: JSON.stringify({ ok, result, error: errorMsg }),
    }).catch(() => {});

    return true;
  }

  function scheduleNext(delayMs) {
    if (!enabled) return;
    if (loopTimer) clearTimeout(loopTimer);
    loopTimer = setTimeout(async () => {
      loopTimer = null;
      if (!enabled || runningLoop) return;
      runningLoop = true;
      let hadWork = false;
      try {
        hadWork = await heartbeatOnce();
      } catch (err) {
        lastError = err?.message || 'Erreur réseau temporaire.';
      } finally {
        runningLoop = false;
      }
      scheduleNext(hadWork ? 450 : 1500);
    }, delayMs);
  }

  async function start() {
    enabled = true;
    lastError = null;
    await chrome.storage.local.set({ [AGENT_STATE_KEY]: true });
    pushLog({ action: 'start', status: 'online' });
    scheduleNext(50);
    return getState();
  }

  async function stop() {
    enabled = false;
    if (loopTimer) {
      clearTimeout(loopTimer);
      loopTimer = null;
    }
    await detachAllDebuggers();
    await chrome.storage.local.set({ [AGENT_STATE_KEY]: false }).catch(() => {});
    // Best-effort notify server offline immediately
    try {
      const cfg = await loadConfig();
      if (cfg?.token && cfg?.serverUrl) {
        await fetch(`${cfg.serverUrl}/api/copilot/ext/agent/heartbeat`, {
          method: 'POST',
          headers: {
            Authorization: `Bearer ${cfg.token}`,
            'Content-Type': 'application/json',
            Accept: 'application/json',
          },
          body: JSON.stringify({ status: 'offline', tabs: [] }),
        }).catch(() => {});
      }
    } catch {
      // Ignore offline notification failures.
    }
    notifyUi?.({ type: 'CHROME_AGENT_UPDATE', status: getSnapshot() });
    return getState();
  }

  async function adoptActiveTab() {
    const [tab] = await chrome.tabs.query({ active: true, currentWindow: true });
    if (!tab?.id || !/^https?:\/\//i.test(tab.url || '')) {
      throw new Error('Ouvrez d’abord une page web http(s) dans l’onglet actif avant de l’ajouter au groupe DemoBox.');
    }
    await ensureTabInDemoBoxGroup(tab.id);
    const tabs = await listGroupedTabs();
    pushLog({ action: 'adopt_tab', status: 'completed' });
    if (enabled) {
      heartbeatOnce().catch(() => {});
    }
    return { tabs, groupId: trackedGroupId };
  }

  async function getState() {
    const tabs = await listGroupedTabs();
    return { ...getSnapshot(), tabs };
  }

  // Restore active state if service worker woke up
  chrome?.storage?.local?.get(AGENT_STATE_KEY).then((res) => {
    if (res?.[AGENT_STATE_KEY] === true) {
      enabled = true;
      scheduleNext(200);
    }
  }).catch(() => {});

  // Keep debugger tracking clean when tabs close or user clicks Chrome's "Cancel" banner
  chrome?.debugger?.onDetach?.addListener((source) => {
    attachedTabs.delete(source?.tabId);
    questions.delete(source?.tabId);
  });
  chrome?.tabs?.onRemoved?.addListener((tabId) => {
    attachedTabs.delete(tabId);
    questions.delete(tabId);
  });
  chrome?.debugger?.onEvent?.addListener(({ tabId }, method, params) => {
    if (method === 'Page.javascriptDialogOpening') {
      questions.set(tabId, String(params?.message ?? '').slice(0, 400));
      interrupted();
    }
    if (method === 'Page.javascriptDialogClosed') questions.delete(tabId);
  });

  return {
    start,
    stop,
    adoptActiveTab,
    getState,
    listGroupedTabs,
    isEnabled: () => enabled,
  };
}
