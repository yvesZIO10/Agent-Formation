// episodes.js — the productions and the product pages, one short episode each, in the hero's grammar.
// Each episode has three beats: you ask (0–2.5 s) → the agent works (2.5–7.5 s) → you get (7.5–12 s),
// then a hold until EP_DUR so the result can be read. Composed in a 1200×750 box, centred in whatever
// logical size the canvas has (E.W × E.H). render(g, id, t) is deterministic.
import * as E from './engine.js';
import { bar, brackets, CLICKS, curTrack, drawERP, erpBuf, mono, pointer, pressAt, ripple, WIN } from './hero.js';

const { PAL, clamp, lerp, seg, eo, eio, back, hash, TAU, rr, font } = E;
const serif = (px, it = false) => `${it ? 'italic ' : ''}400 ${px}px ${E.FONT.serif}`;
const pop = (t, a, d = 0.3) => back(seg(t, a, a + d), 1.3);
const BOX = { w: 1200, h: 750 };

export const EP_DUR = 13.5;
export const BEATS = [0, 2.5, 7.5]; // you ask · the agent works · you get

// ───────── beat 1, shared: the request types itself, is sent, and stays on top as a chip ─────────
function wrap(g, s, maxW) {
    const out = [];
    let cur = '';
    for (const w of s.split(' ')) {
        const nx = cur ? `${cur} ${w}` : w;
        if (g.measureText(nx).width > maxW && cur) { out.push(cur); cur = w; } else cur = nx;
    }
    out.push(cur);
    return out;
}
function ask(g, t, text) {
    const k = eio(seg(t, 2.05, 2.5));
    const w = lerp(900, 820, k), h = lerp(170, 60, k), x = 600 - w / 2, y = lerp(250, 22, k);
    E.panel(g, x, y, w, h, { r: lerp(24, 30, k), fill: PAL.surf, shadow: 1 - 0.5 * k });
    brackets(g, x, y, w, h, { a: 1 - k });
    g.save();
    g.beginPath(); g.rect(x + 16, y, w - 32, h); g.clip();
    if (k < 0.5) {
        g.globalAlpha = 1 - k * 2;
        g.font = font(36, 500); g.textBaseline = 'top';
        const n = Math.round(text.length * eo(seg(t, 0.2, 1.5)));
        let i0 = 0;
        wrap(g, text, 760).slice(0, 2).forEach((ln, li) => {
            const lit = clamp(n - i0, 0, ln.length);
            g.fillStyle = PAL.faint; g.fillText(ln, x + 36, y + 34 + li * 50);
            g.fillStyle = PAL.text; g.fillText(ln.slice(0, lit), x + 36, y + 34 + li * 50);
            i0 += ln.length + 1;
        });
    } else {
        g.globalAlpha = (k - 0.5) * 2;
        g.font = font(24, 500); g.textBaseline = 'middle'; g.fillStyle = PAL.dim;
        g.fillText(text.length > 58 ? `${text.slice(0, 56)}…` : text, x + 62, y + h / 2);
        g.fillStyle = PAL.accent; rr(g, x + 30, y + h / 2 - 8, 16, 16, 3); g.fill(); // the DemoBox orange square
    }
    g.restore();
    const press = Math.exp(-(((t - 1.85) / 0.08) ** 2)), s = 60 * (1 - 0.12 * press) * (1 - k);
    if (s > 2) {
        const sx = x + w - 50, sy = y + h - 50;
        E.glow(g, sx, sy, 90, PAL.accent, 0.25 * press);
        g.fillStyle = PAL.accent; g.beginPath(); g.arc(sx, sy, s / 2, 0, TAU); g.fill();
        g.strokeStyle = '#fff'; g.lineWidth = 3.5; g.lineCap = 'round';
        g.beginPath(); g.moveTo(sx, sy + s * 0.2); g.lineTo(sx, sy - s * 0.2); g.moveTo(sx - s * 0.17, sy - s * 0.04); g.lineTo(sx, sy - s * 0.2); g.lineTo(sx + s * 0.17, sy - s * 0.04); g.stroke();
    }
}

