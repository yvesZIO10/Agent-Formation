// film.js — « Agents Live », the film of the product page (TREATMENT.md). render(g, t) is deterministic.
// The landing's art direction: DemoBox's Dark Tech Keynote engine (engine.js), one accent (the agent), stick figures.
import * as E from './engine.js';
import { clamp, lerp, seg, eo, eio, back, mulberry, TAU } from './lib.js';
import { drawERP, erpBuf, curTrack, pressAt, CLICKS, pointer, ripple, mono, bar } from './hero.js';

const { PAL, rr, font, rgba } = E;
// v2 (04/12, the founder: « trop de pauses, il faut du rythme »): the scenes keep their story time s; the film's
// clock t runs through them at the pace of the voice (KEYS, film → story, piecewise linear), with a punch on each cut.
const KEYS = [[0, 0], [10.3, 9.95], [10.95, 11.0], [12.6, 12.0], [15.4, 14.8], [20.0, 20.2], [24.7, 24.6], [26.45, 25.4], [27.15, 26.2], [31.2, 32.6], [31.6, 33.15], [35.25, 37.6], [35.6, 38.3], [39.7, 43.6], [44.0, 48.2], [48.9, 53.6]];
const pw = (x, a, b) => { for (let i = 1; i < KEYS.length; i++) if (x <= KEYS[i][a] || i === KEYS.length - 1) { const [p, q] = [KEYS[i - 1], KEYS[i]]; return p[b] + (q[b] - p[b]) * clamp((x - p[a]) / (q[a] - p[a])); } return x; };
export const S = (t) => pw(t, 0, 1);   // film → story
export const T = (s) => pw(s, 1, 0);   // story → film
const CUTS = [10.3, 10.95, 15.4, 20.0, 26.45, 31.4, 35.4, 39.7, 44.0];
export const DUR = 48.9;
const serif = (px, it = false) => `${it ? 'italic ' : ''}400 ${px}px ${E.FONT.serif}`;
const pop = (t, a, d = 0.3) => back(seg(t, a, a + d), 1.3);

// ───────── the voice: where each line starts (story time), its subtitle, its envelope ─────────
export const START = { l01: 0.2, l02: 3.1, l03: 6.9, l04: 11.0, l04b: 13.3, l05: 15.45, l06: 20.1, l07: 24.6, l08: 27.2, l09: 31.6, l10: 35.6, l11: 39.8 }; // film time
let ENV = {}, LINES = [];
export function setVoice(env, lines) { ENV = env; LINES = lines; }
const dur = (id) => (ENV[id]?.length ?? 0) / 24;
function level(st) { // how loud the agent's voice is now, 0..1 (st: story time)
    const t = T(st); let v = 0;
    for (const id in START) { const k = Math.floor((t - START[id]) * 24), e = ENV[id]; if (e && k >= 0 && k < e.length) v = Math.max(v, e[k]); }
    return v;
}
const FREEZE = [25.4, 26.2]; // the raised hand: time stops (TREATMENT.md §5)
const ft = (t) => (t > FREEZE[0] && t < FREEZE[1] ? FREEZE[0] : t);

// ───────── people: stick figures, a round head, one hose per limb, no face (the landing's intro) ─────────
const curve = (g, a, c, b) => { g.moveTo(a[0], a[1]); g.quadraticCurveTo(c[0], c[1], b[0], b[1]); };
function figure(g, x, y, h, o = {}) {
    const { dir = 1, slump = 0, run = 0, hand = 0, a = 1, head = PAL.bg0 } = o;
    if (a <= 0) return;
    const lw = 8 * Math.sqrt(h / 380);
    g.save(); g.globalAlpha *= a;
    const lean = run * 0.08 * h * dir;
    const hip = [x, y - 0.47 * h], neck = [x + lean + dir * 0.06 * h * slump, y - (0.82 - 0.05 * slump) * h];
    const hd = [neck[0] + dir * 0.05 * h * slump, neck[1] - (0.09 - 0.02 * slump) * h], sh = [neck[0], neck[1] + 0.04 * h];
    const ph = run * Math.sin(o.phase ?? 0);
    g.strokeStyle = PAL.text; g.lineWidth = lw; g.lineCap = 'round'; g.lineJoin = 'round'; g.beginPath();
    curve(g, hip, [hip[0] + lean * 0.5, (hip[1] + neck[1]) / 2], neck);
    for (const s of [-1, 1]) { const st = s * ph * 0.16 * h; curve(g, hip, [x + s * 0.04 * h + st * 0.5, y - 0.24 * h], [x + s * 0.09 * h + st, y]); }
    const handL = [x - 0.11 * h - ph * 0.08 * h, y - 0.42 * h];
    const up = eio(hand), handR = [lerp(x + 0.11 * h + ph * 0.08 * h, x + 0.16 * h, up), lerp(y - 0.42 * h, neck[1] - 0.2 * h, up)];
    for (const hn of [handL, handR]) curve(g, sh, [(sh[0] + hn[0]) / 2 + (hn[0] - sh[0]) * 0.1, Math.max(sh[1], hn[1]) + 0.07 * h * (1 - up * (hn === handR))], hn);
    g.stroke();
    g.beginPath(); g.arc(hd[0], hd[1], 0.085 * h, 0, TAU); g.fillStyle = head; g.fill(); g.stroke();
    g.restore();
}
// a seated participant, shoulders up (in a room or a video tile)
function bust(g, x, y, r, o = {}) {
    const { a = 1, hand = 0, speak = 0 } = o;
    if (a <= 0) return;
    g.save(); g.globalAlpha *= a;
    g.strokeStyle = PAL.text; g.lineWidth = Math.max(2, r * 0.32); g.lineCap = 'round';
    g.beginPath(); g.arc(x, y + r * 2.6, r * 1.7, Math.PI * 1.12, Math.PI * 1.88); g.stroke(); // shoulders
    if (hand > 0) { const up = eio(hand); g.beginPath(); curve(g, [x + r * 1.25, y + r * 1.5], [x + r * 2.1, y + r * 1.2 - up * r * 1.6], [x + r * 1.55, y + r * 1.4 - up * r * 4.0]); g.stroke(); }
    if (speak > 0) { g.strokeStyle = rgba(PAL.accent, 0.9 * speak); g.lineWidth = r * 0.22; g.beginPath(); g.arc(x, y, r * 1.55, 0, TAU); g.stroke(); g.strokeStyle = PAL.text; g.lineWidth = Math.max(2, r * 0.32); }
    g.beginPath(); g.arc(x, y, r, 0, TAU); g.fillStyle = PAL.bg0; g.fill(); g.stroke();
    g.restore();
}

