/**
 * Deterministic cinema renderer for pure time-based HTML/Canvas/SVG/WebGL motion compositions.
 * Runs completely offline inside media-worker using puppeteer-core + chromium-offline + real ffmpeg:
 *   - Supports BOTH `window.seek(t)` and `window.__timelines['main'].seek(t)`
 *   - Uses independent Chromium worker processes (never background tabs!) so captureScreenshot never deadlocks
 *   - Automatic zero-IPC Canvas 2D fast-path when the composition renders exclusively to a full-frame 2D <canvas>
 *   - True optical motion blur via 3 subframes per frame blended with ffmpeg `tmix`
 *   - Crisp 1920x1080 60fps H.264 High (`crf 17`, `yuv420p`, `+faststart`)
 *
 * Usage:
 *   node /opt/hyperframes/render-cinema.mjs <compDir> <outMp4Path> <durationSec> <fps> <subframes>
 */
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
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
    server.listen(0, '127.0.0.1', () => resolve({ server, port: server.address().port }));
  });
}

async function runWorker({ executablePath, port, startFrame, endFrame, durationSec, fps, subframes, subDir }) {
  const browser = await puppeteer.launch({
    executablePath,
    headless: 'new',
    args: [
      '--no-sandbox',
      '--disable-setuid-sandbox',
      '--disable-dev-shm-usage',
      '--window-size=1920,1080',
    ],
  });
  try {
    const page = await browser.newPage();
    await page.setViewport({ width: 1920, height: 1080, deviceScaleFactor: 1 });
    await page.goto(`http://127.0.0.1:${port}/index.html`, { waitUntil: 'load', timeout: 30000 });
    const pureCanvas2d = await page.evaluate(async () => {
      if (document.fonts) await document.fonts.ready;
      if (window.READY && typeof window.READY.then === 'function') {
        await Promise.race([window.READY, new Promise((r) => setTimeout(r, 5000))]);
      }
      window.__cinemaSeek = (t) => {
        const tls = window.__timelines || {};
        let called = false;
        for (const key of Object.keys(tls)) {
          const tl = tls[key];
          if (tl && typeof tl.seek === 'function') {
            tl.seek(t);
            called = true;
          } else if (tl && typeof tl.time === 'function') {
            tl.time(t);
            called = true;
          }
        }
        if (!called && window.__hyperframes && typeof window.__hyperframes.seek === 'function') {
          window.__hyperframes.seek(t);
          called = true;
        }
        if (!called && typeof window.seek === 'function') {
          window.seek(t);
        }
      };

      // Detect if the scene renders purely onto a single full-frame 2D <canvas> with no other visible DOM elements.
      const canvases = Array.from(document.querySelectorAll('canvas'));
      if (canvases.length !== 1) return false;
      const c = canvases[0];
      const r = c.getBoundingClientRect();
      if (Math.round(r.width) !== 1920 || Math.round(r.height) !== 1080) return false;
      if (c.width !== 1920 || c.height !== 1080) return false;
      if (!c.getContext('2d')) return false;
      const others = Array.from(document.querySelectorAll('body *')).filter((el) => {
        if (el === c || el.contains(c) || el.tagName === 'SCRIPT' || el.tagName === 'STYLE') return false;
        const cs = getComputedStyle(el);
        return cs.display !== 'none' && cs.visibility !== 'hidden' && parseFloat(cs.opacity || '1') > 0.01;
      });
      if (others.length > 0) return false;
      try {
        window.__cinemaSeek(0);
        const test = c.toDataURL('image/jpeg', 0.96);
        if (!test.startsWith('data:image/jpeg;base64,')) return false;
        window.__cinemaCanvas = c;
        return true;
      } catch {
        return false;
      }
    });

    const cdp = pureCanvas2d ? null : await page.createCDPSession();

    for (let f = startFrame; f < endFrame; f++) {
      for (let s = 0; s < subframes; s++) {
        const idx = f * subframes + s;
        const t = Math.min(durationSec - 1e-4, (f + s / subframes) / fps);
        let b64;
        if (pureCanvas2d) {
          b64 = await page.evaluate((sec) => {
            window.__cinemaSeek(sec);
            return window.__cinemaCanvas.toDataURL('image/jpeg', 0.96).slice(23);
          }, t);
        } else {
          await page.evaluate((sec) => {
            window.__cinemaSeek(sec);
          }, t);
          const shot = await cdp.send('Page.captureScreenshot', {
            format: 'jpeg',
            quality: 96,
            optimizeForSpeed: true,
          });
          b64 = shot.data;
        }
        const fname = path.join(subDir, `f_${String(idx).padStart(6, '0')}.jpg`);
        fs.writeFileSync(fname, Buffer.from(b64, 'base64'));
      }
    }
  } finally {
    await browser.close().catch(() => {});
  }
}

