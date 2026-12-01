#!/usr/bin/env node
/**
 * Server-side kinetic visual overlay renderer for filmed tutorials (Chantier 2).
 *
 * Uses offline Chromium (`puppeteer-core`) + `motion-physics.js` closed-form springs
 * to render crisp SVG/HTML pedagogical effects (arrows, callouts, spotlights, click
 * ripples, keystroke HUDs, motion inserts) and composites them with FFmpeg blur & zoom
 * onto `montage.mp4` — 100% server-side, independent of OpenScreen or Windows PCs.
 *
 * Usage:
 *   Preview single annotated frame:
 *     node render-overlay.mjs --mode preview --spec spec.json --bg frame.png --at-ms 3500 --out out.png
 *   Composite full video:
 *     node render-overlay.mjs --mode composite --spec spec.json --input base.mp4 --out out.mp4 --fps 30
 */

import fs from 'node:fs';
import path from 'node:path';
import { execFileSync, spawn } from 'node:child_process';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const puppeteer = require('puppeteer-core');

function parseArgs(argv) {
    const out = {};
    for (let i = 2; i < argv.length; i++) {
        const arg = argv[i];
        if (arg.startsWith('--')) {
            const key = arg.slice(2);
            const next = argv[i + 1];
            if (next && !next.startsWith('--')) {
                out[key] = next;
                i++;
            } else {
                out[key] = true;
            }
        }
    }
    return out;
}

function resolveEffects(spec) {
    const chapters = Array.isArray(spec.chapters) ? spec.chapters : [];
    const byStep = new Map();
    for (const c of chapters) {
        if (typeof c.step === 'number') {
            byStep.set(c.step, c);
        }
    }
    const videoDur = Math.max(1000, Number(spec.duration_ms || 15000));
    const accent = typeof spec.brand?.accent === 'string' && /^#[0-9a-fA-F]{6}$/.test(spec.brand.accent)
        ? spec.brand.accent
        : '#FA5D19';

    const resolved = [];
    for (const raw of Array.isArray(spec.effects) ? spec.effects : []) {
        if (!raw || typeof raw !== 'object') continue;
        const ch = typeof raw.step === 'number' ? byStep.get(raw.step) : null;
        let startMs = typeof raw.start_ms === 'number' ? raw.start_ms : null;
        let endMs = typeof raw.end_ms === 'number' ? raw.end_ms : null;

        if (raw.kind === 'ripple') {
            const dur = typeof raw.duration_ms === 'number' ? raw.duration_ms : 850;
            if (typeof raw.at_ms === 'number') {
                startMs = raw.at_ms;
            } else if (ch) {
                const off = typeof raw.offset_ms === 'number'
                    ? raw.offset_ms
                    : (typeof ch.click_ms === 'number' ? Math.max(0, ch.click_ms - ch.start_ms) : 250);
                startMs = ch.start_ms + off;
            } else {
                startMs = startMs ?? 300;
            }
            endMs = startMs + dur;
        } else {
            if (startMs === null) {
                if (ch) {
                    startMs = ch.start_ms + (typeof raw.offset_ms === 'number' ? raw.offset_ms : 150);
                } else {
                    startMs = 200;
                }
            }
            if (endMs === null) {
                if (typeof raw.duration_ms === 'number') {
                    endMs = startMs + raw.duration_ms;
                } else if (ch) {
                    endMs = Math.max(startMs + 800, ch.end_ms - 120);
                } else {
                    endMs = Math.min(videoDur, startMs + 2800);
                }
            }
        }

        startMs = Math.max(0, Math.min(videoDur - 100, Math.round(startMs)));
        endMs = Math.max(startMs + 200, Math.min(videoDur, Math.round(endMs)));

        resolved.push({
            ...raw,
            color: raw.color || accent,
            start_ms: startMs,
            end_ms: endMs,
        });
    }
    return { effects: resolved, accent, duration_ms: videoDur };
}

function mergeIntervals(effects) {
    const raw = effects
        .filter((e) => !['zoom', 'blur'].includes(e.kind))
        .map((e) => [e.start_ms, e.end_ms])
        .sort((a, b) => a[0] - b[0]);
    const merged = [];
    for (const [s, e] of raw) {
        if (merged.length === 0 || s > merged[merged.length - 1][1] + 250) {
            merged.push([s, e]);
        } else {
            merged[merged.length - 1][1] = Math.max(merged[merged.length - 1][1], e);
        }
    }
    return merged;
}

