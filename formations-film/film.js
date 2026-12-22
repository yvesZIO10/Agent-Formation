// film.js — « Formations », the film of the product page. render(g, t) is deterministic; t is film time.
// Same art direction as the module films (Agents Live, SOP Studio, Capsules): DemoBox's Dark Tech Keynote engine.
// Story: tutorials somewhere, who was trained? → a course (modules, lessons, quiz) → assigned to a team, with a due
// date and reminders → who started, finished, is late → the quiz passed, a certificate anyone can check → the software
// changes: only the touched chapters are filmed again, and wait for your approval → title.
import * as E from './engine.js';
import { clamp, lerp, seg, eo, eio, back, TAU } from './lib.js';
import { pointer, ripple, mono, bar } from './hero.js';

const { PAL, rr, font, rgba } = E;
export const DUR = 37.0;
const serif = (px, it = false) => `${it ? 'italic ' : ''}400 ${px}px ${E.FONT.serif}`;
const pop = (t, a, d = 0.3) => back(seg(t, a, a + d), 1.3);
const fade = (t, a, b, i = 0.3, o = 0.3) => Math.min(seg(t, a, a + i), 1 - seg(t, b - o, b));

// ───────── the voice ─────────
export const START = { l01: 0.3, l02: 4.5, l03: 9.9, l04: 13.6, l05: 17.4, l06: 22.7, l07: 27.1, l08: 30.8, l09: 31.8 };
let ENV = {}, LINES = [];
export function setVoice(env, lines) { ENV = env; LINES = lines; }
const dur = (id) => (ENV[id]?.length ?? 0) / 24;
function level(t) { let v = 0; for (const id in START) { const k = Math.floor((t - START[id]) * 24), e = ENV[id]; if (e && k >= 0 && k < e.length) v = Math.max(v, e[k]); } return v; }
const CUTS = [4.4, 9.8, 13.5, 17.3, 22.6, 30.7];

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


// a video thumbnail: a little screen with a play mark
function thumb(g, x, y, w, h, o = {}) {
    const { a = 1, label = null, rot = 0 } = o;
    if (a <= 0) return;
    g.save(); g.globalAlpha *= a; g.translate(x + w / 2, y + h / 2); g.rotate(rot); g.translate(-w / 2, -h / 2);
    E.panel(g, 0, 0, w, h, { r: 10, fill: PAL.surf2, cheap: true });
    for (let r = 0; r < 3; r++) bar(g, 16, 18 + r * 18, (w - 60) * (0.5 + 0.2 * ((r + 1) % 2)), 7);
    g.fillStyle = rgba(PAL.text, 0.75); g.beginPath(); g.moveTo(w / 2 - 10, h / 2 - 2); g.lineTo(w / 2 + 12, h / 2 + 10); g.lineTo(w / 2 - 10, h / 2 + 22); g.closePath(); g.fill();
    if (label) mono(g, label, 0, h + 22, 12, PAL.mute);
    g.restore();
}
function folder(g, x, y, w, h, name, a = 1) {
    if (a <= 0) return;
    g.save(); g.globalAlpha *= a;
    g.fillStyle = rgba(PAL.text, 0.1); rr(g, x, y, w * 0.4, 30, 8); g.fill();
    E.panel(g, x, y + 16, w, h - 16, { r: 14, fill: PAL.surf, cheap: true });
    mono(g, name, x + 20, y + 48, 13, PAL.mute);
    g.restore();
}

