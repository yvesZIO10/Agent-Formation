/**
 * Universal, template-free visual & geometric QA auditor for HyperFrames 2D/3D compositions.
 * Runs completely offline inside media-worker using puppeteer-core + chromium-offline.
 *
 * Usage:
 *   node /opt/hyperframes/qa-audit.mjs <compositionDir> <timestampsCsv> <outFramesDir> <outReportJson>
 *
 * For each scene timestamp:
 *   - Seeks the composition deterministically via window.__timelines / HyperFrames seek
 *   - Captures a crisp 1920x1080 PNG frame (for both creator preview AND Claude Vision QA)
 *   - Runs an exhaustive DOM, Typography, Layout, 3D WebGL Pixel-Collision, Contrast,
 *     Safe-Area, Subtitle-Zone, Blank-Canvas, and JS-Runtime defect audit.
 */
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const puppeteer = require('/opt/hyperframes/node_modules/puppeteer-core');

const MIME = {
  '.html': 'text/html; charset=utf-8',
  '.js': 'application/javascript; charset=utf-8',
  '.mjs': 'application/javascript; charset=utf-8',
  '.css': 'text/css; charset=utf-8',
  '.png': 'image/png',
  '.jpg': 'image/jpeg',
  '.jpeg': 'image/jpeg',
  '.webp': 'image/webp',
  '.svg': 'image/svg+xml',
  '.mp4': 'video/mp4',
  '.webm': 'video/webm',
  '.json': 'application/json; charset=utf-8',
  '.woff2': 'font/woff2',
  '.ttf': 'font/ttf',
};

function startStaticServer(rootDir) {
  const absRoot = path.resolve(rootDir);
  return new Promise((resolve, reject) => {
    const server = http.createServer((req, res) => {
      const urlPath = decodeURIComponent((req.url || '/').split('?')[0]);
      const rel = urlPath === '/' ? 'index.html' : urlPath.replace(/^\/+/, '');
      if (rel === 'favicon.ico') {
        res.writeHead(204);
        res.end();
        return;
      }
      const full = path.resolve(absRoot, rel);
      if (!full.startsWith(absRoot)) {
        res.writeHead(403);
        res.end();
        return;
      }
      fs.readFile(full, (err, data) => {
        if (err) {
          res.writeHead(404);
          res.end();
          return;
        }
        const ext = path.extname(full).toLowerCase();
        res.writeHead(200, { 'Content-Type': MIME[ext] || 'application/octet-stream' });
        res.end(data);
      });
    });
    server.on('error', reject);
    server.listen(0, '127.0.0.1', () => {
      const addr = server.address();
      resolve({ server, port: addr.port });
    });
  });
}

async function seekTo(page, sec) {
  await page.evaluate(async (t) => {
    let called = false;
    const tls = window.__timelines || {};
    for (const key of Object.keys(tls)) {
      const tl = tls[key];
      if (tl && typeof tl.seek === 'function') {
        await tl.seek(t);
        called = true;
      } else if (tl && typeof tl.time === 'function') {
        await tl.time(t);
        called = true;
      }
    }
    if (!called && window.__hyperframes && typeof window.__hyperframes.seek === 'function') {
      await window.__hyperframes.seek(t);
      called = true;
    }
    if (!called && typeof window.seek === 'function') {
      await window.seek(t);
    }
    await new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r)));
  }, sec);
}

