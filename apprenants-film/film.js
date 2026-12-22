// film.js — « Apprenants », the film of the product page. render(g, t) is deterministic; t is film time.
// Same art direction as the other product films: DemoBox's Dark Tech Keynote engine, one accent, stick figures.
// Story: 3 p.m., Awa is stuck on a supplier invoice → she asks, in her words → the assistant answers from your
// courses and opens the video at the right moment → when it does not know, it says so and the question goes to your
// creators → on her phone she moves on in her course → quiz passed, certificate, her manager sees it → title.
import * as E from './engine.js';
import { clamp, lerp, seg, eo, eio, back, TAU } from './lib.js';
import { pointer, ripple, mono, bar } from './hero.js';

const { PAL, rr, font, rgba } = E;
export const DUR = 33.0;
const serif = (px, it = false) => `${it ? 'italic ' : ''}400 ${px}px ${E.FONT.serif}`;
const pop = (t, a, d = 0.3) => back(seg(t, a, a + d), 1.3);
const fade = (t, a, b, i = 0.3, o = 0.3) => Math.min(seg(t, a, a + i), 1 - seg(t, b - o, b));

export const START = { l01: 0.3, l02: 3.9, l03: 7.5, l04: 12.1, l05: 16.2, l06: 20.2, l07: 26.1, l08: 27.3 };
let ENV = {}, LINES = [];
export function setVoice(env, lines) { ENV = env; LINES = lines; }
const dur = (id) => (ENV[id]?.length ?? 0) / 24;
function level(t) { let v = 0; for (const id in START) { const k = Math.floor((t - START[id]) * 24), e = ENV[id]; if (e && k >= 0 && k < e.length) v = Math.max(v, e[k]); } return v; }
const CUTS = [3.8, 7.4, 12.0, 16.1, 20.1, 26.0];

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


// a chat bubble
function bubble(g, s, x, y, o = {}) {
    const { a = 1, mine = false, px = 24, maxW = 760, n = null } = o;
    if (a <= 0) return 0;
    g.save(); g.globalAlpha *= a; g.font = font(px, 500);
    const shown = n == null ? s : s.slice(0, n);
    const w = Math.min(maxW, g.measureText(s).width + px * 2), h = px * 2.6;
    const bx = mine ? x - w : x;
    g.fillStyle = mine ? PAL.surf3 : rgba(PAL.accent, 0.1); rr(g, bx, y, w, h, h / 2.2); g.fill();
    g.fillStyle = PAL.text; g.textBaseline = 'middle'; g.fillText(shown, bx + px, y + h / 2 + 1);
    g.restore(); return h;
}
// the video player, its playhead jumping to the right moment
function player(g, x, y, w, h, t, o = {}) {
    const { a = 1, jump = 0 } = o;
    if (a <= 0) return;
    g.save(); g.globalAlpha *= a;
    g.fillStyle = PAL.bg1; rr(g, x, y, w, h, 14); g.fill(); g.strokeStyle = PAL.line; g.lineWidth = 1; g.stroke();
    for (let r = 0; r < 5; r++) bar(g, x + 30, y + 30 + r * 32, (w - 60) * (r === 2 ? 0.8 : 0.45 + (r % 2) * 0.25), 9, r === 2 && jump > 0.9 ? rgba(PAL.accent, 0.4) : null);
    if (jump > 0.9) pointer(g, x + w * 0.62 + 30 * Math.sin(t * 2), y + 100, 0.85, 0);
    const py = y + h - 34;
    bar(g, x + 24, py, w - 48, 6);
    const p = lerp(0.04, 0.47, eio(jump));
    bar(g, x + 24, py, (w - 48) * p, 6, PAL.accent);
    g.fillStyle = PAL.accent; g.beginPath(); g.arc(x + 24 + (w - 48) * p, py + 3, 9, 0, TAU); g.fill();
    mono(g, jump > 0.5 ? '01:24 · CRÉER UN AVOIR' : '00:00', x + 24, py - 22, 13, jump > 0.5 ? PAL.accent : PAL.mute);
    g.restore();
}
// a phone
function phone(g, x, y, w, h, a = 1) {
    g.save(); g.globalAlpha *= a;
    E.panel(g, x, y, w, h, { r: 46, fill: PAL.surf });
    g.fillStyle = PAL.surf3; rr(g, x + w / 2 - 50, y + 16, 100, 22, 11); g.fill();
    g.restore();
}

