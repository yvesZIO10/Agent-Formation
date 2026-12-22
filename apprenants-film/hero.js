// hero.js — DemoBox scroll hero, Dark Tech Keynote grammar. render(g, t): t in 0..DUR, deterministic (t comes from scroll).
// In the landing (setMode({ html: true })), the title, the prompt form, the chapter label, the rail and the closing line
// are real HTML drawn over the canvas; the canvas draws the story itself.
import * as E from './engine.js';
const { PAL, clamp, lerp, seg, eo, eio, back, mulberry, hash, TAU, rr, font, rgba } = E;
const W = 1920;                                                     // world width the story is composed in
const serif = (px, it = false) => `${it ? 'italic ' : ''}400 ${px}px ${E.FONT.serif}`;
const MODE = { html: false, portrait: false };
export const setMode = o => Object.assign(MODE, o);
import { track } from './lib.js';

export const DUR = 10;
export const START = -2.3;                                            // the opening (sceneIntro) is told before the title and the request
// Every on-screen string, so the landing can pass __() translations.
export const TEXT = {
  chapters: ['Vous demandez', 'L’agent travaille sur votre poste', 'Il enregistre et explique', 'Vous obtenez', 'Vos équipes apprennent'],
  title: ['Formez vos équipes', 'en un prompt.'],
  prompt: 'Enregistre un tutoriel de 2 minutes : créer un avoir dans notre ERP, avec voix off.',
  app: 'ERP — Avoirs', button: 'Créer un avoir', confirm: 'Valider', step: 'Étape',
  subs: ['Ouvrez le menu Ventes', 'Choisissez la facture', 'Cliquez sur « Créer un avoir »', 'Validez le montant'],
  products: ['Vidéo tutorielle', 'Guide PDF', 'Cours avec quiz', 'Capsule animée'],
  deliverables: ['Vidéo avec voix off', 'Guide PDF', 'Quiz de validation', 'Chapitres et sous-titres'],
  course: 'Créer un avoir dans l’ERP', meta: '4 formats · 6 min', certificate: 'Attestation',
  end: ['Une demande.', 'Une formation complète.'], scroll: 'Défiler',
  pain: ['Filmer', 'Monter', 'Rédiger'], week: 'Semaine', newApp: 'Nouveau logiciel',
};
export const setText = o => Object.assign(TEXT, o);

const CH = [0, 2.2, 4.6, 6.6, 8.4, DUR];            // chapter starts
const chapterAt = t => CH.slice(1, 5).filter(c => t >= c).length;
const pop = (t, a, d = 0.25) => back(seg(t, a, a + d), 1.3);   // typed spawn with one small overshoot

// ───────── small identity pieces ─────────
export function brackets(g, x, y, w, h, o = {}) {
  const { len = 18, off = 12, a = 1, color = PAL.mute } = o;
  if (a <= 0) return;
  g.save(); g.globalAlpha *= a; g.strokeStyle = color; g.lineWidth = 1.5; g.beginPath();
  for (const [cx, cy, sx, sy] of [[x - off, y - off, 1, 1], [x + w + off, y - off, -1, 1], [x - off, y + h + off, 1, -1], [x + w + off, y + h + off, -1, -1]]) {
    g.moveTo(cx, cy + sy * len); g.lineTo(cx, cy); g.lineTo(cx + sx * len, cy);
  }
  g.stroke(); g.restore();
}
export function bar(g, x, y, w, h = 10, c = null) { g.fillStyle = c || `rgba(${PAL.ink},.12)`; rr(g, x, y, Math.max(0, w), h, h / 2); g.fill(); }
export function mono(g, s, x, y, px = 18, c = PAL.mute, align = 'left') {
  g.font = font(px, 500, 'mono'); g.fillStyle = c; g.textAlign = align; g.textBaseline = 'middle';
  if (g.letterSpacing !== undefined) g.letterSpacing = `${px * 0.1}px`;
  g.fillText(s.toUpperCase(), x, y);
  if (g.letterSpacing !== undefined) g.letterSpacing = '0px';
  g.textAlign = 'left';
}
export function pointer(g, x, y, s = 1, press = 0) {            // the agent's cursor: the protagonist, the only accent
  const k = 1 - 0.18 * press;
  const p = new Path2D(); p.moveTo(0, 0); p.lineTo(0, 30); p.lineTo(8, 23); p.lineTo(14, 36); p.lineTo(19, 34); p.lineTo(13, 21); p.lineTo(23, 21); p.closePath();
  g.save(); g.translate(x, y); g.scale(s * k, s * k);
  E.glow(g, 8, 14, 46, PAL.accent, 0.18);
  E.litShape(g, p, { accent: true, glowR: 16, bbox: [0, 0, 24, 36] });
  g.restore();
}
export function ripple(g, x, y, t, tc) {
  const d = t - tc; if (d < 0 || d > 0.35) return;
  const u = d / 0.35; g.save(); g.strokeStyle = rgba(PAL.accent, 0.7 * (1 - u)); g.lineWidth = 2;
  g.beginPath(); g.arc(x, y, 8 + 34 * eo(u), 0, TAU); g.stroke(); g.restore();
}

// ───────── the invented ERP: bars, a few words, one action button ─────────
export const WIN = { x: 410, y: 230, w: 1100, h: 620 };
export const CLICKS = [2.8, 3.3, 3.8, 4.3];
// the window is drawn offscreen at device resolution, then placed in logical units
export function erpBuf() { const r = Math.min(E.B, 2), [c, eg] = E.buf('erp', Math.ceil(WIN.w * r), Math.ceil(WIN.h * r)); eg.clearRect(0, 0, c.width, c.height); eg.scale(r, r); return [c, eg]; }
const TGT = [[110, 137], [650, 290], [975, 78], [670, 382]];       // window-local click targets
export const curTrack = track([[2.3, [1260, 760]], [2.72, TGT[0]], [2.86, TGT[0]], [3.22, TGT[1]], [3.36, TGT[1]], [3.72, TGT[2]], [3.86, TGT[2]], [4.22, TGT[3]], [4.6, TGT[3]]]);
export const stateAt = tr => ({ side: tr >= CLICKS[0] ? 1 : -1, row: tr >= CLICKS[1] ? 2 : -1, modal: clamp((tr - CLICKS[2] - 0.08) / 0.2), done: tr >= CLICKS[3] + 0.1 });
export const pressAt = tr => Math.max(...CLICKS.map(c => Math.exp(-(((tr - c) / 0.05) ** 2))));