async function auditCurrentFrame(page, sceneIndex, timeSec, viewW, viewH) {
  return page.evaluate((sIdx, tSec, W, H) => {
    // Support modular multi-scene iframe orchestrator: audit the active scene iframe's document when present!
    let targetDoc = document;
    let targetWin = window;
    let hasAiVideo = false;
    const frames = Array.from(document.querySelectorAll('iframe.scene-frame'));
    if (frames.length > 0) {
      let best = null;
      let bestZ = -Infinity;
      for (const f of frames) {
        const container = f.closest('.scene-stage') || f;
        const cs = getComputedStyle(container);
        if (cs.display === 'none' || cs.visibility === 'hidden' || parseFloat(cs.opacity || '1') <= 0.1) continue;
        const z = parseInt(cs.zIndex, 10) || 0;
        if (z >= bestZ) {
          bestZ = z;
          best = f;
        }
      }
      if (best && best.contentDocument && best.contentWindow) {
        targetDoc = best.contentDocument;
        targetWin = best.contentWindow;
        const st = best.closest('.scene-stage');
        if (st && st.querySelector('video.scene-ai-video')) hasAiVideo = true;
      }
    } else if (document.querySelector('video')) {
      hasAiVideo = true;
    }

    const SUBTITLE_SAFE_Y = Math.round(H * 0.885); // Bottom ~11.5% reserved for subtitles
    const EDGE_MARGIN = 24;
    const issues = [];
    const seen = new Set();

    function getCS(el) {
      return targetWin.getComputedStyle(el);
    }

    function addIssue(severity, code, message, detail = {}) {
      const key = `${code}:${message}`;
      if (seen.has(key)) return;
      seen.add(key);
      issues.push({ severity, code, scene: sIdx, time_s: Number(tSec.toFixed(2)), message, ...detail });
    }

    function parseColor(str) {
      if (!str) return null;
      const m = str.match(/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([\d.]+))?\)/);
      if (!m) return null;
      return { r: +m[1], g: +m[2], b: +m[3], a: m[4] === undefined ? 1 : +m[4] };
    }

    function luminance(c) {
      const toLin = (v) => {
        const s = v / 255;
        return s <= 0.03928 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4);
      };
      return 0.2126 * toLin(c.r) + 0.7152 * toLin(c.g) + 0.0722 * toLin(c.b);
    }

    function contrastRatio(c1, c2) {
      const l1 = luminance(c1);
      const l2 = luminance(c2);
      return (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
    }

    function effectiveOpacity(el) {
      let cur = el;
      let op = 1;
      while (cur && cur.nodeType === 1) {
        const cs = getCS(cur);
        if (cs.display === 'none' || cs.visibility === 'hidden') return 0;
        op *= parseFloat(cs.opacity || '1');
        if (op <= 0.04) return 0;
        cur = cur.parentElement;
      }
      return op;
    }

    function shortLabel(el) {
      const txt = (el.innerText || el.textContent || '').replace(/\s+/g, ' ').trim();
      if (txt) return txt.length > 42 ? txt.slice(0, 40) + '…' : txt;
      const cls = typeof el.className === 'string' && el.className.trim() ? '.' + el.className.trim().split(/\s+/).slice(0, 2).join('.') : '';
      return `<${el.tagName.toLowerCase()}${el.id ? '#' + el.id : cls}>`;
    }

    function directText(el) {
      let t = '';
      for (const n of el.childNodes) {
        if (n.nodeType === 3) t += n.nodeValue || '';
      }
      return t.replace(/\s+/g, ' ').trim();
    }

    function isInside(a, b) {
      return a.contains(b) || b.contains(a);
    }

    function rectOverlap(a, b) {
      const x1 = Math.max(a.left, b.left);
      const y1 = Math.max(a.top, b.top);
      const x2 = Math.min(a.right, b.right);
      const y2 = Math.min(a.bottom, b.bottom);
      if (x2 <= x1 || y2 <= y1) return 0;
      return (x2 - x1) * (y2 - y1);
    }

    const allEls = Array.from(targetDoc.querySelectorAll('body *'));
    const textLeaves = [];
    const cards = [];
    const canvases = [];
    let visibleForegroundCount = hasAiVideo ? 1 : 0;

    for (const el of allEls) {
      const tag = el.tagName;
      if (tag === 'SCRIPT' || tag === 'STYLE' || tag === 'LINK' || tag === 'META' || tag === 'DEFS' || tag === 'BR') continue;
      if (el.closest('svg') && tag !== 'svg') continue;
      const op = effectiveOpacity(el);
      if (op <= 0.08) continue;
      const rect = el.getBoundingClientRect();
      if (rect.width < 2 || rect.height < 2) continue;

      const cs = getCS(el);
      const txt = directText(el);
      const fullTxt = (el.innerText || '').replace(/\s+/g, ' ').trim();

      // Track visible canvases (3D / 2D), kinetic SVGs, and images
      if (tag === 'CANVAS') {
        canvases.push({ el, rect, op });
        visibleForegroundCount++;
        continue;
      }
      if (tag === 'svg' || tag === 'SVG') {
        const shapes = el.querySelectorAll('path,rect,circle,ellipse,polygon,polyline,line,text,image');
        if (shapes.length > 0 && rect.width >= 24 && rect.height >= 24) {
          visibleForegroundCount++;
        }
        continue;
      }
      if (tag === 'IMG' && rect.width >= 24 && rect.height >= 24) {
        visibleForegroundCount++;
        continue;
      }

      // Check container overflow (catches "10 930" spilling out of its white KPI card)
      const isCardLike =
        (cs.backgroundColor && parseColor(cs.backgroundColor)?.a > 0.2) ||
        parseFloat(cs.borderTopWidth || '0') > 0 ||
        parseFloat(cs.borderRadius || '0') > 0 ||
        cs.overflowX === 'hidden' ||
        cs.overflowX === 'clip' ||
        cs.overflowY === 'hidden' ||
        cs.overflowY === 'clip';

      if (isCardLike && fullTxt.length > 0 && rect.width < W * 0.92 && rect.height < H * 0.92) {
        // Ignore full-screen scene wrappers
        const isSceneWrapper = el.hasAttribute('data-composition-id') || el.hasAttribute('data-scene') || (rect.width > W * 0.85 && rect.height > H * 0.85);
        if (!isSceneWrapper) {
          if (el.scrollWidth > el.clientWidth + 4 && el.clientWidth > 10) {
            addIssue('error', 'text_overflow_x', `Débordement horizontal dans "${shortLabel(el)}" (${el.scrollWidth}px > ${el.clientWidth}px).`, {
              element: shortLabel(el),
              rect: { x: Math.round(rect.left), y: Math.round(rect.top), w: Math.round(rect.width), h: Math.round(rect.height) },
            });
          }
          if (el.scrollHeight > el.clientHeight + 4 && el.clientHeight > 10 && (cs.overflowY === 'hidden' || cs.overflowY === 'clip')) {
            addIssue('error', 'text_overflow_y', `Débordement vertical coupé dans "${shortLabel(el)}" (${el.scrollHeight}px > ${el.clientHeight}px).`, {
              element: shortLabel(el),
              rect: { x: Math.round(rect.left), y: Math.round(rect.top), w: Math.round(rect.width), h: Math.round(rect.height) },
            });
          }
          // Record cards for pairwise collision detection
          if (rect.width >= 60 && rect.height >= 36 && rect.width <= W * 0.7 && rect.height <= H * 0.7) {
            cards.push({ el, rect, label: shortLabel(el), z: parseInt(cs.zIndex, 10) || 0 });
          }
        }
      }

      // Check leaf text nodes / text elements
      if (txt.length > 0 || (el.children.length === 0 && fullTxt.length > 0)) {
        visibleForegroundCount++;
        const label = shortLabel(el);

        // Measure tight text bounding box using Range
        const range = targetDoc.createRange();
        range.selectNodeContents(el);
        const textRects = Array.from(range.getClientRects()).filter((r) => r.width > 1 && r.height > 1);
        const tightRect = textRects.length > 0
          ? {
              left: Math.min(...textRects.map((r) => r.left)),
              top: Math.min(...textRects.map((r) => r.top)),
              right: Math.max(...textRects.map((r) => r.right)),
              bottom: Math.max(...textRects.map((r) => r.bottom)),
            }
          : rect;
        const tightW = tightRect.right - tightRect.left;
        const tightH = tightRect.bottom - tightRect.top;

        // 1. Out-of-viewport clipping
        if (tightRect.left < -2 || tightRect.right > W + 2 || tightRect.top < -2 || tightRect.bottom > H + 2) {
          addIssue('error', 'out_of_bounds', `Texte coupé hors cadre ${W}×${H} : "${label}".`, {
            element: label,
            rect: { x: Math.round(tightRect.left), y: Math.round(tightRect.top), w: Math.round(tightW), h: Math.round(tightH) },
          });
        } else if (tightRect.left < EDGE_MARGIN || tightRect.right > W - EDGE_MARGIN || tightRect.top < EDGE_MARGIN) {
          addIssue('warning', 'edge_margin', `Texte trop proche du bord (<${EDGE_MARGIN}px) : "${label}".`, { element: label });
        }

        // 2. Subtitle zone intrusion (bottom 125px)
        if (tightRect.bottom > SUBTITLE_SAFE_Y && tightRect.top > H * 0.72) {
          addIssue('warning', 'subtitle_zone', `Texte dans la zone réservée aux sous-titres (bas > ${SUBTITLE_SAFE_Y}px) : "${label}".`, {
            element: label,
            bottom: Math.round(tightRect.bottom),
          });
        }

        // 3. Broken numeric / percentage / unit wrapping (catches "88,6" + "%" on 2 lines!)
        const contentStr = fullTxt;
        if (contentStr.length <= 26 && /\d/.test(contentStr) && /[%€$£]|km|ms|min|s\b|h\b|x\b|\+|−|-/.test(contentStr)) {
          // Group rects by vertical line (y difference > 6px = distinct line)
          const lineYs = [];
          for (const r of textRects) {
            if (!lineYs.some((y) => Math.abs(y - r.top) < 8)) {
              lineYs.push(r.top);
            }
          }
          if (lineYs.length > 1) {
            addIssue('error', 'broken_number_wrap', `Valeur numérique/unité cassée sur ${lineYs.length} lignes : "${contentStr}" (ajouter white-space: nowrap; font-variant-numeric: tabular-nums).`, {
              element: label,
            });
          }
        }

        // 4. Text overflowing its immediate card/parent horizontally
        let parent = el.parentElement;
        while (parent && parent !== targetDoc.body) {
          const pcs = getCS(parent);
          const bg = parseColor(pcs.backgroundColor);
          const hasBox = (bg && bg.a > 0.25) || parseFloat(pcs.borderTopWidth || '0') > 0 || pcs.overflowX === 'hidden';
          if (hasBox) {
            const pRect = parent.getBoundingClientRect();
            if (pRect.width < W * 0.85 && (tightRect.right > pRect.right + 3 || tightRect.left < pRect.left - 3)) {
              addIssue('error', 'text_escapes_card', `Le texte "${label}" dépasse les bords de sa carte conteneur (${Math.round(tightRect.right)}px > ${Math.round(pRect.right)}px).`, {
                element: label,
              });
            }
            break;
          }
          parent = parent.parentElement;
        }

        // 5. Contrast check against nearest opaque background (skip gradient backgrounds to avoid false positives)
        const fg = parseColor(cs.color);
        if (fg && fg.a > 0.5) {
          let bgEl = el;
          let bg = null;
          let hasGradient = false;
          while (bgEl && bgEl.nodeType === 1) {
            const bcs = getCS(bgEl);
            if (bcs.backgroundImage && bcs.backgroundImage !== 'none') {
              hasGradient = true;
              break;
            }
            const c = parseColor(bcs.backgroundColor);
            if (c && c.a > 0.85) {
              bg = c;
              break;
            }
            bgEl = bgEl.parentElement;
          }
          if (bg && !hasGradient) {
            const ratio = contrastRatio(fg, bg);
            const fontSize = parseFloat(cs.fontSize || '16');
            const minRatio = fontSize >= 28 ? 2.6 : 3.2;
            if (ratio < minRatio) {
              addIssue('warning', 'low_contrast', `Contraste faible (${ratio.toFixed(1)}:1) sur "${label}".`, { element: label });
            }
          }
        }

        textLeaves.push({ el, rect: { left: tightRect.left, top: tightRect.top, right: tightRect.right, bottom: tightRect.bottom, width: tightW, height: tightH }, label });
      }
    }

    // 6. Pairwise card-to-card overlap detection (catches KPI card 1 overlapping KPI card 2!)
    // Deduplicate nested cards: keep outermost card containers among overlapping card ancestors
    const topCards = cards.filter((c) => !cards.some((other) => other !== c && other.el.contains(c.el)));
    for (let i = 0; i < topCards.length; i++) {
      for (let j = i + 1; j < topCards.length; j++) {
        const a = topCards[i];
        const b = topCards[j];
        if (isInside(a.el, b.el)) continue;
        const inter = rectOverlap(a.rect, b.rect);
        const minArea = Math.min(a.rect.width * a.rect.height, b.rect.width * b.rect.height);
        if (minArea > 0 && inter / minArea > 0.03) {
          addIssue('error', 'card_overlap', `Chevauchement (${Math.round((inter / minArea) * 100)}%) entre les cartes "${a.label}" et "${b.label}".`, {
            elements: [a.label, b.label],
          });
        }
      }
    }

    // 7. Pairwise text-to-text overlap detection (for non-card overlapping text blocks)
    for (let i = 0; i < textLeaves.length; i++) {
      for (let j = i + 1; j < textLeaves.length; j++) {
        const a = textLeaves[i];
        const b = textLeaves[j];
        if (isInside(a.el, b.el)) continue;
        const inter = rectOverlap(a.rect, b.rect);
        const minArea = Math.min(a.rect.width * a.rect.height, b.rect.width * b.rect.height);
        if (minArea > 0 && inter / minArea > 0.08) {
          addIssue('error', 'text_overlap', `Deux textes se chevauchent : "${a.label}" et "${b.label}".`, {
            elements: [a.label, b.label],
          });
        }
      }
    }

    // 8. Canvas blank check + REAL 3D/Canvas pixel-level collision with text!
    // Downsamples each visible canvas to 192x108 to locate actual rendered 3D geometry pixels.
    const DW = 192;
    const DH = 108;
    const scaleX = DW / W;
    const scaleY = DH / H;
    const probe = document.createElement('canvas');
    probe.width = DW;
    probe.height = DH;
    const pctx = probe.getContext('2d', { willReadFrequently: true });

    for (const cObj of canvases) {
      const c = cObj.el;
      const cr = cObj.rect;
      if (cr.width < 20 || cr.height < 20) continue;
      try {
        pctx.clearRect(0, 0, DW, DH);
        // Draw canvas at its screen position inside 192x108 space
        const dx = Math.max(0, cr.left * scaleX);
        const dy = Math.max(0, cr.top * scaleY);
        const dw = Math.min(DW - dx, cr.width * scaleX);
        const dh = Math.min(DH - dy, cr.height * scaleY);
        if (dw <= 1 || dh <= 1) continue;
        pctx.drawImage(c, dx, dy, dw, dh);
        const img = pctx.getImageData(0, 0, DW, DH).data;

        // Detect background color from canvas corners (in case WebGL isn't transparent)
        const cornerIdx = (Math.floor(dy) * DW + Math.floor(dx)) * 4;
        const bgR = img[cornerIdx], bgG = img[cornerIdx + 1], bgB = img[cornerIdx + 2], bgA = img[cornerIdx + 3];

        // Build occupancy grid of non-background drawn pixels (3D objects, lines, shapes)
        const occ = new Uint8Array(DW * DH);
        let activePixels = 0;
        let minX = DW, maxX = 0, minY = DH, maxY = 0;
        const startX = Math.max(0, Math.floor(dx));
        const endX = Math.min(DW, Math.ceil(dx + dw));
        const startY = Math.max(0, Math.floor(dy));
        const endY = Math.min(DH, Math.ceil(dy + dh));

        for (let y = startY; y < endY; y++) {
          for (let x = startX; x < endX; x++) {
            const idx = (y * DW + x) * 4;
            const a = img[idx + 3];
            if (a < 25) continue;
            // If opaque background, check difference from corner color
            const diff = Math.abs(img[idx] - bgR) + Math.abs(img[idx + 1] - bgG) + Math.abs(img[idx + 2] - bgB);
            if (bgA > 230 && diff < 28) continue;
            occ[y * DW + x] = 1;
            activePixels++;
            if (x < minX) minX = x;
            if (x > maxX) maxX = x;
            if (y < minY) minY = y;
            if (y > maxY) maxY = y;
          }
        }

        const canvasArea = Math.max(1, (endX - startX) * (endY - startY));
        if (activePixels < Math.max(12, canvasArea * 0.002)) {
          addIssue('error', 'blank_canvas', `Canvas 2D/3D vide ou noir détecté (${activePixels} pixels actifs) : vérifier WebGL/caméra/render().`);
          continue;
        }

        // Check if any visible text overlaps the actual drawn 3D geometry pixels (catches "Chaque commande" over 3D layers!)
        for (const t of textLeaves) {
          // Skip text that is inside a solid opaque floating UI card (intentional HUD badge over 3D)
          // UNLESS it's a large bare headline/title directly colliding with the 3D mesh!
          let inOpaqueCard = false;
          let p = t.el;
          while (p && p !== targetDoc.body) {
            const pbg = parseColor(getCS(p).backgroundColor);
            const pr = p.getBoundingClientRect();
            if (pbg && pbg.a > 0.85 && pr.width < W * 0.55 && pr.height < H * 0.45) {
              inOpaqueCard = true;
              break;
            }
            p = p.parentElement;
          }
          if (inOpaqueCard) continue;

          const tx1 = Math.max(0, Math.floor(t.rect.left * scaleX));
          const tx2 = Math.min(DW, Math.ceil(t.rect.right * scaleX));
          const ty1 = Math.max(0, Math.floor(t.rect.top * scaleY));
          const ty2 = Math.min(DH, Math.ceil(t.rect.bottom * scaleY));
          let hit = 0;
          let total = 0;
          for (let y = ty1; y < ty2; y++) {
            for (let x = tx1; x < tx2; x++) {
              total++;
              if (occ[y * DW + x] === 1) hit++;
            }
          }
          if (total >= 4 && hit / total > 0.10) {
            addIssue(
              'error',
              'text_over_3d',
              `Le texte "${t.label}" chevauche l'objet 3D/graphique (${Math.round((hit / total) * 100)}% de sa surface) : séparer clairement les zones texte et 3D.`,
              { element: t.label, overlap_pct: Math.round((hit / total) * 100) }
            );
          }
        }
      } catch (_err) {
        // Canvas tainted or unreadable; skip pixel check safely
      }
    }

    if (visibleForegroundCount === 0) {
      addIssue('error', 'blank_scene', `Scène vide à t=${tSec.toFixed(2)}s : aucun élément visible (vérifier les timings data-duration / seek).`);
    }

    const fonts = [];
    if (document.fonts) {
      for (const f of document.fonts) {
        if (f.status === 'loaded') fonts.push(`${f.family}:${f.weight}:${f.style}`);
      }
    }

    return {
      scene: sIdx,
      time_s: Number(tSec.toFixed(2)),
      visible_elements: visibleForegroundCount,
      canvases: canvases.length,
      fonts_loaded: Array.from(new Set(fonts)).slice(0, 12),
      issues,
    };
  }, sceneIndex, timeSec, viewW, viewH);
}

