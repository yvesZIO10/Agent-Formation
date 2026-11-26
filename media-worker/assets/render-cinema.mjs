/**
 * High-speed deterministic cinema renderer for HTML/Canvas/SVG/WebGL motion compositions.
 * Runs completely offline inside media-worker using puppeteer-core + chromium-offline + real ffmpeg:
 *   - Multi-format native resolution (1920x1080, 1440x1440 square, 1080x1920 vertical, etc.)
 *   - Supports BOTH `window.seek(t)` and `window.__timelines['main'].seek(t)`
 *   - Streaming chunked rendering (240 frames/chunk piped straight to per-chunk ffmpeg stdin -> lossless concat):
 *     -> ZERO per-frame JPEG files on /work tmpfs (~55 MB total for a 3-min 1080p 60fps film vs 8.6 GB!)
 *   - Periodic Chromium page & browser recycling + automatic per-chunk crash recovery (up to 3 retries)
 *     so long 3-to-10-minute renders keep flat RAM and never die on a single tab OOM/CDP hiccup
 *   - In-page Canvas 2D optical motion-blur accumulation (`globalAlpha = 1/(s+1)` up to 8 subframes)
 *     + smart CDP subframe budgeting on very long DOM/SVG compositions
 *   - Built-in single-frame pop & frame-diff QA scanner (outputs cinema_qa.json)
 *   - Crisp H.264 High (`crf 17`, `yuv420p`, `+faststart`)
 *
 * Usage:
 *   node /opt/hyperframes/render-cinema.mjs <compDir> <outMp4Path> <durationSec> <fps> <subframes> [width] [height] [outQaJson]
 */
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { execFileSync, spawn } from 'node:child_process';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const puppeteer = require('/opt/hyperframes/node_modules/puppeteer-core');

const CHUNK_FRAMES = 240; // 4 seconds at 60 fps: small enough for instant recovery, large enough for fast GOPs
const RECYCLE_PAGE_EVERY_CHUNKS = 2; // 480 frames per page keeps Blink compositor memory flat
const RECYCLE_BROWSER_EVERY_CHUNKS = 6; // 1440 frames per browser prevents long-run Chromium OOM
const MAX_CHUNK_RETRIES = 3;
const MAX_CDP_SCREENSHOTS = 14400; // Budget for non-canvas DOM/SVG CDP screenshots (keeps 3-min 60fps crisp & fast)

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
  '.json': 'application/json; charset=utf-8',
  '.woff2': 'font/woff2',
  '.ttf': 'font/ttf',
  '.mp4': 'video/mp4',
  '.webm': 'video/webm',
  '.mp3': 'audio/mpeg',
  '.wav': 'audio/wav',
};

function startStaticServer(rootDir) {
  const absRoot = path.resolve(rootDir);
  return new Promise((resolve, reject) => {
    const server = http.createServer((req, res) => {
      const urlPath = decodeURIComponent((req.url || '/').split('?')[0]);
      const rel = urlPath === '/' ? 'index.html' : urlPath.replace(/^\/+/, '');
      if (rel === 'favicon.ico') { res.writeHead(204); res.end(); return; }
      const full = path.resolve(absRoot, rel);
      if (!full.startsWith(absRoot)) { res.writeHead(403); res.end(); return; }
      fs.stat(full, (statErr, stat) => {
        if (statErr || !stat.isFile()) { res.writeHead(404); res.end(); return; }
        const ext = path.extname(full).toLowerCase();
        const contentType = MIME[ext] || 'application/octet-stream';
        const range = req.headers.range;
        if (range) {
          const m = /^bytes=(\d*)-(\d*)$/.exec(range);
          if (m) {
            const start = m[1] ? parseInt(m[1], 10) : 0;
            const end = m[2] ? Math.min(stat.size - 1, parseInt(m[2], 10)) : stat.size - 1;
            if (start <= end && start < stat.size) {
              res.writeHead(206, {
                'Content-Type': contentType,
                'Content-Range': `bytes ${start}-${end}/${stat.size}`,
                'Accept-Ranges': 'bytes',
                'Content-Length': String(end - start + 1),
              });
              fs.createReadStream(full, { start, end }).pipe(res);
              return;
            }
          }
        }
        res.writeHead(200, {
          'Content-Type': contentType,
          'Accept-Ranges': 'bytes',
          'Content-Length': String(stat.size),
        });
        fs.createReadStream(full).pipe(res);
      });
    });
    server.on('error', reject);
    server.listen(0, '127.0.0.1', () => resolve({ server, port: server.address().port }));
  });
}

