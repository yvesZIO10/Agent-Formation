import { buildOpenScreenCursorTrack, MAX_OPENSCREEN_CURSOR_SAMPLES } from './policy.js';

const $ = (id) => document.getElementById(id);

const state = {
  connected: false,
  config: null,
  tab: null,
  chromeAgent: null,
  showSettings: false,
};

function renderChromeAgent(agent) {
  const wrap = $('view-chrome-agent');
  if (!wrap) return;
  const canAgent = Boolean(state.config?.chromeAgentEnabled ?? state.config?.canCapture);
  showEl(wrap, Boolean(state.connected && canAgent));
  if (!state.connected || !canAgent) return;

  const active = Boolean(agent?.enabled);
  const tabs = Array.isArray(agent?.tabs) ? agent.tabs : [];
  const badge = $('agent-status-badge');
  if (active) {
    badge.textContent = tabs.length > 0
      ? `Actif · ${tabs.length} onglet${tabs.length > 1 ? 's' : ''}`
      : 'Actif · Prêt';
    badge.className = 'badge badge-ok';
  } else {
    badge.textContent = 'En veille';
    badge.className = 'badge badge-neutral';
  }

  showEl($('btn-agent-start'), !active);
  showEl($('btn-agent-stop'), active);
  showEl($('btn-agent-adopt'), active);

  const tabsWrap = $('agent-tabs-wrap');
  const tabsList = $('agent-tabs-list');
  showEl(tabsWrap, tabs.length > 0);
  if (tabsList) {
    tabsList.textContent = '';
    for (const t of tabs) {
      const chip = document.createElement('span');
      chip.className = 'chip';
      chip.textContent = t.host || t.title || `Onglet #${t.tab_id}`;
      tabsList.appendChild(chip);
    }
  }

  if (agent?.lastError) {
    $('agent-error').textContent = agent.lastError;
    showEl($('agent-error'), true);
  } else {
    showEl($('agent-error'), false);
  }
}

function sendBg(msg) {
  return new Promise((resolve) => {
    chrome.runtime.sendMessage(msg, (resp) => {
      if (chrome.runtime.lastError) {
        resolve({ ok: false, error: chrome.runtime.lastError.message });
        return;
      }
      resolve(resp || { ok: false, error: 'Aucune réponse du service.' });
    });
  });
}

function showEl(el, visible) {
  el.classList.toggle('hidden', !visible);
}

async function refreshState(autoResolve = false) {
  const res = await sendBg({ type: 'GET_STATE' });
  if (!res.ok) return;

  const prevHost = state.tab?.host || null;
  const prevUrl = state.tab?.sanitizedUrl || null;
  state.connected = res.connected;
  state.config = res.config;
  state.tab = res.tab;
  state.chromeAgent = res.chromeAgent || null;

  // Clear stale results & highlight whenever the active tab changes domain or leaves the allowlist
  if (prevHost !== state.tab?.host || prevUrl !== state.tab?.sanitizedUrl || !state.tab?.allowed) {
    $('steps-container').textContent = '';
    $('kb-container').textContent = '';
    showEl($('main-info'), false);
    showEl($('main-error'), false);
    showEl($('btn-clear-highlight'), false);
    if (state.tab?.id && !state.tab?.allowed) {
      chrome.tabs.sendMessage(state.tab.id, { type: 'COPILOT_CLEAR_HIGHLIGHT' }, () => {
        void chrome.runtime.lastError;
      });
    }
  }

  showEl($('view-connect'), !state.connected);
  showEl($('view-main'), state.connected);
  showEl($('btn-settings'), state.connected);

  if (!state.connected) {
    $('workspace-subtitle').textContent = 'Aide pas à pas sans capture d’écran';
    return;
  }

  $('workspace-subtitle').textContent = state.config.workspaceName || 'DemoBox';
  $('settings-ws').textContent = state.config.workspaceName || '—';
  $('settings-label').textContent = state.config.tokenLabel || '—';
  $('settings-server').textContent = state.config.serverUrl || '—';
  showEl($('view-settings'), state.showSettings);
  showEl($('view-creator-capture'), Boolean(state.config.canCapture));
  showEl($('btn-sync-cloud-session'), Boolean(state.config.cloudCaptureEnabled));
  renderChromeAgent(state.chromeAgent);

  const host = state.tab?.host || 'Page locale ou onglet navigateur';
  $('domain-host').textContent = host;

  const badge = $('domain-badge');
  if (state.tab?.allowed) {
    badge.textContent = 'Domaine autorisé';
    badge.className = 'badge badge-ok';
    $('domain-note').textContent = 'Prêt à vous guider sur cet écran.';
    showEl($('view-blocked'), false);
    showEl($('view-active'), true);
    if (autoResolve) {
      await runResolve('');
    }
  } else {
    badge.textContent = 'Domaine non autorisé';
    badge.className = 'badge badge-warn';
    $('domain-note').textContent = 'Extension en veille sur ce site.';
    showEl($('view-blocked'), true);
    showEl($('view-active'), false);

    const domains = state.config?.allowedDomains || [];
    $('blocked-reason').textContent = domains.length === 0
      ? 'Aucun domaine métier n’est encore autorisé par votre entreprise. Demandez à un administrateur d’ajouter vos outils dans DemoBox (Suivi › Copilote).'
      : 'Pour protéger votre vie privée, le Copilote reste entièrement inactif sur ce site. Aucune donnée n’est envoyée à DemoBox.';

    showEl($('allowed-list-wrap'), domains.length > 0);
    const list = $('allowed-list');
    list.textContent = '';
    for (const d of domains) {
      const chip = document.createElement('span');
      chip.className = 'chip';
      chip.textContent = d;
      list.appendChild(chip);
    }
  }
}