function label(g, s, x, y, c = PAL.mute) { mono(g, s, x, y, 18, c); }
function card(g, x, y, w, h, a, o = {}) {
    if (a <= 0) return false;
    const s = 0.9 + 0.1 * a;
    g.save(); g.globalAlpha *= clamp(a * 2); g.translate(x + w / 2, y + h / 2); g.scale(s, s); g.translate(-x - w / 2, -y - h / 2);
    E.panel(g, x, y, w, h, { r: 16, fill: PAL.surf, cheap: true, ...o }); // offset shadow: a blur per card per frame costs too much
    return true;
}
const done = (g) => g.restore();
function wave(g, x, y, w, p, amp = 30, seed = 1, color = PAL.accent) {
    for (let i = 0; i < w / 9; i++) {
        const u = (i * 9) / w; if (u > p) break;
        const a = (0.3 + 0.7 * hash(i * 3.1 + seed)) * (0.5 + 0.5 * Math.sin(i * 0.5 + seed)) ** 2 * amp + 4;
        g.fillStyle = color; rr(g, x + i * 9, y - a / 2, 5, a, 2.5); g.fill();
    }
}
function check(g, x, y, r, color = PAL.text) {
    g.strokeStyle = color; g.lineWidth = 2.5; g.beginPath(); g.arc(x, y, r, 0, TAU); g.stroke();
    g.beginPath(); g.moveTo(x - r * 0.4, y); g.lineTo(x - r * 0.08, y + r * 0.35); g.lineTo(x + r * 0.45, y - r * 0.35); g.stroke();
}
function play(g, x, y, r) {
    g.fillStyle = PAL.toast; g.beginPath(); g.arc(x, y, r, 0, TAU); g.fill();
    g.fillStyle = PAL.text; g.beginPath(); g.moveTo(x - r * 0.3, y - r * 0.45); g.lineTo(x - r * 0.3, y + r * 0.45); g.lineTo(x + r * 0.5, y); g.closePath(); g.fill();
}
// a tiny scene for the capsule: ground, sun, and a figure that walks with t
function scene(g, x, y, w, h, t, seed = 0) {
    g.save(); g.beginPath(); rr(g, x, y, w, h, 10); g.clip();
    g.fillStyle = PAL.surf2; g.fillRect(x, y, w, h);
    g.fillStyle = PAL.surf3; g.fillRect(x, y + h * 0.72, w, h * 0.28);
    g.fillStyle = PAL.surf3; g.beginPath(); g.arc(x + w * (0.78 - seed * 0.1), y + h * 0.28, h * 0.12, 0, TAU); g.fill();
    const fx = x + w * (0.15 + 0.6 * ((t * 0.18 + seed * 0.3) % 1)), fy = y + h * 0.72, r = h * 0.09, hop = Math.abs(Math.sin(t * 6 + seed)) * h * 0.03;
    g.fillStyle = PAL.accent; g.beginPath(); g.arc(fx, fy - r * 2.4 - hop, r, 0, TAU); g.fill();
    g.fillStyle = PAL.text; rr(g, fx - r * 0.8, fy - r * 1.5 - hop, r * 1.6, r * 1.5, r * 0.5); g.fill();
    g.restore();
}

