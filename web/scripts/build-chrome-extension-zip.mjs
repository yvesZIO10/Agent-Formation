#!/usr/bin/env node
/**
 * Packages ../copilot-extension/ (manifest.json + src/*) into a clean,
 * zero-dependency standard ZIP archive at web/public/downloads/demobox-chrome-extension.zip
 * so any new DemoBox user can install the Chrome extension in 1 click directly from the app.
 */
import fs from 'node:fs';
import path from 'node:path';
import zlib from 'node:zlib';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const webDir = path.resolve(__dirname, '..');
const extDir = path.resolve(webDir, '..', 'copilot-extension');
const outFile = path.resolve(webDir, 'public', 'downloads', 'demobox-chrome-extension.zip');

if (!fs.existsSync(path.join(extDir, 'manifest.json'))) {
    // Inside Docker build (context = web/), ../copilot-extension is outside build context:
    // keep the pre-built zip already copied into public/downloads/.
    if (fs.existsSync(outFile)) {
        console.log('build-chrome-extension-zip: using existing public/downloads/demobox-chrome-extension.zip');
        process.exit(0);
    }
    console.warn('build-chrome-extension-zip: ../copilot-extension not found, skipping');
    process.exit(0);
}

const crcTable = new Uint32Array(256);
for (let i = 0; i < 256; i++) {
    let c = i;
    for (let k = 0; k < 8; k++) {
        c = (c & 1) ? (0xedb88320 ^ (c >>> 1)) : (c >>> 1);
    }
    crcTable[i] = c >>> 0;
}

function crc32(buf) {
    let c = 0xffffffff;
    for (let i = 0; i < buf.length; i++) {
        c = crcTable[(c ^ buf[i]) & 0xff] ^ (c >>> 8);
    }
    return (c ^ 0xffffffff) >>> 0;
}

function collectFiles(dir, prefix = '') {
    const out = [];
    for (const entry of fs.readdirSync(dir, { withFileTypes: true }).sort((a, b) => a.name.localeCompare(b.name))) {
        const full = path.join(dir, entry.name);
        const rel = prefix ? `${prefix}/${entry.name}` : entry.name;
        if (entry.isDirectory()) {
            if (entry.name === 'tests' || entry.name === 'node_modules' || entry.name.startsWith('.')) continue;
            out.push(...collectFiles(full, rel));
        } else if (entry.isFile()) {
            if (entry.name.endsWith('.test.mjs') || entry.name.endsWith('.md')) continue;
            // Place manifest.json & assets directly at ZIP root so Windows "Extraire tout..."
            // and macOS Archive Utility both extract directly to demobox-chrome-extension/manifest.json
            // without creating a confusing nested folder.
            out.push({ full, name: rel });
        }
    }
    return out;
}

function validateManifestAssets(extRoot, collected) {
    const manifest = JSON.parse(fs.readFileSync(path.join(extRoot, 'manifest.json'), 'utf8'));
    const packaged = new Set(collected.map((f) => f.name));
    const referenced = [];

    if (manifest.background?.service_worker) referenced.push(manifest.background.service_worker);
    if (manifest.side_panel?.default_path) referenced.push(manifest.side_panel.default_path);
    if (manifest.icons && typeof manifest.icons === 'object') {
        referenced.push(...Object.values(manifest.icons));
    }
    if (manifest.action?.default_icon) {
        if (typeof manifest.action.default_icon === 'string') {
            referenced.push(manifest.action.default_icon);
        } else if (typeof manifest.action.default_icon === 'object') {
            referenced.push(...Object.values(manifest.action.default_icon));
        }
    }
    for (const cs of manifest.content_scripts || []) {
        for (const f of cs.js || []) referenced.push(f);
        for (const f of cs.css || []) referenced.push(f);
    }

    const missing = referenced.filter((relPath) => !packaged.has(relPath) || !fs.existsSync(path.join(extRoot, relPath)));
    if (missing.length > 0) {
        console.error(`build-chrome-extension-zip: manifest.json references missing file(s): ${missing.join(', ')}`);
        process.exit(1);
    }
}

const files = collectFiles(extDir);
validateManifestAssets(extDir, files);
const localParts = [];
const centralParts = [];
let offset = 0;

for (const file of files) {
    const raw = fs.readFileSync(file.full);
    const compressed = zlib.deflateRawSync(raw, { level: 9 });
    const nameBuf = Buffer.from(file.name, 'utf8');
    const crc = crc32(raw);

    const localHeader = Buffer.alloc(30);
    localHeader.writeUInt32LE(0x04034b50, 0);
    localHeader.writeUInt16LE(20, 4); // version needed
    localHeader.writeUInt16LE(0x0800, 6); // UTF-8
    localHeader.writeUInt16LE(8, 8); // deflate
    localHeader.writeUInt16LE(0, 10); // mod time
    localHeader.writeUInt16LE(0x5421, 12); // mod date
    localHeader.writeUInt32LE(crc, 14);
    localHeader.writeUInt32LE(compressed.length, 18);
    localHeader.writeUInt32LE(raw.length, 22);
    localHeader.writeUInt16LE(nameBuf.length, 26);
    localHeader.writeUInt16LE(0, 28);

    localParts.push(localHeader, nameBuf, compressed);

    const centralHeader = Buffer.alloc(46);
    centralHeader.writeUInt32LE(0x02014b50, 0);
    centralHeader.writeUInt16LE(20, 4); // version made by
    centralHeader.writeUInt16LE(20, 6); // version needed
    centralHeader.writeUInt16LE(0x0800, 8); // UTF-8
    centralHeader.writeUInt16LE(8, 10); // deflate
    centralHeader.writeUInt16LE(0, 12);
    centralHeader.writeUInt16LE(0x5421, 14);
    centralHeader.writeUInt32LE(crc, 16);
    centralHeader.writeUInt32LE(compressed.length, 20);
    centralHeader.writeUInt32LE(raw.length, 24);
    centralHeader.writeUInt16LE(nameBuf.length, 28);
    centralHeader.writeUInt16LE(0, 30);
    centralHeader.writeUInt16LE(0, 32);
    centralHeader.writeUInt16LE(0, 34);
    centralHeader.writeUInt16LE(0, 36);
    centralHeader.writeUInt32LE(0, 38);
    centralHeader.writeUInt32LE(offset, 42);

    centralParts.push(centralHeader, nameBuf);
    offset += localHeader.length + nameBuf.length + compressed.length;
}

const centralSize = centralParts.reduce((s, b) => s + b.length, 0);
const eocd = Buffer.alloc(22);
eocd.writeUInt32LE(0x06054b50, 0);
eocd.writeUInt16LE(0, 4);
eocd.writeUInt16LE(0, 6);
eocd.writeUInt16LE(files.length, 8);
eocd.writeUInt16LE(files.length, 10);
eocd.writeUInt32LE(centralSize, 12);
eocd.writeUInt32LE(offset, 16);
eocd.writeUInt16LE(0, 20);

fs.mkdirSync(path.dirname(outFile), { recursive: true });
const zipBuf = Buffer.concat([...localParts, ...centralParts, eocd]);
fs.writeFileSync(outFile, zipBuf);
console.log(`build-chrome-extension-zip: public/downloads/demobox-chrome-extension.zip (${(zipBuf.length / 1024).toFixed(1)} Ko, ${files.length} fichiers)`);