export function drawERP(g, tr, rec = 1) {
  const { w, h } = WIN, st = stateAt(tr), R = mulberry(7);
  const [cx, cy, cw, ch] = E.windowBox(g, 0, 0, w, h, { title: TEXT.app, app: 6 });
  if (rec > 0) { g.save(); g.globalAlpha = rec; g.fillStyle = PAL.accent; g.beginPath(); g.arc(w - 74, 20, 5, 0, TAU); g.fill(); mono(g, 'REC', w - 62, 21, 13, PAL.dim); g.restore(); }
  // sidebar
  g.fillStyle = `rgba(${PAL.ink},.03)`; g.fillRect(cx, cy, 220, ch); g.fillStyle = PAL.line; g.fillRect(cx + 220, cy, 1, ch);
  for (let i = 0; i < 9; i++) {
    const y = 70 + i * 50, on = i === st.side;
    if (on) { g.fillStyle = `rgba(${PAL.ink},.08)`; rr(g, 12, y, 196, 34, 8); g.fill(); g.fillStyle = PAL.accent; rr(g, 12, y + 8, 3, 18, 2); g.fill(); }
    bar(g, 28, y + 11, 14, 12, `rgba(${PAL.ink},${on ? .5 : .18})`); bar(g, 54, y + 12, 70 + R() * 70, 10, `rgba(${PAL.ink},${on ? .45 : .14})`);
  }
  // toolbar + action button
  bar(g, 244, 70, 180, 14, `rgba(${PAL.ink},.35)`);
  const bp = Math.exp(-(((tr - CLICKS[2]) / 0.06) ** 2));
  E.panel(g, 880, 58 + bp * 2, 190, 40, { r: 10, fill: PAL.surf3, shadow: 0.4 });
  g.font = font(15, 600); g.fillStyle = PAL.text; g.textAlign = 'center'; g.textBaseline = 'middle'; g.fillText(TEXT.button, 975, 79 + bp * 2); g.textAlign = 'left';
  // table
  g.fillStyle = PAL.line; g.fillRect(240, 140, w - 260, 1);
  for (let c = 0; c < 4; c++) bar(g, 260 + c * 200, 122, 60 + c * 8, 8, `rgba(${PAL.ink},.22)`);
  for (let i = 0; i < 8; i++) {
    const y = 160 + i * 52, on = i === st.row;
    if (on) { g.fillStyle = `rgba(${PAL.ink},.07)`; rr(g, 244, y + 4, w - 268, 44, 8); g.fill(); }
    for (let c = 0; c < 4; c++) bar(g, 260 + c * 200, y + 21, (c === 3 ? 70 : 90 + hash(i * 4 + c) * 80), 10, `rgba(${PAL.ink},${on ? .4 : .13})`);
    g.fillStyle = PAL.line; g.fillRect(244, y + 52, w - 268, 1);
  }
  // confirmation modal
  if (st.modal > 0) {
    const m = back(st.modal, 1.3), mw = 440 * (0.9 + 0.1 * m), mh = 230 * (0.9 + 0.1 * m), mx = 550 - mw / 2, my = 300 - mh / 2;
    g.save(); g.globalAlpha = clamp(st.modal * 1.5);
    g.fillStyle = `rgba(0,0,0,${PAL.shadow * 0.45})`; g.fillRect(cx, cy, cw, ch);
    E.panel(g, mx, my, mw, mh, { r: 14, fill: PAL.surf2 });
    bar(g, mx + 30, my + 34, 150, 14, `rgba(${PAL.ink},.4)`);
    for (let k = 0; k < 2; k++) { g.strokeStyle = PAL.line; rr(g, mx + 30, my + 68 + k * 52, mw - 60, 38, 8); g.stroke(); bar(g, mx + 46, my + 82 + k * 52, 120 + k * 60, 10); }
    const vp = Math.exp(-(((tr - CLICKS[3]) / 0.06) ** 2)), ok = st.done;
    g.fillStyle = ok ? PAL.accent : PAL.surf3; rr(g, 600, 362 + vp * 2, 140, 40, 10); g.fill();
    g.font = font(15, 600); g.fillStyle = ok ? '#fff' : PAL.text; g.textAlign = 'center'; g.textBaseline = 'middle'; g.fillText(TEXT.confirm, 670, 383 + vp * 2); g.textAlign = 'left';
    g.restore();
  }
}

// ───────── chapter label, progress rail, camera ─────────
function chrome(g, t) {
  const c = chapterAt(t), k = c ? seg(t, CH[c], CH[c] + 0.25) : 1;
  g.save(); g.beginPath(); g.rect(80, 60, 1000, 56); g.clip();
  const y = 88 + (1 - eo(k)) * 40;
  mono(g, `0${c + 1}`, 96, y, 18, PAL.accent);
  g.fillStyle = PAL.line; g.fillRect(140, y, 28, 1);
  mono(g, TEXT.chapters[c], 182, y, 18, PAL.dim);
  g.restore();
  // 1 px rail with five stops, right edge
  const x = 1840, y0 = 380, gap = 80;
  g.fillStyle = PAL.line; g.fillRect(x, y0, 1, gap * 4);
  g.fillStyle = PAL.accent; g.fillRect(x, y0, 1, gap * 4 * clamp(t / CH[4]));
  for (let i = 0; i < 5; i++) {
    const on = i === c, past = i < c;
    g.fillStyle = on ? PAL.accent : past ? PAL.dim : PAL.bg0; g.strokeStyle = on ? PAL.accent : PAL.faint; g.lineWidth = 1;
    g.beginPath(); g.arc(x + 0.5, y0 + i * gap, on ? 6 : 4, 0, TAU); g.fill(); if (!on && !past) g.stroke();
  }
}
const camTrack = track([[0, [960, 540, 1]], [1.0, [960, 540, 1]], [1.6, [1240, 640, 1.18]], [2.0, [1240, 640, 1.18]], [2.5, [960, 540, 1]], [4.6, [960, 540, 1]], [5.0, [960, 530, 1]], [6.6, [960, 530, 1]]]);
function camAt(t) {
  const oy = MODE.portrait ? 130 : 0;                                 // portrait: the markers sit under the window, centre on both
  if (t < 6.6) { const [x, y, z] = camTrack(t); return E.camera({ x, y: y + oy * seg(t, 2.0, 2.4), zoom: z }); }
  const p = back(seg(t, 6.6, 7.1), 1.3), q = eio(seg(t, 8.4, 9.0));       // whip pull-out, then a slow continued pull
  return E.camera({ x: lerp(960, 1470, p), y: lerp(530 + oy, 800, p), zoom: lerp(1, 0.52, p) * lerp(1, 0.86, q) });
}

