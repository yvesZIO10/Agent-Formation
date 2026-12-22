// film.js — « Capsules », the film of the product page. render(g, t) is deterministic; t is film time.
// Same art direction as « Agents Live » and « SOP Studio »: DemoBox's Dark Tech Keynote engine, one accent, stick figures.
// Story: a safety video for Monday → the usual chain (script, illustrator, voice, editor, three weeks) → describe the
// message and pick a style → the script, scene by scene, in that style → validate: every stage, live → filmed screens
// mixed in → a retouch redoes only what was asked → title.
import * as E from './engine.js';
import { clamp, lerp, seg, eo, eio, back, TAU } from './lib.js';
import { pointer, ripple, mono, bar } from './hero.js';

const { PAL, rr, font, rgba } = E;
export const DUR = 36.5;
const serif = (px, it = false) => `${it ? 'italic ' : ''}400 ${px}px ${E.FONT.serif}`;
const pop = (t, a, d = 0.3) => back(seg(t, a, a + d), 1.3);
const fade = (t, a, b, i = 0.3, o = 0.3) => Math.min(seg(t, a, a + i), 1 - seg(t, b - o, b));

// ───────── the voice ─────────
export const START = { l01: 0.3, l02: 3.7, l03: 10.2, l04: 14.3, l05: 18.0, l06: 23.3, l07: 26.3, l08: 30.0, l09: 31.0 };
let ENV = {}, LINES = [];
export function setVoice(env, lines) { ENV = env; LINES = lines; }
const dur = (id) => (ENV[id]?.length ?? 0) / 24;
function level(t) { let v = 0; for (const id in START) { const k = Math.floor((t - START[id]) * 24), e = ENV[id]; if (e && k >= 0 && k < e.length) v = Math.max(v, e[k]); } return v; }
const CUTS = [10.0, 14.2, 23.2, 26.2, 29.9];

// ───────── small drawing words ─────────
function txt(g, s, x, y, px, o = {}) {
    const { wt = 500, c = PAL.text, align = 'left', fam = 'ui', a = 1 } = o;
    if (a <= 0) return;
    g.save(); g.globalAlpha *= a; g.font = fam === 'serif' ? serif(px, o.it) : font(px, wt, fam); g.fillStyle = c; g.textAlign = align; g.textBaseline = 'middle'; g.fillText(s, x, y); g.restore();
}
function chip(g, s, x, y, px = 18, o = {}) {
    const { a = 1, solid = false } = o;
    if (a <= 0) return 0;
    g.save(); g.globalAlpha *= a; g.font = font(px, 600);
    const w = g.measureText(s).width + px * 1.2, h = px * 1.7;
    g.fillStyle = solid ? PAL.accent : rgba(PAL.accent, 0.13); rr(g, x, y - h / 2, w, h, h / 2); g.fill();
    g.fillStyle = solid ? '#fff' : PAL.accent; g.textBaseline = 'middle'; g.fillText(s, x + px * 0.6, y + 1);
    g.restore(); return w;
}
const curve = (g, a, c, b) => { g.moveTo(a[0], a[1]); g.quadraticCurveTo(c[0], c[1], b[0], b[1]); };
function figure(g, x, y, h, o = {}) {
    const { a = 1, shrug = 0, color = PAL.text, helmet = 0 } = o;
    if (a <= 0) return;
    const lw = 8 * Math.sqrt(h / 380);
    g.save(); g.globalAlpha *= a; g.strokeStyle = color; g.lineWidth = lw; g.lineCap = 'round'; g.lineJoin = 'round';
    const hip = [x, y - 0.47 * h], neck = [x, y - 0.82 * h], sh = [x, neck[1] + 0.04 * h], hd = [x, neck[1] - 0.09 * h];
    g.beginPath(); curve(g, hip, [x, (hip[1] + neck[1]) / 2], neck);
    for (const s of [-1, 1]) curve(g, hip, [x + s * 0.04 * h, y - 0.24 * h], [x + s * 0.09 * h, y]);
    const up = eio(shrug);
    for (const s of [-1, 1]) { const hn = [x + s * lerp(0.11, 0.2, up) * h, lerp(y - 0.42 * h, neck[1] - 0.02 * h, up)]; curve(g, sh, [(sh[0] + hn[0]) / 2, Math.max(sh[1], hn[1]) + 0.07 * h * (1 - up)], hn); }
    g.stroke(); g.beginPath(); g.arc(hd[0], hd[1], 0.085 * h, 0, TAU); g.fillStyle = PAL.bg0; g.fill(); g.stroke();
    if (helmet > 0) { g.fillStyle = PAL.accent; g.globalAlpha *= helmet; g.beginPath(); g.arc(hd[0], hd[1] - 0.01 * h, 0.1 * h, Math.PI, 0); g.closePath(); g.fill(); g.fillRect(hd[0] - 0.13 * h, hd[1] - 0.015 * h, 0.26 * h, 0.025 * h); }
    g.restore();
}
function orb(g, x, y, r, lv = 0, a = 1) {
    if (a <= 0 || r <= 0) return;
    g.save(); g.globalAlpha *= a;
    E.glow(g, x, y, r * 3.2, PAL.accent, 0.16 + 0.22 * lv);
    const r2 = r * (1 + 0.07 * lv), gr = g.createRadialGradient(x - r2 * 0.3, y - r2 * 0.35, r2 * 0.1, x, y, r2);
    gr.addColorStop(0, E.mix(PAL.accent, '#ffffff', 0.35)); gr.addColorStop(1, PAL.accent);
    g.fillStyle = gr; g.beginPath(); g.arc(x, y, r2, 0, TAU); g.fill();
    g.fillStyle = 'rgba(255,255,255,.92)';
    for (let i = -2; i <= 2; i++) { const hh = r * (0.16 + 0.5 * lv * (1 - Math.abs(i) * 0.22) * (0.6 + 0.4 * Math.sin(i * 1.7 + lv * 9))); rr(g, x + i * r * 0.22 - r * 0.05, y - hh / 2, r * 0.1, hh, r * 0.05); g.fill(); }
    g.restore();
}