async function main() {
  const [compDir, outMp4Path, rawDur, rawFps, rawSf] = process.argv.slice(2);
  if (!compDir || !outMp4Path) {
    console.error('Usage: node render-cinema.mjs <compDir> <outMp4Path> <durationSec> <fps> <subframes>');
    process.exit(2);
  }
  const durationSec = Math.max(0.5, parseFloat(rawDur || '10') || 10);
  const fps = Math.max(15, Math.min(60, parseInt(rawFps || '60', 10) || 60));
  const subframes = Math.max(1, Math.min(5, parseInt(rawSf || '1', 10) || 1));
  const totalFrames = Math.max(1, Math.round(durationSec * fps));
  const totalCaptures = totalFrames * subframes;
  const subDir = path.join(compDir, '_cinema_frames');
  fs.rmSync(subDir, { recursive: true, force: true });
  fs.mkdirSync(subDir, { recursive: true });

  const { server, port } = await startStaticServer(compDir);
  try {
    const executablePath = process.env.HYPERFRAMES_BROWSER_PATH || '/usr/local/bin/chromium-offline';
    const workers = Math.min(4, Math.max(1, os.cpus().length), totalFrames);
    const chunkSize = Math.ceil(totalFrames / workers);
    const jobs = [];
    for (let w = 0; w < workers; w++) {
      const startFrame = w * chunkSize;
      const endFrame = Math.min(totalFrames, startFrame + chunkSize);
      if (startFrame < endFrame) {
        jobs.push(runWorker({ executablePath, port, startFrame, endFrame, durationSec, fps, subframes, subDir }));
      }
    }
    await Promise.all(jobs);
  } finally {
    server.close();
  }

  const weights = Array.from({ length: subframes }, () => '1').join(' ');
  const vf = subframes > 1
    ? `tmix=frames=${subframes}:weights='${weights}',select='eq(mod(n,${subframes}),${subframes - 1})',setpts=N/(${fps}*TB),format=yuv420p`
    : 'format=yuv420p';

  const ffArgs = [
    '-hide_banner',
    '-loglevel', 'error',
    '-y',
    '-framerate', String(fps * subframes),
    '-i', path.join(subDir, 'f_%06d.jpg'),
    '-vf', vf,
    '-r', String(fps),
    '-frames:v', String(totalFrames),
    '-c:v', 'libx264',
    '-preset', 'fast',
    '-crf', '17',
    '-pix_fmt', 'yuv420p',
    '-movflags', '+faststart',
    outMp4Path,
  ];
  try {
    execFileSync('ffmpeg', ffArgs, { stdio: 'inherit' });
  } finally {
    fs.rmSync(subDir, { recursive: true, force: true });
  }

  if (!fs.existsSync(outMp4Path) || fs.statSync(outMp4Path).size < 1000) {
    throw new Error(`render-cinema produced empty video (${totalCaptures} captures)`);
  }
}

main().catch((err) => {
  console.error(err);
  process.exit(1);
});