// ───────── tutorial: the agent films, you get the video, the guide and the quiz ─────────
function tutorial(g, t, T) {
    if (t < 7.5) {
        const fold = eio(seg(t, 7.0, 7.5)), s = lerp(0.64, 600 / WIN.w, fold);
        const x = lerp(160, 70, fold), y = lerp(130, 140, fold);
        const tr = lerp(2.3, 4.6, seg(t, 2.6, 6.9));
        const [src, sg] = erpBuf(); drawERP(sg, tr, 1 - fold);
        const cur = curTrack(tr);
        if (tr > 2.3) { pointer(sg, cur[0], cur[1], 1.3, pressAt(tr)); CLICKS.forEach((c) => ripple(sg, cur[0], cur[1], tr, c)); }
        if (t < 3.2) E.lightReveal(g, src, x, y, WIN.w * s, WIN.h * s, seg(t, 2.5, 3.2), { base: 0.06, soft: 260 });
        else g.drawImage(src, x, y, WIN.w * s, WIN.h * s);
        brackets(g, x, y, WIN.w * s, WIN.h * s, { a: 1 - fold });
        CLICKS.forEach((c, k) => {
            const te = lerp(2.6, 6.9, (c - 2.3) / 2.3), a = pop(t, te) * (1 - fold);
            if (a <= 0) return;
            const mx = 940, my = 170 + k * 92;
            g.save(); g.globalAlpha = clamp(a * 2);
            g.fillStyle = PAL.bg0; g.strokeStyle = PAL.accent; g.lineWidth = 2; g.beginPath(); g.arc(mx, my, 22, 0, TAU); g.fill(); g.stroke();
            g.font = font(20, 600, 'mono'); g.fillStyle = PAL.accent; g.textAlign = 'center'; g.textBaseline = 'middle'; g.fillText(String(k + 1), mx, my + 1); g.textAlign = 'left';
            label(g, `${T.step} 0${k + 1}`, mx + 40, my - 10, PAL.dim); bar(g, mx + 40, my + 12, 110 + k * 14, 10);
            g.restore();
        });
        return;
    }
    // you get: the video with chapters, then the PDF guide and the quiz
    const vw = 600, vh = 338, vx = 70, vy = 140;
    const [src, sg] = erpBuf(); drawERP(sg, lerp(2.3, 4.6, seg(t, 7.6, 11.4)), 0);
    g.drawImage(src, vx, vy, vw, vh);
    const p = eio(seg(t, 7.6, 11.4)), sub = Math.min(3, Math.floor(p * 4));
    g.save(); g.font = font(24, 500); const tw = g.measureText(T.subs[sub]).width + 70, ty = vy + vh - 66;
    g.fillStyle = PAL.toast; rr(g, vx + vw / 2 - tw / 2, ty, tw, 46, 23); g.fill();
    g.fillStyle = PAL.accent; g.beginPath(); g.arc(vx + vw / 2 - tw / 2 + 24, ty + 23, 5, 0, TAU); g.fill();
    g.fillStyle = PAL.text; g.textBaseline = 'middle'; g.fillText(T.subs[sub], vx + vw / 2 - tw / 2 + 44, ty + 24); g.restore();
    g.fillStyle = PAL.line; g.fillRect(vx, vy + vh + 40, vw, 2); g.fillStyle = PAL.accent; g.fillRect(vx, vy + vh + 40, vw * p, 2);
    [0.02, 0.27, 0.52, 0.77].forEach((c, k) => { g.fillStyle = p >= c ? PAL.accent : PAL.faint; g.beginPath(); g.arc(vx + vw * c, vy + vh + 41, 7, 0, TAU); g.fill(); });
    wave(g, vx, vy + vh + 84, vw, p, 34, 2);
    label(g, T.video, vx, vy - 26);
    if (card(g, 730, 140, 190, 260, pop(t, 8.0))) {
        g.fillStyle = PAL.surf2; rr(g, 750, 160, 150, 200, 6); g.fill();
        bar(g, 768, 182, 100, 12, `rgba(${PAL.ink},.45)`);
        for (let i = 0; i < 3; i++) { mono(g, `0${i + 1}`, 768, 222 + i * 44, 14, PAL.accent); bar(g, 796, 216 + i * 44, 80, 9); bar(g, 796, 232 + i * 44, 56, 9); }
        label(g, T.pdf, 730, 432);
        done(g);
    }
    if (card(g, 950, 140, 190, 260, pop(t, 8.5))) {
        bar(g, 972, 170, 130, 12, `rgba(${PAL.ink},.45)`);
        for (let i = 0; i < 3; i++) {
            const on = i === 1, yy = 206 + i * 52;
            g.strokeStyle = on ? PAL.accent : PAL.line; g.lineWidth = on ? 2.5 : 1.5; rr(g, 972, yy, 146, 38, 8); g.stroke();
            if (on) { g.fillStyle = PAL.accent; g.beginPath(); g.arc(992, yy + 19, 6, 0, TAU); g.fill(); }
            bar(g, 1008, yy + 15, 70 + i * 10, 9);
        }
        label(g, T.quiz, 950, 432);
        done(g);
    }
}