// one scene of the capsule, drawn « in the company's style »: an orange band, a pictogram
function vignette(g, x, y, w, h, k, o = {}) {
    const { a = 1, redo = 0 } = o;
    if (a <= 0) return;
    g.save(); g.globalAlpha *= a;
    g.fillStyle = PAL.surf2; rr(g, x, y, w, h, 12); g.fill();
    g.save(); rr(g, x, y, w, h, 12); g.clip();
    g.fillStyle = rgba(PAL.accent, 0.9); g.fillRect(x, y + h * 0.82, w, h * 0.18);
    const cx = x + w / 2, cy = y + h * 0.45, s = h / 170;
    g.strokeStyle = PAL.text; g.lineWidth = 4 * s; g.lineCap = 'round'; g.lineJoin = 'round';
    if (k === 0) figure(g, cx, y + h * 0.8, 110 * s, { helmet: 1 });
    if (k === 1) { g.strokeRect(cx - 34 * s, cy - 44 * s, 68 * s, 88 * s); g.beginPath(); g.moveTo(cx - 10 * s, cy); g.lineTo(cx + 54 * s, cy); g.moveTo(cx + 38 * s, cy - 14 * s); g.lineTo(cx + 54 * s, cy); g.lineTo(cx + 38 * s, cy + 14 * s); g.stroke(); figure(g, cx - 62 * s, y + h * 0.8, 70 * s); }
    if (k === 2) { g.beginPath(); g.moveTo(cx - 34 * s, cy + 22 * s); g.quadraticCurveTo(cx - 34 * s, cy - 44 * s, cx, cy - 44 * s); g.quadraticCurveTo(cx + 34 * s, cy - 44 * s, cx + 34 * s, cy + 22 * s); g.closePath(); g.stroke(); g.beginPath(); g.arc(cx, cy + 32 * s, 8 * s, 0, TAU); g.stroke(); for (const d of [-1, 1]) { g.beginPath(); g.arc(cx, cy - 10 * s, 60 * s, d > 0 ? -0.5 : Math.PI + 0.1, d > 0 ? -0.1 : Math.PI + 0.5); g.stroke(); } }
    if (k === 3) { for (let i = 0; i < 3; i++) { const yy = cy - 34 * s + i * 32 * s; g.strokeRect(cx - 50 * s, yy - 10 * s, 20 * s, 20 * s); g.beginPath(); g.moveTo(cx - 46 * s, yy); g.lineTo(cx - 41 * s, yy + 6 * s); g.lineTo(cx - 33 * s, yy - 6 * s); g.stroke(); bar(g, cx - 18 * s, yy - 4 * s, 70 * s, 8 * s); } }
    if (k === 4) { g.fillStyle = PAL.accent; const ls = 1 + 0.5 * redo; rr(g, cx - 30 * s * ls, cy - 30 * s * ls, 60 * s * ls, 60 * s * ls, 14 * s); g.fill(); txt(g, 'A', cx, cy + 2 * s, 36 * s * ls, { wt: 700, c: '#fff', align: 'center' }); }
    g.restore();
    g.restore();
}