// ───────── 1 · the tutorials, somewhere; who was trained? (0–4.4) ─────────
function scattered(g, t) {
    if (t > 4.8) return;
    const gather = eio(seg(t, 4.0, 4.6));
    g.save(); g.globalAlpha *= 1 - gather;
    const F = [[180, 200, 'TUTOS_2023'], [760, 160, 'PARTAGE / COMPTA'], [1340, 220, 'À TRIER']];
    F.forEach(([x, y, name], i) => {
        const k = pop(t, 0.3 + i * 0.25, 0.4);
        folder(g, x, y + (1 - k) * 30, 420, 300, name, clamp(k * 2));
        for (let j = 0; j < 3; j++) thumb(g, x + 30 + (j % 2) * 190, y + 90 + Math.floor(j / 2) * 100 + (1 - k) * 30, 170, 80, { a: clamp(k * 2), rot: (j - 1) * 0.04 });
    });
    // « Mais qui a vraiment été formé ? »
    const floor = 860;
    g.fillStyle = PAL.faint; g.fillRect(420, floor, 1080, 2);
    for (let i = 0; i < 5; i++) {
        const x = 560 + i * 200, a = clamp(pop(t, 1.9 + i * 0.08, 0.3) * 2);
        figure(g, x, floor, 150, { a });
        const q = pop(t, 2.6 + i * 0.1, 0.3);
        if (q > 0) txt(g, '?', x, floor - 190 - q * 10, 40, { wt: 600, c: PAL.mute, align: 'center', a: clamp(q * 2) });
    }
    g.restore();
    if (t > 4.0) E.glow(g, 960, 480, 460 * eo(seg(t, 4.05, 4.6)), PAL.accent, 0.25 * (1 - seg(t, 4.55, 5.1)));
}