// ───────── capsule: the agent writes and edits, you get the capsule in three formats ─────────
function capsule(g, t, T) {
    if (t < 7.5) {
        const xs = [70, 440, 810], fold = eio(seg(t, 7.0, 7.5));
        xs.forEach((x, k) => {
            if (!card(g, x, 130, 320, 250, pop(t, 2.7 + k * 0.3) * (1 - fold))) return;
            label(g, `${T.scene} ${k + 1}`, x + 22, 158, PAL.dim);
            const live = seg(t, 4.4 + k * 0.4, 4.8 + k * 0.4);
            if (live > 0) { g.save(); g.globalAlpha *= live; scene(g, x + 22, 182, 276, 150, t, k); g.restore(); }
            else { for (let i = 0; i < 4; i++) bar(g, x + 22, 194 + i * 34, 220 - i * 30 + hash(k + i) * 40, 10); }
            done(g);
        });
        // the script waits for your approval, then the agent edits
        const okA = pop(t, 3.7);
        if (okA > 0 && fold < 1) {
            const press = Math.exp(-(((t - 3.95) / 0.07) ** 2));
            g.save(); g.globalAlpha = clamp(okA * 2) * (1 - fold);
            g.fillStyle = t > 3.95 ? PAL.accent : PAL.surf3; rr(g, 470, 410, 260, 54, 14); g.fill();
            g.font = font(22, 600); g.fillStyle = t > 3.95 ? '#fff' : PAL.text; g.textAlign = 'center'; g.textBaseline = 'middle';
            g.fillText(t > 3.95 ? `${T.approved} ✓` : T.approve, 600, 438 + press * 2); g.textAlign = 'left';
            const px = lerp(980, 640, eo(seg(t, 3.3, 3.85))), py = lerp(620, 440, eo(seg(t, 3.3, 3.85)));
            if (t < 4.6) { pointer(g, px, py, 1.3, press); ripple(g, px, py, t, 3.95); }
            g.restore();
        }
        if (t > 4.4) {
            const p = seg(t, 4.4, 7.0);
            g.save(); g.globalAlpha = 1 - fold;
            label(g, T.voice, 70, 530); wave(g, 230, 530, 900, p, 34, 3);
            label(g, T.music, 70, 600); wave(g, 230, 600, 900, p, 20, 7, `rgba(${PAL.ink},.35)`);
            g.restore();
        }
        return;
    }
    // three formats from the same edit
    const F = [{ w: 480, h: 270, l: '16:9' }, { w: 270, h: 270, l: '1:1' }, { w: 170, h: 302, l: '9:16' }];
    let x = (1200 - (480 + 270 + 170 + 80)) / 2;
    F.forEach((f, k) => {
        const a = pop(t, 7.7 + k * 0.3), y = 470 - f.h;
        if (card(g, x, y, f.w, f.h, a, { r: 14 })) {
            scene(g, x + 10, y + 10, f.w - 20, f.h - 20, t, k);
            play(g, x + f.w / 2, y + f.h / 2, 26);
            mono(g, f.l, x, 510, 20, PAL.text);
            done(g);
        }
        x += f.w + 40;
    });
}

