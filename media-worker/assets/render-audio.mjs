/**
 * Evaluates an optional Web Audio API (`OfflineAudioContext`) soundtrack declared as
 * `window.renderAudio()` inside a 2D/3D HTML composition, and exports a clean 48 kHz 16-bit PCM WAV.
 *
 * Usage:
 *   node /opt/hyperframes/render-audio.mjs <compositionDir> <outWavPath>
 *
 * If `window.renderAudio` is not defined, exits 0 without writing <outWavPath>.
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
  '.json': 'application/json; charset=utf-8',
  '.svg': 'image/svg+xml',
  '.png': 'image/png',
  '.jpg': 'image/jpeg',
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

async function main() {
  const [compDir, outWavPath] = process.argv.slice(2);
  if (!compDir || !outWavPath) {
    console.error('Usage: node render-audio.mjs <compDir> <outWavPath>');
    process.exit(2);
  }
  const { server, port } = await startStaticServer(compDir);
  let browser;
  try {
    const executablePath = process.env.HYPERFRAMES_BROWSER_PATH || '/usr/local/bin/chromium-offline';
    browser = await puppeteer.launch({
      executablePath,
      headless: 'new',
      args: [
        '--no-sandbox',
        '--disable-setuid-sandbox',
        '--disable-dev-shm-usage',
        '--autoplay-policy=no-user-gesture-required',
      ],
    });
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(String(e.message || e)));
    await page.goto(`http://127.0.0.1:${port}/index.html`, { waitUntil: 'load', timeout: 30000 });

    const b64 = await page.evaluate(async () => {
      if (window.READY && typeof window.READY.then === 'function') {
        await Promise.race([window.READY, new Promise((r) => setTimeout(r, 5000))]);
      }
      if (typeof window.renderAudio !== 'function') {
        return null;
      }
      const raw = await window.renderAudio();
      if (!raw) return null;

      function toBase64(u8) {
        let s = '';
        for (let i = 0; i < u8.length; i += 0x8000) {
          s += String.fromCharCode.apply(null, u8.subarray(i, i + 0x8000));
        }
        return btoa(s);
      }

      function encodeWav(sampleRate, channelArrays) {
        const numCh = Math.min(2, Math.max(1, channelArrays.length));
        const len = channelArrays[0].length;
        const dataBytes = len * numCh * 2;
        const buf = new ArrayBuffer(44 + dataBytes);
        const view = new DataView(buf);
        const writeStr = (off, str) => {
          for (let i = 0; i < str.length; i++) view.setUint8(off + i, str.charCodeAt(i));
        };
        writeStr(0, 'RIFF');
        view.setUint32(4, 36 + dataBytes, true);
        writeStr(8, 'WAVE');
        writeStr(12, 'fmt ');
        view.setUint32(16, 16, true);
        view.setUint16(20, 1, true); // PCM
        view.setUint16(22, numCh, true);
        view.setUint32(24, sampleRate, true);
        view.setUint32(28, sampleRate * numCh * 2, true);
        view.setUint16(32, numCh * 2, true);
        view.setUint16(34, 16, true);
        writeStr(36, 'data');
        view.setUint32(40, dataBytes, true);

        let peak = 0;
        for (let c = 0; c < numCh; c++) {
          const ch = channelArrays[c];
          for (let i = 0; i < len; i++) {
            const a = Math.abs(ch[i]);
            if (a > peak) peak = a;
          }
        }
        const norm = peak > 0.98 ? 0.96 / peak : 1.0;
        let offset = 44;
        for (let i = 0; i < len; i++) {
          for (let c = 0; c < numCh; c++) {
            let v = (channelArrays[c][i] || 0) * norm;
            if (v > 1) v = 1;
            else if (v < -1) v = -1;
            view.setInt16(offset, v < 0 ? v * 0x8000 : v * 0x7fff, true);
            offset += 2;
          }
        }
        return toBase64(new Uint8Array(buf));
      }

      if (typeof raw === 'string') {
        return raw.replace(/^data:audio\/[^;]+;base64,/, '');
      }
      if (raw instanceof Blob) {
        return toBase64(new Uint8Array(await raw.arrayBuffer()));
      }
      if (raw instanceof ArrayBuffer) {
        return toBase64(new Uint8Array(raw));
      }
      if (ArrayBuffer.isView(raw)) {
        return toBase64(new Uint8Array(raw.buffer, raw.byteOffset, raw.byteLength));
      }
      if (typeof raw.getChannelData === 'function' && raw.numberOfChannels > 0) {
        const channels = [];
        for (let c = 0; c < Math.min(2, raw.numberOfChannels); c++) {
          channels.push(raw.getChannelData(c));
        }
        return encodeWav(raw.sampleRate || 48000, channels);
      }
      if (raw.channels && Array.isArray(raw.channels) && raw.channels.length > 0) {
        return encodeWav(raw.sampleRate || 48000, raw.channels);
      }
      return null;
    });

    if (b64) {
      const bytes = Buffer.from(b64, 'base64');
      if (bytes.length > 44) {
        fs.writeFileSync(outWavPath, bytes);
      }
    } else if (errors.length > 0) {
      throw new Error(`renderAudio JS error: ${errors[0]}`);
    }
  } finally {
    if (browser) await browser.close().catch(() => {});
    server.close();
  }
}

main().catch((err) => {
  console.error(err);
  process.exit(1);
});