// ───────── 2 · the course, the team, the tracking, the certificate (4.4–22.6) ─────────
const WIN = { x: 230, y: 110, w: 1460, h: 780 };
const COURSE = [
    ['MODULE 1 · LA SAISIE', [['VIDÉO', 'Saisir une facture'], ['LECTURE', 'Les comptes à utiliser']]],
    ['MODULE 2 · LE CONTRÔLE', [['VIDÉO', 'Rapprocher la commande'], ['VIDÉO', 'Valider le paiement']]],
];
const LEARNERS = [['Awa', 1.0, 'TERMINÉ'], ['Moussa', 1.0, 'TERMINÉ'], ['Fatou', 0.62, 'EN COURS'], ['Yao', 0.35, 'EN COURS'], ['Kofi', 0.08, 'EN RETARD'], ['Mariam', 0, 'EN RETARD']];
function platform(g, t) {
    if (t < 4.3 || t > 23.0) return;
    const open = eio(seg(t, 4.4, 4.9)), out = eio(seg(t, 22.5, 22.95));
    g.save(); g.globalAlpha *= open * (1 - out);
    const s = lerp(0.96, 1, open); g.translate(960, 500); g.scale(s, s); g.translate(-960, -500);
    E.panel(g, WIN.x, WIN.y, WIN.w, WIN.h, { r: 22, fill: PAL.surf });
    g.fillStyle = PAL.line; g.fillRect(WIN.x, WIN.y + 70, WIN.w, 1);
    orb(g, WIN.x + 40, WIN.y + 35, 13, level(t) * 0.5, 1);
    txt(g, 'Formations', WIN.x + 66, WIN.y + 36, 20, { wt: 600 });
    const tab = t < 9.8 ? 'CONTENU' : t < 13.5 ? 'ASSIGNER' : t < 17.3 ? 'SUIVI' : 'ATTESTATIONS';
    mono(g, 'FACTURES FOURNISSEURS · ' + tab, WIN.x + 200, WIN.y + 37, 15, PAL.mute);

    // — the course: modules, lessons, quiz (4.5–9.8)
    const ca = fade(t, 4.6, 9.9, 0.3, 0.3);
    if (ca > 0) {
        g.save(); g.globalAlpha *= ca;
        txt(g, 'Saisie des factures fournisseurs', WIN.x + 70, WIN.y + 130, 40, { fam: 'serif', a: seg(t, 4.8, 5.3) });
        let y = WIN.y + 190;
        COURSE.forEach(([mod, lessons], i) => {
            const k = pop(t, 7.35 + i * 0.25, 0.35); if (k <= 0) { y += 70 + lessons.length * 66; return; }
            g.save(); g.globalAlpha *= clamp(k * 2); g.translate((1 - k) * -30, 0);
            mono(g, mod, WIN.x + 70, y + 20, 15, PAL.accent);
            lessons.forEach(([kind, name], j) => {
                const lk = pop(t, 8.15 + i * 0.2 + j * 0.12, 0.3), ly = y + 46 + j * 66;
                g.save(); g.globalAlpha *= clamp(lk * 2);
                E.panel(g, WIN.x + 70, ly, 820, 54, { r: 12, fill: PAL.surf2, cheap: true });
                if (kind === 'VIDÉO') { g.fillStyle = PAL.accent; g.beginPath(); g.moveTo(WIN.x + 96, ly + 16); g.lineTo(WIN.x + 114, ly + 27); g.lineTo(WIN.x + 96, ly + 38); g.closePath(); g.fill(); }
                else { g.strokeStyle = PAL.mute; g.lineWidth = 2; g.strokeRect(WIN.x + 94, ly + 15, 20, 24); }
                txt(g, name, WIN.x + 136, ly + 28, 20, { wt: 500 });
                mono(g, kind, WIN.x + 860, ly + 28, 12, PAL.mute, 'right');
                g.restore();
            });
            g.restore();
            y += 70 + lessons.length * 66;
        });
        // the quiz
        const qk = pop(t, 9.0, 0.35);
        if (qk > 0) { g.save(); g.globalAlpha *= clamp(qk * 2); E.panel(g, WIN.x + 70, y, 820, 64, { r: 12, fill: rgba(PAL.accent, 0.08), cheap: true, stroke: rgba(PAL.accent, 0.5) }); txt(g, 'Quiz final', WIN.x + 100, y + 33, 21, { wt: 600 }); chip(g, 'RÉUSSITE À 80 %', WIN.x + 690, y + 32, 13); g.restore(); }
        // the course card, on the right
        const cc = seg(t, 5.0, 5.6);
        g.save(); g.globalAlpha *= cc; E.panel(g, WIN.x + 960, WIN.y + 190, 420, 460, { r: 18, fill: PAL.surf2, cheap: true });
        g.fillStyle = PAL.bg1; rr(g, WIN.x + 980, WIN.y + 210, 380, 214, 12); g.fill();
        g.fillStyle = PAL.accent; g.beginPath(); g.arc(WIN.x + 1170, WIN.y + 317, 30, 0, TAU); g.fill();
        g.fillStyle = '#fff'; g.beginPath(); g.moveTo(WIN.x + 1160, WIN.y + 302); g.lineTo(WIN.x + 1184, WIN.y + 317); g.lineTo(WIN.x + 1160, WIN.y + 332); g.closePath(); g.fill();
        txt(g, '2 modules · 4 leçons · 1 quiz', WIN.x + 984, WIN.y + 460, 19, { c: PAL.dim });
        bar(g, WIN.x + 984, WIN.y + 500, 340, 9); bar(g, WIN.x + 984, WIN.y + 528, 240, 9);
        g.restore();
        g.restore();
    }

    // — assign it: a team, a due date, reminders (9.8–13.5)
    const aa = fade(t, 9.85, 13.6, 0.3, 0.3);
    if (aa > 0) {
        g.save(); g.globalAlpha *= aa;
        txt(g, 'Assigner la formation', WIN.x + 70, WIN.y + 130, 34, { fam: 'serif' });
        // the team
        const tk = pop(t, 10.6, 0.4);
        g.save(); g.globalAlpha *= clamp(tk * 2);
        E.panel(g, WIN.x + 70, WIN.y + 190, 620, 300, { r: 18, fill: PAL.surf2, cheap: true, stroke: rgba(PAL.accent, 0.5 * tk) });
        mono(g, 'ÉQUIPE', WIN.x + 100, WIN.y + 226, 14, PAL.mute); txt(g, 'Comptabilité', WIN.x + 100, WIN.y + 268, 28, { wt: 600 });
        for (let i = 0; i < 8; i++) { const k = eo(seg(t, 10.8 + i * 0.06, 11.1 + i * 0.06)); g.strokeStyle = PAL.text; g.lineWidth = 3; g.globalAlpha = aa * k; g.beginPath(); g.arc(WIN.x + 126 + (i % 4) * 80, WIN.y + 340 + Math.floor(i / 4) * 80, 24, 0, TAU); g.stroke(); }
        g.restore();
        // the due date
        const dk = pop(t, 11.55, 0.4);
        g.save(); g.globalAlpha *= clamp(dk * 2);
        E.panel(g, WIN.x + 760, WIN.y + 190, 600, 130, { r: 18, fill: PAL.surf2, cheap: true });
        mono(g, 'ÉCHÉANCE', WIN.x + 790, WIN.y + 226, 14, PAL.mute); txt(g, 'Vendredi 18 décembre', WIN.x + 790, WIN.y + 274, 28, { wt: 600 });
        g.restore();
        // the reminders
        ['Relance · J-7', 'Relance · J-3', 'Relance · la veille'].forEach((r, i) => {
            const k = pop(t, 12.45 + i * 0.18, 0.35); if (k <= 0) return;
            const y = WIN.y + 350 + i * 82;
            g.save(); g.globalAlpha *= clamp(k * 2); g.translate((1 - k) * 30, 0);
            E.panel(g, WIN.x + 760, y, 600, 66, { r: 14, fill: PAL.surf2, cheap: true });
            g.fillStyle = PAL.accent; g.beginPath(); g.arc(WIN.x + 800, y + 33, 16, 0, TAU); g.fill();
            txt(g, r, WIN.x + 832, y + 34, 21, { wt: 500 });
            g.restore();
        });
        g.restore();
    }

    // — follow: started, finished, late (13.5–17.3)
    const fa = fade(t, 13.55, 17.4, 0.3, 0.3);
    if (fa > 0) {
        g.save(); g.globalAlpha *= fa;
        txt(g, 'Suivi · Comptabilité', WIN.x + 70, WIN.y + 130, 34, { fam: 'serif' });
        LEARNERS.forEach(([name, p, state], i) => {
            const k = pop(t, 13.7 + i * 0.1, 0.3), y = WIN.y + 190 + i * 88;
            if (k <= 0) return;
            const hl = state === 'TERMINÉ' ? seg(t, 15.1, 15.4) : state === 'EN RETARD' ? seg(t, 16.1, 16.4) : seg(t, 14.3, 14.6);
            g.save(); g.globalAlpha *= clamp(k * 2);
            E.panel(g, WIN.x + 70, y, 1320, 70, { r: 14, fill: PAL.surf2, cheap: true, stroke: hl > 0.5 ? rgba(PAL.accent, 0.55) : PAL.line });
            g.strokeStyle = PAL.text; g.lineWidth = 3; g.beginPath(); g.arc(WIN.x + 110, y + 35, 17, 0, TAU); g.stroke();
            txt(g, name, WIN.x + 146, y + 36, 22, { wt: 600 });
            bar(g, WIN.x + 380, y + 30, 640, 10); bar(g, WIN.x + 380, y + 30, 640 * p * eo(seg(t, 13.8 + i * 0.1, 14.6 + i * 0.1)), 10, state === 'TERMINÉ' ? PAL.accent : state === 'EN RETARD' ? PAL.mute : rgba(PAL.accent, 0.5));
            chip(g, state, WIN.x + 1110, y + 35, 14, { solid: state === 'TERMINÉ', a: 1 });
            g.restore();
        });
        g.restore();
    }

    // — the quiz passed; the certificate; anyone can check it (17.3–22.6)
    const ce = fade(t, 17.35, 22.7, 0.3, 0.3);
    if (ce > 0) {
        g.save(); g.globalAlpha *= ce;
        // the score
        const sc = Math.round(85 * eo(seg(t, 17.5, 18.4)));
        g.save(); g.globalAlpha *= 1 - seg(t, 18.9, 19.3);
        txt(g, `${sc} %`, 960, 420, 150, { wt: 600, align: 'center' }); chip(g, '✓ QUIZ RÉUSSI', 860, 540, 18, { a: seg(t, 18.4, 18.6), solid: true });
        g.restore();
        // the certificate
        const ck = pop(t, 19.0, 0.5);
        if (ck > 0) {
            g.save(); g.globalAlpha *= clamp(ck * 2); const x = WIN.x + 140, y = WIN.y + 150 + (1 - ck) * 40;
            E.panel(g, x, y, 700, 480, { r: 16, fill: PAL.surf });
            g.strokeStyle = rgba(PAL.accent, 0.6); g.lineWidth = 2; rr(g, x + 18, y + 18, 664, 444, 10); g.stroke();
            mono(g, 'ATTESTATION', x + 350, y + 80, 16, PAL.accent, 'center');
            txt(g, 'Awa Diallo', x + 350, y + 170, 52, { fam: 'serif', align: 'center' });
            txt(g, 'a suivi et réussi', x + 350, y + 230, 20, { c: PAL.dim, align: 'center' });
            txt(g, 'Saisie des factures fournisseurs', x + 350, y + 275, 26, { wt: 600, align: 'center' });
            mono(g, 'CODE · DBX-7Q4K-2M9P', x + 350, y + 400, 15, PAL.mute, 'center');
            g.restore();
        }
        // anyone checks it online
        const vk = pop(t, 20.35, 0.45);
        if (vk > 0) {
            g.save(); g.globalAlpha *= clamp(vk * 2); const x = WIN.x + 900, y = WIN.y + 230 + (1 - vk) * 30;
            E.panel(g, x, y, 460, 320, { r: 16, fill: PAL.surf2, cheap: true });
            g.fillStyle = PAL.surf3; rr(g, x + 24, y + 24, 412, 44, 22); g.fill(); mono(g, 'VÉRIFIER · DBX-7Q4K-2M9P', x + 46, y + 47, 13, PAL.dim);
            const ok = pop(t, 21.0, 0.4);
            g.save(); g.globalAlpha *= clamp(ok * 2);
            g.fillStyle = PAL.accent; g.beginPath(); g.arc(x + 230, y + 160, 44 * ok, 0, TAU); g.fill();
            g.strokeStyle = '#fff'; g.lineWidth = 7; g.lineCap = 'round'; g.beginPath(); g.moveTo(x + 210, y + 160); g.lineTo(x + 225, y + 176); g.lineTo(x + 252, y + 144); g.stroke();
            txt(g, 'Attestation valide', x + 230, y + 245, 26, { wt: 600, align: 'center' }); txt(g, 'Awa Diallo · 11 décembre', x + 230, y + 282, 18, { c: PAL.mute, align: 'center' });
            g.restore(); g.restore();
        }
        g.restore();
    }
    g.restore();
}

