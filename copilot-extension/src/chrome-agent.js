/**
 * DemoBox Chrome Agent — Claude-in-Chrome style grouped-tab pilotage.
 *
 * Security invariants:
 * - Operates ONLY on tabs belonging to the dedicated orange "DemoBox" tab group.
 * - Never reads or modifies any personal/ungrouped tab outside the DemoBox group.
 * - Rejects chrome://, edge://, file://, javascript:, data:, about:, chrome-extension:// URLs.
 * - Masks password, payment (cc-number/iban/cvv), and [data-pii]/[data-sensitive] DOM fields.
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

const SAFE_KEYS = new Set([
  'Enter', 'Escape', 'Tab', 'Backspace', 'Delete', 'Space', ' ',
  'ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Home', 'End', 'PageUp', 'PageDown',
]);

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
 * Checks whether an input descriptor represents a sensitive/PII/payment field that must be masked.
 */
export function isSensitiveElementDescriptor(desc) {
  if (!desc || typeof desc !== 'object') return false;
  const type = String(desc.type || '').toLowerCase();
  if (type === 'password' || type === 'hidden') return true;
  const ac = String(desc.autocomplete || '').toLowerCase();
  if (ac.includes('cc-') || ac.includes('password') || ac.includes('one-time-code')) return true;
  const name = `${desc.name || ''} ${desc.id || ''} ${desc.placeholder || ''}`.toLowerCase();
  if (/(password|passwd|mot.?de.?passe|card.?number|cc-number|cvv|cvc|iban|ssn|social.?security)/i.test(name)) {
    return true;
  }
  if (desc.isPii === true) return true;
  return false;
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

  async function readPageDom(tabId) {
    const [{ result }] = await chrome.scripting.executeScript({
      target: { tabId },
      func: () => {
        const vw = window.innerWidth || 1280;
        const vh = window.innerHeight || 720;
        const clean = (s, max = 96) => String(s || '').replace(/\s+/g, ' ').trim().slice(0, max);
        const isSensitive = (el) => {
          const tag = el.tagName.toLowerCase();
          const type = tag === 'input' ? (el.getAttribute('type') || 'text').toLowerCase() : '';
          if (type === 'password' || type === 'hidden') return true;
          if (el.closest('[data-pii],[data-sensitive]')) return true;
          const ac = (el.getAttribute('autocomplete') || '').toLowerCase();
          if (ac.includes('cc-') || ac.includes('password') || ac.includes('one-time-code')) return true;
          const sig = `${el.getAttribute('name') || ''} ${el.id || ''} ${el.getAttribute('placeholder') || ''}`.toLowerCase();
          return /(password|passwd|mot.?de.?passe|card.?number|cc-number|cvv|cvc|iban|ssn)/i.test(sig);
        };
        const isVisible = (el) => {
          const st = window.getComputedStyle(el);
          if (!st || st.display === 'none' || st.visibility === 'hidden' || Number(st.opacity) === 0) return false;
          const r = el.getBoundingClientRect();
          return r.width >= 6 && r.height >= 6 && r.bottom >= 0 && r.top <= vh && r.right >= 0 && r.left <= vw;
        };

        const selector = [
          'a[href]', 'button', 'input:not([type="hidden"])', 'textarea', 'select',
          '[role="button"]', '[role="link"]', '[role="tab"]', '[role="menuitem"]',
          '[role="checkbox"]', '[role="switch"]', '[contenteditable="true"]',
        ].join(',');

        const nodes = Array.from(document.querySelectorAll(selector));
        const elements = [];
        const seen = new Set();

        for (const el of nodes) {
          if (elements.length >= 60) break;
          if (!isVisible(el)) continue;
          const r = el.getBoundingClientRect();
          const key = `${Math.round(r.left / 8)}:${Math.round(r.top / 8)}:${Math.round(r.width / 8)}`;
          if (seen.has(key)) continue;
          seen.add(key);

          const tag = el.tagName.toLowerCase();
          const role = el.getAttribute('role') || (tag === 'a' ? 'link' : tag === 'button' ? 'button' : tag);
          const inputType = tag === 'input' ? (el.getAttribute('type') || 'text') : null;
          const sensitive = isSensitive(el);
          const label = clean(
            el.getAttribute('aria-label')
            || el.getAttribute('title')
            || el.getAttribute('placeholder')
            || (el.labels && el.labels[0] ? el.labels[0].innerText : '')
            || el.innerText
            || el.textContent
            || el.getAttribute('name')
            || '',
          );
          if (!label && tag !== 'input' && tag !== 'textarea' && tag !== 'select') continue;

          const id = elements.length + 1;
          el.setAttribute('data-dbx-agent-id', String(id));
          const value = (tag === 'input' || tag === 'textarea' || tag === 'select')
            ? (sensitive ? '••••••' : clean(el.value, 60))
            : '';

          elements.push({
            id,
            role,
            ...(inputType ? { type: inputType } : {}),
            label: label || `${role} #${id}`,
            ...(value ? { value } : {}),
            ...(sensitive ? { sensitive: true } : {}),
            cx: Math.round(r.left + r.width / 2),
            cy: Math.round(r.top + r.height / 2),
          });
        }

        const headings = Array.from(document.querySelectorAll('h1, h2, h3'))
          .filter(isVisible)
          .slice(0, 10)
          .map((h) => clean(h.innerText || h.textContent, 120))
          .filter(Boolean);

        const bodyText = clean(document.body?.innerText || '', 2400);
        const maxScroll = Math.max(1, (document.documentElement.scrollHeight || vh) - vh);
        const scrollPct = Math.min(100, Math.max(0, Math.round((window.scrollY / maxScroll) * 100)));

        return {
          url: location.href,
          title: clean(document.title, 140),
          headings,
          scroll_pct: scrollPct,
          text_excerpt: bodyText,
          elements,
        };
      },
    });
    return result || {};
  }

  async function resolveElementCenter(tabId, payload) {
    if (Number.isFinite(Number(payload.x)) && Number.isFinite(Number(payload.y))) {
      return { x: Number(payload.x), y: Number(payload.y), label: `${payload.x},${payload.y}` };
    }
    const [{ result }] = await chrome.scripting.executeScript({
      target: { tabId },
      args: [payload.element_id ?? null, payload.selector ?? null, payload.text ?? null],
      func: (elId, sel, txt) => {
        let el = null;
        if (elId) {
          el = document.querySelector(`[data-dbx-agent-id="${Number(elId)}"]`);
        }
        if (!el && sel) {
          try { el = document.querySelector(sel); } catch { el = null; }
        }
        if (!el && txt) {
          const q = String(txt).toLowerCase().trim();
          const candidates = document.querySelectorAll('a, button, [role="button"], [role="link"], [role="tab"], input, label, span');
          for (const node of candidates) {
            const label = String(node.getAttribute('aria-label') || node.innerText || node.textContent || '').trim().toLowerCase();
            if (label && label.includes(q)) {
              const r = node.getBoundingClientRect();
              if (r.width >= 4 && r.height >= 4) {
                el = node;
                break;
              }
            }
          }
        }
        if (!el) return null;
        el.scrollIntoView({ behavior: 'instant', block: 'center', inline: 'center' });
        const r = el.getBoundingClientRect();
        return {
          x: Math.round(r.left + r.width / 2),
          y: Math.round(r.top + r.height / 2),
          label: String(el.getAttribute('aria-label') || el.innerText || el.tagName).trim().slice(0, 80),
        };
      },
    });
    return result || null;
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
      const loaded = await waitForTabLoad(tab.id, 8000);
      const tabs = await listGroupedTabs();
      return {
        tab_id: tab.id,
        url: sanitizeAgentTabUrl(loaded?.url || safeUrl),
        title: String(loaded?.title || '').slice(0, 140),
        group_title: AGENT_GROUP_TITLE,
        tabs,
      };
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
      const loaded = await waitForTabLoad(tabId, 8000);
      const tabs = await listGroupedTabs();
      return {
        tab_id: tabId,
        url: sanitizeAgentTabUrl(loaded?.url || safeUrl),
        title: String(loaded?.title || '').slice(0, 140),
        tabs,
      };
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
      const dom = await readPageDom(tabId);
      return { tab_id: tabId, scrolled: true, scroll_pct: dom.scroll_pct, url: sanitizeAgentTabUrl(dom.url || '') };
    }

    if (action === 'click') {
      const pt = await resolveElementCenter(tabId, payload);
      if (!pt) {
        throw new Error('Élément cible introuvable sur la page. Appelez d’abord read_page pour lister les éléments.');
      }
      const cdpOk = await ensureDebuggerAttached(tabId);
      if (cdpOk) {
        await chrome.debugger.sendCommand({ tabId }, 'Input.dispatchMouseEvent', {
          type: 'mouseMoved', x: pt.x, y: pt.y,
        });
        await chrome.debugger.sendCommand({ tabId }, 'Input.dispatchMouseEvent', {
          type: 'mousePressed', x: pt.x, y: pt.y, button: 'left', clickCount: 1,
        });
        await chrome.debugger.sendCommand({ tabId }, 'Input.dispatchMouseEvent', {
          type: 'mouseReleased', x: pt.x, y: pt.y, button: 'left', clickCount: 1,
        });
      } else {
        await chrome.scripting.executeScript({
          target: { tabId },
          args: [pt.x, pt.y],
          func: (x, y) => {
            const el = document.elementFromPoint(x, y);
            if (el) {
              el.focus?.();
              el.click?.();
            }
          },
        });
      }
      await new Promise((r) => setTimeout(r, 450));
      const dom = await readPageDom(tabId);
      const tabs = await listGroupedTabs();
      return { tab_id: tabId, clicked: pt.label, ...dom, url: sanitizeAgentTabUrl(dom.url || ''), tabs };
    }

    if (action === 'type') {
      const text = String(payload.text || '').slice(0, 1000);
      if (payload.element_id || payload.selector) {
        const pt = await resolveElementCenter(tabId, payload);
        if (pt) {
          const cdpOk = await ensureDebuggerAttached(tabId);
          if (cdpOk) {
            await chrome.debugger.sendCommand({ tabId }, 'Input.dispatchMouseEvent', {
              type: 'mousePressed', x: pt.x, y: pt.y, button: 'left', clickCount: 1,
            });
            await chrome.debugger.sendCommand({ tabId }, 'Input.dispatchMouseEvent', {
              type: 'mouseReleased', x: pt.x, y: pt.y, button: 'left', clickCount: 1,
            });
          } else {
            await chrome.scripting.executeScript({
              target: { tabId },
              args: [pt.x, pt.y],
              func: (x, y) => {
                const el = document.elementFromPoint(x, y);
                el?.focus?.();
              },
            });
          }
        }
      }
      const cdpOk = await ensureDebuggerAttached(tabId);
      if (cdpOk) {
        if (payload.clear !== false) {
          await chrome.debugger.sendCommand({ tabId }, 'Input.dispatchKeyEvent', {
            type: 'keyDown', key: 'a', code: 'KeyA', modifiers: 2,
          }).catch(() => {});
          await chrome.debugger.sendCommand({ tabId }, 'Input.dispatchKeyEvent', {
            type: 'keyDown', key: 'Backspace', code: 'Backspace',
          }).catch(() => {});
        }
        await chrome.debugger.sendCommand({ tabId }, 'Input.insertText', { text });
        if (payload.submit) {
          await chrome.debugger.sendCommand({ tabId }, 'Input.dispatchKeyEvent', {
            type: 'keyDown', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13,
          });
          await chrome.debugger.sendCommand({ tabId }, 'Input.dispatchKeyEvent', {
            type: 'keyUp', key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13,
          });
        }
      } else {
        await chrome.scripting.executeScript({
          target: { tabId },
          args: [text, payload.clear !== false],
          func: (val, shouldClear) => {
            const el = document.activeElement;
            if (!el) return;
            if ('value' in el) {
              el.value = shouldClear ? val : `${el.value}${val}`;
              el.dispatchEvent(new Event('input', { bubbles: true }));
              el.dispatchEvent(new Event('change', { bubbles: true }));
            } else if (el.isContentEditable) {
              if (shouldClear) el.textContent = '';
              el.textContent = `${el.textContent || ''}${val}`;
              el.dispatchEvent(new Event('input', { bubbles: true }));
            }
          },
        });
      }
      await new Promise((r) => setTimeout(r, 350));
      const dom = await readPageDom(tabId);
      return { tab_id: tabId, typed: true, url: sanitizeAgentTabUrl(dom.url || ''), title: dom.title };
    }

    if (action === 'press_key') {
      const key = String(payload.key || 'Enter');
      if (!SAFE_KEYS.has(key)) {
        throw new Error(`Touche non autorisée : ${key}`);
      }
      const cdpOk = await ensureDebuggerAttached(tabId);
      if (cdpOk) {
        await chrome.debugger.sendCommand({ tabId }, 'Input.dispatchKeyEvent', { type: 'keyDown', key });
        await chrome.debugger.sendCommand({ tabId }, 'Input.dispatchKeyEvent', { type: 'keyUp', key });
      }
      await new Promise((r) => setTimeout(r, 250));
      return { tab_id: tabId, key };
    }

    if (action === 'screenshot') {
      const cdpOk = await ensureDebuggerAttached(tabId);
      if (!cdpOk) {
        throw new Error('Autorisation chrome.debugger requise pour la capture instantanée.');
      }
      const shot = await chrome.debugger.sendCommand({ tabId }, 'Page.captureScreenshot', {
        format: 'jpeg',
        quality: 68,
      });
      return {
        tab_id: tabId,
        url: sanitizeAgentTabUrl(tab.url || ''),
        title: tab.title || '',
        screenshot_base64: String(shot?.data || '').slice(0, 220_000),
      };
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
    const extVersion = chrome?.runtime?.getManifest?.()?.version || '1.2.0';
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
    if (source?.tabId) attachedTabs.delete(source.tabId);
  });
  chrome?.tabs?.onRemoved?.addListener((tabId) => {
    attachedTabs.delete(tabId);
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