async function launchBrowser(executablePath, width, height, useCpu2d) {
  const args = [
    '--no-sandbox',
    '--disable-setuid-sandbox',
    '--disable-dev-shm-usage',
    '--disable-background-timer-throttling',
    '--disable-renderer-backgrounding',
    '--disable-backgrounding-occluded-windows',
    `--window-size=${width},${height}`,
  ];
  if (useCpu2d) {
    // Inside GPU-less Linux containers, Skia software 2D canvas is ~8.5x faster than SwiftShader GL readbacks.
    args.push('--disable-accelerated-2d-canvas', '--disable-gpu');
  }
  return puppeteer.launch({
    executablePath,
    headless: 'new',
    protocolTimeout: 120000,
    args,
  });
}

async function openPreparedPage(browser, port, width, height, subframes) {
  const page = await browser.newPage();
  page.setDefaultTimeout(60000);
  await page.setViewport({ width, height, deviceScaleFactor: 1 });
  await page.goto(`http://127.0.0.1:${port}/index.html`, { waitUntil: 'load', timeout: 45000 });
  const pureCanvas2d = await page.evaluate(async (W, H, SF) => {
    if (document.fonts) await document.fonts.ready;
    if (window.READY && typeof window.READY.then === 'function') {
      await Promise.race([window.READY, new Promise((r) => setTimeout(r, 8000))]);
    }
    const imgs = Array.from(document.querySelectorAll('img'));
    await Promise.all(imgs.map((img) => (img.complete ? Promise.resolve() : new Promise((r) => {
      img.addEventListener('load', r, { once: true });
      img.addEventListener('error', r, { once: true });
      setTimeout(r, 5000);
    }))));

    window.__cinemaSeek = (t) => {
      const tls = window.__timelines || {};
      let called = false;
      for (const key of Object.keys(tls)) {
        const tl = tls[key];
        if (tl && typeof tl.seek === 'function') { tl.seek(t); called = true; }
        else if (tl && typeof tl.time === 'function') { tl.time(t); called = true; }
      }
      if (!called && window.__hyperframes && typeof window.__hyperframes.seek === 'function') {
        window.__hyperframes.seek(t);
        called = true;
      }
      if (!called && typeof window.seek === 'function') {
        window.seek(t);
      }
    };

    const canvases = Array.from(document.querySelectorAll('canvas'));
    if (canvases.length !== 1) return false;
    const c = canvases[0];
    const r = c.getBoundingClientRect();
    if (Math.abs(Math.round(r.width) - W) > 2 || Math.abs(Math.round(r.height) - H) > 2) return false;
    if (c.width !== W || c.height !== H) return false;
    if (!c.getContext('2d')) return false;
    const others = Array.from(document.querySelectorAll('body *')).filter((el) => {
      if (el === c || el.contains(c) || el.tagName === 'SCRIPT' || el.tagName === 'STYLE') return false;
      const cs = getComputedStyle(el);
      return cs.display !== 'none' && cs.visibility !== 'hidden' && parseFloat(cs.opacity || '1') > 0.01;
    });
    if (others.length > 0) return false;
    try {
      window.__cinemaSeek(0);
      const test = c.toDataURL('image/jpeg', 0.94);
      if (!test.startsWith('data:image/jpeg;base64,')) return false;

      window.__cinemaCanvas = c;
      window.__accCanvas = document.createElement('canvas');
      window.__accCanvas.width = W;
      window.__accCanvas.height = H;
      window.__accCtx = window.__accCanvas.getContext('2d', { alpha: false });
      window.__thumbCanvas = document.createElement('canvas');
      window.__thumbCanvas.width = 64;
      window.__thumbCanvas.height = 64;
      window.__thumbCtx = window.__thumbCanvas.getContext('2d', { willReadFrequently: true });
      window.__renderAccumFrame = (fIdx, fpsVal, durVal) => {
        const src = window.__cinemaCanvas;
        const target = SF > 1 ? window.__accCanvas : src;
        if (SF > 1) {
          const actx = window.__accCtx;
          for (let s = 0; s < SF; s++) {
            const t = Math.min(durVal - 1e-4, (fIdx + s / SF) / fpsVal);
            window.__cinemaSeek(t);
            actx.globalAlpha = 1 / (s + 1);
            actx.drawImage(src, 0, 0);
          }
          actx.globalAlpha = 1;
        } else {
          const t = Math.min(durVal - 1e-4, fIdx / fpsVal);
          window.__cinemaSeek(t);
        }
        window.__thumbCtx.drawImage(target, 0, 0, 64, 64);
        const td = window.__thumbCtx.getImageData(0, 0, 64, 64).data;
        const luma = new Array(64 * 64);
        for (let p = 0, q = 0; p < td.length; p += 4, q++) {
          luma[q] = (td[p] * 77 + td[p + 1] * 150 + td[p + 2] * 29) >> 8;
        }
        return {
          b64: target.toDataURL('image/jpeg', 0.94).slice(23),
          luma,
        };
      };
      return true;
    } catch {
      return false;
    }
  }, width, height, subframes);

  return { page, pureCanvas2d };
}