// ───────── the agent: the orb, the only accent; it beats with its voice ─────────
function orb(g, x, y, r, lv = 0, a = 1) {
    if (a <= 0 || r <= 0) return;
    g.save(); g.globalAlpha *= a;
    E.glow(g, x, y, r * 3.2, PAL.accent, 0.16 + 0.22 * lv);
    for (let i = 0; i < 3; i++) { const k = (i + 1) / 3; g.strokeStyle = rgba(PAL.accent, (0.32 - i * 0.09) * (0.35 + lv)); g.lineWidth = 2; g.beginPath(); g.arc(x, y, r * (1.18 + k * 0.5 * (0.4 + lv)), 0, TAU); g.stroke(); }
    const rr2 = r * (1 + 0.07 * lv);
    const gr = g.createRadialGradient(x - rr2 * 0.3, y - rr2 * 0.35, rr2 * 0.1, x, y, rr2);
    gr.addColorStop(0, E.mix ? E.mix(PAL.accent, '#ffffff', 0.35) : PAL.accent); gr.addColorStop(1, PAL.accent);
    g.fillStyle = gr; g.beginPath(); g.arc(x, y, rr2, 0, TAU); g.fill();
    // the voice, as a few bars across the orb
    g.fillStyle = 'rgba(255,255,255,.92)';
    for (let i = -2; i <= 2; i++) { const hh = r * (0.16 + 0.5 * lv * (1 - Math.abs(i) * 0.22) * (0.6 + 0.4 * Math.sin(i * 1.7 + lv * 9))); rr(g, x + i * r * 0.22 - r * 0.05, y - hh / 2, r * 0.1, hh, r * 0.05); g.fill(); }
    g.restore();
}

// ───────── a room: an hour, its people, and whether someone is hosting ─────────
function room(g, x, y, w, h, o = {}) {
    const { hour = '09:00', a = 1, people = 6, waiting = 0, host = 0, lv = 0, q = 0, cheap = false, label = null } = o;
    if (a <= 0) return;
    g.save(); g.globalAlpha *= a;
    E.panel(g, x, y, w, h, { r: 18, fill: PAL.surf, cheap });
    mono(g, hour, x + 26, y + 36, 22, host ? PAL.accent : PAL.dim);
    if (label) mono(g, label, x + w - 26, y + 36, 15, waiting ? PAL.mute : PAL.accent, 'right');
    g.fillStyle = PAL.line; g.fillRect(x, y + 64, w, 1);
    if (host > 0) orb(g, x + w / 2, y + 64 + (h - 64) * 0.34, Math.min(w, h) * 0.12 * eo(host), lv, host);
    const cols = 3, rows = Math.ceil(people / cols);
    for (let i = 0; i < people; i++) {
        const c = i % cols, r = Math.floor(i / cols);
        const bx = x + w * (0.25 + c * 0.25), by = y + 64 + (h - 64) * (host > 0 ? 0.68 + r * 0.17 : 0.36 + r * 0.32) - (rows > 1 && host > 0 ? 18 : 0);
        bust(g, bx, by, Math.min(w, h) * 0.045);
        const qa = q > 0 ? pop(q, i * 0.06, 0.25) : 0;
        if (qa > 0) { g.save(); g.globalAlpha *= clamp(qa * 2); g.font = font(Math.min(w, h) * 0.09, 600); g.fillStyle = PAL.mute; g.textAlign = 'center'; g.fillText('?', bx + 2, by - Math.min(w, h) * 0.08 - qa * 4); g.restore(); }
    }
    g.restore();
}