function buildOverlayHtml(width, height, resolved, bgDataUri = null, previewBlurs = false) {
    const motionPath = '/opt/hyperframes/vendor/motion-physics.js';
    const motionCode = fs.existsSync(motionPath) ? fs.readFileSync(motionPath, 'utf8') : '';
    const specJson = JSON.stringify({
        width,
        height,
        accent: resolved.accent,
        effects: resolved.effects,
        previewBlurs,
    });

    return `<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8" />
<style>
  * { box-sizing: border-box; margin: 0; padding: 0; }
  html, body {
    width: ${width}px;
    height: ${height}px;
    overflow: hidden;
    background: ${bgDataUri ? `url("${bgDataUri}") center/cover no-repeat` : 'transparent'};
    font-family: "Inter", -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
    -webkit-font-smoothing: antialiased;
  }
  #stage {
    position: relative;
    width: ${width}px;
    height: ${height}px;
    overflow: hidden;
  }
  svg#vector-layer {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    pointer-events: none;
  }
  #dom-layer {
    position: absolute;
    inset: 0;
    pointer-events: none;
  }
  .callout-card {
    position: absolute;
    max-width: 340px;
    padding: 12px 16px;
    border-radius: 14px;
    background: rgba(20, 20, 19, 0.90);
    color: #FAF9F5;
    border: 1px solid rgba(250, 249, 245, 0.16);
    box-shadow: 0 18px 40px -12px rgba(0, 0, 0, 0.45), 0 0 0 1px rgba(0, 0, 0, 0.25);
    will-change: transform, opacity;
  }
  .callout-badge {
    display: inline-block;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    padding: 2px 8px;
    border-radius: 999px;
    color: #fff;
    margin-bottom: 6px;
  }
  .callout-title {
    font-size: 16px;
    font-weight: 600;
    line-height: 1.3;
    color: #FAF9F5;
  }
  .callout-body {
    margin-top: 4px;
    font-size: 13px;
    line-height: 1.42;
    color: #C2C0B6;
  }
  .keystroke-hud {
    position: absolute;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 10px 14px;
    border-radius: 14px;
    background: rgba(20, 20, 19, 0.88);
    border: 1px solid rgba(250, 249, 245, 0.18);
    box-shadow: 0 14px 32px -10px rgba(0, 0, 0, 0.48);
  }
  .keycap {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 34px;
    height: 34px;
    padding: 0 11px;
    border-radius: 8px;
    background: linear-gradient(180deg, #3A3936 0%, #262624 100%);
    border: 1px solid rgba(250, 249, 245, 0.22);
    border-bottom-width: 3px;
    color: #FAF9F5;
    font-size: 14px;
    font-weight: 600;
    letter-spacing: 0.01em;
  }
  .keyplus {
    color: #9C9A92;
    font-size: 14px;
    font-weight: 600;
  }
  .motion-card {
    position: absolute;
    left: 50%;
    top: 50%;
    width: min(640px, 72%);
    padding: 28px 34px;
    border-radius: 22px;
    background: rgba(24, 24, 22, 0.92);
    border: 1px solid rgba(250, 249, 245, 0.16);
    box-shadow: 0 28px 64px -18px rgba(0, 0, 0, 0.6);
    text-align: center;
  }
  .motion-headline {
    font-size: 28px;
    font-weight: 600;
    line-height: 1.25;
    letter-spacing: -0.02em;
    color: #FAF9F5;
  }
  .motion-subtitle {
    margin-top: 10px;
    font-size: 16px;
    line-height: 1.45;
    color: #C2C0B6;
  }
  .arrow-label {
    position: absolute;
    padding: 5px 11px;
    border-radius: 999px;
    background: rgba(20, 20, 19, 0.88);
    color: #FAF9F5;
    font-size: 13px;
    font-weight: 600;
    border: 1px solid rgba(250, 249, 245, 0.16);
    box-shadow: 0 8px 20px -6px rgba(0, 0, 0, 0.45);
    white-space: nowrap;
  }
  .blur-preview {
    position: absolute;
    border-radius: 10px;
    backdrop-filter: blur(14px);
    -webkit-backdrop-filter: blur(14px);
    background: rgba(20, 20, 19, 0.28);
    border: 1.5px dashed rgba(250, 249, 245, 0.5);
  }
</style>
</head>
<body>
<div id="stage">
  <svg id="vector-layer" viewBox="0 0 ${width} ${height}" xmlns="http://www.w3.org/2000/svg"></svg>
  <div id="dom-layer"></div>
</div>
<script>
${motionCode}
const SPEC = ${specJson};
const W = SPEC.width;
const H = SPEC.height;
const svg = document.getElementById('vector-layer');
const dom = document.getElementById('dom-layer');

function easeOutCubic(x) {
  const c = Math.max(0, Math.min(1, x));
  return 1 - Math.pow(1 - c, 3);
}

function springIn(elapsedSec) {
  if (elapsedSec <= 0) return 0;
  if (window.Motion && typeof window.Motion.spring === 'function') {
    return Math.max(0, Math.min(1.12, window.Motion.spring(elapsedSec, { stiffness: 260, damping: 22 })));
  }
  return easeOutCubic(elapsedSec / 0.35);
}

function envelope(tMs, startMs, endMs, enterMs = 340, exitMs = 260) {
  if (tMs < startMs || tMs > endMs) return null;
  const elapsed = (tMs - startMs) / 1000;
  const remaining = (endMs - tMs) / 1000;
  const enter = springIn(elapsed);
  const exit = remaining < exitMs / 1000 ? easeOutCubic(remaining / (exitMs / 1000)) : 1;
  return { enter, exit, opacity: Math.min(1, enter) * exit, elapsed, progress: (tMs - startMs) / Math.max(1, endMs - startMs) };
}

function esc(s) {
  return String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

window.seekOverlay = function(tMs) {
  const defs = [];
  const shapes = [];
  const domParts = [];
  let maskIdx = 0;

  for (const fx of SPEC.effects) {
    const env = envelope(tMs, fx.start_ms, fx.end_ms);
    if (!env) continue;
    const color = fx.color || SPEC.accent;

    if (fx.kind === 'spotlight') {
      const [bx, by, bw, bh] = fx.box;
      const rx = bx * W, ry = by * H, rw = bw * W, rh = bh * H;
      const rad = fx.radius ?? 14;
      const mId = 'spot_' + (++maskIdx);
      const dim = (fx.dim ?? 0.48) * env.opacity;
      const pad = (1 - Math.min(1, env.enter)) * 24;
      defs.push(\`<mask id="\${mId}"><rect width="\${W}" height="\${H}" fill="white"/><rect x="\${rx - pad}" y="\${ry - pad}" width="\${rw + pad * 2}" height="\${rh + pad * 2}" rx="\${rad}" fill="black"/></mask>\`);
      shapes.push(\`<rect width="\${W}" height="\${H}" fill="rgba(14,14,13,\${dim.toFixed(3)})" mask="url(#\${mId})"/>\`);
      shapes.push(\`<rect x="\${rx - 2}" y="\${ry - 2}" width="\${rw + 4}" height="\${rh + 4}" rx="\${rad + 2}" fill="none" stroke="\${color}" stroke-width="3" opacity="\${env.opacity.toFixed(3)}"/>\`);
      if (fx.label) {
        const lx = Math.max(24, Math.min(W - 220, rx + rw / 2));
        const ly = ry > 70 ? ry - 44 : ry + rh + 14;
        domParts.push(\`<div class="arrow-label" style="left:\${lx}px;top:\${ly}px;transform:translateX(-50%) scale(\${(0.9 + 0.1 * env.enter).toFixed(3)});opacity:\${env.opacity.toFixed(3)};border-color:\${color}66">\${esc(fx.label)}</div>\`);
      }
    }

    if (fx.kind === 'arrow') {
      const x1 = fx.from[0] * W, y1 = fx.from[1] * H;
      const x2 = fx.to[0] * W, y2 = fx.to[1] * H;
      const dx = x2 - x1, dy = y2 - y1;
      const dist = Math.max(20, Math.hypot(dx, dy));
      const drawT = Math.min(1, easeOutCubic(env.elapsed / 0.42));
      const nx = -dy / dist, ny = dx / dist;
      const bend = fx.curved !== false ? Math.min(72, dist * 0.22) : 0;
      const cx = (x1 + x2) / 2 + nx * bend;
      const cy = (y1 + y2) / 2 + ny * bend;
      const pathD = \`M \${x1.toFixed(1)} \${y1.toFixed(1)} Q \${cx.toFixed(1)} \${cy.toFixed(1)} \${x2.toFixed(1)} \${y2.toFixed(1)}\`;
      const pathLen = dist * 1.15;
      const dashOffset = Math.max(0, pathLen * (1 - drawT));

      // Tangent angle at end point (t=1): vector from control point (cx,cy) to (x2,y2)
      const angle = Math.atan2(y2 - cy, x2 - cx);
      const headScale = Math.max(0, Math.min(1.1, (drawT - 0.55) / 0.45)) * env.exit;
      const headLen = 18 * headScale;
      const a1 = angle - Math.PI * 0.82;
      const a2 = angle + Math.PI * 0.82;
      const hx1 = x2 + Math.cos(a1) * headLen;
      const hy1 = y2 + Math.sin(a1) * headLen;
      const hx2 = x2 + Math.cos(a2) * headLen;
      const hy2 = y2 + Math.sin(a2) * headLen;

      shapes.push(\`<path d="\${pathD}" fill="none" stroke="rgba(0,0,0,0.45)" stroke-width="8" stroke-linecap="round" stroke-dasharray="\${pathLen.toFixed(1)}" stroke-dashoffset="\${dashOffset.toFixed(1)}" opacity="\${env.opacity.toFixed(3)}"/>\`);
      shapes.push(\`<path d="\${pathD}" fill="none" stroke="\${color}" stroke-width="4.5" stroke-linecap="round" stroke-dasharray="\${pathLen.toFixed(1)}" stroke-dashoffset="\${dashOffset.toFixed(1)}" opacity="\${env.opacity.toFixed(3)}"/>\`);
      if (headScale > 0.05) {
        shapes.push(\`<path d="M \${hx1.toFixed(1)} \${hy1.toFixed(1)} L \${x2.toFixed(1)} \${y2.toFixed(1)} L \${hx2.toFixed(1)} \${hy2.toFixed(1)}" fill="none" stroke="\${color}" stroke-width="4.5" stroke-linecap="round" stroke-linejoin="round" opacity="\${env.opacity.toFixed(3)}"/>\`);
      }
      if (fx.label) {
        domParts.push(\`<div class="arrow-label" style="left:\${x1.toFixed(1)}px;top:\${Math.max(16, y1 - 36).toFixed(1)}px;transform:translateX(-50%) scale(\${(0.92 + 0.08 * env.enter).toFixed(3)});opacity:\${env.opacity.toFixed(3)}">\${esc(fx.label)}</div>\`);
      }
    }

    if (fx.kind === 'ripple') {
      const rx = fx.x * W, ry = fx.y * H;
      const rings = fx.rings ?? 2;
      const p = env.progress;
      for (let r = 0; r < rings; r++) {
        const local = Math.max(0, Math.min(1, (p - r * 0.16) / (1 - r * 0.16)));
        if (local <= 0 || local >= 1) continue;
        const radius = 10 + easeOutCubic(local) * 44;
        const alpha = (1 - local) * 0.9;
        shapes.push(\`<circle cx="\${rx.toFixed(1)}" cy="\${ry.toFixed(1)}" r="\${radius.toFixed(1)}" fill="none" stroke="\${color}" stroke-width="3.5" opacity="\${alpha.toFixed(3)}"/>\`);
      }
      if (p < 0.35) {
        const dotAlpha = (1 - p / 0.35) * 0.75;
        shapes.push(\`<circle cx="\${rx.toFixed(1)}" cy="\${ry.toFixed(1)}" r="7" fill="\${color}" opacity="\${dotAlpha.toFixed(3)}"/>\`);
      }
    }

    if (fx.kind === 'callout') {
      const px = fx.x * W, py = fx.y * H;
      const anchor = fx.anchor || 'top';
      shapes.push(\`<circle cx="\${px.toFixed(1)}" cy="\${py.toFixed(1)}" r="7" fill="\${color}" stroke="#FAF9F5" stroke-width="2.5" opacity="\${env.opacity.toFixed(3)}"/>\`);
      let tx = '-50%', ty = '-100%', dx = 0, dy = -18;
      if (anchor === 'bottom') { tx = '-50%'; ty = '0%'; dy = 18; }
      else if (anchor === 'left') { tx = '-100%'; ty = '-50%'; dx = -18; dy = 0; }
      else if (anchor === 'right') { tx = '0%'; ty = '-50%'; dx = 18; dy = 0; }
      const cx = Math.max(24, Math.min(W - 24, px + dx));
      const cy = Math.max(24, Math.min(H - 24, py + dy));
      const sc = 0.88 + 0.12 * env.enter;
      domParts.push(\`<div class="callout-card" style="left:\${cx.toFixed(1)}px;top:\${cy.toFixed(1)}px;transform:translate(\${tx},\${ty}) scale(\${sc.toFixed(3)});opacity:\${env.opacity.toFixed(3)}">
        \${fx.badge ? \`<span class="callout-badge" style="background:\${color}">\${esc(fx.badge)}</span>\` : ''}
        <div class="callout-title">\${esc(fx.title)}</div>
        \${fx.body ? \`<div class="callout-body">\${esc(fx.body)}</div>\` : ''}
      </div>\`);
    }

    if (fx.kind === 'keystroke') {
      const pos = fx.position || 'bottom-right';
      let posCss = 'right:36px;bottom:84px;';
      if (pos === 'bottom-center') posCss = 'left:50%;bottom:84px;transform:translateX(-50%)';
      else if (pos === 'top-right') posCss = 'right:36px;top:36px;';
      const lift = (1 - Math.min(1, env.enter)) * 16;
      const baseTransform = pos === 'bottom-center' ? \`translate(-50%, \${lift.toFixed(1)}px)\` : \`translateY(\${lift.toFixed(1)}px)\`;
      const caps = (fx.keys || []).map((k) => \`<span class="keycap">\${esc(k)}</span>\`).join('<span class="keyplus">+</span>');
      domParts.push(\`<div class="keystroke-hud" style="\${posCss}transform:\${baseTransform};opacity:\${env.opacity.toFixed(3)}">\${caps}</div>\`);
    }

    if (fx.kind === 'motion_insert') {
      const sc = 0.92 + 0.08 * env.enter;
      domParts.push(\`<div class="motion-card" style="transform:translate(-50%,-50%) scale(\${sc.toFixed(3)});opacity:\${env.opacity.toFixed(3)}">
        \${fx.badge ? \`<span class="callout-badge" style="background:\${color}">\${esc(fx.badge)}</span>\` : ''}
        <div class="motion-headline">\${esc(fx.headline)}</div>
        \${fx.subtitle ? \`<div class="motion-subtitle">\${esc(fx.subtitle)}</div>\` : ''}
      </div>\`);
    }

    if (fx.kind === 'blur' && SPEC.previewBlurs) {
      const [bx, by, bw, bh] = fx.box;
      domParts.push(\`<div class="blur-preview" style="left:\${(bx * W).toFixed(1)}px;top:\${(by * H).toFixed(1)}px;width:\${(bw * W).toFixed(1)}px;height:\${(bh * H).toFixed(1)}px;opacity:\${env.opacity.toFixed(3)}"></div>\`);
    }
  }

  svg.innerHTML = (defs.length ? \`<defs>\${defs.join('')}</defs>\` : '') + shapes.join('');
  dom.innerHTML = domParts.join('');
};
</script>
</body>
</html>`;
}