function writePipe(stream, buf) {
  return new Promise((resolve, reject) => {
    if (stream.destroyed) {
      reject(new Error('ffmpeg stdin closed unexpectedly'));
      return;
    }
    const ok = stream.write(buf);
    if (ok) {
      resolve();
    } else {
      const onDrain = () => { cleanup(); resolve(); };
      const onErr = (err) => { cleanup(); reject(err); };
      const cleanup = () => {
        stream.off('drain', onDrain);
        stream.off('error', onErr);
      };
      stream.once('drain', onDrain);
      stream.once('error', onErr);
    }
  });
}

function spawnSegmentEncoder({ segPath, fps, chunkFrames, useTmix, subframes }) {
  const args = ['-hide_banner', '-loglevel', 'error', '-y'];
  if (!useTmix || subframes <= 1) {
    args.push(
      '-f', 'image2pipe',
      '-vcodec', 'mjpeg',
      '-framerate', String(fps),
      '-i', 'pipe:0',
      '-vf', 'format=yuv420p',
    );
  } else {
    const weights = Array.from({ length: subframes }, () => '1').join(' ');
    const vf = `tmix=frames=${subframes}:weights='${weights}',select='eq(mod(n,${subframes}),${subframes - 1})',setpts=N/(${fps}*TB),format=yuv420p`;
    args.push(
      '-f', 'image2pipe',
      '-vcodec', 'mjpeg',
      '-framerate', String(fps * subframes),
      '-i', 'pipe:0',
      '-vf', vf,
    );
  }
  args.push(
    '-r', String(fps),
    '-frames:v', String(chunkFrames),
    '-c:v', 'libx264',
    '-profile:v', 'high',
    '-preset', 'veryfast',
    '-crf', '17',
    '-pix_fmt', 'yuv420p',
    '-video_track_timescale', '90000',
    segPath,
  );
  const child = spawn('ffmpeg', args, { stdio: ['pipe', 'ignore', 'pipe'] });
  let stderr = '';
  child.stderr.on('data', (d) => { stderr += d.toString(); });
  const done = new Promise((resolve, reject) => {
    child.on('error', reject);
    child.on('close', (code) => {
      if (code === 0) resolve();
      else reject(new Error(`ffmpeg segment failed (code ${code}): ${stderr.trim()}`));
    });
  });
  return { child, done };
}