// ───────── 1 · three rooms, one trainer (0–10.6) ─────────
const ROOMS = [[180, 230], [750, 230], [1320, 230]], RW = 420, RH = 330, FLOOR = 760;
function threeRooms(g, t) {
    const sqY = 1 - eio(seg(t, 9.95, 10.2)), sqX = 1 - eio(seg(t, 10.15, 10.5)); // the screen switches off into a point
    if (sqX <= 0.002) return;
    g.save(); g.translate(960, 470); g.scale(Math.max(0.002, sqX), Math.max(0.002, sqY)); g.translate(-960, -470);
    const hours = ['09:00', '14:00', '22:00'], at = [0.3, 1.3, 2.52];
    ROOMS.forEach(([x, y], k) => {
        const a = pop(t, at[k] - 0.15, 0.3), waiting = k > 0 && t > 5.9;
        room(g, x, y, RW, RH, { hour: hours[k], a: clamp(a * 2), waiting: waiting ? 1 : 0, label: k === 0 ? 'EN COURS' : t > 5.9 ? 'EN ATTENTE' : null, q: k > 0 ? t - 5.9 - k * 0.15 : 0 });
    });
    // the floor and the trainer: he runs from the first room toward the second, and stops halfway
    g.fillStyle = PAL.faint; g.fillRect(120, FLOOR, 1680, 2);
    const run = seg(t, 7.66, 9.2), x = lerp(400, 820, eio(run)), runK = run > 0 && run < 1 ? 1 : 0;
    const slump = eo(seg(t, 9.35, 9.8));
    figure(g, x, FLOOR, 170, { dir: 1, run: runK, phase: t * 14, slump, a: clamp(pop(t, 0.6, 0.3) * 2) });
    g.restore();
    if (sqX < 1) { E.glow(g, 960, 470, 60, PAL.text, 0.25 * sqX); }
}

// ───────── 2 · the agent switches on (10.6–14.6) ─────────
function ignite(g, t) {
    if (t < 10.9 || t > 15.4) return;
    const on = back(seg(t, 11.0, 11.45), 1.3), toW = eio(seg(t, 14.85, 15.3));
    const ox = lerp(960, 330, toW), oy = lerp(420, 236, toW), r = lerp(84, 34, toW) * on;
    if (t < 11.6) E.glow(g, 960, 420, 700 * eo(seg(t, 10.85, 11.5)), PAL.accent, 0.22 * (1 - seg(t, 11.3, 11.9)));
    orb(g, ox, oy, r, level(t), 1);
    // the name, letter by letter, in the landing's serif
    const name = 'Agents Live', out = eio(seg(t, 14.8, 15.1));
    if (t > 11.95 && out < 1) {
        g.save(); g.font = serif(112); g.textAlign = 'left'; g.textBaseline = 'alphabetic';
        const w = g.measureText(name).width; let cx = 960 - w / 2;
        [...name].forEach((ch, i) => { const a = eo(seg(t, 12.0 + i * 0.035, 12.25 + i * 0.035)); g.globalAlpha = a * (1 - out); g.fillStyle = i < 6 ? PAL.text : PAL.accent; g.fillText(ch, cx, 680 - (1 - a) * 18 - out * 30); cx += g.measureText(ch).width; });
        g.restore();
    }
}

