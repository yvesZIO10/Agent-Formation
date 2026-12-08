const $ = (id) => document.getElementById(id);

const state = {
  connected: false,
  config: null,
  tab: null,
  showSettings: false,
};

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

  // Clear stale results & highlight whenever the active tab changes domain or leaves the allowlist
  if (prevHost !== state.tab?.host || prevUrl !== state.tab?.sanitizedUrl || !state.tab?.allowed) {
    $('steps-container').textContent = '';
    $('kb-container').textContent = '';
    showEl($('main-info'), false);
    showEl($('main-error'), false);
    showEl($('btn-clear-highlight'), false);
    if (state.tab?.id && !state.tab?.allowed) {
      chrome.tabs.sendMessage(state.tab.id, { type: 'COPILOT_CLEAR_HIGHLIGHT' }, () => {});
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
    chrome.tabs.sendMessage(state.tab.id, { type: 'COPILOT_CLEAR_HIGHLIGHT' }, () => {});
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
  chrome.tabs.onUpdated.addListener((_tabId, changeInfo, tab) => {
    if (tab?.active && (changeInfo.url || changeInfo.status === 'complete')) {
      refreshState(false);
    }
  });
}

refreshState(true);
