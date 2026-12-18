import { createChromeAgentController } from './chrome-agent.js';
import { chromeCookiesToPlaywrightStorageState, isHostAllowed, sanitizeUrlForCopilot } from './policy.js';

const STORAGE_KEY = 'demobox_copilot_config_v1';

// Open the side panel when the user clicks the toolbar icon
if (chrome?.sidePanel?.setPanelBehavior) {
  chrome.sidePanel.setPanelBehavior({ openPanelOnActionClick: true }).catch(() => {});
}

async function loadConfig() {
  const res = await chrome.storage.local.get(STORAGE_KEY);
  return res[STORAGE_KEY] || null;
}

async function saveConfig(cfg) {
  await chrome.storage.local.set({ [STORAGE_KEY]: cfg });
}

async function clearConfig() {
  await chrome.storage.local.remove(STORAGE_KEY);
}

const chromeAgent = createChromeAgentController({
  loadConfig,
  notifyUi: (msg) => {
    chrome.runtime.sendMessage(msg).catch?.(() => {});
  },
});

function normalizeServerUrl(raw) {
  const trimmed = String(raw || '').trim().replace(/\/+$/, '');
  const parsed = new URL(trimmed);
  if (parsed.protocol !== 'https:' && parsed.protocol !== 'http:') {
    throw new Error('L’adresse DemoBox doit commencer par https:// ou http://.');
  }
  return `${parsed.protocol}//${parsed.host}`;
}

async function fetchRemoteConfig(serverUrl, token) {
  const resp = await fetch(`${serverUrl}/api/copilot/ext/config`, {
    method: 'GET',
    headers: {
      Authorization: `Bearer ${token}`,
      Accept: 'application/json',
    },
  });
  const body = await resp.json().catch(() => ({}));
  if (!resp.ok) {
    const msg = body?.message || 'Clé invalide, révoquée ou forfait Pro/Entreprise requis.';
    const err = new Error(msg);
    err.status = resp.status;
    throw err;
  }
  return body.data;
}