// ───────── webinar: the agent speaks live, a hand goes up, the agent gives the floor ─────────
const PEOPLE = ['AK', 'MS', 'FD', 'YB', 'NT', 'LC', 'OD', 'RB', 'SE'];
function webinar(g, t, T) {
    if (t < 7.5) {
        const fold = eio(seg(t, 7.0, 7.5));
        if (card(g, 60, 120, 640, 400, pop(t, 2.6) * (1 - fold))) {
            g.fillStyle = PAL.surf2; rr(g, 80, 140, 600, 360, 12); g.fill();
            g.fillStyle = PAL.accent; g.beginPath(); g.arc(108, 172, 6, 0, TAU); g.fill(); label(g, T.live, 124, 173, PAL.accent);
            const floor = seg(t, 5.0, 5.2) * (1 - seg(t, 6.4, 6.6));
            const lvl = (0.5 + 0.5 * Math.sin(t * 9) * Math.sin(t * 3.7)) * (1 - floor);
            E.glow(g, 260, 330, 150, PAL.accent, 0.12 + 0.18 * lvl);
            g.fillStyle = PAL.accent; g.beginPath(); g.arc(260, 330, 62 + 10 * lvl, 0, TAU); g.fill();       // the agent's voice
            for (let i = 0; i < 4; i++) bar(g, 400, 270 + i * 40, 220 - i * 34, 12, `rgba(${PAL.ink},${i ? 0.18 : 0.4})`);
            if (floor > 0.5) {
                g.save(); g.font = font(26, 500); const s = T.floor, tw = g.measureText(s).width + 70;
                g.fillStyle = PAL.toast; rr(g, 380 - tw / 2, 440, tw, 46, 23); g.fill();
                g.fillStyle = PAL.text; g.textBaseline = 'middle'; g.fillText(s, 380 - tw / 2 + 35, 464); g.restore();
            }
            done(g);
        }
        PEOPLE.forEach((p, i) => {
            const a = pop(t, 2.9 + i * 0.08) * (1 - fold); if (a <= 0) return;
            const cx = 800 + (i % 3) * 130, cy = 190 + Math.floor(i / 3) * 130, on = i === 1;
            g.save(); g.globalAlpha = clamp(a * 2);
            const speaking = on && t > 5.0 && t < 6.5;
            g.fillStyle = PAL.surf3; g.beginPath(); g.arc(cx, cy, 44, 0, TAU); g.fill();
            if (speaking) { g.strokeStyle = PAL.accent; g.lineWidth = 4; g.beginPath(); g.arc(cx, cy, 52 + 4 * Math.abs(Math.sin(t * 8)), 0, TAU); g.stroke(); }
            g.font = font(22, 600); g.fillStyle = PAL.dim; g.textAlign = 'center'; g.textBaseline = 'middle'; g.fillText(p, cx, cy + 1); g.textAlign = 'left';
            if (on) {
                const h = pop(t, 4.0, 0.25) * (t < 6.5 ? 1 : 1 - seg(t, 6.5, 6.7));
                if (h > 0) {
                    g.globalAlpha *= clamp(h * 2);
                    const bw = 190, by = cy - 96 - (1 - h) * 10;
                    g.fillStyle = PAL.toast; rr(g, cx - bw / 2, by, bw, 40, 20); g.fill(); g.strokeStyle = PAL.accent; g.lineWidth = 1.5; rr(g, cx - bw / 2, by, bw, 40, 20); g.stroke();
                    mono(g, `${T.hand} · #1`, cx, by + 21, 15, PAL.accent, 'center');
                }
            }
            g.restore();
        });
        return;
    }
    // you get: everything around the session
    const C = [
        [T.registration, (x, y) => { for (let i = 0; i < 2; i++) { g.strokeStyle = PAL.line; g.lineWidth = 1.5; rr(g, x, y + i * 50, 190, 36, 8); g.stroke(); bar(g, x + 14, y + 13 + i * 50, 90, 9); } g.fillStyle = PAL.accent; rr(g, x, y + 112, 190, 40, 10); g.fill(); }],
        [T.invite, (x, y) => { for (let i = 0; i < 20; i++) { const on = i === 11; g.fillStyle = on ? PAL.accent : `rgba(${PAL.ink},.1)`; rr(g, x + (i % 5) * 40, y + Math.floor(i / 5) * 38, 30, 28, 5); g.fill(); } }],
        [T.reminders, (x, y) => { ['J-1', 'H-1', '0'].forEach((d, i) => { mono(g, d, x, y + 16 + i * 50, 16, i === 2 ? PAL.accent : PAL.dim); bar(g, x + 60, y + 11 + i * 50, 120 - i * 20, 10); }); }],
        [T.replay, (x, y) => { g.fillStyle = PAL.surf2; rr(g, x, y, 190, 110, 8); g.fill(); play(g, x + 95, y + 55, 22); wave(g, x, y + 140, 190, 1, 18, 5); }],
    ];
    C.forEach(([l, draw], k) => {
        const x = 45 + k * 285;
        if (!card(g, x, 150, 255, 290, pop(t, 7.7 + k * 0.25))) return;
        draw(x + 32, 190); label(g, l, x, 476);
        done(g);
    });
}