// ───────── 1 · 3 p.m., stuck (0–3.8) ─────────
function stuck(g, t) {
    if (t > 4.2) return;
    const out = eio(seg(t, 3.5, 4.0));
    g.save(); g.globalAlpha *= 1 - out;
    const floor = 860;
    g.fillStyle = PAL.faint; g.fillRect(260, floor, 1400, 2);
    // the desk and the screen
    g.fillStyle = PAL.surf3; rr(g, 640, 700, 700, 18, 9); g.fill();
    const k = pop(t, 0.3, 0.45);
    g.save(); g.globalAlpha *= clamp(k * 2);
    E.panel(g, 760, 260 + (1 - k) * 30, 640, 400, { r: 16, fill: PAL.surf });
    g.fillStyle = PAL.surf2; g.fillRect(760, 260, 640, 44); mono(g, 'ERP · FACTURE FRS-2041', 784, 283, 13, PAL.mute);
    for (let r = 0; r < 6; r++) bar(g, 790, 340 + r * 42, r === 3 ? 520 : 300 + (r * 60) % 200, 10, r === 3 ? rgba(PAL.accent, 0.35) : null);
    g.restore();
    // Awa
    figure(g, 560, floor, 210, { a: clamp(pop(t, 0.5, 0.3) * 2), shrug: seg(t, 1.9, 2.3) * (1 - seg(t, 3.0, 3.4)) });
    txt(g, 'Awa', 560, floor + 36, 20, { wt: 600, align: 'center', a: seg(t, 0.8, 1.1) });
    const q = pop(t, 2.0, 0.35);
    if (q > 0) txt(g, '?', 640, 560 - q * 14, 64, { wt: 600, c: PAL.mute, align: 'center', a: clamp(q * 2) });
    // the clock: 15:00
    const ck = pop(t, 0.45, 0.4);
    g.save(); g.globalAlpha *= clamp(ck * 2);
    g.strokeStyle = PAL.text; g.lineWidth = 4; g.beginPath(); g.arc(380, 260, 64, 0, TAU); g.stroke();
    g.lineCap = 'round'; g.beginPath(); g.moveTo(380, 260); g.lineTo(380, 214); g.moveTo(380, 260); g.lineTo(424, 260); g.stroke();
    mono(g, '15:00', 380, 356, 16, PAL.mute, 'center');
    g.restore();
    g.restore();
}