async function main() {
  const [compDir, timestampsCsv, outFramesDir, outReportPath, rawW, rawH] = process.argv.slice(2);
  if (!compDir || !timestampsCsv || !outFramesDir || !outReportPath) {
    console.error('Usage: node qa-audit.mjs <compDir> <timestampsCsv> <outFramesDir> <outReportPath> [width] [height]');
    process.exit(2);
  }
  const viewW = Math.max(360, Math.min(1920, parseInt(rawW || '1920', 10) || 1920)) & ~1;
  const viewH = Math.max(360, Math.min(1920, parseInt(rawH || '1080', 10) || 1080)) & ~1;
  const timestamps = timestampsCsv
    .split(',')
    .map((s) => parseFloat(s.trim()))
    .filter((n) => Number.isFinite(n) && n >= 0);

  fs.mkdirSync(outFramesDir, { recursive: true });
  const { server, port } = await startStaticServer(compDir);
  const runtimeErrors = [];
  let browser;

  try {
    const executablePath = process.env.HYPERFRAMES_BROWSER_PATH || '/usr/local/bin/chromium-offline';
    const htmlPath = path.join(compDir, 'index.html');
    const htmlText = fs.existsSync(htmlPath) ? fs.readFileSync(htmlPath, 'utf8') : '';
    const needsWebGL = /\b(webgl2?|three(\.module)?\.min\.js|THREE\.(WebGLRenderer|Scene)|getContext\s*\(\s*['"]webgl)/i.test(htmlText);
    const launchArgs = [
      '--no-sandbox',
      '--disable-setuid-sandbox',
      '--disable-dev-shm-usage',
      `--window-size=${viewW},${viewH}`,
    ];
    if (!needsWebGL) {
      launchArgs.push('--disable-accelerated-2d-canvas', '--disable-gpu');
    }
    browser = await puppeteer.launch({
      executablePath,
      headless: 'new',
      args: launchArgs,
    });
    const page = await browser.newPage();
    await page.setViewport({ width: viewW, height: viewH, deviceScaleFactor: 1 });

    page.on('pageerror', (err) => {
      runtimeErrors.push({ severity: 'error', code: 'js_exception', message: String(err.message || err).slice(0, 260) });
    });
    page.on('console', (msg) => {
      if (msg.type() === 'error') {
        const txt = msg.text();
        if (!txt.includes('favicon.ico')) {
          runtimeErrors.push({ severity: 'error', code: 'console_error', message: txt.slice(0, 260) });
        }
      }
    });

    await page.goto(`http://127.0.0.1:${port}/index.html`, { waitUntil: 'load', timeout: 30000 });
    await page.evaluate(async () => {
      if (document.fonts) await document.fonts.ready;
      if (window.READY && typeof window.READY.then === 'function') {
        await Promise.race([window.READY, new Promise((r) => setTimeout(r, 8000))]);
      }
      const topImgs = Array.from(document.querySelectorAll('img'));
      await Promise.all(topImgs.map((img) => (
        img.complete ? Promise.resolve() : new Promise((r) => { img.addEventListener('load', r, { once: true }); img.addEventListener('error', r, { once: true }); setTimeout(r, 4000); })
      )));
      const iframes = Array.from(document.querySelectorAll('iframe.scene-frame'));
      await Promise.all(iframes.map((f) => new Promise((resolve) => {
        const done = () => {
          const doc = f.contentDocument;
          const waitImgs = doc ? Array.from(doc.querySelectorAll('img')).map((img) => (
            img.complete ? Promise.resolve() : new Promise((r) => { img.addEventListener('load', r, { once: true }); img.addEventListener('error', r, { once: true }); setTimeout(r, 4000); })
          )) : [];
          const waitFonts = doc && doc.fonts ? doc.fonts.ready.catch(() => {}) : Promise.resolve();
          Promise.all([waitFonts, ...waitImgs]).then(resolve).catch(resolve);
        };
        if (f.contentDocument && f.contentDocument.readyState === 'complete') done();
        else {
          f.addEventListener('load', done, { once: true });
          setTimeout(resolve, 6000);
        }
      })));
      // Preload AI video poster images so preview screenshots always show the real video frame
      const posters = Array.from(document.querySelectorAll('video.scene-ai-video'))
        .map((v) => v.getAttribute('poster'))
        .filter(Boolean);
      await Promise.all(posters.map((src) => new Promise((resolve) => {
        const img = new Image();
        img.onload = resolve;
        img.onerror = resolve;
        img.src = src;
        setTimeout(resolve, 4000);
      })));
    });

    const scenes = [];
    const frameBuffers = [];
    for (let i = 0; i < timestamps.length; i++) {
      const t = timestamps[i];
      await seekTo(page, t);
      const framePath = path.join(outFramesDir, `frame_${i + 1}.png`);
      await page.screenshot({ path: framePath, type: 'png' });
      const buf = fs.readFileSync(framePath);
      if (frameBuffers.length > 0 && buf.equals(frameBuffers[frameBuffers.length - 1])) {
        runtimeErrors.push({
          severity: 'error',
          code: 'frozen_animation',
          scene: i + 1,
          message: `La scène ${i + 1} (t=${t.toFixed(2)}s) est strictement identique à la scène ${i} : l'animation n'avance pas dans seek(sec) (vérifie la conversion millisecondes → secondes de window.__AUDIO_TIMING !).`,
        });
      }
      frameBuffers.push(buf);
      const audit = await auditCurrentFrame(page, i + 1, t, viewW, viewH);
      scenes.push(audit);
    }

    const allIssues = [
      ...runtimeErrors,
      ...scenes.flatMap((s) => s.issues),
    ];
    const errorCount = allIssues.filter((i) => i.severity === 'error').length;
    const warningCount = allIssues.filter((i) => i.severity === 'warning').length;

    const report = {
      passed: errorCount === 0,
      error_count: errorCount,
      warning_count: warningCount,
      runtime_errors: runtimeErrors,
      scenes,
      issues: allIssues,
    };
    fs.writeFileSync(outReportPath, JSON.stringify(report, null, 2));
  } finally {
    if (browser) await browser.close().catch(() => {});
    server.close();
  }
}

main().catch((err) => {
  console.error(err);
  process.exit(1);
});