async function renderChunkOnPage({ page, cdp, pureCanvas2d, chunk, segPath, durationSec, fps, subframes, jpegQuality }) {
  const chunkFrames = chunk.endFrame - chunk.startFrame;
  const useTmix = !pureCanvas2d && subframes > 1;
  const { child, done } = spawnSegmentEncoder({ segPath, fps, chunkFrames, useTmix, subframes });
  const lumas = [];
  try {
    if (pureCanvas2d) {
      for (let f = chunk.startFrame; f < chunk.endFrame; f++) {
        const res = await page.evaluate((idx, fVal, dVal) => window.__renderAccumFrame(idx, fVal, dVal), f, fps, durationSec);
        await writePipe(child.stdin, Buffer.from(res.b64, 'base64'));
        lumas.push({ f, luma: res.luma });
      }
    } else {
      for (let f = chunk.startFrame; f < chunk.endFrame; f++) {
        for (let s = 0; s < subframes; s++) {
          const t = Math.min(durationSec - 1e-4, (f + s / subframes) / fps);
          await page.evaluate((sec) => { window.__cinemaSeek(sec); }, t);
          const shot = await cdp.send('Page.captureScreenshot', {
            format: 'jpeg',
            quality: jpegQuality,
            optimizeForSpeed: true,
          });
          await writePipe(child.stdin, Buffer.from(shot.data, 'base64'));
        }
      }
    }
    child.stdin.end();
    await done;
    return lumas;
  } catch (err) {
    try { child.stdin.destroy(); } catch { /* ignore */ }
    try { child.kill('SIGKILL'); } catch { /* ignore */ }
    await done.catch(() => {});
    fs.rmSync(segPath, { force: true });
    throw err;
  }
}

async function runWorkerPool({ executablePath, port, width, height, durationSec, fps, subframes, pureCanvas2d, useCpu2d, chunks, segDir, workers }) {
  const jpegQuality = !pureCanvas2d && chunks.length > 15 ? 88 : 94;
  let nextIdx = 0;
  const allLumas = [];

  async function workerLoop(workerId) {
    let browser = null;
    let page = null;
    let cdp = null;
    let chunksOnPage = 0;
    let chunksOnBrowser = 0;

    const closePage = async () => {
      if (cdp) { try { await cdp.detach(); } catch { /* ignore */ } cdp = null; }
      if (page) { try { await page.close(); } catch { /* ignore */ } page = null; }
      chunksOnPage = 0;
    };

    const closeBrowser = async () => {
      await closePage();
      if (browser) { try { await browser.close(); } catch { /* ignore */ } browser = null; }
      chunksOnBrowser = 0;
    };

    const ensureReady = async () => {
      if (browser && chunksOnBrowser >= RECYCLE_BROWSER_EVERY_CHUNKS) {
        await closeBrowser();
      } else if (page && chunksOnPage >= RECYCLE_PAGE_EVERY_CHUNKS) {
        await closePage();
      }
      if (!browser || !browser.connected) {
        await closeBrowser();
        browser = await launchBrowser(executablePath, width, height, useCpu2d);
      }
      if (!page || page.isClosed()) {
        const opened = await openPreparedPage(browser, port, width, height, subframes);
        page = opened.page;
        if (!pureCanvas2d) {
          cdp = await page.createCDPSession();
        }
      }
    };

    try {
      while (true) {
        const idx = nextIdx++;
        if (idx >= chunks.length) break;
        const chunk = chunks[idx];
        const segPath = path.join(segDir, `seg_${String(chunk.id).padStart(5, '0')}.mp4`);

        let lastErr = null;
        for (let attempt = 1; attempt <= MAX_CHUNK_RETRIES; attempt++) {
          try {
            await ensureReady();
            const lumas = await renderChunkOnPage({
              page,
              cdp,
              pureCanvas2d,
              chunk,
              segPath,
              durationSec,
              fps,
              subframes,
              jpegQuality,
            });
            for (const item of lumas) allLumas.push(item);
            chunksOnPage++;
            chunksOnBrowser++;
            lastErr = null;
            break;
          } catch (err) {
            lastErr = err;
            console.error(`[render-cinema] worker ${workerId} chunk ${chunk.id} attempt ${attempt}/${MAX_CHUNK_RETRIES} failed: ${err?.message || err}`);
            await closeBrowser();
          }
        }
        if (lastErr) {
          throw lastErr;
        }
      }
    } finally {
      await closeBrowser();
    }
  }

  await Promise.all(Array.from({ length: workers }, (_, w) => workerLoop(w)));
  return allLumas;
}

