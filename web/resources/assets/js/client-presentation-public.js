import { getCsrfToken } from './helpers.js';
import { __, loadLocaleCatalog } from './base/translate.js';
import { buildPublicPresentationJsonRequest } from './client-presentation-public-utils.js';
import { assetCardHtml, watchAssetMedia } from './app/asset-card.js';
// Loaded on demand: an entry's own CSS is not linked by the page, a dynamic import is.
import('../css/annotations.css');

const state = {
  presentation: null,
  recipient: null,
  recipientToken: '',
  reviewTokens: {},
  password: '',
  reviewNotice: '',
  viewedBlocks: new Set(),
  // The author's "See it as the client will": nothing is sent or counted.
  preview: false,
  // The render being annotated (e26): its card and the numbered points with their remarks.
  annotation: null,
};

function readPayload() {
  const element = document.getElementById('client-presentation-public-data');
  if (!element) {
    return { presentation: null, recipient: null };
  }

  try {
    return JSON.parse(element.textContent || '{}');
  } catch {
    return { presentation: null, recipient: null };
  }
}

function takeInvitationFromFragment() {
  const fragment = window.location.hash.startsWith('#')
    ? window.location.hash.slice(1)
    : '';
  if (!fragment) {
    return { recipientToken: '', reviewTokens: {} };
  }

  const params = new URLSearchParams(fragment);
  const recipientToken = params.get('recipient') || '';
  const reviewTokens = {
    approved: params.get('review_approved') || '',
    changes_requested: params.get('review_changes_requested') || '',
  };
  if (!recipientToken && !reviewTokens.approved && !reviewTokens.changes_requested) {
    return { recipientToken: '', reviewTokens: {} };
  }

  // URL fragments are not sent to the server. Remove the capabilities from
  // browser history after capture and keep them in memory only.
  window.history.replaceState(null, '', `${window.location.pathname}${window.location.search}`);

  return { recipientToken, reviewTokens };
}

function escapeHtml(value) {
  const div = document.createElement('div');
  div.textContent = String(value || '');
  return div.innerHTML;
}

function inlineHtml(value) {
  return escapeHtml(value)
    .replace(/&lt;(\/?(?:b|strong|i|em|u|mark|code))&gt;/g, '<$1>')
    .replace(/&lt;br\s*\/?&gt;/g, '<br>');
}

function blockHtml(block) {
  const type = block?.type || '';
  const data = block?.data || {};
  const blockId = block?.id || data.block_id || '';

  // An empty line or heading (a template's hint not written in) is not shown.
  if (['paragraph', 'header'].includes(type) && !String(data.text || '').replace(/<[^>]*>/g, '').trim()) {
    return '';
  }

  let html = '';
  if (type === 'header') {
    const level = Math.min(3, Math.max(1, Number(data.level || 2)));
    const sizeClass = level === 1 ? 'text-3xl' : 'text-2xl';
    html = `<h${level} class="mt-8 ${sizeClass} font-bold">${inlineHtml(data.text)}</h${level}>`;
  } else if (type === 'quote') {
    html = `<blockquote class="my-6 border-s-4 border-line bg-intermediate p-4 text-content-dimmed">${inlineHtml(data.text)}</blockquote>`;
  } else if (type === 'list') {
    const items = Array.isArray(data.items) ? data.items : [];
    const tag = data.style === 'ordered' ? 'ol' : 'ul';
    html = `<${tag} class="my-4 ms-6 ${tag === 'ol' ? 'list-decimal' : 'list-disc'}">${items.map((item) => `<li>${inlineHtml(item?.content || item)}</li>`).join('')}</${tag}>`;
  } else if (type === 'avataworkAsset') {
    html = assetHtml(data);
  } else {
    html = `<p class="my-4 leading-relaxed text-content-dimmed">${inlineHtml(data.text || '')}</p>`;
  }

  return `<div data-view-block="${escapeHtml(blockId)}">${html}</div>`;
}