// ───────── 01 · you ask ─────────
const BAR = { x: 470, y: 500, w: 980, h: 150 };
function drawChip(g) {
  const bw = 820, bh = 56, bx = 960 - bw / 2, by = 150, s = TEXT.prompt;
  E.panel(g, bx, by, bw, bh, { r: 28, fill: PAL.surf, shadow: 0.5 });
  g.save(); g.beginPath(); g.rect(bx + 20, by, bw - 40, bh); g.clip();
  g.font = font(20, 500); g.textBaseline = 'middle'; g.fillStyle = PAL.dim;
  g.fillText(s.length > 62 ? s.slice(0, 60) + '…' : s, bx + 56, by + bh / 2);
  g.fillStyle = PAL.accent; rr(g, bx + 26, by + bh / 2 - 7, 14, 14, 3); g.fill();         // the DemoBox orange square
  g.restore();
}
function sceneAsk(g, t) {
  if (MODE.html) {
    const a = seg(t, 1.9, 2.2); if (a <= 0) return;
    g.save(); g.globalAlpha = eo(a); g.translate(0, (1 - back(a, 1.3)) * 40); drawChip(g); g.restore();
    return;
  }
  const send = seg(t, 1.75, 2.25), gone = eio(send);
  // title: retracts line by line once the prompt is sent
  for (let i = 0; i < 2; i++) {
    const r = eio(seg(t, 1.7 + i * 0.12, 2.0 + i * 0.12));
    if (r >= 1) continue;
    g.save(); g.beginPath(); g.rect(0, 238 + i * 90, W, 106); g.clip();
    g.font = serif(84, !!i); g.fillStyle = i ? PAL.cream : PAL.text; g.textAlign = 'center'; g.textBaseline = 'alphabetic';
    if (g.letterSpacing !== undefined) g.letterSpacing = '-1.2px';
    g.fillText(TEXT.title[i], 960, 320 + i * 90 - r * 130); g.restore();
  }
  // prompt bar → collapses into the request chip that the rest of the story hangs from
  const bw = lerp(BAR.w, 820, gone), bh = lerp(BAR.h, 56, gone), bx = 960 - bw / 2, by = lerp(BAR.y, 150, gone);
  E.panel(g, bx, by, bw, bh, { r: lerp(22, 28, gone), fill: PAL.surf, shadow: 1 - gone * 0.5 });
  brackets(g, bx, by, bw, bh, { a: 1 - gone });
  const s = TEXT.prompt, n = Math.round(s.length * eo(seg(t, 0.15, 1.35)));
  g.save(); g.beginPath(); g.rect(bx + 20, by, bw - 100, bh); g.clip();
  if (gone < 0.5) {
    g.font = font(26, 400); g.textBaseline = 'top'; g.globalAlpha = 1 - gone * 2;
    const lines = wrap(g, s, BAR.w - 140);
    let i0 = 0; lines.forEach((ln, li) => {
      const lit = clamp(n - i0, 0, ln.length);
      g.fillStyle = PAL.faint; g.fillText(ln, bx + 28, by + 26 + li * 38);
      g.fillStyle = PAL.text; g.fillText(ln.slice(0, lit), bx + 28, by + 26 + li * 38);
      if (lit > 0 && lit < ln.length) E.caret(g, bx + 30 + g.measureText(ln.slice(0, lit)).width, by + 40 + li * 38, 30, { glow: 0.4 });
      i0 += ln.length;
    });
  } else {
    g.font = font(20, 500); g.textBaseline = 'middle'; g.fillStyle = PAL.dim; g.globalAlpha = (gone - 0.5) * 2;
    const short = s.length > 62 ? s.slice(0, 60) + '…' : s; g.fillText(short, bx + 56, by + bh / 2);
    g.fillStyle = PAL.accent; rr(g, bx + 26, by + bh / 2 - 7, 14, 14, 3); g.fill();      // the DemoBox orange square
  }
  g.restore();
  // send button: pressed on the beat
  const press = Math.exp(-(((t - 1.62) / 0.07) ** 2)), bs = 52 * (1 - 0.12 * press) * (1 - gone);
  if (bs > 2) {
    const sx = bx + bw - 44, sy = by + bh - 44;
    E.glow(g, sx, sy, 80, PAL.accent, 0.25 * press);
    g.fillStyle = PAL.accent; g.beginPath(); g.arc(sx, sy, bs / 2, 0, TAU); g.fill();
    g.strokeStyle = '#fff'; g.lineWidth = 3; g.lineCap = 'round'; g.beginPath(); g.moveTo(sx, sy + bs * 0.2); g.lineTo(sx, sy - bs * 0.2); g.moveTo(sx - bs * 0.17, sy - bs * 0.04); g.lineTo(sx, sy - bs * 0.2); g.lineTo(sx + bs * 0.17, sy - bs * 0.04); g.stroke();
  }
  if (t < 0.6) { g.save(); g.globalAlpha = 1 - seg(t, 0.1, 0.6); mono(g, TEXT.scroll, 960, 960, 15, PAL.mute, 'center'); g.fillStyle = PAL.faint; g.fillRect(960, 980, 1, 36); g.restore(); }
}
function wrap(g, s, maxW) {
  const out = []; let cur = '';
  for (const w of s.split(' ')) { const nx = cur ? cur + ' ' + w : w; if (g.measureText(nx).width > maxW && cur) { out.push(cur + ' '); cur = w; } else cur = nx; }
  out.push(cur); return out;
}