// ───────── 3 · register, the invitation, the reminders (14.4–20.2) ─────────
const NAMES = ['AK', 'MS', 'FD', 'YB', 'NT', 'LC', 'OD', 'RB', 'SE', 'KA'];
function register(g, t) {
    if (t < 14.85 || t > 20.4) return;
    const open = eio(seg(t, 14.85, 15.35)), toLive = eio(seg(t, 19.4, 20.1)), fade = 1 - toLive;
    // the registration page opens out of the orb
    const X = 260, Y = 150, Wd = 700, Hd = 700;
    if (open > 0) {
        g.save(); g.globalAlpha *= fade;
        const cx = lerp(330, X + Wd / 2, open), cy = lerp(236, Y + Hd / 2, open);
        g.translate(cx, cy); g.scale(lerp(0.08, 1, open), lerp(0.08, 1, open)); g.translate(-(X + Wd / 2), -(Y + Hd / 2));
        const [cx0, cy0, cw] = E.windowBox(g, X, Y, Wd, Hd, { title: 'Inscription · Intégration comptable', app: 6 });
        g.font = serif(38); g.fillStyle = PAL.text; g.textBaseline = 'alphabetic'; g.fillText('Intégration comptable', cx0 + 36, cy0 + 70);
        mono(g, 'CHAQUE JOUR · 9 H · EN DIRECT', cx0 + 36, cy0 + 108, 15, PAL.mute);
        // registrations fall in, one per sixteenth
        NAMES.forEach((n, i) => {
            const a = eo(seg(t, 15.3 + i * 0.1, 15.52 + i * 0.1)); if (a <= 0) return;
            const ry = cy0 + 150 + i * 46 - (1 - a) * 24;
            g.save(); g.globalAlpha *= a;
            g.fillStyle = PAL.surf2; g.beginPath(); g.arc(cx0 + 52, ry + 14, 16, 0, TAU); g.fill();
            mono(g, n, cx0 + 52, ry + 15, 11, PAL.dim, 'center');
            bar(g, cx0 + 84, ry + 8, 150 + ((i * 37) % 90), 11);
            mono(g, `${8 + Math.floor(i / 3)}:${String((i * 17) % 60).padStart(2, '0')}`, cx0 + cw - 36, ry + 15, 12, PAL.faint, 'right');
            g.restore();
        });
        // the counter of registrations
        E.scramble(g, '48', cx0 + cw - 150, cy0 + 82, t, [16.3, 16.42], { px: 64, wt: 600, color: PAL.text, start: 15.3 });
        mono(g, 'INSCRITS', cx0 + cw - 36, cy0 + 108, 13, PAL.mute, 'right');
        g.restore();
    }
    // the invitation flies into the calendar
    const CX = 1060, CY = 150, CW = 600, CH = 360;
    const calA = eo(seg(t, 15.7, 16.0)) * fade;
    if (calA > 0) {
        g.save(); g.globalAlpha *= calA;
        E.panel(g, CX, CY, CW, CH, { r: 16, fill: PAL.surf });
        mono(g, 'AGENDA', CX + 28, CY + 34, 14, PAL.mute);
        for (let i = 0; i < 28; i++) {
            const c = i % 7, r = Math.floor(i / 7), on = i === 16 && t > 16.75;
            g.fillStyle = on ? PAL.accent : `rgba(${PAL.ink},.07)`; rr(g, CX + 28 + c * 80, CY + 70 + r * 68, 68, 56, 8); g.fill();
            if (on) mono(g, '9:00', CX + 28 + c * 80 + 34, CY + 70 + r * 68 + 29, 13, '#fff', 'center');
        }
        g.restore();
    }
    const fly = seg(t, 16.05, 16.75);
    if (fly > 0 && fly < 1) {
        const p = E.flyPose({ x: 880, y: 300, s: 1 }, { x: CX + 28 + 2 * 80 + 34, y: CY + 70 + 2 * 68 + 28, s: 0.5 }, fly, { over: 1.3 });
        g.save(); g.translate(p.x, p.y); g.scale(p.s, p.s);
        E.panel(g, -110, -34, 220, 68, { r: 12, fill: PAL.surf, cheap: true });
        g.fillStyle = PAL.accent; rr(g, -94, -16, 32, 32, 7); g.fill();
        mono(g, 'INVITATION · 9:00', -50, 1, 13, PAL.text);
        g.restore();
    }
    // two reminders, the day before and the hour before
    [['Rappel · demain, 9 h', 17.2], ['Rappel · dans 1 h', 17.6]].forEach(([s, at], k) => {
        const a = pop(t, at, 0.28); if (a <= 0) return;
        const ny = CY + CH + 30 + k * 112, nx = CX + (1 - clamp(a)) * 40;
        if (k === 1 && toLive > 0) return; // the last reminder becomes the live room
        g.save(); g.globalAlpha *= clamp(a * 2) * fade;
        E.panel(g, nx, ny, CW, 92, { r: 20, fill: PAL.surf, cheap: true });
        g.fillStyle = PAL.accent; g.beginPath(); g.arc(nx + 46, ny + 46, 20, 0, TAU); g.fill();
        g.font = font(26, 600); g.fillStyle = PAL.text; g.textBaseline = 'middle'; g.fillText(s, nx + 84, ny + 38);
        g.font = font(20, 400); g.fillStyle = PAL.dim; g.fillText('Intégration comptable · en direct', nx + 84, ny + 66);
        g.restore();
    });
}