// ───────── 1 · Monday, a safety video; the usual chain, three weeks (0–10) ─────────
const CHAIN = [['SCRIPT', 4.55], ['ILLUSTRATION', 5.35], ['VOIX', 6.55], ['MONTAGE', 7.25]];
function before(g, t) {
    if (t > 10.3) return;
    const gone = eio(seg(t, 9.45, 10.0));
    g.save(); g.globalAlpha *= 1 - gone;
    // Monday: the calendar, the note, the one who has to deliver
    const a1 = fade(t, 0.2, 4.2, 0.35, 0.5);
    if (a1 > 0) {
        g.save(); g.globalAlpha *= a1;
        E.panel(g, 980, 200, 420, 360, { r: 18, fill: PAL.surf });
        mono(g, 'CALENDRIER', 1010, 236, 14, PAL.mute);
        const days = ['LUN', 'MAR', 'MER', 'JEU', 'VEN'];
        days.forEach((d, i) => { const x = 1012 + i * 76, on = i === 0; g.fillStyle = on ? rgba(PAL.accent, 0.14 + 0.1 * Math.sin(t * 6) ** 2) : PAL.surf2; rr(g, x, 270, 64, 250, 10); g.fill(); mono(g, d, x + 32, 294, 13, on ? PAL.accent : PAL.mute, 'center'); });
        g.save(); g.translate(1040, 420); g.rotate(-0.05 + 0.02 * Math.sin(t * 2)); const k = pop(t, 0.9, 0.4);
        g.globalAlpha *= clamp(k * 2); g.fillStyle = PAL.accent; rr(g, -70, -70 + (1 - k) * -30, 200, 120, 6); g.fill();
        txt(g, 'Vidéo sécurité', -54, -30, 20, { wt: 600, c: '#fff' }); txt(g, 'pour lundi !', -54, 0, 20, { c: '#fff' }); g.restore();
        g.fillStyle = PAL.faint; g.fillRect(420, 820, 1080, 2);
        figure(g, 720, 820, 190, { a: clamp(pop(t, 0.5, 0.3) * 2), shrug: seg(t, 2.3, 2.7) * (1 - seg(t, 3.4, 3.7)) });
        g.restore();
    }
    // « a script, an illustrator, a voice, an editor… »
    CHAIN.forEach(([name, at], i) => {
        const k = pop(t, at, 0.4); if (k <= 0) return;
        const x = 190 + i * 400, y = 300;
        g.save(); g.globalAlpha *= clamp(k * 2); g.translate(0, (1 - k) * 30);
        E.panel(g, x, y, 340, 240, { r: 18, fill: PAL.surf, cheap: true });
        mono(g, name, x + 24, y + 34, 15, PAL.mute);
        g.strokeStyle = PAL.text; g.lineWidth = 4; g.lineCap = 'round';
        const cx = x + 170, cy = y + 140;
        if (i === 0) for (let r = 0; r < 4; r++) bar(g, cx - 80, cy - 40 + r * 24, r === 3 ? 90 : 160, 9);
        if (i === 1) { g.beginPath(); g.moveTo(cx - 60, cy + 40); g.lineTo(cx + 40, cy - 50); g.stroke(); g.fillStyle = rgba(PAL.text, 0.12); g.beginPath(); g.ellipse(cx - 10, cy + 10, 70, 40, 0.3, 0, TAU); g.fill(); }
        if (i === 2) { rr(g, cx - 22, cy - 60, 44, 74, 22); g.stroke(); g.beginPath(); g.arc(cx, cy, 40, 0.1, Math.PI - 0.1); g.moveTo(cx, cy + 40); g.lineTo(cx, cy + 60); g.stroke(); }
        if (i === 3) for (let r = 0; r < 3; r++) for (let c = 0; c < 4; c++) { g.fillStyle = (r + c) % 3 === 0 ? rgba(PAL.text, 0.35) : rgba(PAL.text, 0.12); rr(g, cx - 110 + c * 56, cy - 40 + r * 30, 48 - (r * 7 + c * 5) % 18, 20, 5); g.fill(); }
        g.restore();
        if (i < 3) { const ar = eio(seg(t, at + 0.3, at + 0.6)); g.strokeStyle = rgba(PAL.text, 0.4); g.lineWidth = 2; g.setLineDash([4, 8]); g.beginPath(); g.moveTo(x + 344, y + 120); g.lineTo(x + 344 + 52 * ar, y + 120); g.stroke(); g.setLineDash([]); }
    });
    // « … and three weeks »
    const wk = seg(t, 8.2, 9.3);
    if (wk > 0) {
        g.save(); g.globalAlpha *= clamp(wk * 4);
        bar(g, 190, 640, 1540, 12); bar(g, 190, 640, 1540 * eo(wk), 12, PAL.mute);
        ['SEMAINE 1', 'SEMAINE 2', 'SEMAINE 3'].forEach((s, i) => mono(g, s, 190 + (i + 0.5) * 513, 680, 15, wk > i / 3 ? PAL.dim : PAL.faint, 'center'));
        g.restore();
    }
    g.restore();
    if (t > 9.5) E.glow(g, 960, 470, 480 * eo(seg(t, 9.55, 10.15)), PAL.accent, 0.25 * (1 - seg(t, 10.1, 10.7)));
}