// ───────── 3 · the software changes: only the touched chapters, waiting for you (22.6–30.7) ─────────
const CHAPS = ['Ouvrir le module achats', 'Saisir l\'en-tête', 'Saisir les lignes', 'Rapprocher la commande', 'Valider la facture'];
const TOUCHED = [1, 3];
function update(g, t) {
    if (t < 22.5 || t > 31.0) return;
    const a = fade(t, 22.6, 30.9, 0.35, 0.35);
    g.save(); g.globalAlpha *= a;
    // the software, version 2: a screen that changed
    const vk = pop(t, 22.75, 0.45);
    g.save(); g.globalAlpha *= clamp(vk * 2);
    E.panel(g, 160, 170, 560, 400, { r: 16, fill: PAL.surf, cheap: true });
    g.fillStyle = PAL.surf2; g.fillRect(160, 170, 560, 44); mono(g, 'ERP', 184, 193, 13, PAL.mute); chip(g, 'NOUVELLE VERSION', 520, 192, 12, { solid: true, a: seg(t, 23.0, 23.3) });
    for (let r = 0; r < 7; r++) bar(g, 190, 250 + r * 40, r === 2 || r === 4 ? 420 : 260, 10, (r === 2 || r === 4) && t > 23.3 ? rgba(PAL.accent, 0.4) : null);
    g.restore();
    // the chapters: the agent replays them; only the touched ones are filmed again
    CHAPS.forEach((name, i) => {
        const k = pop(t, 23.0 + i * 0.12, 0.35); if (k <= 0) return;
        const x = 800, y = 170 + i * 92, touched = TOUCHED.includes(i);
        const scan = t > 23.9 + i * 0.25;
        const film = touched ? seg(t, 25.1 + TOUCHED.indexOf(i) * 0.35, 26.4 + TOUCHED.indexOf(i) * 0.35) : 0;
        g.save(); g.globalAlpha *= clamp(k * 2);
        E.panel(g, x, y, 960, 74, { r: 14, fill: PAL.surf2, cheap: true, stroke: touched && scan ? rgba(PAL.accent, 0.6) : PAL.line });
        txt(g, `${i + 1}`, x + 34, y + 38, 20, { wt: 700, c: touched && scan ? PAL.accent : PAL.mute, align: 'center' });
        txt(g, name, x + 66, y + 38, 22, { wt: 500 });
        if (scan) {
            if (!touched) mono(g, 'INCHANGÉ', x + 930, y + 38, 13, PAL.mute, 'right');
            else if (film < 1) { mono(g, film > 0 ? 'FILMÉ À NOUVEAU…' : 'ÉCRAN CHANGÉ', x + 930, y + 38, 13, PAL.accent, 'right'); if (film > 0) { bar(g, x + 520, y + 34, 200, 6); bar(g, x + 520, y + 34, 200 * film, 6, PAL.accent); } }
            else { const ok = t > 29.65; chip(g, ok ? '✓ VALIDÉ' : 'ATTEND VOTRE ACCORD', x + (ok ? 790 : 680), y + 38, 13, { solid: ok }); }
        }
        g.restore();
    });
    // « avant de remplacer l'ancienne vidéo »: the old one stays, the button
    const wk = seg(t, 27.4, 27.8);
    if (wk > 0) {
        g.save(); g.globalAlpha *= wk;
        txt(g, 'Vos équipes gardent l\'ancienne vidéo jusqu\'à votre accord.', 800, 680, 20, { c: PAL.mute });
        const press = Math.exp(-(((t - 29.6) / 0.06) ** 2)), bx = 1500, by = 650;
        g.save(); g.translate(bx + 130, by + 28); g.scale(1 - 0.06 * press, 1 - 0.06 * press); g.translate(-bx - 130, -by - 28);
        g.fillStyle = PAL.accent; rr(g, bx, by, 260, 56, 12); g.fill(); txt(g, 'Valider 2 chapitres', bx + 130, by + 29, 19, { wt: 600, c: '#fff', align: 'center' }); g.restore();
        if (t > 28.6 && t < 30.4) { const p = eio(seg(t, 28.6, 29.5)); pointer(g, lerp(1700, bx + 150, p), lerp(950, by + 30, p), 1.1, press); }
        ripple(g, bx + 155, by + 34, t, 29.62);
        g.restore();
    }
    g.restore();
}