// ───────── 02 · the agent works / 03 · it records and explains ─────────
const VID = { x: 480, y: 230, w: 960, h: 540 };
const TL = { x: 480, y: 830, w: 960 }, CHAP = [0.03, 0.29, 0.54, 0.79];
function sceneWork(g, t) {
  const fold = eio(seg(t, 4.6, 5.0));                                  // window folds into the video frame
  const x = lerp(WIN.x, VID.x, fold), y = lerp(WIN.y, VID.y, fold), sx = lerp(1, VID.w / WIN.w, fold), sy = lerp(1, VID.h / WIN.h, fold);
  const playing = t >= 5.0, p = eio(seg(t, 5.0, 6.4));
  const tr = playing ? lerp(2.3, 4.6, p) : Math.min(t, 4.6);           // the video replays the same session
  const [src, sg] = erpBuf(); drawERP(sg, tr, 1 - fold);
  const cur = curTrack(tr);
  if (tr > 2.3) { pointer(sg, cur[0], cur[1], 1, pressAt(tr)); CLICKS.forEach(c => ripple(sg, cur[0], cur[1], tr, c)); }
  const out = t >= 6.6 ? 1 : 0;
  g.save(); g.globalAlpha = 1 - eio(seg(t, 8.4, 8.85));
  if (t < 2.75) E.lightReveal(g, src, x, y, WIN.w * sx, WIN.h * sy, seg(t, 2.15, 2.75), { base: 0.06, soft: 300 });
  else g.drawImage(src, x, y, WIN.w * sx, WIN.h * sy);
  g.restore();
  brackets(g, x, y, WIN.w * sx, WIN.h * sy, { a: 1 - out });
  if (fold > 0) {                                                         // the frame becomes a player
    const sub = CHAP.reduce((a, c, i) => (p >= c ? i : a), 0);
    if (playing && t < 6.6) {
      const fs = MODE.portrait ? 38 : 24, ph = fs * 1.9;
      g.save(); g.font = font(fs, 500); const tw = g.measureText(TEXT.subs[sub]).width + fs * 2.9, ty = VID.y + VID.h - ph - 24;
      g.fillStyle = PAL.toast; rr(g, 960 - tw / 2, ty, tw, ph, ph / 2); g.fill(); g.strokeStyle = PAL.line; rr(g, 960 - tw / 2 + .5, ty + .5, tw - 1, ph - 1, ph / 2); g.stroke();
      g.fillStyle = PAL.accent; g.beginPath(); g.arc(960 - tw / 2 + fs, ty + ph / 2, fs * 0.2, 0, TAU); g.fill();
      g.fillStyle = PAL.text; g.textBaseline = 'middle'; g.fillText(TEXT.subs[sub], 960 - tw / 2 + fs * 1.8, ty + ph / 2 + 1); g.restore();
    }
  }
  // step markers: drop on the rail at each click, then slide onto the timeline as chapters
  const put = eio(seg(t, 6.6, 6.9));
  for (let k = 0; k < 4; k++) {
    const a = pop(t, CLICKS[k] + 0.02); if (a <= 0) continue;
    const rx = MODE.portrait ? WIN.x + 40 + k * 270 : WIN.x + WIN.w + 70, ry = (MODE.portrait ? WIN.y + WIN.h + 90 : WIN.y + 100 + k * 110) - (1 - a) * 30;
    const m = eio(seg(t, 4.65 + k * 0.06, 5.05 + k * 0.06));
    const mx = lerp(rx, TL.x + CHAP[k] * TL.w, m), my = lerp(ry, TL.y, m) + put * 40;
    g.save(); g.globalAlpha = clamp(a * 2) * (1 - put);
    const lit = !playing || p >= CHAP[k];
    g.fillStyle = PAL.bg0; g.strokeStyle = lit ? PAL.accent : PAL.faint; g.lineWidth = 1.5;
    g.beginPath(); g.arc(mx, my, 17, 0, TAU); g.fill(); g.stroke();
    g.font = font(15, 600, 'mono'); g.fillStyle = lit ? PAL.accent : PAL.mute; g.textAlign = 'center'; g.textBaseline = 'middle'; g.fillText(String(k + 1), mx, my + 1); g.textAlign = 'left';
    if (m < 0.5) { g.globalAlpha *= 1 - m * 2; mono(g, `${TEXT.step} 0${k + 1}`, mx + 32, my - 8, 13, PAL.dim); bar(g, mx + 32, my + 8, 90 + k * 14, 8); }
    g.restore();
  }
  // timeline + voice waveform under the player
  if (fold > 0 && put < 1) {
    g.save(); g.globalAlpha = fold * (1 - put);
    const w = TL.w * eo(seg(t, 4.8, 5.2));
    g.fillStyle = PAL.line; g.fillRect(TL.x, TL.y, w, 1);
    g.fillStyle = PAL.accent; g.fillRect(TL.x, TL.y, TL.w * p, 2);
    for (let i = 0; i < 96; i++) {
      const u = i / 96; if (u * TL.w > w) break;
      const amp = (0.25 + 0.75 * hash(i * 3.7)) * (0.5 + 0.5 * Math.sin(i * 0.45)) ** 2 * 26 + 3;
      g.fillStyle = u <= p ? PAL.accent : `rgba(${PAL.ink},.16)`; rr(g, TL.x + u * TL.w, TL.y + 44 - amp / 2, 5, amp, 2.5); g.fill();
    }
    g.fillStyle = PAL.text; g.beginPath(); g.arc(TL.x + TL.w * p, TL.y, 7, 0, TAU); g.fill();
    g.restore();
  }
}