function assetHtml(data) {
  // The documents' card; the comment and annotate buttons are this page's own.
  const target = `data-comment-block="${escapeHtml(data.block_id)}" data-comment-asset="${escapeHtml(data.asset_id)}" data-comment-type="${escapeHtml(data.asset_type || 'asset')}"`;
  const annotable = ['image', 'video'].includes(data.asset_type) && Boolean(data.preview_url || data.thumbnail_url || data.download_url);

  return `<div class="my-6">${assetCardHtml(data, {
    footer: `<div class="flex flex-wrap gap-2">
      <button type="button" class="button button-sm button-outline" ${target}>
        <i class="ti ti-message-plus"></i>
        ${__('Comment on this')}
      </button>
      ${annotable ? `<button type="button" class="button button-sm button-outline" data-annotate ${target}>
        <i class="ti ti-pencil-pin"></i>
        ${__('Annotate')}
      </button>` : ''}
    </div>`,
  })}</div>`;
}

/** The numbered points over a render (e26), placed in percent of the picture. */
function pinsHtml(points) {
  return points.map((point, n) => `<span class="cp-annot-pin" style="left:${point.x * 100}%;top:${point.y * 100}%">${n + 1}</span>`).join('');
}

function renderComments(comments = []) {
  if (!comments.length) {
    return `<p class="text-sm text-content-dimmed">${__('No comments yet.')}</p>`;
  }

  return comments.map((comment) => `
    <article class="rounded-lg border border-line-dimmed bg-main p-3">
      <div class="flex items-center justify-between gap-3">
        <strong>${escapeHtml(comment.author_name)}</strong>
        <span class="badge">${comment.annotations?.length
          ? escapeHtml(comment.annotations.length === 1
            ? __('1 point on the picture')
            : __(':count points on the picture').replace(':count', comment.annotations.length))
          : (comment.block_id ? __('Block') : 'Global')}</span>
      </div>
      <p class="mt-2 whitespace-pre-line text-sm text-content-dimmed">${escapeHtml(comment.message)}</p>
    </article>
  `).join('');
}

function reviewStatusLabel(status) {
  return {
    open: __('Open for comments'),
    requested: __('Approval requested'),
    approved: __('Approved by the client'),
    changes_requested: __('Changes requested'),
  }[status] || status || __('Open for comments');
}

function renderReviewPanel(presentation, recipient) {
  const status = presentation.review_status || 'open';
  const reviewTokens = state.reviewTokens;
  const approvedToken = reviewTokens.approved || '';
  const changesToken = reviewTokens.changes_requested || '';
  const canReview = Boolean(state.recipientToken && (approvedToken || changesToken));

  if (!canReview) {
    return `
      <section class="mt-12 rounded-2xl border border-line-dimmed bg-intermediate p-5" data-review-panel>
        <h2 class="text-xl font-medium">${__('Client approval')}</h2>
        <p class="mt-1 text-sm text-content-dimmed">${escapeHtml(__('Current status: :status').replace(':status', () => reviewStatusLabel(status)))}</p>
        <p class="mt-3 text-sm text-content-dimmed">${__('You can keep viewing with this link. To approve or request changes, use the personal, time-limited invitation you received by email.')}</p>
      </section>
    `;
  }

  const recipientIdentity = recipient?.name || recipient?.email;

  return `
    <section class="mt-12 rounded-2xl border border-line-dimmed bg-intermediate p-5" data-review-panel>
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 class="text-xl font-medium">${__('Client approval')}</h2>
          <p class="mt-1 text-sm text-content-dimmed">${escapeHtml(__('Current status: :status').replace(':status', () => reviewStatusLabel(status)))}</p>
        </div>
        ${state.reviewNotice ? `<span class="badge">${escapeHtml(state.reviewNotice)}</span>` : ''}
      </div>

      <form class="mt-4 grid gap-3" data-review-form>
        <input type="hidden" name="review_token" value="">
        <p class="text-sm text-content-dimmed">${recipientIdentity
          ? __('You’re replying as <strong>:name</strong>.').replace(':name', () => escapeHtml(recipientIdentity))
          : __('You’re replying through your personal invitation.')}</p>
        <textarea class="input hidden min-h-28" name="message" placeholder="${escapeHtml(__('Describe the changes you need'))}" data-review-message></textarea>
        <p class="hidden text-sm text-failure" data-review-error></p>
        <div class="flex flex-col gap-2 sm:flex-row">
          ${approvedToken ? `<button type="button" class="button" data-review-submit="approved">
            <i class="ti ti-circle-check"></i>
            ${__('Approve')}
          </button>` : ''}
          ${changesToken ? `<button type="button" class="button button-outline" data-review-submit="changes_requested">
            <i class="ti ti-pencil"></i>
            ${__('Request changes')}
          </button>` : ''}
        </div>
      </form>
    </section>
  `;
}