async function highlightInTab(step) {
  if (!state.tab?.id || !state.tab?.allowed || !step.dom_selector) return;
  chrome.tabs.sendMessage(
    state.tab.id,
    {
      type: 'COPILOT_HIGHLIGHT_STEP',
      selector: step.dom_selector,
      stepIndex: step.step_index,
      stepLabel: step.step_label,
      instruction: step.instruction,
    },
    (resp) => {
      if (chrome.runtime.lastError || !resp?.found) {
        $('main-info').textContent = 'Élément non visible sur l’écran actuel. Vérifiez que vous êtes sur la bonne vue.';
        showEl($('main-info'), true);
      } else {
        showEl($('btn-clear-highlight'), true);
      }
    },
  );
}

function renderResults(data) {
  const stepsWrap = $('steps-container');
  const kbWrap = $('kb-container');
  stepsWrap.textContent = '';
  kbWrap.textContent = '';
  showEl($('main-error'), false);

  if (data.message) {
    $('main-info').textContent = data.message;
    showEl($('main-info'), true);
  } else {
    showEl($('main-info'), false);
  }

  const steps = Array.isArray(data.steps) ? data.steps : [];
  for (const step of steps) {
    const card = document.createElement('article');
    card.className = 'step-card';

    const num = document.createElement('span');
    num.className = 'step-num';
    num.textContent = `Étape ${step.step_index}`;

    const title = document.createElement('p');
    title.className = 'step-title';
    title.textContent = step.step_label || '';

    const instr = document.createElement('p');
    instr.className = 'step-instr';
    instr.textContent = step.instruction || '';

    const actions = document.createElement('div');
    actions.className = 'row-actions';

    if (step.dom_selector) {
      const hlBtn = document.createElement('button');
      hlBtn.type = 'button';
      hlBtn.className = 'btn btn-primary btn-sm';
      hlBtn.textContent = 'Surligner à l’écran';
      hlBtn.addEventListener('click', () => highlightInTab(step));
      actions.appendChild(hlBtn);
    }

    const okBtn = document.createElement('button');
    okBtn.type = 'button';
    okBtn.className = 'btn btn-outline btn-sm';
    okBtn.textContent = 'J’ai réussi';
    okBtn.addEventListener('click', async () => {
      okBtn.disabled = true;
      await sendBg({ type: 'SEND_FEEDBACK', signatureId: step.signature_id, stuck: false });
      okBtn.textContent = 'Noté ✓';
    });

    const stuckBtn = document.createElement('button');
    stuckBtn.type = 'button';
    stuckBtn.className = 'btn btn-outline btn-sm';
    stuckBtn.textContent = 'Je bloque';
    stuckBtn.addEventListener('click', async () => {
      stuckBtn.disabled = true;
      await sendBg({ type: 'SEND_FEEDBACK', signatureId: step.signature_id, stuck: true });
      stuckBtn.textContent = 'Signalé aux créateurs';
    });

    actions.appendChild(okBtn);
    actions.appendChild(stuckBtn);

    card.appendChild(num);
    card.appendChild(title);
    if (step.instruction && step.instruction !== step.step_label) {
      card.appendChild(instr);
    }
    card.appendChild(actions);
    stepsWrap.appendChild(card);
  }

  const hits = Array.isArray(data.knowledge_hits) ? data.knowledge_hits : [];
  for (const hit of hits) {
    const card = document.createElement('article');
    card.className = 'step-card';

    const title = document.createElement('p');
    title.className = 'step-title';
    title.textContent = hit.title || 'Procédure vérifiée';

    const excerpt = document.createElement('p');
    excerpt.className = 'step-instr';
    excerpt.textContent = hit.excerpt || '';

    card.appendChild(title);
    card.appendChild(excerpt);
    kbWrap.appendChild(card);
  }
}