// ───────── 4 · the live session, a raised hand (19.8–33.0) ─────────
const LIVE = { x: 160, y: 110, w: 1600, h: 810 };
const TILE = (i) => ({ x: 930 + (i % 3) * 262, y: 230 + Math.floor(i / 3) * 214, w: 240, h: 196 });
const HAND = 4; // the participant who raises a hand
function live(g, t, o = {}) {
    const { a = 1, still = false } = o;
    const tt = still ? 22 : ft(t);
    const { x, y, w, h } = LIVE;
    g.save(); g.globalAlpha *= a;
    E.panel(g, x, y, w, h, { r: 22, fill: PAL.surf });
    g.fillStyle = PAL.accent; g.beginPath(); g.arc(x + 40, y + 42, 7, 0, TAU); g.fill();
    mono(g, 'EN DIRECT', x + 58, y + 43, 15, PAL.accent);
    mono(g, 'INTÉGRATION COMPTABLE · 9:00', x + w - 36, y + 43, 15, PAL.mute, 'right');
    g.fillStyle = PAL.line; g.fillRect(x, y + 80, w, 1);
    // the floor: with the agent, or with the participant who raised a hand
    const pass = still ? 0 : eio(seg(tt, 28.6, 29.0)) * (1 - eio(seg(tt, 30.15, 30.5)));
    const answering = !still && tt > 30.5 && tt < 32.5 ? 0.45 + 0.45 * Math.abs(Math.sin(tt * 7.3) * Math.sin(tt * 2.9)) : 0;
    const lv = still ? 0.3 : Math.max(level(tt), answering);
    orb(g, x + 380, y + 400, 110, lv * (1 - pass), 1 - 0.55 * pass);
    mono(g, 'AGENT · EN DIRECT', x + 380, y + 600, 15, pass > 0.5 ? PAL.mute : PAL.accent, 'center');
    for (let i = 0; i < 9; i++) {
        const T = TILE(i);
        g.fillStyle = PAL.surf2; rr(g, T.x, T.y, T.w, T.h, 14); g.fill();
        const raised = i === HAND && !still ? eo(seg(tt, 24.9, 25.35)) * (1 - eio(seg(tt, 28.6, 29.0))) : 0;
        const dip = i === HAND && !still ? Math.sin(Math.PI * seg(tt, 24.6, 24.9)) * 4 : 0;
        const speak = i === HAND ? pass * (0.55 + 0.45 * Math.abs(Math.sin(tt * 8.1))) : 0;
        bust(g, T.x + T.w / 2, T.y + T.h * 0.42 + dip, 26, { hand: raised, speak });
        if (speak > 0) { g.strokeStyle = rgba(PAL.accent, pass); g.lineWidth = 3; rr(g, T.x + 1.5, T.y + 1.5, T.w - 3, T.h - 3, 13); g.stroke(); }
        mono(g, NAMES[i], T.x + 18, T.y + T.h - 20, 12, PAL.faint);
    }
    // the raised hand, in the queue
    const pill = still ? 0 : pop(tt, 26.45, 0.28) * (1 - eio(seg(tt, 30.2, 30.5)));
    if (pill > 0) {
        const T = TILE(HAND);
        g.save(); g.globalAlpha *= clamp(pill * 2);
        const pw = 250, px0 = T.x + T.w / 2 - pw / 2, py0 = T.y - 30 - (1 - clamp(pill)) * 10;
        g.fillStyle = PAL.toast; rr(g, px0, py0, pw, 44, 22); g.fill(); g.strokeStyle = PAL.accent; g.lineWidth = 1.5; rr(g, px0, py0, pw, 44, 22); g.stroke();
        mono(g, pass > 0.5 ? 'A LA PAROLE' : 'MAIN LEVÉE · N° 1', T.x + T.w / 2, py0 + 23, 14, PAL.accent, 'center');
        g.restore();
    }
    // the floor travels: an arc from the orb to the tile, and back
    const go = seg(tt, 28.55, 28.95), back2 = seg(tt, 30.1, 30.45);
    const arc = go > 0 && go < 1 ? go : back2 > 0 && back2 < 1 ? 1 - back2 : -1;
    if (arc >= 0) {
        const T = TILE(HAND), A = [x + 380, y + 400], B = [T.x + T.w / 2, T.y + T.h * 0.42];
        const u = eio(arc), mx = (A[0] + B[0]) / 2, my = Math.min(A[1], B[1]) - 220;
        const px = (1 - u) ** 2 * A[0] + 2 * (1 - u) * u * mx + u * u * B[0], py = (1 - u) ** 2 * A[1] + 2 * (1 - u) * u * my + u * u * B[1];
        E.glow(g, px, py, 60, PAL.accent, 0.5); g.fillStyle = PAL.accent; g.beginPath(); g.arc(px, py, 12, 0, TAU); g.fill();
    }
    g.restore();
}
function liveScene(g, t) {
    if (t < 19.4 || t > 33.3) return;
    const open = eio(seg(t, 19.45, 20.15)), close = eio(seg(t, 32.6, 33.15));
    // it opens out of the last reminder, and folds into the replay player
    const from = { x: 1060, y: 150 + 360 + 30 + 112, w: 600, h: 92 }, to = LIVE, player = { x: 360, y: 150, w: 1200, h: 600 };
    const k = open < 1 ? open : 1 - close, dst = open < 1 ? from : player;
    const bx = lerp(dst.x, to.x, k), by = lerp(dst.y, to.y, k), bw = lerp(dst.w, to.w, k), bh = lerp(dst.h, to.h, k);
    g.save(); g.translate(bx, by); g.scale(bw / to.w, bh / to.h); g.translate(-to.x, -to.y);
    live(g, t, { a: clamp(k * 3) });
    g.restore();
}