function renderLocked(root) {
  const presentation = state.presentation || {};
  const options = presentation.share_options || {};

  root.innerHTML = `
    <section class="mx-auto max-w-xl rounded-2xl border border-line-dimmed bg-intermediate p-6">
      <div class="text-sm font-semibold text-content-dimmed">${escapeHtml(options.branding_title || presentation.folder?.name || __('Presentation'))}</div>
      <h1 class="mt-2 text-3xl font-bold">${escapeHtml(presentation.title)}</h1>
      ${options.branding_note ? `<p class="mt-3 text-content-dimmed">${escapeHtml(options.branding_note)}</p>` : ''}
      <form class="mt-6 grid gap-3" data-unlock-form>
        <label class="text-sm font-bold">${__('Password')}</label>
        <input class="input" type="password" name="password" autocomplete="current-password" placeholder="${escapeHtml(__('Password you received with the presentation'))}" required>
        <button type="submit" class="button w-full">
          <i class="ti ti-lock-open"></i>
          ${__('Open presentation')}
        </button>
        <p class="hidden text-sm text-failure" data-unlock-error>${__('Incorrect password.')}</p>
      </form>
    </section>
  `;

  root.querySelector('[data-unlock-form]')?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const form = event.currentTarget;
    const password = String(new FormData(form).get('password') || '');
    const token = tokenFromUrl();
    const response = await fetch(
      `/api/public/presentations/${token}/unlock`,
      buildPublicPresentationJsonRequest({
        password,
        recipient_token: state.recipientToken,
      }, getCsrfToken())
    );

    if (!response.ok) {
      form.querySelector('[data-unlock-error]')?.classList.remove('hidden');
      return;
    }

    state.password = password;
    state.presentation = await response.json();
    renderUnlocked(root);
  });
}

function renderUnlocked(root) {
  const presentation = state.presentation;
  const recipient = state.recipient;
  const options = presentation.share_options || {};
  const content = Array.isArray(presentation.content?.blocks) ? presentation.content.blocks : [];
  // A presentation opens on its title heading: it is the page's title, not a second one.
  const lead = content[0]?.type === 'header' && Number(content[0].data?.level) === 1
    && String(content[0].data?.text || '').replace(/<[^>]*>/g, '').trim()
    ? content[0]
    : null;
  const blocks = lead ? content.slice(1) : content;

  root.innerHTML = `
    <header class="mb-10 border-b border-line-dimmed pb-6">
      <div class="text-sm font-semibold text-content-dimmed">${escapeHtml(options.branding_title || presentation.folder?.name || __('Presentation'))}</div>
      <h1 class="mt-2 text-4xl font-bold">${lead ? inlineHtml(lead.data.text) : escapeHtml(presentation.title)}</h1>
      ${options.branding_note ? `<p class="mt-3 max-w-2xl text-content-dimmed">${escapeHtml(options.branding_note)}</p>` : ''}
    </header>

    <section class="client-presentation-body">
      ${blocks.map(blockHtml).join('')}
    </section>

    ${renderReviewPanel(presentation, recipient)}

    <section class="mt-12 rounded-2xl border border-line-dimmed bg-intermediate p-5">
      <h2 class="text-xl font-bold">${__('Leave feedback')}</h2>
      <form class="mt-4 grid gap-3" data-feedback-form>
        <input type="hidden" name="recipient_token" value="${escapeHtml(state.recipientToken)}">
        <input type="hidden" name="block_id" value="">
        <input type="hidden" name="asset_id" value="">
        <input type="hidden" name="asset_type" value="">
        <input type="text" name="website" value="" autocomplete="off" tabindex="-1" class="hidden" aria-hidden="true">
        <div class="grid gap-3 sm:grid-cols-2">
          <input class="input" name="name" placeholder="${escapeHtml(__('Your name'))}" value="${escapeHtml(recipient?.name || '')}" required>
          <input class="input" name="email" type="email" placeholder="${escapeHtml(__('Your email'))}" value="${escapeHtml(recipient?.email || '')}" required>
        </div>
        <textarea class="input min-h-28" name="message" placeholder="${escapeHtml(__('Your comment'))}" required></textarea>
        <div data-captcha-slot></div>
        <button type="submit" class="button w-full sm:w-auto">${__('Send feedback')}</button>
      </form>
      <div class="mt-6 grid gap-3" data-comments>${renderComments(presentation.comments || [])}</div>
    </section>
  `;

  bind(root);
  watchAssetMedia(root);
  if (!state.preview) {
    trackSections(root);
  }
}

