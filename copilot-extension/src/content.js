/**
 * Lot 16, PR 16.2: Non-intrusive Shadow DOM step highlighter for DemoBox Copilot.
 *
 * Security & privacy invariants:
 * - Completely inert until explicitly triggered by the user from the Side Panel on an allowlisted domain.
 * - Never reads input values, passwords, or PII; never takes screenshots.
 * - Renders inside an isolated Shadow DOM container so host page styles remain untouched.
 */
(() => {
  if (globalThis.__demoboxCopilotContentLoaded) {
    return;
  }
  globalThis.__demoboxCopilotContentLoaded = true;
  const HOST_ID = 'demobox-copilot-highlight-root';
  let activeCleanup = null;

  function clearHighlight() {
    if (typeof activeCleanup === 'function') {
      activeCleanup();
      activeCleanup = null;
    }
    const existing = document.getElementById(HOST_ID);
    if (existing) existing.remove();
  }

  const SENSITIVE_AUTOCOMPLETE = new Set([
    'current-password',
    'new-password',
    'one-time-code',
    'cc-number',
    'cc-csc',
    'cc-exp',
    'cc-name',
  ]);
  const SENSITIVE_HINT_RE = /(password|mot.?de.?passe|secret|token|iban|carte.?bancaire|cvv|cvc|ssn|nir|secu)/i;

  function isSensitiveTarget(el) {
    if (!el) return false;
    const type = String(el.type || '').toLowerCase();
    if (type === 'password' || type === 'hidden') return true;

    const ac = String(el.getAttribute?.('autocomplete') || el.autocomplete || '').toLowerCase().trim();
    if (ac && SENSITIVE_AUTOCOMPLETE.has(ac)) return true;

    if (el.closest && el.closest('[data-pii],[data-sensitive]')) {
      return true;
    }

    const hint = `${el.getAttribute?.('name') || el.name || ''} ${el.id || ''}`;
    if (hint.trim() && SENSITIVE_HINT_RE.test(hint)) return true;

    return false;
  }

  function highlightStep({ selector, stepIndex, stepLabel, instruction }) {
    clearHighlight();
    if (!selector || typeof selector !== 'string') {
      return { found: false, reason: 'no_selector' };
    }

    let target = null;
    try {
      target = document.querySelector(selector);
    } catch {
      return { found: false, reason: 'invalid_selector' };
    }

    if (!target) {
      return { found: false, reason: 'not_found' };
    }

    // Never highlight sensitive inputs or elements inside [data-pii]/[data-sensitive]
    if (isSensitiveTarget(target)) {
      return { found: false, reason: 'sensitive_element' };
    }

    target.scrollIntoView({ behavior: 'smooth', block: 'center', inline: 'center' });

    const host = document.createElement('div');
    host.id = HOST_ID;
    host.style.position = 'fixed';
    host.style.inset = '0';
    host.style.pointerEvents = 'none';
    host.style.zIndex = '2147483647';

    const shadow = host.attachShadow({ mode: 'closed' });
    const style = document.createElement('style');
    style.textContent = `
      .ring {
        position: fixed;
        border: 3px solid #2563eb;
        border-radius: 10px;
        box-shadow: 0 0 0 4px rgba(37, 99, 235, 0.22), 0 8px 24px rgba(15, 23, 42, 0.25);
        pointer-events: none;
        transition: all 140ms ease;
      }
      .tip {
        position: fixed;
        max-width: 320px;
        background: #0f172a;
        color: #f8fafc;
        border: 1px solid rgba(148, 163, 184, 0.35);
        border-radius: 12px;
        padding: 10px 12px;
        font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
        font-size: 13px;
        line-height: 1.4;
        box-shadow: 0 12px 32px rgba(15, 23, 42, 0.38);
        pointer-events: auto;
      }
      .tip-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        margin-bottom: 4px;
      }
      .tip-badge {
        font-size: 11px;
        font-weight: 600;
        color: #93c5fd;
        text-transform: uppercase;
        letter-spacing: 0.03em;
      }
      .tip-close {
        background: transparent;
        border: none;
        color: #cbd5e1;
        cursor: pointer;
        font-size: 14px;
        line-height: 1;
        padding: 2px 4px;
        border-radius: 4px;
      }
      .tip-close:hover { background: rgba(255, 255, 255, 0.12); color: #fff; }
      .tip-title { font-weight: 600; margin: 0 0 2px; color: #ffffff; }
      .tip-body { margin: 0; color: #e2e8f0; }
    `;

    const ring = document.createElement('div');
    ring.className = 'ring';

    const tip = document.createElement('div');
    tip.className = 'tip';

    const head = document.createElement('div');
    head.className = 'tip-head';

    const badge = document.createElement('span');
    badge.className = 'tip-badge';
    badge.textContent = `DemoBox · Étape ${Number(stepIndex) || 1}`;

    const closeBtn = document.createElement('button');
    closeBtn.type = 'button';
    closeBtn.className = 'tip-close';
    closeBtn.textContent = '✕';
    closeBtn.setAttribute('aria-label', 'Fermer le surlignage');
    closeBtn.addEventListener('click', clearHighlight);

    head.appendChild(badge);
    head.appendChild(closeBtn);
    tip.appendChild(head);

    if (stepLabel) {
      const titleEl = document.createElement('p');
      titleEl.className = 'tip-title';
      titleEl.textContent = String(stepLabel);
      tip.appendChild(titleEl);
    }

    if (instruction && instruction !== stepLabel) {
      const bodyEl = document.createElement('p');
      bodyEl.className = 'tip-body';
      bodyEl.textContent = String(instruction);
      tip.appendChild(bodyEl);
    }

    shadow.appendChild(style);
    shadow.appendChild(ring);
    shadow.appendChild(tip);
    document.documentElement.appendChild(host);

    const reposition = () => {
      const rect = target.getBoundingClientRect();
      const pad = 4;
      ring.style.left = `${Math.max(0, rect.left - pad)}px`;
      ring.style.top = `${Math.max(0, rect.top - pad)}px`;
      ring.style.width = `${rect.width + pad * 2}px`;
      ring.style.height = `${rect.height + pad * 2}px`;

      const tipTop = rect.bottom + 12 + 120 < window.innerHeight
        ? rect.bottom + 12
        : Math.max(12, rect.top - 110);
      const tipLeft = Math.min(Math.max(12, rect.left), Math.max(12, window.innerWidth - 336));
      tip.style.top = `${tipTop}px`;
      tip.style.left = `${tipLeft}px`;
    };

    reposition();
    window.addEventListener('scroll', reposition, true);
    window.addEventListener('resize', reposition);

    activeCleanup = () => {
      window.removeEventListener('scroll', reposition, true);
      window.removeEventListener('resize', reposition);
    };

    return { found: true };
  }

  let captureActive = false;
  let captureStartedAt = 0;
  let capturedSteps = [];
  let cursorBuffer = [];
  let cursorFlushTimer = null;
  let lastMoveSampleAt = 0;
  let lastCursorPos = { cx: 0.5, cy: 0.5, cursorType: 'arrow' };
  let captureCleanup = null;

  const CURSOR_SAMPLE_INTERVAL_MS = 33;
  const CURSOR_FLUSH_INTERVAL_MS = 450;
  const CURSOR_FLUSH_BATCH_SIZE = 32;
  const NON_TEXT_INPUT_TYPES = new Set(['button', 'submit', 'reset', 'checkbox', 'radio', 'range', 'file', 'color', 'image', 'hidden']);

  function detectCursorType(el) {
    if (!el || typeof el !== 'object') return 'arrow';
    try {
      const tag = String(el.tagName || '').toUpperCase();
      if (tag === 'TEXTAREA') return 'text';
      if (tag === 'INPUT') {
        const t = String(el.type || 'text').toLowerCase();
        return NON_TEXT_INPUT_TYPES.has(t) ? 'pointer' : 'text';
      }
      if (el.isContentEditable) return 'text';
      if (el.closest?.('a[href], button, select, summary, [role="button"], [role="link"], [role="tab"], [role="menuitem"]')) {
        return 'pointer';
      }
      const computed = window.getComputedStyle ? window.getComputedStyle(el).cursor : '';
      if (computed === 'pointer') return 'pointer';
      if (computed === 'text' || computed === 'vertical-text') return 'text';
      if (computed === 'grab' || computed === 'grabbing' || computed === 'crosshair' || computed === 'move' || computed === 'not-allowed') {
        return computed;
      }
    } catch {
      // Ignore style access errors on exotic nodes.
    }
    return 'arrow';
  }

  function flushCursorBuffer() {
    if (cursorBuffer.length === 0) return;
    const batch = cursorBuffer;
    cursorBuffer = [];
    try {
      chrome.runtime.sendMessage({ type: 'CAPTURE_CURSOR_BATCH', samples: batch }, () => {
        void chrome.runtime.lastError;
      });
    } catch { /* noop */ }
  }

  function pushCursorSample(clientX, clientY, interactionType, target, visible = true) {
    if (!captureActive) return;
    const w = window.innerWidth || 1;
    const h = window.innerHeight || 1;
    const cx = Number(Math.max(0, Math.min(1, clientX / w)).toFixed(5));
    const cy = Number(Math.max(0, Math.min(1, clientY / h)).toFixed(5));
    const cursorType = target ? detectCursorType(target) : lastCursorPos.cursorType;
    lastCursorPos = { cx, cy, cursorType };

    cursorBuffer.push({
      timeMs: Math.max(0, Date.now() - captureStartedAt),
      cx,
      cy,
      visible,
      cursorType,
      interactionType,
    });

    if (cursorBuffer.length >= CURSOR_FLUSH_BATCH_SIZE) {
      flushCursorBuffer();
    }
  }

  function cleanLabelOf(el) {
    if (!el || isSensitiveTarget(el)) return '';
    const interactive = el.closest?.('button, a, [role="button"], [role="menuitem"], [role="tab"], input, select, textarea, label') || el;
    if (isSensitiveTarget(interactive)) return '';
    const aria = interactive.getAttribute?.('aria-label') || interactive.getAttribute?.('title') || '';
    if (aria.trim()) return aria.trim().replace(/\s+/g, ' ').slice(0, 100);
    const placeholder = interactive.getAttribute?.('placeholder') || '';
    if (placeholder.trim()) return placeholder.trim().replace(/\s+/g, ' ').slice(0, 100);
    // Never read `.value` of inputs — only static text of buttons/links/labels.
    if (!['INPUT', 'TEXTAREA', 'SELECT'].includes(interactive.tagName)) {
      const txt = (interactive.innerText || interactive.textContent || '').trim().replace(/\s+/g, ' ');
      if (txt) return txt.slice(0, 100);
    }
    return interactive.tagName ? interactive.tagName.toLowerCase() : '';
  }

  function currentCleanUrl() {
    try {
      const u = new URL(window.location.href);
      return `${u.origin}${u.pathname}`;
    } catch {
      return '';
    }
  }

  function recordStep(action, x, y, label) {
    if (!captureActive || capturedSteps.length >= 150) return;
    const step = {
      t_ms: Math.max(0, Date.now() - captureStartedAt),
      x: typeof x === 'number' ? Number(Math.max(0, Math.min(1, x)).toFixed(4)) : null,
      y: typeof y === 'number' ? Number(Math.max(0, Math.min(1, y)).toFixed(4)) : null,
      action,
      label: String(label || '').slice(0, 100),
      url: currentCleanUrl(),
    };
    capturedSteps.push(step);
    try {
      chrome.runtime.sendMessage({ type: 'CAPTURE_STEP_EVENT', step, count: capturedSteps.length }, () => {
        void chrome.runtime.lastError;
      });
    } catch { /* noop */ }
  }

  function startCaptureTracking(startedAt) {
    stopCaptureTracking();
    captureActive = true;
    captureStartedAt = Number(startedAt) || Date.now();
    capturedSteps = [];
    cursorBuffer = [];
    lastMoveSampleAt = 0;

    const onMouseMove = (ev) => {
      if (!captureActive || !ev.isTrusted) return;
      const now = performance.now();
      if (now - lastMoveSampleAt < CURSOR_SAMPLE_INTERVAL_MS) return;
      lastMoveSampleAt = now;
      pushCursorSample(ev.clientX, ev.clientY, 'move', ev.target, true);
    };
    const onMouseDown = (ev) => {
      if (!captureActive || !ev.isTrusted) return;
      const interactionType = ev.button === 2
        ? 'right-click'
        : ev.button === 1
          ? 'middle-click'
          : (ev.detail >= 2 ? 'double-click' : 'click');
      pushCursorSample(ev.clientX, ev.clientY, interactionType, ev.target, true);
    };
    const onMouseUp = (ev) => {
      if (!captureActive || !ev.isTrusted) return;
      pushCursorSample(ev.clientX, ev.clientY, 'mouseup', ev.target, true);
    };
    const onMouseLeave = () => {
      if (!captureActive) return;
      cursorBuffer.push({
        timeMs: Math.max(0, Date.now() - captureStartedAt),
        cx: lastCursorPos.cx,
        cy: lastCursorPos.cy,
        visible: false,
        cursorType: lastCursorPos.cursorType,
        interactionType: 'move',
      });
    };
    const onMouseEnter = (ev) => {
      if (!captureActive || !ev.isTrusted) return;
      pushCursorSample(ev.clientX, ev.clientY, 'move', ev.target, true);
    };
    const onClick = (ev) => {
      if (!captureActive || !ev.isTrusted) return;
      const w = window.innerWidth || 1;
      const h = window.innerHeight || 1;
      recordStep('click', ev.clientX / w, ev.clientY / h, cleanLabelOf(ev.target));
    };
    const onSubmit = (ev) => {
      if (!captureActive) return;
      recordStep('submit', null, null, cleanLabelOf(ev.target));
    };
    const onNav = () => {
      if (!captureActive) return;
      recordStep('navigate', null, null, document.title || '');
    };
    const onPageHide = () => {
      flushCursorBuffer();
    };

    window.addEventListener('mousemove', onMouseMove, true);
    window.addEventListener('mousedown', onMouseDown, true);
    window.addEventListener('mouseup', onMouseUp, true);
    document.addEventListener('mouseleave', onMouseLeave);
    document.addEventListener('mouseenter', onMouseEnter);
    window.addEventListener('click', onClick, true);
    window.addEventListener('submit', onSubmit, true);
    window.addEventListener('popstate', onNav);
    window.addEventListener('hashchange', onNav);
    window.addEventListener('pagehide', onPageHide);
    cursorFlushTimer = setInterval(flushCursorBuffer, CURSOR_FLUSH_INTERVAL_MS);

    captureCleanup = () => {
      window.removeEventListener('mousemove', onMouseMove, true);
      window.removeEventListener('mousedown', onMouseDown, true);
      window.removeEventListener('mouseup', onMouseUp, true);
      document.removeEventListener('mouseleave', onMouseLeave);
      document.removeEventListener('mouseenter', onMouseEnter);
      window.removeEventListener('click', onClick, true);
      window.removeEventListener('submit', onSubmit, true);
      window.removeEventListener('popstate', onNav);
      window.removeEventListener('hashchange', onNav);
      window.removeEventListener('pagehide', onPageHide);
      if (cursorFlushTimer !== null) {
        clearInterval(cursorFlushTimer);
        cursorFlushTimer = null;
      }
    };
  }

  function stopCaptureTracking() {
    captureActive = false;
    if (typeof captureCleanup === 'function') {
      captureCleanup();
      captureCleanup = null;
    }
    const remainingSamples = cursorBuffer.slice();
    cursorBuffer = [];
    return {
      steps: capturedSteps.slice(),
      cursorSamples: remainingSamples,
    };
  }

  chrome.runtime.onMessage.addListener((msg, _sender, sendResponse) => {
    if (msg?.type === 'COPILOT_HIGHLIGHT_STEP') {
      sendResponse(highlightStep(msg));
      return true;
    }
    if (msg?.type === 'COPILOT_CLEAR_HIGHLIGHT') {
      clearHighlight();
      sendResponse({ cleared: true });
      return true;
    }
    if (msg?.type === 'DEMOBOX_CAPTURE_START') {
      startCaptureTracking(msg.startedAt);
      sendResponse({ ok: true });
      return true;
    }
    if (msg?.type === 'DEMOBOX_CAPTURE_STOP') {
      const { steps, cursorSamples } = stopCaptureTracking();
      sendResponse({ ok: true, steps, cursorSamples });
      return true;
    }
    return false;
  });
})();