async function runResolve(query) {
  const btn = $('btn-resolve');
  btn.disabled = true;
  btn.textContent = 'Recherche…';
  showEl($('main-error'), false);

  const res = await sendBg({ type: 'RESOLVE_TAB', query });
  btn.disabled = false;
  btn.textContent = 'Trouver les étapes';

  if (!res.ok) {
    $('main-error').textContent = res.error || 'Erreur de connexion.';
    showEl($('main-error'), true);
    if (res.authExpired) {
      state.showSettings = true;
      showEl($('view-settings'), true);
    }
    return;
  }

  renderResults(res.data || {});
}

$('form-connect').addEventListener('submit', async (e) => {
  e.preventDefault();
  showEl($('connect-error'), false);
  const btn = $('btn-connect');
  btn.disabled = true;
  btn.textContent = 'Connexion…';

  const res = await sendBg({
    type: 'CONNECT',
    serverUrl: $('input-server').value,
    token: $('input-token').value,
  });

  btn.disabled = false;
  btn.textContent = 'Connecter l’extension';

  if (!res.ok) {
    $('connect-error').textContent = res.error || 'Connexion impossible.';
    showEl($('connect-error'), true);
    return;
  }

  $('input-token').value = '';
  state.showSettings = false;
  await refreshState(true);
});

$('form-query').addEventListener('submit', async (e) => {
  e.preventDefault();
  await runResolve($('input-query').value);
});

$('btn-refresh-tab').addEventListener('click', () => refreshState(true));

$('btn-clear-highlight').addEventListener('click', () => {
  if (state.tab?.id) {
    chrome.tabs.sendMessage(state.tab.id, { type: 'COPILOT_CLEAR_HIGHLIGHT' }, () => {
      void chrome.runtime.lastError;
    });
  }
  showEl($('btn-clear-highlight'), false);
});

$('btn-settings').addEventListener('click', () => {
  state.showSettings = !state.showSettings;
  showEl($('view-settings'), state.showSettings);
});

$('btn-sync-config').addEventListener('click', async () => {
  const btn = $('btn-sync-config');
  btn.disabled = true;
  await sendBg({ type: 'REFRESH_CONFIG' });
  btn.disabled = false;
  await refreshState(false);
});

$('btn-disconnect').addEventListener('click', async () => {
  await sendBg({ type: 'DISCONNECT' });
  state.showSettings = false;
  await refreshState(false);
});

if (chrome?.tabs?.onActivated) {
  chrome.tabs.onActivated.addListener(() => refreshState(false));
}

if (chrome?.tabs?.onUpdated) {
  chrome.tabs.onUpdated.addListener((tabId, changeInfo, tab) => {
    if (tab?.active && (changeInfo.url || changeInfo.status === 'complete')) {
      refreshState(false);
    }
    // Re-attach cursor & click tracking seamlessly if the recorded tab navigates to a new page.
    if (
      extRecorder
      && extRecorder.state === 'recording'
      && extCaptureTabId !== null
      && tabId === extCaptureTabId
      && changeInfo.status === 'complete'
    ) {
      chrome.tabs.sendMessage(
        extCaptureTabId,
        { type: 'DEMOBOX_CAPTURE_START', startedAt: extCaptureStartedAt },
        () => { void chrome.runtime.lastError; },
      );
    }
  });
}