function render() {
  const payload = readPayload();
  const invitation = takeInvitationFromFragment();
  state.presentation = payload.presentation;
  state.recipient = payload.recipient;
  state.preview = Boolean(payload.preview);
  state.recipientToken = invitation.recipientToken || payload.recipient?.token || '';
  state.reviewTokens = invitation.reviewTokens;
  const root = document.getElementById('client-presentation-public-root');

  if (!root || !state.presentation) {
    return;
  }

  state.presentation.requires_password ? renderLocked(root) : renderUnlocked(root);
}

function bind(root) {
  const form = root.querySelector('[data-feedback-form]');
  const blockInput = form?.querySelector('[name="block_id"]');
  const assetInput = form?.querySelector('[name="asset_id"]');
  const typeInput = form?.querySelector('[name="asset_type"]');
  moveCaptchaIntoForm(form);
  bindReview(root);

  const target = (button) => {
    blockInput.value = button.dataset.commentBlock || '';
    assetInput.value = button.dataset.commentAsset || '';
    typeInput.value = button.dataset.commentType || '';
  };

  root.querySelectorAll('[data-comment-block]:not([data-annotate])').forEach((button) => {
    button.addEventListener('click', () => {
      stopAnnotating();
      target(button);
      form.scrollIntoView({ behavior: 'smooth', block: 'center' });
      form.querySelector('[name="message"]')?.focus();
    });
  });

  root.querySelectorAll('[data-annotate]').forEach((button) => {
    button.addEventListener('click', () => startAnnotating(button, form, () => target(button)));
  });

  form?.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (state.preview) {
      window.toast?.show?.(__('This is a preview: nothing is sent.'), 'ti-eye');
      return;
    }

    const token = tokenFromUrl();
    const payload = Object.fromEntries(new FormData(form).entries());
    payload.password = state.password;
    const points = state.annotation?.points.filter((point) => point.text.trim()) || [];
    if (points.length) {
      payload.annotations = points;
    }
    payload['captcha-token'] = window.captcha?.el?.value || payload['captcha-token'] || '';

    const response = await fetch(
      `/api/public/presentations/${token}/comments`,
      buildPublicPresentationJsonRequest(payload, getCsrfToken())
    );

    if (!response.ok) {
      let message = __('Couldn’t send your feedback right now.');
      try {
        const error = await response.json();
        message = error.message || message;
      } catch {}
      // V5 feedback is a toast; it renders HTML, so the server text is escaped.
      window.toast?.error(escapeHtml(message));
      return;
    }

    const comment = await response.json();
    if (comment.ok && !comment.id) {
      form.reset();
      resetCaptcha();
      return;
    }

    const list = root.querySelector('[data-comments]');
    list.insertAdjacentHTML('afterbegin', renderComments([comment]));
    stopAnnotating();
    const name = form.querySelector('[name="name"]')?.value || '';
    const email = form.querySelector('[name="email"]')?.value || '';
    form.reset();
    form.querySelector('[name="recipient_token"]').value = state.recipientToken;
    form.querySelector('[name="name"]').value = name;
    form.querySelector('[name="email"]').value = email;
    resetCaptcha();
  });
}

/**
 * Annotating a render (e26): each click on the picture places a numbered point (8 at most), a video
 * paused where it was clicked; the remarks are written under the card and sent as one comment with
 * the name and email of the feedback form.
 */