// ───────── 4 · the title (30.7–37) ─────────
function finale(g, t) {
    if (t < 30.6) return;
    const a = seg(t, 30.7, 31.2);
    g.save(); g.globalAlpha *= a;
    for (let i = 0; i < 15; i++) {
        const c = i % 5, r = Math.floor(i / 5), x = 120 + c * 344, y = 170 + r * 250, on = eo(seg(t, 30.8 + i * 0.06, 31.2 + i * 0.06));
        g.save(); g.globalAlpha *= 0.1 + 0.1 * on; thumb(g, x, y, 316, 190); g.restore();
    }
    const gr = g.createRadialGradient(960, 520, 50, 960, 520, 760); gr.addColorStop(0, rgba(PAL.bg0, 0.97)); gr.addColorStop(0.6, rgba(PAL.bg0, 0.7)); gr.addColorStop(1, rgba(PAL.bg0, 0));
    g.fillStyle = gr; g.fillRect(0, 0, 1920, 1080);
    const name = 'Formations';
    g.save(); g.font = serif(150, true); g.textBaseline = 'alphabetic';
    const w = g.measureText(name).width; let cx = 960 - w / 2;
    [...name].forEach((ch, i) => { const k = eo(seg(t, 30.8 + i * 0.04, 31.1 + i * 0.04)); g.globalAlpha = a * k; g.fillStyle = PAL.accent; g.font = serif(150, true); g.fillText(ch, cx, 560 - (1 - k) * 20); cx += g.measureText(ch).width; });
    g.restore();
    txt(g, 'Vos tutos deviennent des formations, toujours à jour.', 960, 655, 40, { c: PAL.dim, align: 'center', a: eo(seg(t, 31.8, 32.3)) });
    g.restore();
}