// ───────── course: the agent builds modules, lessons and quizzes, you get a certified course ─────────
function course(g, t, T) {
    if (t < 7.5) {
        const fold = eio(seg(t, 7.0, 7.5));
        [70, 450, 830].forEach((x, m) => {
            if (!card(g, x, 120, 300, 470, pop(t, 2.7 + m * 0.25) * (1 - fold))) return;
            label(g, `${T.module} ${m + 1}`, x + 24, 152, PAL.dim);
            for (let i = 0; i < 4; i++) {
                const quiz = i === 3, a = eo(seg(t, (quiz ? 5.6 : 3.3) + m * 0.35 + (quiz ? 0 : i * 0.3), (quiz ? 5.95 : 3.65) + m * 0.35 + (quiz ? 0 : i * 0.3)));
                if (a <= 0) continue;
                const y = 190 + i * 92 + (1 - a) * 40;
                g.save(); g.globalAlpha *= a;
                g.strokeStyle = quiz ? PAL.accent : PAL.line; g.lineWidth = quiz ? 2 : 1.5; rr(g, x + 20, y, 260, 72, 12); g.stroke();
                if (quiz) mono(g, T.quiz, x + 44, y + 37, 18, PAL.accent);
                else { play(g, x + 54, y + 36, 18); bar(g, x + 86, y + 26, 150 - i * 20, 10, `rgba(${PAL.ink},.35)`); bar(g, x + 86, y + 44, 90, 8); }
                g.restore();
            }
            done(g);
        });
        return;
    }
    // you get: the course, and a certificate anyone can verify
    if (card(g, 90, 130, 520, 420, pop(t, 7.6))) {
        for (let m = 0; m < 3; m++) {
            const y = 160 + m * 86;
            check(g, 130, y + 30, 16, t > 8.6 + m * 0.35 ? PAL.text : PAL.faint);
            bar(g, 166, y + 18, 220, 12, `rgba(${PAL.ink},.35)`); bar(g, 166, y + 38, 140, 9);
        }
        g.font = serif(38); g.fillStyle = PAL.text; g.textBaseline = 'alphabetic'; g.fillText(T.courseName, 120, 470);
        label(g, T.export, 120, 510);
        done(g);
    }
    const ca = pop(t, 9.4, 0.35);
    if (card(g, 680, 200, 420, 260, ca, { fill: PAL.surf2, stroke: PAL.accent })) {
        E.glow(g, 890, 330, 300, PAL.accent, 0.14);
        g.font = serif(46, true); g.fillStyle = PAL.text; g.textBaseline = 'alphabetic'; g.fillText(T.certificate, 716, 280);
        bar(g, 716, 318, 200, 12, `rgba(${PAL.ink},.3)`); bar(g, 716, 344, 140, 12);
        mono(g, `${T.verified} ✓`, 716, 412, 18, PAL.accent);
        E.litShape(g, E.sparklePath(1050, 410, 34, 0.22), { accent: true, glowR: 22, bbox: [1016, 376, 68, 68] });
        done(g);
    }
}