// ───────── 04 · you get: four productions snap into a grid ─────────
const SLOTS = [[480, 230], [1500, 230], [480, 830], [1500, 830]];
function tile(g, k, x, y, w, h, a) {
  g.save(); g.globalAlpha *= a; g.translate(x, y); g.scale(w / 960, h / 540);
  if (k > 0) E.panel(g, 0, 0, 960, 540, { r: 18, fill: PAL.surf });
  const R = mulberry(k * 31);
  if (k === 1) {                                         // guide PDF: numbered steps with thumbnails
    E.panel(g, 300, 40, 360, 480, { r: 6, fill: PAL.surf2, shadow: 0.6 });
    bar(g, 336, 82, 210, 16, `rgba(${PAL.ink},.5)`);
    for (let i = 0; i < 3; i++) {
      const yy = 130 + i * 122; g.fillStyle = PAL.surf3; rr(g, 336, yy, 120, 90, 6); g.fill();
      mono(g, `0${i + 1}`, 478, yy + 16, 14, PAL.accent); bar(g, 478, yy + 38, 140, 9, `rgba(${PAL.ink},.3)`); bar(g, 478, yy + 58, 110, 9);
    }
  } else if (k === 2) {                                  // course with quiz
    for (let i = 0; i < 5; i++) {
      const yy = 110 + i * 70, done = i < 3;
      g.strokeStyle = done ? PAL.text : PAL.faint; g.fillStyle = done ? PAL.text : 'transparent'; g.lineWidth = 2;
      g.beginPath(); g.arc(90, yy, 13, 0, TAU); done ? g.fill() : g.stroke();
      if (done) { g.strokeStyle = PAL.surf; g.beginPath(); g.moveTo(84, yy); g.lineTo(89, yy + 5); g.lineTo(97, yy - 5); g.stroke(); }
      bar(g, 122, yy - 5, 160 + R() * 100, 10, `rgba(${PAL.ink},${done ? .3 : .14})`);
    }
    E.panel(g, 470, 80, 430, 380, { r: 14, fill: PAL.surf2, shadow: 0.5 });
    bar(g, 506, 124, 300, 14, `rgba(${PAL.ink},.45)`); bar(g, 506, 152, 220, 10);
    for (let i = 0; i < 3; i++) {
      const yy = 200 + i * 76, on = i === 1;
      g.strokeStyle = on ? PAL.accent : PAL.line; g.lineWidth = on ? 2 : 1; rr(g, 506, yy, 358, 56, 10); g.stroke();
      g.strokeStyle = on ? PAL.accent : PAL.faint; g.beginPath(); g.arc(536, yy + 28, 9, 0, TAU); g.stroke();
      if (on) { g.fillStyle = PAL.accent; g.beginPath(); g.arc(536, yy + 28, 5, 0, TAU); g.fill(); }
      bar(g, 560, yy + 23, 140 + i * 30, 10);
    }
  } else if (k === 3) {                                  // animated capsule: a few shapes, a play head
    g.fillStyle = PAL.surf2; rr(g, 60, 60, 840, 380, 12); g.fill();
    g.fillStyle = PAL.surf3; g.beginPath(); g.arc(330, 250, 110, 0, TAU); g.fill();
    rr(g, 470, 170, 240, 160, 16); g.fill();
    g.beginPath(); g.moveTo(760, 330); g.lineTo(840, 190); g.lineTo(880, 330); g.closePath(); g.fill();
    g.fillStyle = PAL.text; g.beginPath(); g.moveTo(450, 380); g.lineTo(450, 420); g.lineTo(484, 400); g.closePath(); g.globalAlpha *= 0.85; g.fill(); g.globalAlpha /= 0.85;
    g.fillStyle = PAL.line; g.fillRect(60, 480, 840, 2); g.fillStyle = PAL.accent; g.fillRect(60, 480, 840 * 0.38, 2);
  }
  // label chip
  g.font = font(22, 500, 'mono'); const lw = g.measureText(TEXT.products[k].toUpperCase()).width + 44;
  g.fillStyle = PAL.toast; rr(g, 24, 24, lw, 44, 10); g.fill(); g.strokeStyle = PAL.line; g.lineWidth = 1; rr(g, 24.5, 24.5, lw - 1, 43, 10); g.stroke();
  mono(g, TEXT.products[k], 44, 47, 20, PAL.text);
  g.restore();
}
function sceneGet(g, t) {
  const fold = 1 - eio(seg(t, 8.4, 8.85));
  tile(g, 0, VID.x, VID.y, VID.w, VID.h, seg(t, 6.85, 7.05) * fold);          // the player gets its label
  for (let k = 1; k < 4; k++) {
    const p = seg(t, 6.75 + k * 0.2, 7.05 + k * 0.2); if (p <= 0) continue;   // each card lands on its word (voice/script.json)
    const f = E.flyPose({ x: VID.x + 480, y: VID.y + 270, s: 0.4 }, { x: SLOTS[k][0] + 480, y: SLOTS[k][1] + 270, s: 1 }, p, { over: 1.3 });
    tile(g, k, f.x - 480 * f.s, f.y - 270 * f.s, 960 * f.s, 540 * f.s, clamp(p * 4) * fold);
  }
  if (t < 8.4) brackets(g, 480, 230, 1980, 1140, { a: seg(t, 7.7, 7.9), off: 30, len: 50, color: PAL.faint });
}