async function launchBrowser() {
    const execPath = process.env.PUPPETEER_EXECUTABLE_PATH || process.env.CHROME_PATH || '/usr/bin/chromium-offline';
    return puppeteer.launch({
        executablePath: execPath,
        headless: 'new',
        args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage', '--hide-scrollbars'],
    });
}

function probeVideo(videoPath) {
    const out = execFileSync('ffprobe', [
        '-v', 'error', '-select_streams', 'v:0',
        '-show_entries', 'stream=width,height',
        '-show_entries', 'format=duration',
        '-of', 'json', videoPath,
    ], { encoding: 'utf8' });
    const parsed = JSON.parse(out);
    const stream = parsed.streams?.[0] || {};
    return {
        width: Number(stream.width || 1920),
        height: Number(stream.height || 1080),
        durationMs: Math.round(Number(parsed.format?.duration || 10) * 1000),
    };
}

async function runPreview(args, spec) {
    const bgPath = args.bg;
    const outPath = args.out;
    const atMs = Number(args['at-ms'] ?? 0);
    const bgBytes = fs.readFileSync(bgPath);
    const ext = path.extname(bgPath).toLowerCase() === '.jpg' ? 'image/jpeg' : 'image/png';
    const bgDataUri = `data:${ext};base64,${bgBytes.toString('base64')}`;

    const probe = execFileSync('ffprobe', [
        '-v', 'error', '-select_streams', 'v:0',
        '-show_entries', 'stream=width,height', '-of', 'json', bgPath,
    ], { encoding: 'utf8' });
    const st = JSON.parse(probe).streams?.[0] || {};
    const width = Number(st.width || 1280);
    const height = Number(st.height || 720);

    const resolved = resolveEffects(spec);
    const html = buildOverlayHtml(width, height, resolved, bgDataUri, true);

    const browser = await launchBrowser();
    try {
        const page = await browser.newPage();
        await page.setViewport({ width, height, deviceScaleFactor: 1 });
        await page.setContent(html, { waitUntil: 'load' });
        await page.evaluate((t) => window.seekOverlay(t), atMs);
        await page.screenshot({ path: outPath, type: 'png' });
    } finally {
        await browser.close();
    }
}