// ───────── 2 · the studio: describe, choose a style, the script, validate, every stage (10–23.2) ─────────
const WIN = { x: 230, y: 120, w: 1460, h: 760 };
const STYLES = [['TRAIT', 0], ['KEYNOTE', 1], ['AQUARELLE', 2], ['VOTRE STYLE', 3]];
const SCENES = ['Le casque', 'La sortie', 'L\'alerte', 'Le récap'];
function styleCard(g, x, y, w, h, k, sel) {
    E.panel(g, x, y, w, h, { r: 14, fill: PAL.surf2, cheap: true, stroke: sel > 0 ? rgba(PAL.accent, 0.5 + 0.5 * sel) : PAL.line });
    g.save(); rr(g, x + 10, y + 10, w - 20, h - 52, 10); g.clip();
    const ix = x + 10, iy = y + 10, iw = w - 20, ih = h - 52;
    if (k === 0) { g.fillStyle = '#fafaf7'; g.fillRect(ix, iy, iw, ih); figure(g, ix + iw / 2, iy + ih - 12, ih * 0.78, { color: '#111' }); }
    if (k === 1) { g.fillStyle = '#171615'; g.fillRect(ix, iy, iw, ih); E.glow(g, ix + iw / 2, iy + ih / 2, 80, PAL.accent, 0.5); g.fillStyle = PAL.accent; g.beginPath(); g.arc(ix + iw / 2, iy + ih / 2, 22, 0, TAU); g.fill(); }
    if (k === 2) { g.fillStyle = '#f6f1ea'; g.fillRect(ix, iy, iw, ih); [['rgba(90,140,220,.35)', 0.35, 0.45, 60], ['rgba(230,120,150,.3)', 0.62, 0.55, 52], ['rgba(250,190,90,.32)', 0.5, 0.3, 44]].forEach(([c, u, v, r]) => { const gr = g.createRadialGradient(ix + iw * u, iy + ih * v, 4, ix + iw * u, iy + ih * v, r); gr.addColorStop(0, c); gr.addColorStop(1, 'rgba(0,0,0,0)'); g.fillStyle = gr; g.fillRect(ix, iy, iw, ih); }); }
    if (k === 3) { g.fillStyle = PAL.bg1; g.fillRect(ix, iy, iw, ih); g.fillStyle = PAL.accent; g.fillRect(ix, iy + ih * 0.78, iw, ih * 0.22); rr(g, ix + iw / 2 - 26, iy + ih * 0.3 - 4, 52, 52, 12); g.fill(); txt(g, 'A', ix + iw / 2, iy + ih * 0.3 + 23, 30, { wt: 700, c: '#fff', align: 'center' }); }
    g.restore();
    mono(g, STYLES[k][0], x + 16, y + h - 22, 13, sel > 0 ? PAL.accent : PAL.dim);
}
function studio(g, t) {
    if (t < 9.9 || t > 23.6) return;
    const open = eio(seg(t, 10.0, 10.5)), out = eio(seg(t, 23.15, 23.55));
    g.save(); g.globalAlpha *= open * (1 - out);
    const s = lerp(0.96, 1, open); g.translate(960, 500); g.scale(s, s); g.translate(-960, -500);
    E.panel(g, WIN.x, WIN.y, WIN.w, WIN.h, { r: 22, fill: PAL.surf });
    g.fillStyle = PAL.line; g.fillRect(WIN.x, WIN.y + 70, WIN.w, 1);
    orb(g, WIN.x + 40, WIN.y + 35, 13, level(t) * 0.6, 1);
    txt(g, 'Capsules', WIN.x + 66, WIN.y + 36, 20, { wt: 600 });
    const head = t < 14.2 ? 'NOUVELLE CAPSULE' : t < 18.4 ? 'SCÉNARIO · 4 SCÈNES' : 'FABRICATION';
    mono(g, head, WIN.x + 180, WIN.y + 37, 15, PAL.mute);
    // describe: the request typed
    const ask = 'Une capsule de 45 s sur les 3 réflexes sécurité, pour les nouveaux.';
    const n = Math.floor(ask.length * seg(t, 10.35, 12.0)), askA = 1 - eio(seg(t, 14.1, 14.4));
    if (askA > 0) {
        g.save(); g.globalAlpha *= askA;
        E.panel(g, WIN.x + 60, WIN.y + 120, WIN.w - 120, 84, { r: 16, fill: PAL.surf2, cheap: true, stroke: t < 12.2 ? rgba(PAL.accent, 0.5) : PAL.line });
        txt(g, ask.slice(0, n), WIN.x + 90, WIN.y + 162, 25);
        if (t < 12.3 && Math.floor(t * 4) % 2 === 0) { g.font = font(25, 500); g.fillStyle = PAL.accent; g.fillRect(WIN.x + 92 + g.measureText(ask.slice(0, n)).width, WIN.y + 146, 2, 32); }
        // choose a style
        mono(g, 'CHOISISSEZ UN STYLE', WIN.x + 60, WIN.y + 250, 14, PAL.faint);
        STYLES.forEach(([, k], i) => {
            const kk = pop(t, 12.15 + i * 0.12, 0.35); if (kk <= 0) return;
            const sel = k === 3 ? eo(seg(t, 13.35, 13.6)) : 0;
            g.save(); g.globalAlpha *= clamp(kk * 2); g.translate(0, (1 - kk) * 24);
            styleCard(g, WIN.x + 60 + i * 340, WIN.y + 280, 316, 300, k, sel);
            if (k === 3) chip(g, '★ ENTREPRISE', WIN.x + 60 + i * 340 + 160, WIN.y + 560, 12, { a: sel, solid: true });
            g.restore();
        });
        if (t > 12.6 && t < 14.2) { const p = eio(seg(t, 12.6, 13.3)); pointer(g, lerp(1500, WIN.x + 60 + 3 * 340 + 170, p), lerp(900, WIN.y + 430, p), 1.1, Math.exp(-(((t - 13.4) / 0.06) ** 2))); }
        ripple(g, WIN.x + 60 + 3 * 340 + 175, WIN.y + 436, t, 13.42);
        g.restore();
    }
    // the script: four scenes, already in that style
    const scA = fade(t, 14.3, 18.6, 0.3, 0.35);
    if (scA > 0) {
        g.save(); g.globalAlpha *= scA;
        SCENES.forEach((name, i) => {
            const k = pop(t, 14.55 + i * 0.22, 0.4); if (k <= 0) return;
            const x = WIN.x + 60 + i * 340, y = WIN.y + 120;
            g.save(); g.globalAlpha *= clamp(k * 2); g.translate(0, (1 - k) * 30);
            E.panel(g, x, y, 316, 440, { r: 16, fill: PAL.surf2, cheap: true });
            vignette(g, x + 16, y + 16, 284, 220, i);
            txt(g, `${i + 1} · ${name}`, x + 20, y + 270, 22, { wt: 600 });
            for (let r = 0; r < 3; r++) bar(g, x + 20, y + 310 + r * 28, r === 2 ? 140 : 250, 9);
            g.restore();
        });
        // validate: a button, what it commits written above it
        const press = Math.exp(-(((t - 18.35) / 0.06) ** 2)), bx = WIN.x + WIN.w - 330, by = WIN.y + WIN.h - 96;
        txt(g, 'Le film se fabrique ensuite, étape par étape.', bx - 500, by + 28, 18, { c: PAL.mute, a: seg(t, 16.4, 16.8) });
        g.save(); g.globalAlpha *= seg(t, 16.3, 16.7); g.translate(bx + 135, by + 28); g.scale(1 - 0.06 * press, 1 - 0.06 * press); g.translate(-bx - 135, -by - 28);
        g.fillStyle = PAL.accent; rr(g, bx, by, 270, 56, 12); g.fill(); txt(g, 'Valider le scénario', bx + 135, by + 29, 20, { wt: 600, c: '#fff', align: 'center' }); g.restore();
        if (t > 17.3 && t < 18.7) { const p = eio(seg(t, 17.3, 18.2)); pointer(g, lerp(1500, bx + 150, p), lerp(980, by + 30, p), 1.1, press); }
        ripple(g, bx + 155, by + 34, t, 18.37);
        g.restore();
    }
    // every stage, live, while the film fills in
    const mk = fade(t, 18.6, 23.3, 0.35, 0.3);
    if (mk > 0) {
        g.save(); g.globalAlpha *= mk;
        const STAGES = [['Scénario', 18.6], ['Voix', 19.25], ['Dessin', 19.9], ['Contrôle des images', 20.55], ['Rendu', 21.2], ['Musique et mixage', 21.85], ['Livraison', 22.5]];
        STAGES.forEach(([name, done], i) => {
            const y = WIN.y + 130 + i * 78, on = t >= done, cur = !on && (i === 0 || t >= STAGES[i - 1][1]);
            g.fillStyle = on ? PAL.accent : cur ? rgba(PAL.accent, 0.25) : PAL.surf2; g.beginPath(); g.arc(WIN.x + 90, y, 18, 0, TAU); g.fill();
            if (on) { g.strokeStyle = '#fff'; g.lineWidth = 3.5; g.beginPath(); g.moveTo(WIN.x + 81, y); g.lineTo(WIN.x + 88, y + 7); g.lineTo(WIN.x + 100, y - 7); g.stroke(); }
            txt(g, name, WIN.x + 126, y + 1, 22, { wt: on || cur ? 600 : 500, c: on ? PAL.text : cur ? PAL.accent : PAL.mute });
            if (i < STAGES.length - 1) { g.fillStyle = on ? rgba(PAL.accent, 0.5) : PAL.line; g.fillRect(WIN.x + 89, y + 20, 2, 38); }
        });
        // the film, filling in
        const fx = WIN.x + 560, fy = WIN.y + 150, fw = 820, fh = 461;
        g.fillStyle = PAL.bg1; rr(g, fx, fy, fw, fh, 16); g.fill(); g.strokeStyle = PAL.line; g.lineWidth = 1; g.stroke();
        const shown = Math.floor(clamp(seg(t, 19.9, 22.5) * 4, 0, 3.999)), sk = seg(t, 19.9, 22.5) * 4 - shown;
        if (t > 19.9) vignette(g, fx + 20, fy + 20, fw - 40, fh - 40, shown, { a: clamp(sk * 3) });
        else { for (let r = 0; r < 5; r++) bar(g, fx + 60, fy + 80 + r * 60, 300 + (r % 2) * 200, 12); }
        bar(g, fx, fy + fh + 30, fw, 8); bar(g, fx, fy + fh + 30, fw * seg(t, 18.7, 22.6), 8, PAL.accent);
        mono(g, t > 22.5 ? 'LIVRÉ · 0:45' : 'EN COURS', fx, fy + fh + 66, 14, t > 22.5 ? PAL.accent : PAL.mute);
        g.restore();
    }
    g.restore();
}