// ───────── 5 · the replay, chapter by chapter (32.6–38.3) ─────────
const PLAYER = { x: 360, y: 150, w: 1200, h: 600 };
const CHAPTERS = [['01 ACCUEIL', 0.04, 35.42], ['02 LA SAISIE', 0.3, 35.78], ['03 LES AVOIRS', 0.56, 36.12], ['04 VOS QUESTIONS', 0.82, 36.46]];
function replay(g, t) {
    if (t < 32.9 || t > 38.4) return;
    const a = eo(seg(t, 32.95, 33.3)), toDemo = eio(seg(t, 37.7, 38.3));
    const { x, y, w, h } = PLAYER;
    g.save(); g.globalAlpha *= a * (1 - toDemo);
    E.panel(g, x, y, w, h, { r: 18, fill: PAL.surf2 });
    g.save(); g.beginPath(); rr(g, x, y, w, h, 18); g.clip();
    g.translate(x, y); g.scale(w / LIVE.w, h / LIVE.h); g.translate(-LIVE.x, -LIVE.y);
    g.globalAlpha *= 0.5; live(g, t, { still: true });
    g.restore();
    g.fillStyle = PAL.toast; rr(g, x + 24, y + 24, 128, 38, 19); g.fill(); mono(g, 'REPLAY', x + 88, y + 44, 14, PAL.text, 'center');
    // the play mark and the timeline with its chapters
    g.fillStyle = PAL.accent; g.beginPath(); g.arc(x + w / 2, y + h / 2, 46, 0, TAU); g.fill();
    g.fillStyle = '#fff'; g.beginPath(); g.moveTo(x + w / 2 - 14, y + h / 2 - 22); g.lineTo(x + w / 2 - 14, y + h / 2 + 22); g.lineTo(x + w / 2 + 24, y + h / 2); g.closePath(); g.fill();
    const ty = y + h + 70, p = lerp(0.02, 0.9, seg(t, 34.7, 37.6));
    g.fillStyle = PAL.line; g.fillRect(x, ty, w, 4); g.fillStyle = PAL.accent; g.fillRect(x, ty, w * p, 4);
    CHAPTERS.forEach(([s, u, at]) => {
        const c = pop(t, at, 0.25); if (c <= 0) return;
        g.save(); g.globalAlpha *= clamp(c * 2);
        g.fillStyle = p >= u ? PAL.accent : PAL.text; g.beginPath(); g.arc(x + w * u, ty + 2, 9, 0, TAU); g.fill();
        mono(g, s, x + w * u, ty + 42, 14, PAL.dim, 'center');
        g.restore();
    });
    g.restore();
}

// ───────── 6 · demo mode: the agent presents the product (37.7–44.4) ─────────
const DEMO = { x: 410, y: 190, w: 1100, h: 620 };
const trOf = (t) => lerp(2.3, 4.6, seg(t, 39.6, 42.8));
export const clickTimes = CLICKS.map((c) => 39.6 + ((c - 2.3) / 2.3) * 3.2);
function demo(g, t, o = {}) {
    const { a = 1, lv = level(t), badge = 1, cheap = false } = o;
    const tr = trOf(t);
    g.save(); g.globalAlpha *= a;
    const [src, sg] = erpBuf(); drawERP(sg, tr, 0);
    const cur = curTrack(tr);
    if (tr > 2.3) { pointer(sg, cur[0], cur[1], 1.3, pressAt(tr)); CLICKS.forEach((c) => ripple(sg, cur[0], cur[1], tr, c)); }
    if (!cheap) E.panel(g, DEMO.x - 2, DEMO.y - 2, DEMO.w + 4, DEMO.h + 4, { r: 16, fill: PAL.surf });
    g.drawImage(src, DEMO.x, DEMO.y, DEMO.w, DEMO.h);
    if (badge > 0) {
        const b = clamp(badge);
        g.save(); g.globalAlpha *= b;
        g.fillStyle = PAL.accent; rr(g, DEMO.x + DEMO.w - 218, DEMO.y + 52, 190, 44, 22); g.fill();
        mono(g, 'MODE DÉMO', DEMO.x + DEMO.w - 123, DEMO.y + 75, 15, '#fff', 'center');
        g.restore();
    }
    orb(g, DEMO.x + DEMO.w - 70, DEMO.y + DEMO.h - 70, 30, lv, 1);
    g.restore();
}
function demoScene(g, t) {
    if (t < 37.7 || t > 53) return;
    const open = eio(seg(t, 37.75, 38.35));
    const from = PLAYER, k = open;
    g.save();
    g.translate(lerp(from.x, DEMO.x, k), lerp(from.y, DEMO.y, k)); g.scale(lerp(from.w, DEMO.w, k) / DEMO.w, lerp(from.h, DEMO.h, k) / DEMO.h); g.translate(-DEMO.x, -DEMO.y);
    demo(g, t, { a: clamp(k * 3), badge: pop(t, 39.0, 0.3), lv: t < 44.4 ? level(t) : 0.25 });
    g.restore();
    // the prospects watching
    if (t < 44.6) PROS.forEach(([px, py], i) => bust(g, px, py, 20, { a: clamp(pop(t, 40.9 + i * 0.1, 0.25) * 2) * (1 - seg(t, 43.6, 44.1)) }));
}
const PROS = [[810, 900], [880, 900], [950, 900], [1020, 900], [1090, 900]];