async function renderOverlayClip(page, startMs, endMs, fps, outMov) {
    const totalFrames = Math.max(1, Math.ceil(((endMs - startMs) / 1000) * fps));
    const ff = spawn('ffmpeg', [
        '-hide_banner', '-loglevel', 'error', '-y',
        '-f', 'image2pipe', '-vcodec', 'png', '-r', String(fps), '-i', 'pipe:0',
        '-c:v', 'png', '-pix_fmt', 'rgba', outMov,
    ]);
    let stderr = '';
    ff.stderr.on('data', (d) => { stderr += d.toString(); });
    const done = new Promise((resolve, reject) => {
        ff.on('close', (code) => (code === 0 ? resolve() : reject(new Error(`ffmpeg overlay clip failed (${code}): ${stderr}`))));
    });

    for (let i = 0; i < totalFrames; i++) {
        const tMs = startMs + Math.round((i * 1000) / fps);
        await page.evaluate((t) => window.seekOverlay(t), tMs);
        const buf = await page.screenshot({ type: 'png', omitBackground: true });
        if (!ff.stdin.write(buf)) {
            await new Promise((r) => ff.stdin.once('drain', r));
        }
    }
    ff.stdin.end();
    await done;
}

async function runComposite(args, spec) {
    const inputPath = args.input;
    const outPath = args.out;
    const fps = Math.max(15, Math.min(60, Number(args.fps || 30)));
    const info = probeVideo(inputPath);
    const resolved = resolveEffects({ ...spec, duration_ms: spec.duration_ms || info.durationMs });

    const blurs = resolved.effects.filter((e) => e.kind === 'blur');
    const zooms = resolved.effects.filter((e) => e.kind === 'zoom');
    const intervals = mergeIntervals(resolved.effects);

    if (blurs.length === 0 && zooms.length === 0 && intervals.length === 0) {
        fs.copyFileSync(inputPath, outPath);
        return;
    }

    const workDir = path.dirname(outPath);
    const clips = [];

    if (intervals.length > 0) {
        const html = buildOverlayHtml(info.width, info.height, resolved, null, false);
        const browser = await launchBrowser();
        try {
            const page = await browser.newPage();
            await page.setViewport({ width: info.width, height: info.height, deviceScaleFactor: 1 });
            await page.setContent(html, { waitUntil: 'load' });
            for (let idx = 0; idx < intervals.length; idx++) {
                const [sMs, eMs] = intervals[idx];
                const clipPath = path.join(workDir, `_ov_clip_${idx}.mov`);
                await renderOverlayClip(page, sMs, eMs, fps, clipPath);
                clips.push({ path: clipPath, startSec: sMs / 1000, endSec: eMs / 1000 });
            }
        } finally {
            await browser.close();
        }
    }

    // Build FFmpeg composite filtergraph: base -> blurs -> zooms -> RGBA overlay clips.
    const ffArgs = ['-hide_banner', '-loglevel', 'error', '-y', '-i', inputPath];
    for (const c of clips) {
        ffArgs.push('-itsoffset', c.startSec.toFixed(3), '-i', c.path);
    }

    const filters = [];
    let current = '[0:v]';
    let stepIdx = 0;

    // 1. Privacy blur / mosaic boxes
    for (const b of blurs) {
        const [bx, by, bw, bh] = b.box;
        const x = Math.max(0, Math.round(bx * info.width));
        const y = Math.max(0, Math.round(by * info.height));
        const w = Math.max(16, Math.round(bw * info.width));
        const h = Math.max(16, Math.round(bh * info.height));
        const s = (b.start_ms / 1000).toFixed(3);
        const e = (b.end_ms / 1000).toFixed(3);
        const blurFilter = b.style === 'mosaic'
            ? `scale=max(2\\,iw/18):max(2\\,ih/18):flags=neighbor,scale=${w}:${h}:flags=neighbor`
            : 'boxblur=16:2';
        const baseLbl = `bb_${stepIdx}`;
        const cropLbl = `bc_${stepIdx}`;
        const outLbl = `bo_${stepIdx}`;
        filters.push(`${current}split[${baseLbl}][${cropLbl}_in]`);
        filters.push(`[${cropLbl}_in]crop=${w}:${h}:${x}:${y},${blurFilter}[${cropLbl}]`);
        filters.push(`[${baseLbl}][${cropLbl}]overlay=${x}:${y}:enable='between(t,${s},${e})'[${outLbl}]`);
        current = `[${outLbl}]`;
        stepIdx++;
    }

    // 2. Smooth server-side zooms (first non-overlapping zoom per pass)
    for (const z of zooms.slice(0, 4)) {
        const s = (z.start_ms / 1000).toFixed(3);
        const e = (z.end_ms / 1000).toFixed(3);
        const ramp = Math.min(0.45, Math.max(0.15, (z.end_ms - z.start_ms) / 4000)).toFixed(3);
        const target = Math.max(1.1, Math.min(2.4, Number(z.scale || 1.45)));
        const delta = (target - 1.0).toFixed(3);
        const fx = Math.max(0.05, Math.min(0.95, Number(z.x || 0.5))).toFixed(4);
        const fy = Math.max(0.05, Math.min(0.95, Number(z.y || 0.5))).toFixed(4);
        const outLbl = `zm_${stepIdx}`;
        // Smooth trapezoid zoom curve: ease-in -> hold -> ease-out
        const zExpr = `if(between(t,${s},${e}),1+${delta}*min(1,min((t-${s})/${ramp},(${e}-t)/${ramp})),1)`;
        filters.push(
            `${current}scale=iw*2:ih*2,crop=w='iw/(${zExpr})':h='ih/(${zExpr})':x='max(0,min(iw-ow,iw*${fx}-ow/2))':y='max(0,min(ih-oh,ih*${fy}-oh/2))',scale=${info.width}:${info.height}:flags=lanczos[${outLbl}]`
        );
        current = `[${outLbl}]`;
        stepIdx++;
    }

    // 3. Transparent kinetic RGBA overlay clips
    for (let i = 0; i < clips.length; i++) {
        const outLbl = `ov_${i}`;
        const s = clips[i].startSec.toFixed(3);
        const e = clips[i].endSec.toFixed(3);
        filters.push(`${current}[${i + 1}:v]overlay=0:0:eof_action=pass:format=auto:enable='between(t,${s},${e})'[${outLbl}]`);
        current = `[${outLbl}]`;
    }

    filters.push(`${current}format=yuv420p[vout]`);

    ffArgs.push(
        '-filter_complex', filters.join(';'),
        '-map', '[vout]',
        '-map', '0:a?',
        '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '19',
        '-c:a', 'copy',
        '-movflags', '+faststart',
        outPath,
    );
    execFileSync('ffmpeg', ffArgs, { stdio: 'pipe' });

    for (const c of clips) {
        try { fs.unlinkSync(c.path); } catch {}
    }
}

const args = parseArgs(process.argv);
const spec = JSON.parse(fs.readFileSync(args.spec, 'utf8'));

if (args.mode === 'preview') {
    await runPreview(args, spec);
} else if (args.mode === 'composite') {
    await runComposite(args, spec);
} else {
    console.error('Usage: --mode preview|composite');
    process.exit(2);
}