function startAnnotating(button, form, aim) {
  const card = button.closest('.avata-presentation-asset');
  const frame = card?.querySelector('.avata-presentation-asset__media');
  const media = frame?.querySelector('img, video');
  if (!media) {
    return;
  }
  if (state.annotation?.card === card) {
    state.annotation.layer.focus();
    return;
  }
  stopAnnotating();
  aim();
  if (media.tagName === 'VIDEO') {
    media.pause();
  }

  // The layer lies over the media, at its size, without moving it: a video moved in the page starts over.
  const box = media.parentElement;
  box.classList.add('cp-annot-host');
  const layer = document.createElement('div');
  layer.className = 'cp-annot-layer';
  layer.tabIndex = 0;
  layer.setAttribute('role', 'application');
  layer.setAttribute('aria-label', __('Click on the picture to place a point'));
  box.append(layer);
  const fit = () => Object.assign(layer.style, {
    left: `${media.offsetLeft}px`, top: `${media.offsetTop}px`, width: `${media.offsetWidth}px`, height: `${media.offsetHeight}px`,
  });
  fit();
  window.addEventListener('resize', fit);

  const panel = document.createElement('div');
  panel.className = 'mt-3 grid gap-3 rounded-xl border border-line-dimmed bg-intermediate p-4';
  card.after(panel);

  state.annotation = { card, box, media, layer, panel, fit, points: [] };
  const message = form.querySelector('[name="message"]');

  const draw = () => {
    const { points } = state.annotation;
    layer.innerHTML = pinsHtml(points);
    message.required = points.length === 0;
    panel.innerHTML = `
      <div class="flex flex-wrap items-center justify-between gap-2">
        <strong class="text-sm">${__('Annotate')}</strong>
        <span class="text-xs text-content-dimmed">${points.length >= 8
          ? __('8 points at most.')
          : __('Click on the picture to place a point, then say what to change there.')}</span>
      </div>
      ${points.map((point, n) => `
        <div class="flex items-center gap-2">
          <span class="cp-annot-pin cp-annot-pin--static">${n + 1}</span>
          <input class="input input-sm grow" data-annot-text="${n}" value="${escapeHtml(point.text)}" maxlength="500" placeholder="${escapeHtml(__('What to change here'))}">
          <button type="button" class="button button-xs button-outline" data-annot-remove="${n}" aria-label="${escapeHtml(__('Remove this point'))}"><i class="ti ti-x"></i></button>
        </div>`).join('')}
      <div class="flex flex-wrap gap-2">
        <button type="button" class="button button-sm" data-annot-send ${points.length ? '' : 'disabled'}>
          <i class="ti ti-send"></i>
          ${__('Send my remarks')}
        </button>
        <button type="button" class="button button-sm button-outline" data-annot-cancel>${__('Cancel')}</button>
      </div>`;
  };

  layer.addEventListener('click', (event) => {
    const { points } = state.annotation;
    if (points.length >= 8) {
      return;
    }
    readRemarks();
    // Measured on the layer the pins are drawn on, so a point lands where it was clicked.
    const rect = layer.getBoundingClientRect();
    points.push({
      x: Math.min(1, Math.max(0, (event.clientX - rect.left) / rect.width)),
      y: Math.min(1, Math.max(0, (event.clientY - rect.top) / rect.height)),
      t: media.tagName === 'VIDEO' ? Math.round(media.currentTime * 100) / 100 : null,
      text: '',
    });
    draw();
    // The page stays still while points are placed: the next click lands where the picture is seen.
    panel.querySelector(`[data-annot-text="${points.length - 1}"]`)?.focus({ preventScroll: true });
  });

  // The remarks are read from their fields, the only place they are written.
  const readRemarks = () => panel.querySelectorAll('[data-annot-text]').forEach((input) => {
    state.annotation.points[Number(input.dataset.annotText)].text = input.value;
  });

  panel.addEventListener('click', (event) => {
    const remove = event.target.closest('[data-annot-remove]');
    readRemarks();
    if (remove) {
      state.annotation.points.splice(Number(remove.dataset.annotRemove), 1);
      draw();
    } else if (event.target.closest('[data-annot-cancel]')) {
      stopAnnotating();
    } else if (event.target.closest('[data-annot-send]')) {
      const blank = panel.querySelector('[data-annot-text]:placeholder-shown');
      if (!state.annotation.points.some((point) => point.text.trim())) {
        window.toast?.error(escapeHtml(__('Say what to change at each point.')));
        blank?.focus();
        return;
      }
      // Name and email come from the feedback form: it asks for them if they are missing.
      if (!form.reportValidity()) {
        form.scrollIntoView({ behavior: 'smooth', block: 'center' });
        return;
      }
      form.requestSubmit();
    }
  });

  draw();
  card.scrollIntoView({ behavior: 'smooth', block: 'center' });
}