// ───────── 7 · day and night: twenty-four rooms (43.4–53) ─────────
const TW = DEMO.w, TH = DEMO.h, GAPX = 90, GAPY = 90, COLS = 6, ROWS = 4, SLOT = [2, 1];
const G0 = { x: DEMO.x - SLOT[0] * (TW + GAPX), y: DEMO.y - SLOT[1] * (TH + GAPY) };
const GC = { x: G0.x + (COLS * TW + (COLS - 1) * GAPX) / 2, y: G0.y + (ROWS * TH + (ROWS - 1) * GAPY) / 2 };
const order = (() => { // the rooms light from the demo outward
    const all = []; for (let r = 0; r < ROWS; r++) for (let c = 0; c < COLS; c++) all.push([c, r, Math.hypot(c - SLOT[0], (r - SLOT[1]) * 1.3)]);
    all.sort((a, b) => a[2] - b[2]); const m = {}; all.forEach(([c, r], i) => { m[`${c},${r}`] = i; }); return m;
})();
export const lightTime = (c, r) => 44.95 + order[`${c},${r}`] * 0.1;
function dayAndNight(g, t) {
    if (t < 43.5) return;
    for (let r = 0; r < ROWS; r++) for (let c = 0; c < COLS; c++) {
        if (c === SLOT[0] && r === SLOT[1]) continue;
        const x = G0.x + c * (TW + GAPX), y = G0.y + r * (TH + GAPY), hour = r * COLS + c;
        const on = eo(seg(t, lightTime(c, r), lightTime(c, r) + 0.3));
        room(g, x, y, TW, TH, { hour: `${String(hour).padStart(2, '0')}:00`, people: 6, host: on, lv: on * (0.3 + 0.3 * Math.abs(Math.sin(t * 3 + hour))), a: eo(seg(t, 43.6, 44.4)), cheap: true });
    }
}
function finale(g, t) {
    const a = eo(seg(t, 48.2, 48.9)); if (a <= 0) return;
    E.reset(g);
    g.save(); g.globalAlpha = a; g.translate(960, 560); g.scale(1.9, 1); const gr = g.createRadialGradient(0, 0, 60, 0, 0, 560); gr.addColorStop(0, rgba(PAL.bg0, 0.97)); gr.addColorStop(0.55, rgba(PAL.bg0, 0.9)); gr.addColorStop(1, rgba(PAL.bg0, 0)); g.fillStyle = gr; g.fillRect(-560, -560, 1120, 1120); g.restore();
    g.save(); g.textAlign = 'center'; g.textBaseline = 'alphabetic';
    g.globalAlpha = a; g.font = serif(150); g.fillStyle = PAL.text;
    const w1 = g.measureText('Agents ').width, w2 = g.measureText('Live').width, x0 = 960 - (w1 + w2) / 2;
    g.textAlign = 'left'; g.fillText('Agents ', x0, 560 - (1 - a) * 20); g.fillStyle = PAL.accent; g.font = serif(150, true); g.fillText('Live', x0 + w1, 560 - (1 - a) * 20);
    const b = eo(seg(t, 48.9, 49.5)); g.globalAlpha = b; g.textAlign = 'center'; g.font = font(40, 500); g.fillStyle = PAL.dim; g.fillText('Vos sessions, animées en direct, jour et nuit.', 960, 650 - (1 - b) * 12);
    g.restore();
}

// ───────── the camera: one reason per move (TREATMENT.md §4) ─────────
function cam(t, ft0) {
    let x = 960, y = 520, z = 1;
    const push = eio(seg(t, 6.6, 9.4)) * (1 - eio(seg(t, 9.7, 10.0)));          // on the trainer, who can only be in one place
    x = lerp(x, 700, push * 0.6); y = lerp(y, 600, push * 0.5); z = lerp(z, 1.22, push);
    const track = eio(seg(t, 15.6, 17.9)) * (1 - eio(seg(t, 19.3, 20.0)));      // left to right: register → calendar → reminders
    x = lerp(x, 1080, track);
    const hand = eio(seg(t, 25.4, 26.15)) * (1 - eio(seg(t, 27.4, 28.4)));      // pushed through the frozen frame, on the hand
    const T = TILE(HAND); x = lerp(x, T.x + T.w / 2, hand * 0.75); y = lerp(y, T.y + T.h / 2, hand * 0.7); z = lerp(z, 1.55, hand);
    const lat = eio(seg(t, 35.1, 37.2)) * (1 - eio(seg(t, 37.6, 38.2)));        // along the replay's timeline
    x = lerp(x, 1040, lat); y = lerp(y, 600, lat * 0.6);
    const demoPush = eio(seg(t, 39.4, 42.9)) * (1 - eio(seg(t, 43.4, 43.7)));  // into the product
    z = lerp(z, 1.08, demoPush);
    const pull = seg(t, 43.6, 46.6);                                             // the signature: a pull-back in log space
    if (pull > 0) {
        const u = eio(pull), zEnd = (1920 * 0.94) / (COLS * TW + (COLS - 1) * GAPX);
        z = Math.exp(lerp(Math.log(z), Math.log(zEnd), u)); x = lerp(960, GC.x, u); y = lerp(520, GC.y, u);
    }
    for (const c of CUTS) if (ft0 >= c && ft0 < c + 0.6) z *= 1 + 0.07 * (1 - eo(seg(ft0, c, c + 0.6)));   // the cut lands
    z *= 1 + 0.012 * Math.sin((ft0 * TAU) / 9);                                                              // never still
    return E.camera({ x, y, zoom: z });
}