async function getActiveTab() {
  const isWeb = (t) => Boolean(t && typeof t.url === 'string' && /^https?:\/\//i.test(t.url));
  const [current] = await chrome.tabs.query({ active: true, currentWindow: true });
  if (isWeb(current)) {
    return current;
  }
  const [focused] = await chrome.tabs.query({ active: true, lastFocusedWindow: true });
  if (isWeb(focused)) {
    return focused;
  }
  const all = await chrome.tabs.query({ currentWindow: true });
  const fallbackWeb = all.slice().reverse().find(isWeb);
  return fallbackWeb || current || focused || null;
}

chrome.runtime.onMessage.addListener((message, _sender, sendResponse) => {
  (async () => {
    try {
      switch (message?.type) {
        case 'GET_STATE': {
          const cfg = await loadConfig();
          const tab = await getActiveTab();
          const sanitized = sanitizeUrlForCopilot(tab?.url || '');
          const allowed = cfg ? isHostAllowed(sanitized?.host, cfg.allowedDomains || []) : false;
          const agentState = await chromeAgent.getState();
          sendResponse({
            ok: true,
            connected: Boolean(cfg?.token),
            config: cfg ? {
              serverUrl: cfg.serverUrl,
              workspaceName: cfg.workspaceName,
              tokenLabel: cfg.tokenLabel,
              allowedDomains: cfg.allowedDomains || [],
              canCapture: Boolean(cfg.canCapture),
              chromeAgentEnabled: Boolean(cfg.chromeAgentEnabled ?? cfg.canCapture),
              cloudCaptureEnabled: Boolean(cfg.cloudCaptureEnabled),
              syncedAt: cfg.syncedAt || null,
            } : null,
            chromeAgent: agentState,
            tab: {
              id: tab?.id ?? null,
              host: sanitized?.host ?? null,
              path: sanitized?.path ?? null,
              sanitizedUrl: sanitized?.sanitizedUrl ?? null,
              rawUrl: tab?.url ?? null,
              title: tab?.title ?? null,
              allowed,
            },
          });
          return;
        }

        case 'CONNECT': {
          const serverUrl = normalizeServerUrl(message.serverUrl);
          const token = String(message.token || '').trim();
          if (!token.startsWith('dbx_cop_')) {
            throw new Error('La clé Copilote doit commencer par « dbx_cop_ ».');
          }
          const remote = await fetchRemoteConfig(serverUrl, token);
          const cfg = {
            serverUrl,
            token,
            workspaceId: remote.workspace_id,
            workspaceName: remote.workspace_name || 'DemoBox',
            tokenLabel: remote.token_label || 'Extension navigateur',
            allowedDomains: Array.isArray(remote.allowed_domains) ? remote.allowed_domains : [],
            canCapture: Boolean(remote.can_capture),
            chromeAgentEnabled: Boolean(remote.chrome_agent_enabled ?? remote.can_capture),
            cloudCaptureEnabled: Boolean(remote.cloud_capture_enabled),
            syncedAt: Date.now(),
          };
          await saveConfig(cfg);
          sendResponse({ ok: true, config: cfg });
          return;
        }

        case 'REFRESH_CONFIG': {
          const cfg = await loadConfig();
          if (!cfg?.token) {
            sendResponse({ ok: false, error: 'Non connecté.' });
            return;
          }
          const remote = await fetchRemoteConfig(cfg.serverUrl, cfg.token);
          const next = {
            ...cfg,
            workspaceName: remote.workspace_name || cfg.workspaceName,
            allowedDomains: Array.isArray(remote.allowed_domains) ? remote.allowed_domains : [],
            canCapture: Boolean(remote.can_capture),
            chromeAgentEnabled: Boolean(remote.chrome_agent_enabled ?? remote.can_capture),
            cloudCaptureEnabled: Boolean(remote.cloud_capture_enabled),
            syncedAt: Date.now(),
          };
          await saveConfig(next);
          sendResponse({ ok: true, config: next });
          return;
        }

        case 'DISCONNECT': {
          await chromeAgent.stop();
          await clearConfig();
          sendResponse({ ok: true });
          return;
        }

        case 'CHROME_AGENT_START': {
          const agent = await chromeAgent.start();
          sendResponse({ ok: true, chromeAgent: agent });
          return;
        }

        case 'CHROME_AGENT_STOP': {
          const agent = await chromeAgent.stop();
          sendResponse({ ok: true, chromeAgent: agent });
          return;
        }

        case 'CHROME_AGENT_ADOPT_TAB': {
          const adopted = await chromeAgent.adoptActiveTab();
          const agent = await chromeAgent.getState();
          sendResponse({ ok: true, ...adopted, chromeAgent: agent });
          return;
        }

        case 'CHROME_AGENT_STATUS': {
          const agent = await chromeAgent.getState();
          sendResponse({ ok: true, chromeAgent: agent });
          return;
        }

        case 'RESOLVE_TAB': {
          const cfg = await loadConfig();
          if (!cfg?.token) {
            sendResponse({ ok: false, error: 'Connectez d’abord votre clé DemoBox.' });
            return;
          }
          const tab = await getActiveTab();
          const sanitized = sanitizeUrlForCopilot(tab?.url || '');
          // Strictly enforce enterprise allowlist client-side BEFORE any network request
          if (!sanitized || !isHostAllowed(sanitized.host, cfg.allowedDomains || [])) {
            sendResponse({
              ok: true,
              data: {
                resolved: false,
                source: 'domain_not_allowed',
                steps: [],
                knowledge_hits: [],
                message: (cfg.allowedDomains || []).length === 0
                  ? 'Aucun domaine métier n’est encore autorisé par votre entreprise.'
                  : 'Ce site ne fait pas partie des outils autorisés par votre entreprise. Aucune donnée n’a été envoyée.',
              },
            });
            return;
          }

          const resp = await fetch(`${cfg.serverUrl}/api/copilot/ext/resolve`, {
            method: 'POST',
            headers: {
              Authorization: `Bearer ${cfg.token}`,
              'Content-Type': 'application/json',
              Accept: 'application/json',
            },
            body: JSON.stringify({
              url: sanitized.sanitizedUrl,
              query: typeof message.query === 'string' ? message.query.trim().slice(0, 500) : '',
            }),
          });
          const body = await resp.json().catch(() => ({}));
          if (resp.status === 401) {
            sendResponse({
              ok: false,
              authExpired: true,
              error: body?.message || 'Votre clé a été révoquée ou n’est plus valide. Reconnectez-vous.',
            });
            return;
          }
          if (!resp.ok) {
            sendResponse({ ok: false, error: body?.message || 'Impossible d’interroger DemoBox.' });
            return;
          }
          sendResponse({ ok: true, data: body.data, tabId: tab?.id ?? null });
          return;
        }

        case 'SEND_FEEDBACK': {
          const cfg = await loadConfig();
          if (!cfg?.token) {
            sendResponse({ ok: false, error: 'Non connecté.' });
            return;
          }
          const resp = await fetch(`${cfg.serverUrl}/api/copilot/ext/feedback`, {
            method: 'POST',
            headers: {
              Authorization: `Bearer ${cfg.token}`,
              'Content-Type': 'application/json',
              Accept: 'application/json',
            },
            body: JSON.stringify({
              signature_id: String(message.signatureId || ''),
              stuck: Boolean(message.stuck),
            }),
          });
          if (!resp.ok) {
            const body = await resp.json().catch(() => ({}));
            sendResponse({ ok: false, error: body?.message || 'Échec de l’envoi du retour.' });
            return;
          }
          sendResponse({ ok: true });
          return;
        }

        case 'GET_UPLOAD_AUTH': {
          const cfg = await loadConfig();
          if (!cfg?.token) {
            sendResponse({ ok: false, error: 'Connectez d’abord votre clé DemoBox.' });
            return;
          }
          sendResponse({ ok: true, serverUrl: cfg.serverUrl, token: cfg.token });
          return;
        }

        case 'SYNC_CLOUD_SESSION': {
          const cfg = await loadConfig();
          if (!cfg?.token) {
            sendResponse({ ok: false, error: 'Connectez d’abord votre clé DemoBox.' });
            return;
          }
          const tab = await getActiveTab();
          const tabUrl = tab?.url || '';
          if (!/^https?:\/\//i.test(tabUrl)) {
            sendResponse({ ok: false, error: 'Ouvrez d’abord le site web où vous êtes connecté dans l’onglet actif.' });
            return;
          }
          const chromeCookies = await chrome.cookies.getAll({ url: tabUrl });
          let localStorageEntries = [];
          if (tab?.id && chrome?.scripting?.executeScript) {
            try {
              const [{ result }] = await chrome.scripting.executeScript({
                target: { tabId: tab.id },
                func: () => {
                  const out = [];
                  try {
                    for (let i = 0; i < Math.min(window.localStorage.length, 120); i++) {
                      const k = window.localStorage.key(i);
                      if (k) out.push({ name: k, value: String(window.localStorage.getItem(k) ?? '') });
                    }
                  } catch { /* ignore cross-origin/storage restriction */ }
                  return out;
                },
              });
              if (Array.isArray(result)) localStorageEntries = result;
            } catch {
              // Best-effort: cookies alone are still enough for most SaaS apps.
            }
          }

          const storageState = chromeCookiesToPlaywrightStorageState(chromeCookies, tabUrl, localStorageEntries);
          const resp = await fetch(`${cfg.serverUrl}/api/copilot/ext/cloud-session`, {
            method: 'POST',
            headers: {
              Authorization: `Bearer ${cfg.token}`,
              'Content-Type': 'application/json',
              Accept: 'application/json',
            },
            body: JSON.stringify({
              target_url: tabUrl,
              label: typeof message.label === 'string' && message.label.trim() ? message.label.trim() : (tab?.title || null),
              storage_state: storageState,
            }),
          });
          const body = await resp.json().catch(() => ({}));
          if (!resp.ok) {
            sendResponse({ ok: false, error: body?.message || 'Impossible de synchroniser cette session.' });
            return;
          }
          sendResponse({ ok: true, data: body.data, message: body.message });
          return;
        }

        default:
          sendResponse({ ok: false, error: 'Action inconnue.' });
      }
    } catch (err) {
      sendResponse({ ok: false, error: err?.message || 'Erreur inattendue.' });
    }
  })();

  return true; // keep async message channel open
});