// ───────── 2 · she asks; the assistant answers and opens the video (3.8–12) ─────────
const ASK = 'Comment faire un avoir sur une facture déjà payée ?';
function assistant(g, t) {
    if (t < 3.7 || t > 16.3) return;
    const open = eio(seg(t, 3.8, 4.3)), out = eio(seg(t, 15.9, 16.25));
    g.save(); g.globalAlpha *= open * (1 - out);
    const P = { x: 260, y: 110, w: 1400, h: 780 };
    E.panel(g, P.x, P.y, P.w, P.h, { r: 24, fill: PAL.surf });
    orb(g, P.x + 44, P.y + 40, 15, level(t) * (t > 7.4 ? 0.8 : 0.2), 1);
    txt(g, 'Assistant', P.x + 72, P.y + 41, 21, { wt: 600 }); mono(g, 'RÉPOND À PARTIR DE VOS FORMATIONS', P.x + 200, P.y + 42, 13, PAL.mute);
    g.fillStyle = PAL.line; g.fillRect(P.x, P.y + 82, P.w, 1);
    // her question, typed
    const n = Math.floor(ASK.length * seg(t, 4.4, 6.4));
    if (t < 6.6) {
        E.panel(g, P.x + 60, P.y + P.h - 120, P.w - 120, 72, { r: 18, fill: PAL.surf2, cheap: true, stroke: rgba(PAL.accent, 0.5) });
        txt(g, ASK.slice(0, n), P.x + 90, P.y + P.h - 83, 24);
    }
    // sent
    bubble(g, ASK, P.x + P.w - 60, P.y + 120, { mine: true, a: seg(t, 6.6, 6.9) * (1 - seg(t, 12.0, 12.2)) });
    // the answer, typed
    const ans = 'Créez un avoir depuis la facture payée, puis rapprochez-le du règlement.';
    const an = Math.floor(ans.length * seg(t, 7.6, 9.2));
    if (t > 7.0 && t < 7.6) for (let i = 0; i < 3; i++) { g.save(); g.fillStyle = PAL.mute; g.globalAlpha *= 0.4 + 0.6 * Math.abs(Math.sin(t * 8 - i)); g.beginPath(); g.arc(P.x + 80 + i * 20, P.y + 240, 7, 0, TAU); g.fill(); g.restore(); }
    if (an > 0 && t < 12.2) bubble(g, ans, P.x + 60, P.y + 210, { n: an, maxW: 1100 });
    // the source, and the video at the right moment
    const sa = fade(t, 9.4, 12.2, 0.35, 0.3);
    if (sa > 0) {
        g.save(); g.globalAlpha *= sa;
        mono(g, 'SOURCE', P.x + 64, P.y + 310, 13, PAL.faint);
        chip(g, 'FACTURES FOURNISSEURS · LEÇON 3', P.x + 60, P.y + 346, 15);
        player(g, P.x + 60, P.y + 390, 720, 330, t, { jump: seg(t, 10.3, 11.0) });
        g.restore();
    }
    // « s'il ne sait pas, il le dit »: another question
    const q2 = 'On exporte comment vers notre logiciel de paie ?';
    const qa = seg(t, 12.2, 12.5);
    if (qa > 0) {
        g.save(); g.globalAlpha *= qa;
        bubble(g, q2, P.x + P.w - 60, P.y + 120, { mine: true });
        const na = 'Je ne trouve pas cela dans vos formations.';
        bubble(g, na, P.x + 60, P.y + 210, { n: Math.floor(na.length * seg(t, 12.9, 13.9)) });
        g.restore();
    }
    // the question leaves for the creators
    const fl = eio(seg(t, 14.0, 14.9));
    if (t > 14.0 && t < 15.95) {
        const x = lerp(P.x + P.w - 460, P.x + P.w - 380, fl), y = lerp(P.y + 140, P.y + 470, fl);
        g.save(); g.globalAlpha *= 1 - seg(t, 14.9, 15.1); chip(g, 'QUESTION → CRÉATEURS', x, y, 14, { solid: true }); g.restore();
        const ck = pop(t, 14.8, 0.4);
        g.save(); g.globalAlpha *= clamp(ck * 2);
        E.panel(g, P.x + P.w - 560, P.y + 420, 500, 260, { r: 18, fill: PAL.surf2, cheap: true, stroke: rgba(PAL.accent, 0.5) });
        mono(g, 'INSPIRATION · DEMANDÉ PAR VOS SALARIÉS', P.x + P.w - 532, P.y + 456, 12, PAL.accent);
        txt(g, 'Exporter vers le logiciel de paie', P.x + P.w - 532, P.y + 506, 22, { wt: 600 });
        txt(g, 'Demandé par Awa · aujourd\'hui', P.x + P.w - 532, P.y + 540, 17, { c: PAL.mute });
        g.fillStyle = PAL.accent; rr(g, P.x + P.w - 532, P.y + 590, 200, 50, 12); g.fill(); txt(g, 'En faire un tuto', P.x + P.w - 432, P.y + 616, 18, { wt: 600, c: '#fff', align: 'center' });
        g.restore();
    }
    g.restore();
}