// ───────── SOP Studio: a document dropped, the procedure drawn out step by step with its roles, published ─────────
function sopDoc(g, x, y, w, h, t, T, stepsUntil = 99) {
    E.panel(g, x, y, w, h, { r: 14, fill: PAL.surf, cheap: true });
    label(g, T.procedure, x + 24, y + 30, PAL.dim);
    bar(g, x + 24, y + 54, w * 0.55, 14, `rgba(${PAL.ink},.45)`);
    for (let i = 0; i < 4; i++) {
        const a = eo(seg(t, 3.2 + i * 0.45, 3.5 + i * 0.45)); if (a <= 0 || i >= stepsUntil) continue;
        const yy = y + 100 + i * 58;
        g.save(); g.globalAlpha *= a; g.translate((1 - a) * 18, 0);
        g.fillStyle = PAL.bg0; g.strokeStyle = PAL.accent; g.lineWidth = 2; g.beginPath(); g.arc(x + 40, yy, 16, 0, TAU); g.fill(); g.stroke();
        g.font = font(16, 600, 'mono'); g.fillStyle = PAL.accent; g.textAlign = 'center'; g.textBaseline = 'middle'; g.fillText(String(i + 1), x + 40, yy + 1); g.textAlign = 'left';
        bar(g, x + 70, yy - 6, w * (0.42 - i * 0.04), 11);
        if (i === 1) { // the role of the step
            const r = pop(t, 4.25, 0.25); if (r > 0) {
                g.globalAlpha *= clamp(r * 2); const tw = 150;
                g.fillStyle = `rgba(250,93,25,.12)`; rr(g, x + w - tw - 24, yy - 16, tw, 32, 16); g.fill();
                mono(g, T.role, x + w - tw / 2 - 24, yy + 1, 14, PAL.accent, 'center');
            }
        }
        g.restore();
    }
}
function sop(g, t, T) {
    if (t < 7.5) {
        const fold = eio(seg(t, 7.0, 7.5));
        g.save(); g.globalAlpha *= 1 - fold;
        // the document dropped from the PC: Word or PDF, its structure read
        const d = back(seg(t, 2.6, 3.0), 1.3), fx = lerp(60, 120, eo(seg(t, 2.6, 3.0)));
        if (d > 0 && card(g, fx, 170, 220, 280, d)) {
            g.fillStyle = PAL.surf2; rr(g, fx + 24, 196, 172, 200, 8); g.fill();
            for (let i = 0; i < 7; i++) bar(g, fx + 42, 220 + i * 24, 120 - (i % 3) * 22, 8);
            mono(g, 'PROCEDURE.DOCX', fx + 110, 425, 14, PAL.dim, 'center');
            done(g);
        }
        // the read: a line runs from the file to the procedure
        const run = seg(t, 2.9, 3.3);
        if (run > 0) { g.strokeStyle = PAL.accent; g.lineWidth = 2; g.setLineDash([6, 8]); g.beginPath(); g.moveTo(360, 310); g.lineTo(lerp(360, 440, run), 310); g.stroke(); g.setLineDash([]); }
        if (t > 3.0) sopDoc(g, 450, 130, 680, 360, t, T);
        // published: version 1, read by the teams and by their assistant
        const pub = pop(t, 6.2, 0.3);
        if (pub > 0) {
            const press = Math.exp(-(((t - 6.2) / 0.07) ** 2));
            g.save(); g.globalAlpha *= clamp(pub * 2);
            g.fillStyle = PAL.accent; rr(g, 900, 520, 230, 54, 14); g.fill();
            g.font = font(22, 600); g.fillStyle = '#fff'; g.textAlign = 'center'; g.textBaseline = 'middle'; g.fillText(`${T.published} · v1`, 1015, 548 + press * 2); g.textAlign = 'left';
            g.restore();
            const px = lerp(1180, 1010, eo(seg(t, 5.7, 6.15))), py = lerp(700, 550, eo(seg(t, 5.7, 6.15)));
            if (t < 6.9) { pointer(g, px, py, 1.3, press); ripple(g, px, py, t, 6.2); }
        }
        g.restore();
        return;
    }
    // you get: the procedure, its PDF guide, its diagram, and a tutorial made from it
    const C = [
        [T.procedure, (x, y) => { for (let i = 0; i < 4; i++) { g.strokeStyle = PAL.accent; g.lineWidth = 2; g.beginPath(); g.arc(x + 12, y + 12 + i * 30, 9, 0, TAU); g.stroke(); bar(g, x + 32, y + 7 + i * 30, 120 - i * 14, 9); } }],
        [T.pdf, (x, y) => { g.fillStyle = PAL.surf2; rr(g, x + 30, y - 6, 130, 150, 6); g.fill(); g.fillStyle = PAL.accent; g.fillRect(x + 30, y - 6, 130, 30); for (let i = 0; i < 4; i++) bar(g, x + 46, y + 44 + i * 20, 90, 8); }],
        [T.diagram, (x, y) => { const B = [[x + 50, y], [x + 50, y + 56], [x + 50, y + 112]]; g.strokeStyle = PAL.line; g.lineWidth = 2; g.beginPath(); g.moveTo(x + 95, y + 34); g.lineTo(x + 95, y + 56); g.moveTo(x + 95, y + 90); g.lineTo(x + 95, y + 112); g.stroke(); B.forEach(([bx, by], i) => { g.fillStyle = i === 1 ? `rgba(250,93,25,.16)` : PAL.surf2; rr(g, bx, by, 90, 34, 8); g.fill(); }); }],
        [T.video, (x, y) => { g.fillStyle = PAL.surf2; rr(g, x, y, 190, 110, 8); g.fill(); play(g, x + 95, y + 55, 22); }],
    ];
    C.forEach(([l, draw], k) => {
        const x = 45 + k * 285;
        if (!card(g, x, 150, 255, 290, pop(t, 7.7 + k * 0.25))) return;
        draw(x + 32, 190); label(g, l, x, 476);
        done(g);
    });
}