// ───────── 05 · your teams learn ─────────
const LAND = { card: { x: 230, y: 300, w: 600, h: 520 }, rows: [950, 310], cert: [1540, 812] };
const PORT = { card: { x: 660, y: -70, w: 600, h: 520 }, rows: [580, 530], cert: [960, 1060] };
let CARD = LAND.card;
const PEOPLE = [['AK', 1], ['MS', 1], ['FD', 0.82], ['YB', 0.64]];
function sceneLearn(g, t) {
  const L = MODE.portrait ? PORT : LAND; CARD = L.card;
  const c = eio(seg(t, 8.5, 8.95));
  const [erp, eg] = erpBuf(); drawERP(eg, 4.6, 0);
  // the whole grid collapses into one course card
  g.save(); g.globalAlpha = c;
  E.panel(g, CARD.x, CARD.y, CARD.w, CARD.h, { r: 18, fill: PAL.surf });
  for (let k = 0; k < 4; k++) {
    const tw = (CARD.w - 60) / 2, th = tw * 0.5625;
    const x = CARD.x + 20 + (k % 2) * (tw + 20), y = CARD.y + 20 + Math.floor(k / 2) * (th + 14);
    g.save(); g.beginPath(); rr(g, x, y, tw, th, 8); g.clip();
    if (k === 0) g.drawImage(erp, x, y, tw, th); else tile(g, k, x, y, tw, th, 1);
    g.restore();
  }
  const ty = CARD.y + 20 + 2 * ((CARD.w - 60) / 2 * 0.5625 + 14) + 30;
  g.font = serif(36); g.fillStyle = PAL.text; g.textBaseline = 'alphabetic'; g.fillText(TEXT.course, CARD.x + 28, ty + 24);
  mono(g, TEXT.meta, CARD.x + 28, ty + 66, 15, PAL.mute);
  g.restore();
  brackets(g, CARD.x, CARD.y, CARD.w, CARD.h, { a: c });
  // learners: rows slide in, progress fills
  PEOPLE.forEach(([ini, goal], i) => {
    const a = pop(t, 8.7 + i * 0.08); if (a <= 0) return;
    const x = L.rows[0] + (1 - a) * 60, y = L.rows[1] + i * 96;
    g.save(); g.globalAlpha = clamp(a * 2);
    E.panel(g, x, y, 760, 76, { r: 14, fill: PAL.surf, shadow: 0.4, cheap: true });
    g.fillStyle = PAL.surf3; g.beginPath(); g.arc(x + 44, y + 38, 22, 0, TAU); g.fill();
    g.font = font(15, 600); g.fillStyle = PAL.dim; g.textAlign = 'center'; g.textBaseline = 'middle'; g.fillText(ini, x + 44, y + 39); g.textAlign = 'left';
    bar(g, x + 86, y + 24, 140 + hash(i) * 60, 10, `rgba(${PAL.ink},.3)`);
    const f = goal * eo(seg(t, 8.95 + i * 0.07, 9.55 + i * 0.07)), bw = 420;
    g.fillStyle = `rgba(${PAL.ink},.08)`; rr(g, x + 86, y + 46, bw, 6, 3); g.fill();
    g.fillStyle = f >= 0.999 ? PAL.text : PAL.dim; rr(g, x + 86, y + 46, bw * f, 6, 3); g.fill();
    mono(g, `${Math.round(f * 100)} %`, x + 530, y + 49, 14, PAL.mute);
    if (f >= 0.999) { g.strokeStyle = PAL.text; g.lineWidth = 2; g.beginPath(); g.arc(x + 718, y + 38, 13, 0, TAU); g.stroke(); g.beginPath(); g.moveTo(x + 712, y + 38); g.lineTo(x + 717, y + 43); g.lineTo(x + 725, y + 33); g.stroke(); }
    g.restore();
  });
  // one certificate lights up in the accent
  const ca = pop(t, 9.35, 0.3);
  if (ca > 0) {
    const w = 340 * (0.85 + 0.15 * ca), h = 200 * (0.85 + 0.15 * ca), x = L.cert[0] - w / 2, y = L.cert[1] - h / 2;
    g.save(); g.globalAlpha = clamp(ca * 2);
    E.glow(g, x + w / 2, y + h / 2, 260, PAL.accent, 0.16);
    E.panel(g, x, y, w, h, { r: 16, fill: PAL.surf2, stroke: PAL.accent });
    g.font = serif(38, true); g.fillStyle = PAL.text; g.textBaseline = 'alphabetic'; g.fillText(TEXT.certificate, x + 30, y + 64);
    bar(g, x + 30, y + 96, 170, 10, `rgba(${PAL.ink},.3)`); bar(g, x + 30, y + 118, 120, 10);
    E.litShape(g, E.sparklePath(x + w - 62, y + h - 58, 30, 0.22), { accent: true, glowR: 20, bbox: [x + w - 92, y + h - 88, 60, 60] });
    g.restore();
  }
  // the line that closes the hero (HTML in the landing)
  for (let i = 0; i < 2 && !MODE.html; i++) {
    const a = eo(seg(t, 9.45 + i * 0.15, 9.8 + i * 0.15)); if (a <= 0) continue;
    g.save(); g.beginPath(); g.rect(0, 150, W, 110); g.clip();
    g.fillStyle = i ? PAL.cream : PAL.text; g.textBaseline = 'alphabetic';
    const s0 = TEXT.end[0] + ' ', w0 = (g.font = serif(62), g.measureText(s0).width), w1 = (g.font = serif(62, true), g.measureText(TEXT.end[1]).width);
    g.font = serif(62, !!i);
    g.fillText(TEXT.end[i], 960 - (w0 + w1) / 2 + (i ? w0 : 0), 225 + (1 - a) * 70);
    g.restore();
  }
}

export function render(g, t) {
  const raw = t;
  t = clamp(t, 0, DUR);
  E.reset(g);
  E.bg(g, { cool: 0.6 });
  const cam = camAt(t);
  const gs = cam.apply(g, 0); E.reset(g);
  const o = cam.proj(0, 0); E.grid(g, { ox: o.x, oy: o.y, scale: gs, alpha: 0.9 });
  cam.apply(g, 0);
  if (t < 2.3) sceneAsk(g, t);
  else if (t < 8.85) { sceneAskChip(g, t); sceneWork(g, t); if (t >= 6.6) sceneGet(g, t); }
  E.reset(g);
  E.reset(g, (E.W - 1920) / 2, (E.H - 1080) / 2);
  if (t >= 8.5) sceneLearn(g, t);
  if (raw < 0.05) sceneIntro(g, raw);
  E.reset(g);
  E.vignette(g);
  if (!MODE.html) chrome(g, t);
}
// after sending, the request stays on screen as a chip above the work, until the pull-out
function sceneAskChip(g, t) {
  const a = 1 - eio(seg(t, 6.6, 6.8)); if (a <= 0) return;
  g.save(); g.globalAlpha = a; sceneAsk(g, 2.3); g.restore();
}