// ───────── 3 · filmed screens mixed in (23.2–26.2) ─────────
const TL = { x: 260, y: 720, w: 1400, h: 72 };
function hybrid(g, t) {
    if (t < 23.1 || t > 26.5) return;
    const a = fade(t, 23.2, 26.4, 0.35, 0.3);
    g.save(); g.globalAlpha *= a;
    const merge = eio(seg(t, 24.4, 25.3));
    // the animated scene and the filmed screen, side by side
    const k1 = pop(t, 23.3, 0.4), k2 = pop(t, 23.55, 0.4);
    g.save(); g.globalAlpha *= clamp(k1 * 2) * (1 - 0.5 * merge); vignette(g, 260, 150 + (1 - k1) * 40, 660, 420, 0); mono(g, 'SCÈNE ANIMÉE', 260, 600, 14, PAL.mute); g.restore();
    g.save(); g.globalAlpha *= clamp(k2 * 2) * (1 - 0.5 * merge);
    const sx = 1000, sy = 150 + (1 - k2) * 40;
    E.panel(g, sx, sy, 660, 420, { r: 14, fill: PAL.surf, cheap: true });
    g.fillStyle = PAL.surf2; g.fillRect(sx, sy, 660, 40); for (let i = 0; i < 3; i++) { g.fillStyle = PAL.faint; g.beginPath(); g.arc(sx + 22 + i * 18, sy + 20, 5, 0, TAU); g.fill(); }
    for (let r = 0; r < 7; r++) bar(g, sx + 40, sy + 80 + r * 44, r === 3 ? 520 : 300 + (r * 53) % 200, 10, r === 3 ? rgba(PAL.accent, 0.35) : null);
    pointer(g, sx + 200 + 260 * eio(seg(t, 23.7, 24.6)), sy + 120 + 100 * eio(seg(t, 23.7, 24.6)), 1, 0);
    mono(g, 'TUTO FILMÉ', sx, 600, 14, PAL.mute); g.restore();
    // one timeline: animation and screens, together
    const tk = seg(t, 24.4, 24.9);
    if (tk > 0) {
        g.save(); g.globalAlpha *= tk;
        const parts = [['ANIM', 0.22], ['ÉCRAN', 0.2], ['ANIM', 0.18], ['ÉCRAN', 0.22], ['ANIM', 0.18]];
        let x = TL.x;
        parts.forEach(([kind, w], i) => {
            const ww = TL.w * w - 8, on = eo(seg(t, 24.45 + i * 0.12, 24.75 + i * 0.12));
            g.fillStyle = kind === 'ANIM' ? rgba(PAL.accent, 0.2 + 0.2 * on) : rgba(PAL.text, 0.12 + 0.06 * on); rr(g, x, TL.y, ww * on, TL.h, 10); g.fill();
            if (on > 0.8) mono(g, kind, x + 16, TL.y + TL.h / 2, 13, kind === 'ANIM' ? PAL.accent : PAL.dim);
            x += TL.w * w;
        });
        const ph = TL.x + TL.w * seg(t, 24.9, 26.3); g.fillStyle = PAL.text; g.fillRect(ph, TL.y - 12, 3, TL.h + 24);
        g.restore();
    }
    g.restore();
}

