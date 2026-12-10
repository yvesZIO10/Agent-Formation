// Precompresses built text/JSON/JS/CSS/SVG assets in public/assets into `.gz` siblings
// so Nginx (`gzip_static on;`) serves them with exact `Content-Length` instead of chunked transfer.
import fs from 'node:fs';
import path from 'node:path';
import zlib from 'node:zlib';

const root = path.resolve(import.meta.dirname, '..');
const assetsDir = path.join(root, 'public', 'assets');
const COMPRESSIBLE = /\.(js|css|json|svg)$/i;
const MIN_BYTES = 256;

if (!fs.existsSync(assetsDir)) {
    process.exit(0);
}

let written = 0;
let rawTotal = 0;
let gzTotal = 0;

for (const name of fs.readdirSync(assetsDir)) {
    if (!COMPRESSIBLE.test(name)) {
        continue;
    }
    const full = path.join(assetsDir, name);
    const stat = fs.statSync(full);
    if (!stat.isFile() || stat.size < MIN_BYTES) {
        continue;
    }
    const raw = fs.readFileSync(full);
    const gz = zlib.gzipSync(raw, { level: 9 });
    if (gz.length >= raw.length) {
        continue;
    }
    const gzPath = `${full}.gz`;
    fs.writeFileSync(gzPath, gz);
    fs.utimesSync(gzPath, stat.atime, stat.mtime);
    written++;
    rawTotal += raw.length;
    gzTotal += gz.length;
}

const savedPct = rawTotal > 0 ? Math.round((1 - gzTotal / rawTotal) * 100) : 0;
console.log(
    `precompress-assets: ${written} fichier(s) .gz générés (${(rawTotal / 1024).toFixed(0)} Ko -> ${(gzTotal / 1024).toFixed(0)} Ko, -${savedPct}%)`
);