// --- Creator Mode: Chrome tab capture (+ OpenScreen cursor & click telemetry) & 1-click Cloud Session Sync ---
let extRecorder = null;
let extStreams = [];
let extChunks = [];
let extCaptureTabId = null;
let extCaptureUrl = '';
let extCaptureTitle = '';
let extCaptureStartedAt = 0;
let extCapturedSteps = [];
let extCursorSamples = [];
let extStepCount = 0;

function resetExtCaptureUi() {
  extStreams.forEach((s) => s.getTracks().forEach((t) => t.stop()));
  extStreams = [];
  extRecorder = null;
  extChunks = [];
  extCaptureTabId = null;
  extCaptureStartedAt = 0;
  extCapturedSteps = [];
  extCursorSamples = [];
  showEl($('btn-chrome-capture-start'), true);
  showEl($('btn-chrome-capture-stop'), false);
  showEl($('capture-live-badge'), false);
}

function appendCapturedStep(step) {
  if (!step || typeof step !== 'object' || extCapturedSteps.length >= 150) return;
  const key = `${step.t_ms}|${step.action}|${step.x}|${step.y}|${step.label}`;
  const duplicate = extCapturedSteps.some(
    (s) => `${s.t_ms}|${s.action}|${s.x}|${s.y}|${s.label}` === key,
  );
  if (!duplicate) {
    extCapturedSteps.push(step);
  }
}

chrome.runtime.onMessage.addListener((msg, sender) => {
  const fromTrackedTab = extCaptureTabId === null || !sender?.tab?.id || sender.tab.id === extCaptureTabId;

  if (msg?.type === 'CAPTURE_STEP_EVENT' && fromTrackedTab && extRecorder) {
    appendCapturedStep(msg.step);
    extStepCount = extCapturedSteps.length;
    $('capture-live-badge').textContent = `Enregistrement · ${extStepCount} clic${extStepCount > 1 ? 's' : ''}`;
  }
  if (msg?.type === 'CAPTURE_STEP_COUNT' && fromTrackedTab && extRecorder) {
    extStepCount = Math.max(extCapturedSteps.length, Number(msg.count) || 0);
    $('capture-live-badge').textContent = `Enregistrement · ${extStepCount} clic${extStepCount > 1 ? 's' : ''}`;
  }
  if (msg?.type === 'CAPTURE_CURSOR_BATCH' && fromTrackedTab && extRecorder && Array.isArray(msg.samples)) {
    const cap = MAX_OPENSCREEN_CURSOR_SAMPLES * 2;
    for (const s of msg.samples) {
      if (extCursorSamples.length >= cap) break;
      extCursorSamples.push(s);
    }
  }
  if (msg?.type === 'CHROME_AGENT_UPDATE') {
    sendBg({ type: 'CHROME_AGENT_STATUS' }).then((res) => {
      if (res?.ok && res.chromeAgent) {
        state.chromeAgent = res.chromeAgent;
        renderChromeAgent(res.chromeAgent);
      }
    });
  }
});

$('btn-agent-start')?.addEventListener('click', async () => {
  showEl($('agent-error'), false);
  showEl($('agent-info'), false);
  const btn = $('btn-agent-start');
  btn.disabled = true;

  if (chrome?.permissions?.request) {
    const granted = await chrome.permissions.request({
      permissions: ['tabGroups', 'debugger'],
      // Without the sites themselves, the agent opens tabs that it can neither read nor use.
      origins: ['https://*/*', 'http://*/*'],
    }).catch(() => false);
    if (!granted) {
      btn.disabled = false;
      $('agent-error').textContent = 'Autorisation refusée : l’agent a besoin de votre accord pour créer le groupe d’onglets orange « DemoBox », y lire les pages et y agir.';
      showEl($('agent-error'), true);
      return;
    }
  }

  const res = await sendBg({ type: 'CHROME_AGENT_START' });
  btn.disabled = false;
  if (!res.ok) {
    $('agent-error').textContent = res.error || 'Impossible de démarrer l’agent Chrome.';
    showEl($('agent-error'), true);
    return;
  }
  state.chromeAgent = res.chromeAgent;
  renderChromeAgent(res.chromeAgent);
  $('agent-info').textContent = 'Connecté à DemoBox. Vous pouvez maintenant demander à l’agent d’ouvrir des onglets dans votre Chrome depuis le chat créateur.';
  showEl($('agent-info'), true);
});

