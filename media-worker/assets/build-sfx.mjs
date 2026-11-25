/**
 * Generates 8 clean, studio-grade, royalty-free UI & motion SFX WAV files (48 kHz, 16-bit stereo)
 * deterministically at Docker build time into /opt/hyperframes/sfx/.
 *
 * Sounds: click, pop, whoosh, swoosh, chime, success, typing, tick.
 */
import fs from 'node:fs';
import path from 'node:path';

const SR = 48000;
const outDir = process.argv[2] || '/opt/hyperframes/sfx';
fs.mkdirSync(outDir, { recursive: true });

// Deterministic seeded PRNG for smooth noise synthesis (whoosh / swoosh / click transient)
function mulberry32(seed) {
  let a = seed >>> 0;
  return function () {
    a |= 0;
    a = (a + 0x6d2b79f5) | 0;
    let t = Math.imul(a ^ (a >>> 15), 1 | a);
    t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  };
}

function writeWavStereo(filePath, left, right) {
  const n = left.length;
  const dataSize = n * 4;
  const buf = Buffer.alloc(44 + dataSize);
  buf.write('RIFF', 0);
  buf.writeUInt32LE(36 + dataSize, 4);
  buf.write('WAVE', 8);
  buf.write('fmt ', 12);
  buf.writeUInt32LE(16, 16);
  buf.writeUInt16LE(1, 20); // PCM
  buf.writeUInt16LE(2, 22); // stereo
  buf.writeUInt32LE(SR, 24);
  buf.writeUInt32LE(SR * 4, 28);
  buf.writeUInt16LE(4, 32);
  buf.writeUInt16LE(16, 34);
  buf.write('data', 36);
  buf.writeUInt32LE(dataSize, 40);
  for (let i = 0; i < n; i++) {
    const l = Math.max(-1, Math.min(1, left[i]));
    const r = Math.max(-1, Math.min(1, right[i]));
    buf.writeInt16LE(Math.round(l * 32767), 44 + i * 4);
    buf.writeInt16LE(Math.round(r * 32767), 44 + i * 4 + 2);
  }
  fs.writeFileSync(filePath, buf);
}

function synth(durSec, fn) {
  const n = Math.floor(SR * durSec);
  const L = new Float32Array(n);
  const R = new Float32Array(n);
  fn(L, R, n);
  return { L, R };
}

// 1. click.wav — crisp Apple/trackpad tactile click (35 ms)
{
  const rand = mulberry32(101);
  const { L, R } = synth(0.045, (L, R, n) => {
    for (let i = 0; i < n; i++) {
      const t = i / SR;
      const env = Math.exp(-t * 170);
      const clickBody = Math.sin(2 * Math.PI * (1900 * Math.exp(-t * 60) + 420) * t) * 0.55;
      const tap = (rand() * 2 - 1) * Math.exp(-t * 420) * 0.45;
      const s = (clickBody + tap) * env * 0.85;
      L[i] = s;
      R[i] = s;
    }
  });
  writeWavStereo(path.join(outDir, 'click.wav'), L, R);
}

// 2. pop.wav — warm organic UI bubble pop (90 ms)
{
  const { L, R } = synth(0.095, (L, R, n) => {
    let phase = 0;
    for (let i = 0; i < n; i++) {
      const t = i / SR;
      const freq = 260 + 460 * (1 - Math.exp(-t * 48));
      phase += (2 * Math.PI * freq) / SR;
      const env = Math.min(1, t / 0.004) * Math.exp(-t * 42);
      const s = (Math.sin(phase) * 0.78 + Math.sin(phase * 2) * 0.14) * env * 0.75;
      L[i] = s;
      R[i] = s;
    }
  });
  writeWavStereo(path.join(outDir, 'pop.wav'), L, R);
}

// 3. whoosh.wav — silky airy studio transition whoosh (380 ms)
{
  const rand = mulberry32(303);
  const { L, R } = synth(0.40, (L, R, n) => {
    let lpL = 0, hpL = 0, lpR = 0, hpR = 0;
    for (let i = 0; i < n; i++) {
      const t = i / SR;
      const u = t / 0.40;
      const env = Math.sin(Math.PI * Math.pow(u, 0.85)) * Math.exp(-Math.max(0, u - 0.55) * 3.5);
      const cut = 260 + 1750 * Math.sin(Math.PI * u);
      const alpha = Math.min(0.6, (2 * Math.PI * cut) / SR);
      const nL = rand() * 2 - 1;
      const nR = rand() * 2 - 1;
      lpL += alpha * (nL - lpL);
      hpL += 0.03 * (lpL - hpL);
      lpR += alpha * (nR - lpR);
      hpR += 0.03 * (lpR - hpR);
      const sub = Math.sin(2 * Math.PI * (110 + 90 * u) * t) * 0.14;
      L[i] = ((lpL - hpL) * 0.9 + sub) * env * 0.72;
      R[i] = ((lpR - hpR) * 0.9 + sub) * env * 0.72;
    }
  });
  writeWavStereo(path.join(outDir, 'whoosh.wav'), L, R);
}