function stopAnnotating() {
  const annotation = state.annotation;
  if (!annotation) {
    return;
  }
  annotation.layer.remove();
  annotation.box.classList.remove('cp-annot-host');
  window.removeEventListener('resize', annotation.fit);
  annotation.panel.remove();
  document.querySelector('[data-feedback-form] [name="message"]')?.setAttribute('required', '');
  state.annotation = null;
}

function bindReview(root) {
  const form = root.querySelector('[data-review-form]');
  const error = form?.querySelector('[data-review-error]');
  const message = form?.querySelector('[data-review-message]');
  if (!form || !error || !message) {
    return;
  }

  form.querySelectorAll('[data-review-submit]').forEach((button) => {
    button.addEventListener('click', async () => {
      const status = button.dataset.reviewSubmit || '';
      const reviewToken = state.reviewTokens[status] || '';
      error.classList.add('hidden');
      error.textContent = '';

      if (!reviewToken) {
        error.textContent = __('Invalid or expired approval invitation.');
        error.classList.remove('hidden');
        return;
      }

      form.querySelector('[name="review_token"]').value = reviewToken;

      if (status === 'changes_requested') {
        message.classList.remove('hidden');
        message.required = true;
        if (!message.value.trim()) {
          error.textContent = __('Describe the changes you’re requesting.');
          error.classList.remove('hidden');
          message.focus();
          return;
        }
      } else {
        message.required = false;
      }

      if (!form.reportValidity()) {
        return;
      }

      await submitReview(root, form, status, button);
    });
  });
}

async function submitReview(root, form, status, button) {
  button.disabled = true;
  const token = tokenFromUrl();
  const payload = Object.fromEntries(new FormData(form).entries());
  payload.status = status;
  payload.password = state.password;

  try {
    const response = await fetch(
      `/api/public/presentations/${token}/review`,
      buildPublicPresentationJsonRequest(payload, getCsrfToken())
    );

    if (!response.ok) {
      let message = __('Couldn’t save your decision right now.');
      try {
        const error = await response.json();
        message = error.message || message;
      } catch {}
      throw new Error(message);
    }

    state.presentation = await response.json();
    state.reviewNotice = status === 'approved'
      ? __('Approval sent')
      : __('Request sent');
    state.reviewTokens = {};
    renderUnlocked(root);
  } catch (error) {
    const errorNode = form.querySelector('[data-review-error]');
    errorNode.textContent = error.message;
    errorNode.classList.remove('hidden');
  } finally {
    button.disabled = false;
  }
}

function moveCaptchaIntoForm(form) {
  const slot = form?.querySelector('[data-captcha-slot]');
  const source = document.getElementById('client-presentation-captcha-source');
  if (!slot || !source || !source.firstElementChild) {
    return;
  }

  const captcha = source.firstElementChild;
  captcha.classList.remove('hidden');
  slot.appendChild(captcha);
  source.remove();
}

function resetCaptcha() {
  try {
    window.captcha?.reset?.();
  } catch {}
}

function trackSections(root) {
  if (!('IntersectionObserver' in window)) {
    return;
  }

  const observer = new IntersectionObserver((entries) => {
    const visible = entries
      .filter((entry) => entry.isIntersecting)
      .map((entry) => entry.target.dataset.viewBlock)
      .filter((id) => id && !state.viewedBlocks.has(id));

    if (!visible.length) {
      return;
    }

    visible.forEach((id) => state.viewedBlocks.add(id));
    fetch(
      `/api/public/presentations/${tokenFromUrl()}/events`,
      buildPublicPresentationJsonRequest({
        password: state.password,
        block_ids: visible,
        recipient_token: state.recipientToken,
      }, getCsrfToken())
    ).catch(() => {});
  }, { threshold: 0.65 });

  root.querySelectorAll('[data-view-block]').forEach((node) => observer.observe(node));
}

function tokenFromUrl() {
  return window.location.pathname.split('/').filter(Boolean).pop();
}

// The page renders once the viewer's catalogue is in, like the app does.
loadLocaleCatalog().then(render);