$('btn-agent-stop')?.addEventListener('click', async () => {
  showEl($('agent-error'), false);
  showEl($('agent-info'), false);
  const res = await sendBg({ type: 'CHROME_AGENT_STOP' });
  if (res.ok) {
    state.chromeAgent = res.chromeAgent;
    renderChromeAgent(res.chromeAgent);
  }
});

$('btn-agent-adopt')?.addEventListener('click', async () => {
  showEl($('agent-error'), false);
  showEl($('agent-info'), false);
  const res = await sendBg({ type: 'CHROME_AGENT_ADOPT_TAB' });
  if (!res.ok) {
    $('agent-error').textContent = res.error || 'Impossible d’ajouter cet onglet au groupe DemoBox.';
    showEl($('agent-error'), true);
    return;
  }
  state.chromeAgent = res.chromeAgent;
  renderChromeAgent(res.chromeAgent);
  $('agent-info').textContent = 'Onglet ajouté au groupe orange « DemoBox ». L’agent peut maintenant le consulter ou le piloter.';
  showEl($('agent-info'), true);
});

$('btn-chrome-capture-start')?.addEventListener('click', async () => {
  showEl($('creator-error'), false);
  showEl($('creator-info'), false);
  showEl($('creator-open-chat'), false);

  try {
    const auth = await sendBg({ type: 'GET_UPLOAD_AUTH' });
    if (!auth.ok) throw new Error(auth.error || 'Non connecté.');

    // Refresh active web tab immediately before recording so tabId/URL/title are never stale.
    await refreshState(false);

    const displayStream = await navigator.mediaDevices.getDisplayMedia({
      video: { cursor: 'never', frameRate: { ideal: 30, max: 60 }, displaySurface: 'browser' },
      audio: true,
    });
    extStreams = [displayStream];
    extChunks = [];
    extCapturedSteps = [];
    extCursorSamples = [];
    extStepCount = 0;
    extCaptureTabId = state.tab?.id ?? null;
    extCaptureUrl = state.tab?.rawUrl || state.tab?.sanitizedUrl || '';
    extCaptureTitle = state.tab?.title || state.tab?.host || '';

    const startedAt = Date.now();
    extCaptureStartedAt = startedAt;
    if (extCaptureTabId) {
      const startTracking = () => new Promise((resolve) => {
        chrome.tabs.sendMessage(extCaptureTabId, { type: 'DEMOBOX_CAPTURE_START', startedAt }, (resp) => {
          resolve(!chrome.runtime.lastError && Boolean(resp?.ok));
        });
      });
      const ok = await startTracking();
      // If the tab was already open before installing/reloading the extension, inject content.js on demand.
      if (!ok && chrome?.scripting?.executeScript && /^https?:\/\//i.test(extCaptureUrl)) {
        await chrome.scripting.executeScript({
          target: { tabId: extCaptureTabId },
          files: ['src/content.js'],
        }).catch(() => {});
        await startTracking();
      }
    }

    const mime = ['video/webm;codecs=vp9,opus', 'video/webm;codecs=vp8,opus', 'video/webm']
      .find((m) => typeof MediaRecorder !== 'undefined' && MediaRecorder.isTypeSupported(m)) || '';
    const rec = mime
      ? new MediaRecorder(displayStream, { mimeType: mime, videoBitsPerSecond: 4_000_000 })
      : new MediaRecorder(displayStream);
    extRecorder = rec;

    rec.ondataavailable = (ev) => {
      if (ev.data && ev.data.size > 0) extChunks.push(ev.data);
    };

    rec.onstop = async () => {
      const captureUrl = extCaptureUrl;
      const captureTitle = extCaptureTitle;
      const durationMs = Math.max(1000, Date.now() - extCaptureStartedAt);

      if (extCaptureTabId) {
        const finalPayload = await new Promise((resolve) => {
          chrome.tabs.sendMessage(extCaptureTabId, { type: 'DEMOBOX_CAPTURE_STOP' }, (resp) => {
            if (chrome.runtime.lastError || !resp) {
              resolve({ steps: [], cursorSamples: [] });
            } else {
              resolve({
                steps: Array.isArray(resp.steps) ? resp.steps : [],
                cursorSamples: Array.isArray(resp.cursorSamples) ? resp.cursorSamples : [],
              });
            }
          });
        });
        for (const s of finalPayload.steps) {
          appendCapturedStep(s);
        }
        for (const c of finalPayload.cursorSamples) {
          extCursorSamples.push(c);
        }
      }

      const steps = extCapturedSteps.slice();
      const cursorTrack = buildOpenScreenCursorTrack(extCursorSamples, durationMs);
      const blob = new Blob(extChunks, { type: mime || 'video/webm' });
      resetExtCaptureUi();

      if (blob.size === 0) return;
      const cursorNote = cursorTrack.samples.length > 0 ? ', suivi souris inclus' : '';
      $('creator-info').textContent = `Envoi de la capture (${(blob.size / (1024 * 1024)).toFixed(1)} Mo, ${steps.length} repères${cursorNote})…`;
      showEl($('creator-info'), true);

      try {
        const fd = new FormData();
        fd.append('video', blob, 'capture-chrome.webm');
        fd.append('target_url', captureUrl);
        fd.append('title', captureTitle);
        fd.append('steps', JSON.stringify(steps));
        if (cursorTrack.samples.length > 0) {
          fd.append(
            'cursor_track',
            new Blob([JSON.stringify(cursorTrack)], { type: 'application/json' }),
            'capture-chrome.cursor.json',
          );
        }

        const resp = await fetch(`${auth.serverUrl}/api/copilot/ext/captures`, {
          method: 'POST',
          headers: {
            Authorization: `Bearer ${auth.token}`,
            Accept: 'application/json',
          },
          body: fd,
        });
        const body = await resp.json().catch(() => ({}));
        if (!resp.ok) {
          throw new Error(body?.message || 'Impossible d’envoyer la capture.');
        }
        const chatUrl = `${auth.serverUrl}${body.data.chat_url}`;
        const hasCursor = Number(body.data.cursor_samples || 0) > 0;
        $('creator-info').textContent = hasCursor
          ? `Capture prête dans DemoBox (${body.data.steps_count} repères de clics et suivi souris enregistrés).`
          : `Capture prête dans DemoBox (${body.data.steps_count} repères de clics enregistrés).`;
        const link = $('creator-open-chat');
        link.href = chatUrl;
        showEl(link, true);
      } catch (uploadErr) {
        showEl($('creator-info'), false);
        $('creator-error').textContent = uploadErr?.message || 'Échec de l’envoi de la capture.';
        showEl($('creator-error'), true);
      }
    };

    displayStream.getVideoTracks()[0]?.addEventListener('ended', () => {
      if (extRecorder && extRecorder.state !== 'inactive') extRecorder.stop();
    });

    rec.start(500);
    $('capture-live-badge').textContent = 'Enregistrement · 0 clic';
    showEl($('capture-live-badge'), true);
    showEl($('btn-chrome-capture-start'), false);
    showEl($('btn-chrome-capture-stop'), true);
  } catch (err) {
    resetExtCaptureUi();
    if (err?.name !== 'NotAllowedError') {
      $('creator-error').textContent = err?.message || 'Impossible de démarrer la capture.';
      showEl($('creator-error'), true);
    }
  }
});