// ───────── 00 · the opening: a team, a new software, weeks of work (before the title and the request) ─────────
// Stick figures after Lemo-Opuscar's Stick-figure Explainer grammar: a round head, one continuous hose per limb, no face,
// one accent (the manager who will do it all); the decor is line art. Each action lands on its word (voice/script.json):
// « équipes » -1.85 · « logiciel » -1.55 · « semaines » -1.2 · « filmer » -0.85 · « monter » -0.6 · « rédiger » -0.35.
const GROUND = 850, FIG = 300;
const SCR = { x: 700, y: 300, w: 520, h: 330 };                      // the new software, on a stand
const TEAM = [1330, 1440, 1550, 1660];
const CAL = { x: 1420, y: 110, w: 220, h: 176 };
const DOC = { x: 120, y: 330, w: 200, h: 250 };
const FLIPS = [-1.2, -1.12, -0.85, -0.6, -0.35];                     // « semaines »: 1 → 3; then a week per task
const curve = (g, a, c, b) => { g.moveTo(a[0], a[1]); g.quadraticCurveTo(c[0], c[1], b[0], b[1]); };
function person(g, x, o = {}) {
  const { accent = false, dir = 1, slump = 0, hands = null, a = 1, rise = 1, h = FIG } = o;
  if (a <= 0 || rise <= 0) return;
  const y = GROUND, lw = 8 * Math.sqrt(h / 380);
  g.save(); g.globalAlpha *= a; g.translate(x, y); g.scale(1, rise); g.translate(-x, -y);
  const hip = [x, y - 0.47 * h], neck = [x + dir * 0.06 * h * slump, y - (0.82 - 0.05 * slump) * h];
  const head = [neck[0] + dir * 0.05 * h * slump, neck[1] - (0.09 - 0.02 * slump) * h], sh = [neck[0], neck[1] + 0.04 * h];
  const hd = hands || [[x - 0.11 * h, y - 0.42 * h], [x + 0.11 * h, y - 0.42 * h]];
  g.strokeStyle = PAL.text; g.lineWidth = lw; g.lineCap = 'round'; g.lineJoin = 'round'; g.beginPath();
  curve(g, hip, [hip[0] + dir * 0.08 * h * slump, (hip[1] + neck[1]) / 2], neck);
  for (const sx of [-1, 1]) curve(g, hip, [x + sx * 0.04 * h, y - 0.24 * h], [x + sx * 0.09 * h, y]);
  for (const hand of hd) curve(g, sh, [(sh[0] + hand[0]) / 2 + (hand[0] - sh[0]) * 0.1, Math.max(sh[1], hand[1]) + 0.07 * h], hand);
  g.stroke();
  g.beginPath(); g.arc(head[0], head[1], 0.085 * h, 0, TAU);
  g.fillStyle = accent ? PAL.accent : PAL.bg0; g.fill(); if (!accent) g.stroke();
  g.restore();
}
function screenApp(g, t, a) {                                         // the new software, then the editing timeline
  const { x, y, w, h } = SCR;
  g.strokeStyle = PAL.dim; g.lineWidth = 3; g.lineCap = 'round';
  g.beginPath(); g.moveTo(x + w / 2, y + h); g.lineTo(x + w / 2, GROUND); g.moveTo(x + w / 2 - 70, GROUND); g.lineTo(x + w / 2 + 70, GROUND); g.stroke();
  const on = eo(seg(t, -1.6, -1.48));
  if (on <= 0) { E.panel(g, x, y, w, h, { r: 14, fill: PAL.surf2, shadow: 0.4 }); return; }
  const [cx, cy, cw, ch] = E.windowBox(g, x, y, w, h, { title: TEXT.newApp, app: 6, alpha: a });
  const edit = eio(seg(t, -0.64, -0.52));
  g.save(); g.globalAlpha *= on * (1 - edit);                         // menus nobody knows yet
  g.fillStyle = `rgba(${PAL.ink},.05)`; g.fillRect(cx, cy, 120, ch);
  for (let i = 0; i < 6; i++) bar(g, cx + 18, cy + 22 + i * 36, 70 - (i % 3) * 14, 9);
  for (let i = 0; i < 5; i++) { bar(g, cx + 150, cy + 26 + i * 46, cw - 190, 12, `rgba(${PAL.ink},.08)`); bar(g, cx + 150, cy + 26 + i * 46, (cw - 190) * (0.3 + 0.13 * ((i * 7) % 5)), 12); }
  g.restore();
  if (edit > 0) {                                                     // « monter »: tracks, clips, a playhead
    g.save(); g.globalAlpha *= edit;
    const R = mulberry(5);
    for (let r = 0; r < 3; r++) {
      let px = cx + 20; const ry = cy + 40 + r * 70;
      while (px < cx + cw - 40) { const cwid = 40 + R() * 90; g.fillStyle = r === 1 ? rgba(PAL.accent, 0.35) : `rgba(${PAL.ink},.14)`; rr(g, px, ry, Math.min(cwid, cx + cw - 20 - px), 44, 6); g.fill(); px += cwid + 8; }
    }
    const ph = cx + 20 + (cw - 40) * clamp((t + 0.6) / 0.6);
    g.fillStyle = PAL.accent; g.fillRect(ph, cy + 24, 2, 220);
    mono(g, TEXT.pain[1], cx + 20, cy + ch - 18, 15, PAL.accent);
    g.restore();
  }
}
function calendar(g, t) {
  const { x, y, w, h } = CAL, n = FLIPS.filter(f => t >= f).length, last = FLIPS[n - 1], turn = n ? seg(t, last, last + 0.06) : 1;
  E.panel(g, x, y, w, h, { r: 12, fill: PAL.surf, shadow: 0.5 });
  const page = (k, lift = 0) => {
    g.save(); g.beginPath(); g.rect(x, y, w, h); g.clip();
    g.translate(0, -lift * h * 0.6); g.globalAlpha *= 1 - lift;
    g.fillStyle = PAL.surf; g.fillRect(x + 1, y + 1, w - 2, h - 2);
    g.fillStyle = PAL.accent; g.fillRect(x, y, w, 36);
    mono(g, TEXT.week, x + w / 2, y + 19, 15, '#fff', 'center');
    g.font = serif(84); g.fillStyle = PAL.text; g.textAlign = 'center'; g.textBaseline = 'alphabetic'; g.fillText(String(k), x + w / 2, y + h - 34); g.textAlign = 'left';
    g.restore();
  };
  page(n + 1);
  if (turn < 1) page(n, eo(turn));                                    // the old week tears off
  g.strokeStyle = PAL.dim; g.lineWidth = 3; for (const k of [0.3, 0.7]) { g.beginPath(); g.moveTo(x + w * k, y - 12); g.lineTo(x + w * k, y + 8); g.stroke(); }
}
function camera(g, t) {                                               // « filmer »: a camera on its tripod, recording
  const a = back(seg(t, -0.9, -0.78), 1.3) * (1 - eio(seg(t, -0.66, -0.56))); if (a <= 0) return;
  const cx = 600, top = 620;
  g.save(); g.globalAlpha *= clamp(a); g.translate(cx, GROUND); g.scale(1, clamp(a, 0, 1.1)); g.translate(-cx, -GROUND);
  g.strokeStyle = PAL.text; g.lineWidth = 4; g.lineCap = 'round'; g.beginPath();
  g.moveTo(cx, top + 40); g.lineTo(cx - 45, GROUND); g.moveTo(cx, top + 40); g.lineTo(cx + 45, GROUND); g.moveTo(cx, top + 40); g.lineTo(cx, GROUND); g.stroke();
  g.fillStyle = PAL.text; rr(g, cx - 46, top - 14, 92, 54, 8); g.fill(); rr(g, cx + 46, top - 2, 26, 30, 4); g.fill();
  if (Math.floor((t + 2) * 14) % 2 === 0) { g.fillStyle = PAL.accent; g.beginPath(); g.arc(cx - 28, top + 4, 6, 0, TAU); g.fill(); }
  mono(g, TEXT.pain[0], cx, GROUND + 40, 15, PAL.accent, 'center');
  g.restore();
}
function documentSheet(g, t) {                                        // « rédiger »: a guide writes itself, line by line
  const a = eo(seg(t, -0.4, -0.3)); if (a <= 0) return;
  const { x, y, w, h } = DOC;
  g.save(); g.globalAlpha *= a; g.translate(0, (1 - a) * 20);
  E.panel(g, x, y, w, h, { r: 8, fill: PAL.surf, shadow: 0.6 });
  g.fillStyle = PAL.text; g.fillRect(x + 22, y + 26, 90, 8);
  for (let i = 0; i < 8; i++) bar(g, x + 22, y + 56 + i * 22, (w - 44) * (i % 4 === 3 ? 0.6 : 1) * clamp((t + 0.36 - i * 0.03) / 0.05), 7);
  mono(g, TEXT.pain[2], x + w / 2, y + h + 34, 15, PAL.accent, 'center');
  g.restore();
}
// the welcome (before the story): what a tutorial gives floats around the title (HTML): video, guide, quiz, subtitles
const TEASE = [[90, 200, -3], [1560, 180, 4], [140, 660, 3], [1520, 680, -4]];
function teaser(g, t) {
  const a = 1 - eio(seg(t, START + 0.02, START + 0.22)); if (a <= 0 || MODE.portrait) return; // portrait: no margin beside the title
  E.glow(g, 960, 520, 640, PAL.accent, 0.10 * a);
  TEASE.forEach(([x, y, rot], k) => {
    const w = 270, h = 170, cx = x + w / 2, cy = y + h / 2;
    g.save(); g.globalAlpha = a; g.translate(cx, cy - (1 - a) * 30); g.rotate(rot * Math.PI / 180); g.translate(-cx, -cy);
    E.panel(g, x, y, w, h, { r: 18, fill: PAL.surf, shadow: 0.8 });
    brackets(g, x, y, w, h, { off: 10, len: 14, color: PAL.faint });
    const gx = x + 28, gy = y + 30;
    if (k === 0) { g.fillStyle = PAL.accent; g.beginPath(); g.arc(gx + 24, gy + 24, 24, 0, TAU); g.fill(); g.fillStyle = '#fff'; g.beginPath(); g.moveTo(gx + 17, gy + 13); g.lineTo(gx + 35, gy + 24); g.lineTo(gx + 17, gy + 35); g.fill(); }
    if (k === 1) { E.panel(g, gx, gy - 4, 40, 54, { r: 5, fill: PAL.surf2, shadow: 0 }); for (let i = 0; i < 4; i++) bar(g, gx + 7, gy + 6 + i * 10, i === 0 ? 18 : 26, 4, i === 0 ? PAL.accent : null); }
    if (k === 2) for (let i = 0; i < 3; i++) { g.strokeStyle = PAL.accent; g.lineWidth = 3; g.lineCap = 'round'; g.beginPath(); g.moveTo(gx + 2, gy + 6 + i * 17); g.lineTo(gx + 7, gy + 11 + i * 17); g.lineTo(gx + 15, gy + 1 + i * 17); g.stroke(); bar(g, gx + 24, gy + 2 + i * 17, 70 - i * 12, 7); }
    if (k === 3) { for (let i = 0; i < 2; i++) { g.fillStyle = PAL.toast; rr(g, gx + (i ? 14 : 0), gy + 6 + i * 26, i ? 70 : 96, 20, 10); g.fill(); bar(g, gx + (i ? 24 : 10), gy + 12 + i * 26, i ? 48 : 74, 7, i ? PAL.accent : null); } } // chapters and subtitles
    mono(g, TEXT.deliverables[k], x + 28, y + h - 36, 15, PAL.dim);
    bar(g, x + 28, y + h - 18, 120, 5);
    g.restore();
  });
}
function sceneIntro(g, t) {
  const out = eio(seg(t, -0.18, 0.04)); if (out >= 1) return;
  E.reset(g);
  const s = Math.min(E.W / 1920, E.H / 1080);                         // the 1920 × 1080 set, contained (portrait included)
  g.translate((E.W - 1920 * s) / 2, (E.H - 1080 * s) / 2 + out * 50); g.scale(s, s);
  teaser(g, t);
  g.globalAlpha = (1 - out) * eo(seg(t, START + 0.12, START + 0.3));    // the set arrives as the welcome leaves
  g.fillStyle = PAL.faint; g.fillRect(80, GROUND, 1760, 2);           // the floor everyone stands on
  calendar(g, t);
  screenApp(g, t, 1);
  const away = eio(seg(t, -1.0, -0.86));                              // the team steps back; the manager is alone with it
  TEAM.forEach((x, k) => {
    const rise = back(seg(t, -1.92 + k * 0.04, -1.74 + k * 0.04), 1.3);
    person(g, x, { dir: -1, rise, a: 1 - 0.7 * away });
    const q = pop(t, -1.52 + k * 0.05, 0.2);                          // « logiciel »: nobody knows where to start
    if (q > 0 && away < 1) { g.save(); g.globalAlpha *= clamp(q) * (1 - away); g.font = font(44, 600); g.fillStyle = PAL.mute; g.textAlign = 'center'; g.fillText('?', x + 12, GROUND - FIG - 40 - 10 * q); g.textAlign = 'left'; g.restore(); }
  });
  const walk = eio(seg(t, -1.0, -0.88));
  if (walk > 0) {
    const mx = lerp(180, 470, walk), slump = 0.35 * seg(t, -0.85, -0.7) + 0.3 * seg(t, -0.6, -0.45) + 0.35 * seg(t, -0.35, -0.2);
    const writing = seg(t, -0.4, -0.32), editing = seg(t, -0.62, -0.55) * (1 - writing);
    const dir = writing > 0.5 ? -1 : 1, y = GROUND;
    const hands = writing > 0.5 ? [[DOC.x + DOC.w - 10, DOC.y + 150], [mx + 0.11 * FIG, y - 0.42 * FIG]]
      : editing > 0.5 ? [[mx - 0.11 * FIG, y - 0.42 * FIG], [SCR.x + 20, SCR.y + 240]]
      : t > -0.86 ? [[mx - 0.11 * FIG, y - 0.42 * FIG], [560, 616]] : null;
    person(g, mx, { accent: true, dir, slump, hands, a: walk });
  }
  camera(g, t);
  documentSheet(g, t);
  g.globalAlpha = 1;
}