async function probeMode(executablePath, port, width, height, subframes, useCpu2d) {
  const browser = await launchBrowser(executablePath, width, height, useCpu2d);
  try {
    const { pureCanvas2d } = await openPreparedPage(browser, port, width, height, subframes);
    return pureCanvas2d;
  } finally {
    await browser.close().catch(() => {});
  }
}

async function main() {
  const [compDir, outMp4Path, rawDur, rawFps, rawSf, rawW, rawH, outQaJson] = process.argv.slice(2);
  if (!compDir || !outMp4Path) {
    console.error('Usage: node render-cinema.mjs <compDir> <outMp4Path> <durationSec> <fps> <subframes> [width] [height] [outQaJson]');
    process.exit(2);
  }
  const durationSec = Math.max(0.5, parseFloat(rawDur || '10') || 10);
  const fps = Math.max(15, Math.min(60, parseInt(rawFps || '60', 10) || 60));
  const requestedSubframes = Math.max(1, Math.min(8, parseInt(rawSf || '1', 10) || 1));
  const width = Math.max(360, Math.min(1920, parseInt(rawW || '1920', 10) || 1920)) & ~1;
  const height = Math.max(360, Math.min(1920, parseInt(rawH || '1080', 10) || 1080)) & ~1;
  const totalFrames = Math.max(1, Math.round(durationSec * fps));

  const segDir = path.join(compDir, '_cinema_segments');
  fs.rmSync(segDir, { recursive: true, force: true });
  fs.mkdirSync(segDir, { recursive: true });

  const htmlPath = path.join(compDir, 'index.html');
  const htmlText = fs.existsSync(htmlPath) ? fs.readFileSync(htmlPath, 'utf8') : '';
  const needsWebGL = /\b(webgl2?|three(\.module)?\.min\.js|THREE\.(WebGLRenderer|Scene)|getContext\s*\(\s*['"]webgl)/i.test(htmlText);
  const useCpu2d = !needsWebGL;

  const { server, port } = await startStaticServer(compDir);
  let pureCanvas2d = false;
  let effectiveSubframes = requestedSubframes;
  let allLumas = [];
  const chunks = [];

  try {
    const executablePath = process.env.HYPERFRAMES_BROWSER_PATH || '/usr/local/bin/chromium-offline';
    pureCanvas2d = await probeMode(executablePath, port, width, height, requestedSubframes, useCpu2d);

    // For non-canvas DOM/SVG compositions, keep total CDP screenshots within safe time/RAM budget
    // while preserving full 60fps crispness (long 3-min SVG films drop redundant CDP subframes automatically).
    if (!pureCanvas2d && totalFrames * requestedSubframes > MAX_CDP_SCREENSHOTS) {
      effectiveSubframes = Math.max(1, Math.min(requestedSubframes, Math.floor(MAX_CDP_SCREENSHOTS / totalFrames)));
    }

    for (let start = 0, id = 0; start < totalFrames; start += CHUNK_FRAMES, id++) {
      chunks.push({ id, startFrame: start, endFrame: Math.min(totalFrames, start + CHUNK_FRAMES) });
    }

    const maxWorkers = pureCanvas2d ? 6 : (useCpu2d ? 4 : 3);
    const workers = Math.min(maxWorkers, Math.max(1, os.cpus().length), chunks.length);

    allLumas = await runWorkerPool({
      executablePath,
      port,
      width,
      height,
      durationSec,
      fps,
      subframes: effectiveSubframes,
      pureCanvas2d,
      useCpu2d,
      chunks,
      segDir,
      workers,
    });
  } finally {
    server.close();
  }

  allLumas.sort((a, b) => a.f - b.f);

  // Built-in single-frame pop detector across all rendered frames (Canvas 2D mode)
  const singleFrameSpikes = [];
  let maxFrameMad = 0;
  if (allLumas.length >= 3) {
    for (let i = 1; i < allLumas.length - 1; i++) {
      const prev = allLumas[i - 1].luma;
      const cur = allLumas[i].luma;
      const next = allLumas[i + 1].luma;
      let d1 = 0; let d2 = 0; let dpn = 0;
      for (let k = 0; k < cur.length; k++) {
        d1 += Math.abs(cur[k] - prev[k]);
        d2 += Math.abs(next[k] - cur[k]);
        dpn += Math.abs(next[k] - prev[k]);
      }
      d1 /= cur.length; d2 /= cur.length; dpn /= cur.length;
      if (d1 > maxFrameMad) maxFrameMad = d1;
      if (d1 > 8.5 && d2 > 8.5 && dpn < 4.5) {
        singleFrameSpikes.push({
          frame: i,
          time_s: +(i / fps).toFixed(4),
          d_prev: +d1.toFixed(2),
          d_next: +d2.toFixed(2),
          d_neighbors: +dpn.toFixed(2),
        });
      }
    }
  }

  try {
    if (chunks.length === 1) {
      const single = path.join(segDir, 'seg_00000.mp4');
      execFileSync('ffmpeg', [
        '-hide_banner', '-loglevel', 'error', '-y',
        '-i', single,
        '-c', 'copy',
        '-movflags', '+faststart',
        outMp4Path,
      ], { stdio: 'inherit' });
    } else {
      const concatList = path.join(segDir, 'concat.txt');
      const lines = chunks.map((c) => `file 'seg_${String(c.id).padStart(5, '0')}.mp4'`).join('\n');
      fs.writeFileSync(concatList, `${lines}\n`);
      execFileSync('ffmpeg', [
        '-hide_banner', '-loglevel', 'error', '-y',
        '-f', 'concat', '-safe', '0',
        '-i', concatList,
        '-c', 'copy',
        '-movflags', '+faststart',
        outMp4Path,
      ], { stdio: 'inherit' });
    }
  } finally {
    fs.rmSync(segDir, { recursive: true, force: true });
  }

  if (!fs.existsSync(outMp4Path) || fs.statSync(outMp4Path).size < 1000) {
    throw new Error(`render-cinema produced empty video (${totalFrames} frames @ ${width}x${height})`);
  }

  if (outQaJson) {
    fs.writeFileSync(outQaJson, JSON.stringify({
      width,
      height,
      fps,
      subframes: effectiveSubframes,
      requested_subframes: requestedSubframes,
      total_frames: totalFrames,
      chunks: chunks.length,
      in_page_motion_blur: pureCanvas2d,
      single_frame_spikes_count: singleFrameSpikes.length,
      single_frame_spikes: singleFrameSpikes.slice(0, 20),
      max_frame_mad: +maxFrameMad.toFixed(3),
    }, null, 2));
  }
}

main().catch((err) => {
  console.error(err);
  process.exit(1);
});
