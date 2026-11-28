<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Laminas\Diactoros\Stream;
use Presentation\Response\Response;
use Presentation\Security\CanonicalPublicUrl;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Lightweight zero-dependency website embed script (`/embed/demo.js`).
 *
 * Lets any company drop a single `<script>` tag on their marketing site to open
 * their live AI Demo Agent in a full-screen modal iframe over any "Demander une démo" button.
 */
#[Route(path: '/embed/demo.js', method: RequestMethod::GET)]
class DemoEmbedScriptRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private CanonicalPublicUrl $urls,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $origin = rtrim($this->urls->forPath('/'), '/');
        $originJson = json_encode($origin, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        $js = <<<JS
(function () {
  if (window.__afDemoLoaded) return;
  window.__afDemoLoaded = true;

  var script = document.currentScript;
  var fallbackOrigin = {$originJson};
  var scriptOrigin = fallbackOrigin;
  try {
    if (script && script.src) {
      scriptOrigin = new URL(script.src).origin;
    }
  } catch (e) {}

  var defaultSlug = script ? (script.getAttribute('data-demo') || '').trim() : '';
  var buttonLabel = script ? (script.getAttribute('data-label') || 'Demander une démo').trim() : 'Demander une démo';
  var accent = script ? (script.getAttribute('data-accent') || '#111827').trim() : '#111827';
  var showFloating = !script || script.getAttribute('data-floating') !== 'false';
  var position = script ? (script.getAttribute('data-position') || 'bottom-right').trim() : 'bottom-right';

  var backdrop = null;
  var frame = null;

  function closeModal() {
    if (!backdrop) return;
    backdrop.style.opacity = '0';
    var node = backdrop;
    backdrop = null;
    frame = null;
    document.body.style.overflow = '';
    setTimeout(function () {
      if (node && node.parentNode) node.parentNode.removeChild(node);
    }, 180);
  }

  function openModal(slug) {
    var targetSlug = (slug || defaultSlug || '').trim();
    if (!targetSlug) return;
    closeModal();

    backdrop = document.createElement('div');
    backdrop.setAttribute('role', 'dialog');
    backdrop.setAttribute('aria-modal', 'true');
    backdrop.style.cssText = [
      'position:fixed', 'inset:0', 'z-index:2147483647',
      'display:flex', 'align-items:center', 'justify-content:center',
      'padding:16px', 'background:rgba(9,11,16,0.72)',
      'backdrop-filter:blur(8px)', '-webkit-backdrop-filter:blur(8px)',
      'opacity:0', 'transition:opacity 180ms ease'
    ].join(';');

    var shell = document.createElement('div');
    shell.style.cssText = [
      'position:relative', 'width:min(1180px, 96vw)', 'height:min(760px, 92vh)',
      'border-radius:18px', 'overflow:hidden',
      'background:#0d0f12', 'box-shadow:0 28px 90px rgba(0,0,0,0.48)',
      'border:1px solid rgba(255,255,255,0.12)'
    ].join(';');

    frame = document.createElement('iframe');
    frame.src = scriptOrigin + '/w/' + encodeURIComponent(targetSlug) + '?embed=1';
    frame.allow = 'microphone; autoplay; clipboard-write; fullscreen';
    frame.setAttribute('allowfullscreen', 'true');
    frame.style.cssText = 'width:100%;height:100%;border:0;display:block;background:transparent;';

    shell.appendChild(frame);
    backdrop.appendChild(shell);
    backdrop.addEventListener('click', function (ev) {
      if (ev.target === backdrop) closeModal();
    });

    document.body.style.overflow = 'hidden';
    document.body.appendChild(backdrop);
    requestAnimationFrame(function () {
      if (backdrop) backdrop.style.opacity = '1';
    });
  }

  window.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape' && backdrop) closeModal();
  });

  window.addEventListener('message', function (ev) {
    if (ev.origin !== scriptOrigin) return;
    if (ev.data && ev.data.type === 'af-demo:close') closeModal();
  });

  document.addEventListener('click', function (ev) {
    var el = ev.target && ev.target.closest ? ev.target.closest('[data-demo-trigger]') : null;
    if (!el) return;
    ev.preventDefault();
    var slug = (el.getAttribute('data-demo-trigger') || el.getAttribute('data-demo') || defaultSlug).trim();
    openModal(slug);
  });

  function mountFloatingButton() {
    if (!showFloating || !defaultSlug || document.getElementById('af-demo-launcher')) return;
    var btn = document.createElement('button');
    btn.id = 'af-demo-launcher';
    btn.type = 'button';
    btn.style.cssText = [
      'position:fixed',
      position === 'bottom-left' ? 'left:22px' : 'right:22px',
      'bottom:22px', 'z-index:2147483000',
      'display:inline-flex', 'align-items:center', 'gap:10px',
      'padding:11px 18px', 'border-radius:999px', 'border:1px solid rgba(255,255,255,0.16)',
      'background:' + accent, 'color:#ffffff',
      'font:600 14px/1.2 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif',
      'box-shadow:0 12px 32px rgba(0,0,0,0.28)', 'cursor:pointer',
      'transition:transform 140ms ease, box-shadow 140ms ease'
    ].join(';');

    var orb = document.createElement('span');
    orb.style.cssText = 'width:10px;height:10px;border-radius:999px;background:radial-gradient(circle at 30% 30%,#a7f3d0,#38bdf8 65%,#2563eb);box-shadow:0 0 10px rgba(56,189,248,0.85);flex-shrink:0;';
    var txt = document.createElement('span');
    txt.textContent = buttonLabel;
    btn.appendChild(orb);
    btn.appendChild(txt);
    btn.addEventListener('mouseenter', function () { btn.style.transform = 'translateY(-1px)'; });
    btn.addEventListener('mouseleave', function () { btn.style.transform = 'none'; });
    btn.addEventListener('click', function () { openModal(defaultSlug); });
    document.body.appendChild(btn);
  }

  window.AgentFormationDemo = { open: openModal, close: closeModal };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', mountFloatingButton);
  } else {
    mountFloatingButton();
  }
})();
JS;

        $stream = new Stream('php://temp', 'wb+');
        $stream->write($js);
        $stream->rewind();

        return new Response($stream, StatusCode::OK, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'public, max-age=300',
            'Access-Control-Allow-Origin' => '*',
            'Cross-Origin-Resource-Policy' => 'cross-origin',
        ]);
    }
}