// 4. swoosh.wav — tight snappy micro-swoosh for card/element slides (190 ms)
{
  const rand = mulberry32(404);
  const { L, R } = synth(0.20, (L, R, n) => {
    let lpL = 0, lpR = 0;
    for (let i = 0; i < n; i++) {
      const t = i / SR;
      const u = t / 0.20;
      const env = Math.sin(Math.PI * Math.pow(u, 0.75));
      const cut = 480 + 2400 * Math.sin(Math.PI * u);
      const alpha = Math.min(0.65, (2 * Math.PI * cut) / SR);
      lpL += alpha * ((rand() * 2 - 1) - lpL);
      lpR += alpha * ((rand() * 2 - 1) - lpR);
      L[i] = lpL * env * 0.55;
      R[i] = lpR * env * 0.55;
    }
  });
  writeWavStereo(path.join(outDir, 'swoosh.wav'), L, R);
}

// 5. chime.wav — crystalline minimalist two-note chime (440 ms)
{
  const { L, R } = synth(0.46, (L, R, n) => {
    for (let i = 0; i < n; i++) {
      const t = i / SR;
      const n1 = Math.sin(2 * Math.PI * 1046.5 * t) * Math.exp(-t * 8.5) * Math.min(1, t / 0.005);
      const t2 = Math.max(0, t - 0.065);
      const n2 = t > 0.065 ? Math.sin(2 * Math.PI * 1567.98 * t2) * Math.exp(-t2 * 7.5) * Math.min(1, t2 / 0.005) : 0;
      const s = (n1 * 0.45 + n2 * 0.42) * 0.68;
      L[i] = s * 0.96;
      R[i] = s * 1.0;
    }
  });
  writeWavStereo(path.join(outDir, 'chime.wav'), L, R);
}

// 6. success.wav — warm uplifting major triad confirmation (520 ms)
{
  const { L, R } = synth(0.54, (L, R, n) => {
    const notes = [
      { f: 523.25, at: 0.0, g: 0.36 },
      { f: 659.25, at: 0.055, g: 0.34 },
      { f: 783.99, at: 0.11, g: 0.36 },
      { f: 1046.5, at: 0.165, g: 0.24 },
    ];
    for (let i = 0; i < n; i++) {
      const t = i / SR;
      let acc = 0;
      for (const note of notes) {
        if (t >= note.at) {
          const dt = t - note.at;
          const env = Math.min(1, dt / 0.008) * Math.exp(-dt * 6.5);
          acc += (Math.sin(2 * Math.PI * note.f * dt) + 0.18 * Math.sin(4 * Math.PI * note.f * dt)) * env * note.g;
        }
      }
      L[i] = acc * 0.72;
      R[i] = acc * 0.72;
    }
  });
  writeWavStereo(path.join(outDir, 'success.wav'), L, R);
}

// 7. typing.wav — subtle mechanical keystroke tap (24 ms)
{
  const rand = mulberry32(707);
  const { L, R } = synth(0.028, (L, R, n) => {
    for (let i = 0; i < n; i++) {
      const t = i / SR;
      const env = Math.exp(-t * 260);
      const body = Math.sin(2 * Math.PI * 1350 * t) * 0.35 + (rand() * 2 - 1) * 0.5;
      const s = body * env * 0.55;
      L[i] = s;
      R[i] = s;
    }
  });
  writeWavStereo(path.join(outDir, 'typing.wav'), L, R);
}

// 8. tick.wav — crisp precision counter tick (18 ms)
{
  const { L, R } = synth(0.022, (L, R, n) => {
    for (let i = 0; i < n; i++) {
      const t = i / SR;
      const env = Math.exp(-t * 340);
      const s = Math.sin(2 * Math.PI * 2600 * t) * env * 0.52;
      L[i] = s;
      R[i] = s;
    }
  });
  writeWavStereo(path.join(outDir, 'tick.wav'), L, R);
}

console.log('Generated 8 studio SFX WAVs in', outDir);