// ───────── the camera ─────────
function cam(t) {
    let x = 960, y = 520, z = 1;
    z = lerp(z, 1.06, eio(seg(t, 0, 3.9)) * (1 - eio(seg(t, 4.0, 4.4))));
    const crs = eio(seg(t, 7.2, 9.0)) * (1 - eio(seg(t, 9.3, 9.8)));             // down the course
    x = lerp(x, 760, crs); y = lerp(y, 560, crs); z = lerp(z, 1.12, crs);
    const rem = eio(seg(t, 12.2, 12.9)) * (1 - eio(seg(t, 13.1, 13.5)));         // on the reminders
    x = lerp(x, 1250, rem); y = lerp(y, 560, rem); z = lerp(z, 1.15, rem);
    const late = eio(seg(t, 15.9, 16.5)) * (1 - eio(seg(t, 16.9, 17.3)));        // on who is late
    y = lerp(y, 760, late); z = lerp(z, 1.14, late);
    const ver = eio(seg(t, 20.3, 21.0)) * (1 - eio(seg(t, 22.0, 22.5)));         // anyone can check
    x = lerp(x, 1330, ver); y = lerp(y, 500, ver); z = lerp(z, 1.2, ver);
    const ch = eio(seg(t, 24.0, 25.0)) * (1 - eio(seg(t, 27.2, 27.8)));          // the chapters touched
    x = lerp(x, 1280, ch); y = lerp(y, 420, ch); z = lerp(z, 1.14, ch);
    const ok = eio(seg(t, 28.5, 29.3)) * (1 - eio(seg(t, 30.0, 30.6)));          // your approval
    x = lerp(x, 1440, ok); y = lerp(y, 600, ok); z = lerp(z, 1.2, ok);
    if (t > 30.7) z = Math.exp(lerp(Math.log(1.22), 0, eio(seg(t, 30.7, 34.2))));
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
    scattered(g, t); platform(g, t); update(g, t); finale(g, t);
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
    if (t > 31.3) out.push({ id: 'title', text: 'Formations', x0: 560, y0: 420, x1: 1360, y1: 590 });
    if (t > 32.3) out.push({ id: 'sub', text: 'Vos tutos deviennent des formations, toujours à jour.', x0: 460, y0: 625, x1: 1460, y1: 685 });
    return out;
}
export function events() {
    const ev = [], add = (t, type, k = 0) => ev.push({ t: +t.toFixed(3), type, k });
    [0.3, 0.55, 0.8].forEach((t, i) => add(t, 'drop', i)); for (let i = 0; i < 5; i++) add(1.9 + i * 0.08, 'step'); for (let i = 0; i < 5; i++) add(2.6 + i * 0.1, 'q', i);
    add(4.0, 'shimmer'); add(4.4, 'ignite');
    add(4.8, 'whoosh'); [7.35, 7.6].forEach((t, i) => add(t, 'drop', i + 3)); for (let i = 0; i < 4; i++) add(8.15 + i * 0.12, 'tick', i); add(9.0, 'glass', 2);
    add(9.85, 'whoosh'); add(10.6, 'pop'); add(11.55, 'pop', 1); for (let i = 0; i < 3; i++) add(12.45 + i * 0.18, 'notif', i % 2);
    add(13.55, 'whoosh'); LEARNERS.forEach((_, i) => add(13.7 + i * 0.1, 'tick', i));
    add(17.35, 'whoosh'); for (let i = 0; i < 8; i++) add(17.5 + i * 0.1, 'key', i); add(18.45, 'glass', 4); add(19.0, 'land'); add(20.35, 'flick'); add(21.0, 'chime');
    add(22.6, 'whooshLong'); add(23.0, 'pop', 2); CHAPS.forEach((_, i) => add(23.9 + i * 0.25, 'tick', i)); TOUCHED.forEach((_, i) => add(25.1 + i * 0.35, 'glass', i + 1));
    add(29.6, 'mouse'); add(29.62, 'tap'); add(29.7, 'glass', 3);
    add(30.7, 'shimmer'); for (let i = 0; i < 10; i++) add(30.8 + i * 0.04, 'key', i); add(30.85, 'chime');
    for (const id in START) ev.push({ t: START[id], type: 'voice', k: id });
    return ev.sort((a, b) => a.t - b.t);
}