// ───────── 3 · on her phone; the quiz; the certificate; her manager (16.1–26) ─────────
function mobile(g, t) {
    if (t < 16.0 || t > 26.3) return;
    const a = fade(t, 16.1, 26.2, 0.4, 0.4);
    g.save(); g.globalAlpha *= a;
    const X = 700, Y = 90, W = 520, H = 900;
    const shift = eio(seg(t, 22.6, 23.3)) * 360;           // the phone moves aside for the manager's view
    g.save(); g.translate(-shift, 0);
    phone(g, X, Y, W, H);
    const ix = X + 34, iw = W - 68;
    // the course, lesson after lesson
    const ca = 1 - seg(t, 20.2, 20.5);
    if (ca > 0) {
        g.save(); g.globalAlpha *= ca;
        mono(g, 'MES FORMATIONS', ix, Y + 82, 13, PAL.mute);
        txt(g, 'Factures fournisseurs', ix, Y + 130, 30, { fam: 'serif' });
        const pr = lerp(0.25, 0.8, eio(seg(t, 16.6, 19.6)));
        bar(g, ix, Y + 170, iw, 10); bar(g, ix, Y + 170, iw * pr, 10, PAL.accent); mono(g, `${Math.round(pr * 100)} %`, ix + iw, Y + 200, 13, PAL.accent, 'right');
        ['Saisir une facture', 'Les comptes à utiliser', 'Créer un avoir', 'Rapprocher la commande', 'Quiz final'].forEach((name, i) => {
            const y = Y + 240 + i * 96, done = t > 16.7 + i * 0.7 && i < 4, cur = !done && (i === 0 || t > 16.7 + (i - 1) * 0.7) && i < 4;
            E.panel(g, ix, y, iw, 80, { r: 16, fill: PAL.surf2, cheap: true, stroke: cur ? rgba(PAL.accent, 0.6) : PAL.line });
            g.fillStyle = done ? PAL.accent : cur ? rgba(PAL.accent, 0.25) : PAL.surf3; g.beginPath(); g.arc(ix + 40, y + 40, 16, 0, TAU); g.fill();
            if (done) { g.strokeStyle = '#fff'; g.lineWidth = 3.5; g.beginPath(); g.moveTo(ix + 32, y + 40); g.lineTo(ix + 38, y + 46); g.lineTo(ix + 49, y + 34); g.stroke(); }
            txt(g, name, ix + 72, y + 41, 21, { wt: done || cur ? 600 : 500, c: done || cur ? PAL.text : PAL.mute });
        });
        g.restore();
    }
    // the quiz passed, the certificate
    const qa = seg(t, 20.2, 20.6);
    if (qa > 0) {
        g.save(); g.globalAlpha *= qa;
        const sc = Math.round(90 * eo(seg(t, 20.3, 21.1)));
        txt(g, `${sc} %`, X + W / 2, Y + 240, 96, { wt: 600, align: 'center' });
        chip(g, '✓ QUIZ RÉUSSI', X + W / 2 - 90, Y + 330, 17, { solid: true, a: seg(t, 21.1, 21.3) });
        const ck = pop(t, 21.4, 0.5);
        if (ck > 0) {
            g.save(); g.globalAlpha *= clamp(ck * 2); const cy = Y + 400 + (1 - ck) * 40;
            E.panel(g, ix, cy, iw, 380, { r: 18, fill: PAL.surf2, cheap: true });
            g.strokeStyle = rgba(PAL.accent, 0.6); g.lineWidth = 2; rr(g, ix + 14, cy + 14, iw - 28, 352, 12); g.stroke();
            mono(g, 'ATTESTATION', X + W / 2, cy + 60, 14, PAL.accent, 'center');
            txt(g, 'Awa Diallo', X + W / 2, cy + 140, 42, { fam: 'serif', align: 'center' });
            txt(g, 'Factures fournisseurs', X + W / 2, cy + 200, 21, { wt: 600, align: 'center' });
            mono(g, 'VÉRIFIABLE EN LIGNE', X + W / 2, cy + 300, 13, PAL.mute, 'center');
            g.restore();
        }
        g.restore();
    }
    g.restore();
    // her manager sees it, in the team's tracking
    const ma = seg(t, 22.9, 23.4);
    if (ma > 0) {
        g.save(); g.globalAlpha *= ma; const mx = 1000, my = 240;
        E.panel(g, mx, my, 760, 520, { r: 20, fill: PAL.surf });
        mono(g, 'SUIVI DE MON ÉQUIPE · RESPONSABLE', mx + 30, my + 40, 13, PAL.mute);
        txt(g, 'Comptabilité', mx + 30, my + 90, 30, { fam: 'serif' });
        [['Awa', 1, 'TERMINÉ'], ['Moussa', 1, 'TERMINÉ'], ['Fatou', 0.6, 'EN COURS'], ['Kofi', 0.1, 'EN RETARD']].forEach(([name, p, st], i) => {
            const y = my + 140 + i * 86, hl = i === 0 && t > 23.9;
            E.panel(g, mx + 30, y, 700, 68, { r: 14, fill: PAL.surf2, cheap: true, stroke: hl ? rgba(PAL.accent, 0.7) : PAL.line });
            txt(g, name, mx + 60, y + 35, 21, { wt: 600 });
            bar(g, mx + 200, y + 30, 300, 9); bar(g, mx + 200, y + 30, 300 * (i === 0 ? lerp(0.8, 1, eio(seg(t, 23.6, 24.2))) : p), 9, st === 'EN RETARD' ? PAL.mute : PAL.accent);
            chip(g, i === 0 && t < 24.0 ? 'EN COURS' : st, mx + 540, y + 34, 13, { solid: st === 'TERMINÉ' && (i > 0 || t >= 24.0) });
        });
        g.restore();
    }
    g.restore();
}