// ───────── 4 · a retouch: only what was asked (26.2–29.9) ─────────
function retouch(g, t) {
    if (t < 26.1 || t > 30.2) return;
    const a = fade(t, 26.2, 30.1, 0.35, 0.35);
    g.save(); g.globalAlpha *= a;
    // the request, in the chat
    const q = pop(t, 26.55, 0.35);
    if (q > 0) {
        g.save(); g.globalAlpha *= clamp(q * 2); g.translate(0, (1 - q) * 16);
        const s = 'Agrandis le logo dans la dernière scène.'; g.font = font(26, 500); const w = g.measureText(s).width + 56;
        g.fillStyle = PAL.surf2; rr(g, 1660 - w, 170, w, 72, 24); g.fill(); txt(g, s, 1688 - w, 207, 26);
        g.restore();
    }
    // five scenes; the first four stay, the fifth is made again
    for (let i = 0; i < 5; i++) {
        const x = 260 + i * 284, y = 330, w = 260, h = 180, last = i === 4;
        const redo = last ? seg(t, 27.5, 28.8) : 0, done = last && t > 28.8;
        g.save();
        if (!last) g.globalAlpha *= 1 - 0.45 * seg(t, 27.2, 27.6);
        vignette(g, x, y, w, h, last ? 4 : i, { redo: done ? 1 : 0 });
        if (last && redo > 0 && redo < 1) {
            g.save(); rr(g, x, y, w, h, 12); g.clip(); const sx = x + w * redo;
            const gr = g.createLinearGradient(sx - 80, 0, sx + 20, 0); gr.addColorStop(0, rgba(PAL.accent, 0)); gr.addColorStop(1, rgba(PAL.accent, 0.45)); g.fillStyle = gr; g.fillRect(x, y, w, h); g.restore();
        }
        if (last && done) { g.strokeStyle = PAL.accent; g.lineWidth = 3; rr(g, x - 4, y - 4, w + 8, h + 8, 14); g.stroke(); E.glow(g, x + w / 2, y + h / 2, 200, PAL.accent, 0.12); }
        mono(g, last ? (done ? 'REFAITE' : redo > 0 ? 'EN COURS…' : 'SCÈNE 5') : `SCÈNE ${i + 1} · GARDÉE`, x, y + h + 30, 13, last ? PAL.accent : PAL.mute);
        g.restore();
    }
    chip(g, 'RETOUCHE · 1 SCÈNE SUR 5', 1396, 620, 16, { a: pop(t, 28.85, 0.3), solid: true });
    g.restore();
}