$('btn-chrome-capture-stop')?.addEventListener('click', () => {
  if (extRecorder && extRecorder.state !== 'inactive') {
    extRecorder.stop();
  }
});

$('btn-sync-cloud-session')?.addEventListener('click', async () => {
  const btn = $('btn-sync-cloud-session');
  btn.disabled = true;
  btn.textContent = 'Synchronisation…';
  showEl($('creator-error'), false);
  showEl($('creator-info'), false);
  showEl($('creator-open-chat'), false);

  if (chrome?.permissions?.request) {
    const granted = await chrome.permissions.request({ permissions: ['cookies'] }).catch(() => false);
    if (!granted) {
      btn.disabled = false;
      btn.textContent = 'Sync session Cloud';
      $('creator-error').textContent = 'Autorisation refusée : l’extension a besoin de votre accord pour lire la session de cet onglet.';
      showEl($('creator-error'), true);
      return;
    }
  }

  const res = await sendBg({ type: 'SYNC_CLOUD_SESSION' });
  btn.disabled = false;
  btn.textContent = 'Sync session Cloud';

  if (!res.ok) {
    $('creator-error').textContent = res.error || 'Synchronisation impossible.';
    showEl($('creator-error'), true);
    return;
  }

  $('creator-info').textContent = res.message || `Session synchronisée pour ${state.tab?.host || 'ce site'} (30 jours).`;
  showEl($('creator-info'), true);
});

refreshState(true);