// ───────── 4 · the title (26–33) ─────────
function finale(g, t) {
    if (t < 25.9) return;
    const a = seg(t, 26.0, 26.5);
    g.save(); g.globalAlpha *= a;
    for (let i = 0; i < 15; i++) {
        const c = i % 5, r = Math.floor(i / 5), x = 120 + c * 344, y = 170 + r * 250, on = eo(seg(t, 26.1 + i * 0.06, 26.5 + i * 0.06));
        g.save(); g.globalAlpha *= 0.1 + 0.1 * on; figure(g, x + 150, y + 200, 160); g.restore();
    }
    const gr = g.createRadialGradient(960, 520, 50, 960, 520, 760); gr.addColorStop(0, rgba(PAL.bg0, 0.97)); gr.addColorStop(0.6, rgba(PAL.bg0, 0.7)); gr.addColorStop(1, rgba(PAL.bg0, 0));
    g.fillStyle = gr; g.fillRect(0, 0, 1920, 1080);
    const name = 'Apprenants';
    g.save(); g.font = serif(150, true); g.textBaseline = 'alphabetic';
    const w = g.measureText(name).width; let cx = 960 - w / 2;
    [...name].forEach((ch, i) => { const k = eo(seg(t, 26.15 + i * 0.04, 26.45 + i * 0.04)); g.globalAlpha = a * k; g.fillStyle = PAL.accent; g.font = serif(150, true); g.fillText(ch, cx, 560 - (1 - k) * 20); cx += g.measureText(ch).width; });
    g.restore();
    txt(g, 'Vos équipes apprennent au moment où elles en ont besoin.', 960, 655, 38, { c: PAL.dim, align: 'center', a: eo(seg(t, 27.3, 27.8)) });
    g.restore();
}

function cam(t) {
    let x = 960, y = 520, z = 1;
    z = lerp(z, 1.08, eio(seg(t, 0, 3.4)) * (1 - eio(seg(t, 3.5, 3.9))));
    const typing = eio(seg(t, 4.3, 5.0)) * (1 - eio(seg(t, 6.3, 6.9)));         // on what she types
    y = lerp(y, 760, typing); z = lerp(z, 1.18, typing);
    const vid = eio(seg(t, 9.6, 10.4)) * (1 - eio(seg(t, 11.5, 12.0)));        // the video jumps to 01:24
    x = lerp(x, 760, vid); y = lerp(y, 640, vid); z = lerp(z, 1.22, vid);
    const cr = eio(seg(t, 14.6, 15.2)) * (1 - eio(seg(t, 15.6, 16.0)));        // the creators get the question
    x = lerp(x, 1360, cr); y = lerp(y, 640, cr); z = lerp(z, 1.18, cr);
    z = lerp(z, 1.05, eio(seg(t, 16.3, 19.8)) * (1 - seg(t, 19.9, 20.2)));
    const tm = eio(seg(t, 23.6, 24.2)) * (1 - eio(seg(t, 25.2, 25.8)));        // Awa, finished, in her team
    x = lerp(x, 1250, tm); y = lerp(y, 420, tm); z = lerp(z, 1.2, tm);
    if (t > 26.0) z = Math.exp(lerp(Math.log(1.22), 0, eio(seg(t, 26.0, 29.5))));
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
    stuck(g, t); assistant(g, t); mobile(g, t); finale(g, t);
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
    if (t > 26.6) out.push({ id: 'title', text: 'Apprenants', x0: 560, y0: 420, x1: 1360, y1: 590 });
    if (t > 27.8) out.push({ id: 'sub', text: 'Vos équipes apprennent au moment où elles en ont besoin.', x0: 420, y0: 625, x1: 1500, y1: 685 });
    return out;
}
export function events() {
    const ev = [], add = (t, type, k = 0) => ev.push({ t: +t.toFixed(3), type, k });
    add(0.3, 'drop'); add(0.45, 'tick'); add(0.5, 'step'); add(2.0, 'q', 0);
    add(3.8, 'whoosh'); for (let i = 0; i < 26; i++) add(4.4 + i * 0.077, 'key', i); add(6.6, 'notif', 0);
    for (let i = 0; i < 20; i++) add(7.6 + i * 0.08, 'key', i); add(9.4, 'glass', 2); add(10.3, 'flick'); add(11.0, 'tap');
    add(12.2, 'notif', 1); add(14.0, 'whoosh'); add(14.8, 'pop');
    add(16.1, 'whoosh'); for (let i = 0; i < 4; i++) add(16.7 + i * 0.7, 'glass', i);
    add(20.2, 'whoosh'); for (let i = 0; i < 8; i++) add(20.3 + i * 0.1, 'tick', i); add(21.15, 'glass', 4); add(21.4, 'land'); add(22.9, 'whoosh'); add(24.0, 'chime');
    add(26.0, 'shimmer'); for (let i = 0; i < 10; i++) add(26.15 + i * 0.04, 'key', i); add(26.2, 'chime');
    for (const id in START) ev.push({ t: START[id], type: 'voice', k: id });
    return ev.sort((a, b) => a.t - b.t);
}