// ───────── 5 · the title, over a wall of capsules (29.9–36.5) ─────────
function finale(g, t) {
    if (t < 29.8) return;
    const a = seg(t, 29.9, 30.4);
    g.save(); g.globalAlpha *= a;
    for (let i = 0; i < 15; i++) {
        const c = i % 5, r = Math.floor(i / 5), x = 120 + c * 344, y = 170 + r * 250, on = eo(seg(t, 30.0 + i * 0.06, 30.4 + i * 0.06));
        g.save(); g.globalAlpha *= 0.1 + 0.1 * on;
        if (i % 4 === 3) styleCard(g, x, y, 316, 220, [0, 1, 2, 3][i % 4], 0); else vignette(g, x, y, 316, 200, i % 5);
        g.restore();
    }
    const gr = g.createRadialGradient(960, 520, 50, 960, 520, 760); gr.addColorStop(0, rgba(PAL.bg0, 0.97)); gr.addColorStop(0.6, rgba(PAL.bg0, 0.7)); gr.addColorStop(1, rgba(PAL.bg0, 0));
    g.fillStyle = gr; g.fillRect(0, 0, 1920, 1080);
    const name = 'Capsules';
    g.save(); g.font = serif(160, true); g.textBaseline = 'alphabetic';
    const w = g.measureText(name).width; let cx = 960 - w / 2;
    [...name].forEach((ch, i) => { const k = eo(seg(t, 30.0 + i * 0.045, 30.3 + i * 0.045)); g.globalAlpha = a * k; g.fillStyle = PAL.accent; g.font = serif(160, true); g.fillText(ch, cx, 560 - (1 - k) * 20); cx += g.measureText(ch).width; });
    g.restore();
    txt(g, 'Vos messages, animés à votre image.', 960, 655, 40, { c: PAL.dim, align: 'center', a: eo(seg(t, 31.0, 31.5)) });
    g.restore();
}