// ───────── learners: a question to the assistant, the answer with its source and the video at the right moment ─────────
function learners(g, t, T) {
    if (t < 7.5) {
        const fold = eio(seg(t, 7.0, 7.5));
        g.save(); g.globalAlpha *= 1 - fold;
        if (card(g, 60, 130, 560, 440, pop(t, 2.6))) {
            g.fillStyle = PAL.accent; g.beginPath(); g.arc(98, 170, 14, 0, TAU); g.fill();
            label(g, T.assistant, 124, 171, PAL.dim);
            for (let i = 0; i < 5; i++) { const a = seg(t, 3.0 + i * 0.22, 3.3 + i * 0.22); bar(g, 90, 220 + i * 34, (440 - (i % 3) * 70) * eo(a), 11); }
            // the source: the course and the moment of the video
            const src = pop(t, 4.5, 0.3);
            if (src > 0) {
                g.save(); g.globalAlpha *= clamp(src * 2);
                g.strokeStyle = PAL.accent; g.lineWidth = 2; rr(g, 90, 410, 440, 64, 14); g.stroke();
                play(g, 124, 442, 16); mono(g, T.source, 150, 443, 15, PAL.text);
                g.restore();
            }
            done(g);
        }
        // the video opens at that moment
        const v = eo(seg(t, 5.1, 5.6));
        if (v > 0 && card(g, 660, 150, 480, 300, v)) {
            const [src, sg] = erpBuf(); drawERP(sg, lerp(3.2, 4.4, seg(t, 5.4, 6.9)), 0);
            g.drawImage(src, 676, 166, 448, 254);
            g.fillStyle = PAL.line; g.fillRect(676, 432, 448, 3);
            const p = lerp(0.42, 0.58, seg(t, 5.4, 6.9)); g.fillStyle = PAL.accent; g.fillRect(676, 432, 448 * p, 3);
            g.beginPath(); g.arc(676 + 448 * p, 433.5, 7, 0, TAU); g.fill();
            done(g);
        }
        const px = lerp(1150, 400, eo(seg(t, 4.4, 4.95))), py = lerp(680, 442, eo(seg(t, 4.4, 4.95)));
        if (t > 4.3 && t < 6.0) { pointer(g, px, py, 1.3, Math.exp(-(((t - 5.0) / 0.07) ** 2))); ripple(g, px, py, t, 5.0); }
        g.restore();
        return;
    }
    // you get: the course finished, the quiz passed, the certificate delivered
    if (card(g, 90, 150, 520, 360, pop(t, 7.6))) {
        g.font = serif(36); g.fillStyle = PAL.text; g.textBaseline = 'alphabetic'; g.fillText(T.courseName, 120, 220);
        g.fillStyle = PAL.line; rr(g, 120, 260, 450, 12, 6); g.fill();
        g.fillStyle = PAL.accent; rr(g, 120, 260, 450 * eo(seg(t, 7.8, 8.7)), 12, 6); g.fill();
        for (let m = 0; m < 3; m++) { const y = 320 + m * 56; check(g, 140, y, 16, t > 8.1 + m * 0.25 ? PAL.text : PAL.faint); bar(g, 176, y - 6, 220 - m * 30, 11, `rgba(${PAL.ink},.3)`); }
        mono(g, `${T.quiz} ✓`, 120, 480, 16, t > 8.9 ? PAL.accent : PAL.faint);
        done(g);
    }
    const ca = pop(t, 9.3, 0.35);
    if (card(g, 680, 200, 420, 260, ca, { fill: PAL.surf2, stroke: PAL.accent })) {
        E.glow(g, 890, 330, 300, PAL.accent, 0.14);
        g.font = serif(46, true); g.fillStyle = PAL.text; g.textBaseline = 'alphabetic'; g.fillText(T.certificate, 716, 280);
        bar(g, 716, 318, 200, 12, `rgba(${PAL.ink},.3)`); bar(g, 716, 344, 140, 12);
        mono(g, `${T.verified} ✓`, 716, 412, 18, PAL.accent);
        E.litShape(g, E.sparklePath(1050, 410, 34, 0.22), { accent: true, glowR: 22, bbox: [1016, 376, 68, 68] });
        done(g);
    }
}

const DRAW = { tutorial, capsule, webinar, course, sop, learners };

// the stage never moves: draw it once per size and theme, then copy it
let stageKey = '';
function stage(g) {
    const cw = g.canvas.width, ch = g.canvas.height, key = [cw, ch, E.B, PAL.bg0, PAL.ink].join();
    const [c, sg] = E.buf('episode-stage', cw, ch);
    if (key !== stageKey) {
        stageKey = key;
        E.reset(sg);
        E.bg(sg, { cool: 0.4 });
        E.grid(sg, { ox: E.W / 2, oy: E.H / 2, scale: 1, alpha: 0.7 });
    }
    g.setTransform(1, 0, 0, 1, 0, 0);
    g.drawImage(c, 0, 0);
}

export function renderEpisode(g, id, t, T) {
    t = clamp(t, 0, EP_DUR);
    stage(g);
    E.reset(g, (E.W - BOX.w) / 2, (E.H - BOX.h) / 2);
    ask(g, t, T.asks[id]);
    if (t >= 2.5) DRAW[id](g, t, T);
    E.reset(g);
}