// ───────── one frame ─────────
export function render(g, ft0) {
    ft0 = clamp(ft0, 0, DUR); const t = S(ft0);
    E.reset(g);
    E.bg(g, { cool: 0.5 });
    const c = cam(t, ft0), s = c.apply(g, 0);
    E.reset(g); const o = c.proj(0, 0); E.grid(g, { ox: o.x, oy: o.y, scale: s, alpha: 0.85 });
    c.apply(g, 0);
    threeRooms(g, t);
    ignite(g, t);
    register(g, t);
    liveScene(g, t);
    replay(g, t);
    dayAndNight(g, t);
    demoScene(g, t);
    finale(g, t);
    E.reset(g);
    E.vignette(g);
    subtitles(g, ft0);
}

// the captions: the style's toast, bottom centre; each line held at least 1.8 s and the line + 0.6 s
export function cues() {
    const starts = Object.values(START).sort((a, b) => a - b);
    return LINES.filter((l) => START[l.id] != null && l.sub).map((l) => {
        const t0 = START[l.id], next = starts.find((x) => x > t0) ?? DUR, t1 = Math.min(t0 + Math.max(1.8, dur(l.id) + 0.6), next - 0.05);
        return { t0, t1, text: l.sub };
    });
}
function subtitles(g, t) {
    if (new URLSearchParams(location.search).has('nosub')) return;
    for (const q of cues()) {
        if (t < q.t0 || t > q.t1) continue;
        const a = Math.min(seg(t, q.t0, q.t0 + 0.16), 1 - seg(t, q.t1 - 0.16, q.t1));
        E.toast(g, q.text, a, { y: 1080 - 44, px: 34 });
    }
}

// texts the film needs read, for readcheck (the rest is UI that passes by)
export function texts(ft0) {
    const t = S(ft0), out = [];
    if (t > 12.6 && t < 14.8) out.push({ id: 'name', text: 'Agents Live', x0: 640, y0: 580, x1: 1280, y1: 700 });
    if (t > 49.0) out.push({ id: 'title', text: 'Agents Live', x0: 600, y0: 420, x1: 1320, y1: 580 }, { id: 'sub', text: 'Vos sessions, animées en direct, jour et nuit.', x0: 500, y0: 610, x1: 1420, y1: 670 });
    return out;
}

// the sound events, for mix.py: every visible action has its sound (TREATMENT.md §7)
export function events() {
    const ev = [], add = (t, type, k = 0) => ev.push({ t: +T(t).toFixed(3), type, k }); // story → film
    [0.15, 1.15, 2.37].forEach((t, k) => add(t, 'room', k));
    for (let k = 0; k < 12; k++) add(5.9 + k * 0.06, 'q', k);
    for (let t = 7.7; t < 9.2; t += 0.19) add(t, 'step');
    add(9.4, 'slump'); add(9.95, 'crtoff'); add(10.85, 'shimmer'); add(11.0, 'ignite');
    for (let i = 0; i < 11; i++) add(12.0 + i * 0.035, 'key', i);
    add(14.85, 'whoosh'); NAMES.forEach((_, i) => add(15.3 + i * 0.1, 'drop', i)); add(16.35, 'tick');
    add(16.05, 'flick'); add(16.75, 'land'); add(17.2, 'notif', 0); add(17.6, 'notif', 1);
    add(19.45, 'whooshLong'); add(24.62, 'cloth'); add(25.4, 'freeze'); add(26.45, 'glass', 4);
    add(28.55, 'pass'); add(30.1, 'pass', 1); add(32.6, 'whoosh'); CHAPTERS.forEach(([, , at], k) => add(at, 'chapter', k));
    add(37.75, 'whoosh'); add(39.0, 'glass', 2); clickTimes.forEach((t) => { add(t, 'mouse'); add(t + 0.03, 'tap'); });
    PROS.forEach((_, i) => add(40.9 + i * 0.1, 'pop', i)); add(43.6, 'whooshLong');
    for (let r = 0; r < ROWS; r++) for (let c = 0; c < COLS; c++) if (!(c === SLOT[0] && r === SLOT[1])) add(lightTime(c, r), 'light', order[`${c},${r}`]);
    add(48.2, 'chime');
    for (const id in START) ev.push({ t: START[id], type: 'voice', k: id });
    return ev.sort((a, b) => a.t - b.t);
}