// ───────── the camera: one reason per move ─────────
function cam(t) {
    let x = 960, y = 520, z = 1;
    const desk = eio(seg(t, 0.2, 3.4)) * (1 - eio(seg(t, 3.5, 4.2)));          // on the note: Monday
    x = lerp(x, 1080, desk * 0.6); z = lerp(z, 1.12, desk);
    x = lerp(x, 1100, eio(seg(t, 4.4, 8.0)) * (1 - eio(seg(t, 8.1, 8.9))));     // along the chain
    const typing = eio(seg(t, 10.3, 11.4)) * (1 - eio(seg(t, 11.9, 12.4)));   // into the request
    x = lerp(x, 960, typing); y = lerp(y, 330, typing); z = lerp(z, 1.16, typing);
    const pick = eio(seg(t, 12.9, 13.5)) * (1 - eio(seg(t, 13.9, 14.3)));     // on « your style »
    x = lerp(x, 1080, pick); y = lerp(y, 520, pick); z = lerp(z, 1.06, pick);
    const val = eio(seg(t, 17.2, 18.1)) * (1 - eio(seg(t, 18.6, 19.2)));      // to the button
    x = lerp(x, 1300, val); y = lerp(y, 760, val); z = lerp(z, 1.2, val);
    z = lerp(z, 1.06, eio(seg(t, 19.2, 22.8)) * (1 - seg(t, 22.9, 23.2)));      // the film filling in
    const red = eio(seg(t, 27.3, 28.0)) * (1 - eio(seg(t, 29.0, 29.6)));       // on the scene made again
    x = lerp(x, 1400, red); y = lerp(y, 430, red); z = lerp(z, 1.35, red);
    if (t > 29.9) z = Math.exp(lerp(Math.log(1.22), 0, eio(seg(t, 29.9, 33.4))));
    for (const c of CUTS) if (t >= c && t < c + 0.6) z *= 1 + 0.07 * (1 - eo(seg(t, c, c + 0.6)));
    z *= 1 + 0.012 * Math.sin((t * TAU) / 9);
    return E.camera({ x, y, zoom: z });
}

export function render(g, t) {
    t = clamp(t, 0, DUR);
    E.reset(g); E.bg(g, { cool: 0.5 });
    const c = cam(t), s = c.apply(g, 0);
    E.reset(g); const o = c.proj(0, 0); E.grid(g, { ox: o.x, oy: o.y, scale: s, alpha: 0.85 });
    c.apply(g, 0);
    before(g, t); studio(g, t); hybrid(g, t); retouch(g, t); finale(g, t);
    E.reset(g); E.vignette(g);
    subtitles(g, t);
}

export function cues() {
    const starts = Object.values(START).sort((a, b) => a - b);
    return LINES.filter((l) => START[l.id] != null && l.sub).map((l) => {
        const t0 = START[l.id], next = starts.find((x) => x > t0) ?? DUR;
        return { t0, t1: Math.min(t0 + Math.max(1.8, dur(l.id) + 0.6), next - 0.05), text: l.sub };
    });
}
function subtitles(g, t) {
    if (new URLSearchParams(location.search).has('nosub')) return;
    for (const q of cues()) { if (t < q.t0 || t > q.t1) continue; E.toast(g, q.text, Math.min(seg(t, q.t0, q.t0 + 0.16), 1 - seg(t, q.t1 - 0.16, q.t1)), { y: 1080 - 44, px: 34 }); }
}
export function texts(t) {
    const out = [];
    if (t > 30.5) out.push({ id: 'title', text: 'Capsules', x0: 600, y0: 420, x1: 1320, y1: 590 });
    if (t > 31.5) out.push({ id: 'sub', text: 'Vos messages, animés à votre image.', x0: 560, y0: 625, x1: 1360, y1: 685 });
    return out;
}
export function events() {
    const ev = [], add = (t, type, k = 0) => ev.push({ t: +t.toFixed(3), type, k });
    add(0.5, 'step'); add(0.9, 'drop', 0); add(2.3, 'cloth');
    CHAIN.forEach(([, at], i) => add(at, 'drop', i + 1)); for (let i = 0; i < 6; i++) add(8.2 + i * 0.18, 'tick', i);
    add(9.5, 'shimmer'); add(10.0, 'ignite');
    for (let i = 0; i < 30; i++) add(10.35 + i * 0.055, 'key', i);
    STYLES.forEach((_, i) => add(12.15 + i * 0.12, 'pop', i)); add(13.4, 'mouse'); add(13.42, 'tap');
    add(14.2, 'whoosh'); SCENES.forEach((_, i) => add(14.55 + i * 0.22, 'drop', i + 2));
    add(18.35, 'mouse'); add(18.37, 'tap'); [19.25, 19.9, 20.55, 21.2, 21.85].forEach((t, i) => add(t, 'glass', i)); add(22.5, 'chime');
    add(23.2, 'whoosh'); add(23.55, 'flick'); for (let i = 0; i < 5; i++) add(24.45 + i * 0.12, 'tick', i);
    add(26.2, 'whoosh'); add(26.55, 'notif', 0); add(27.5, 'shimmer'); add(28.8, 'glass', 4);
    add(29.9, 'shimmer'); for (let i = 0; i < 8; i++) add(30.0 + i * 0.045, 'key', i); add(30.05, 'chime');
    for (const id in START) ev.push({ t: START[id], type: 'voice', k: id });
    return ev.sort((a, b) => a.t - b.t);
}
