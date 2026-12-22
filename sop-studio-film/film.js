// film.js — « SOP Studio », the film of the product page. render(g, t) is deterministic; t is film time.
// Same art direction as « Agents Live » (agents-live-film/): DemoBox's Dark Tech Keynote engine, one accent, stick figures.
// Story: the pile of versions → the document dropped → steps and roles → corrected together → published (v2) →
// produced (PDF guide, flowchart, filmed tutorial) → the assistant answers with the exact step → title.
import * as E from './engine.js';
import { clamp, lerp, seg, eo, eio, back, TAU } from './lib.js';
import { pointer, ripple, mono, bar } from './hero.js';

const { PAL, rr, font, rgba } = E;
export const DUR = 38.5;
const serif = (px, it = false) => `${it ? 'italic ' : ''}400 ${px}px ${E.FONT.serif}`;
const pop = (t, a, d = 0.3) => back(seg(t, a, a + d), 1.3);
const fade = (t, a, b, i = 0.3, o = 0.3) => Math.min(seg(t, a, a + i), 1 - seg(t, b - o, b));

// ───────── the voice ─────────
export const START = { l01: 0.3, l02: 4.4, l03: 8.45, l04: 10.0, l05: 13.4, l06: 17.7, l07: 21.5, l08: 27.3, l09: 31.45, l10: 32.9 };
let ENV = {}, LINES = [];
export function setVoice(env, lines) { ENV = env; LINES = lines; }
const dur = (id) => (ENV[id]?.length ?? 0) / 24;
function level(t) { let v = 0; for (const id in START) { const k = Math.floor((t - START[id]) * 24), e = ENV[id]; if (e && k >= 0 && k < e.length) v = Math.max(v, e[k]); } return v; }
const CUTS = [8.3, 21.4, 27.1, 31.1];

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
    const { a = 1, look = 0, shrug = 0 } = o;
    if (a <= 0) return;
    const lw = 8 * Math.sqrt(h / 380);
    g.save(); g.globalAlpha *= a; g.strokeStyle = PAL.text; g.lineWidth = lw; g.lineCap = 'round'; g.lineJoin = 'round';
    const hip = [x, y - 0.47 * h], neck = [x + look * 0.03 * h, y - 0.82 * h], sh = [neck[0], neck[1] + 0.04 * h], hd = [neck[0] + look * 0.03 * h, neck[1] - 0.09 * h];
    g.beginPath(); curve(g, hip, [x, (hip[1] + neck[1]) / 2], neck);
    for (const s of [-1, 1]) curve(g, hip, [x + s * 0.04 * h, y - 0.24 * h], [x + s * 0.09 * h, y]);
    const up = eio(shrug);
    for (const s of [-1, 1]) { const hn = [x + s * lerp(0.11, 0.2, up) * h, lerp(y - 0.42 * h, neck[1] - 0.02 * h, up)]; curve(g, sh, [(sh[0] + hn[0]) / 2, Math.max(sh[1], hn[1]) + 0.07 * h * (1 - up)], hn); }
    g.stroke(); g.beginPath(); g.arc(hd[0], hd[1], 0.085 * h, 0, TAU); g.fillStyle = PAL.bg0; g.fill(); g.stroke(); g.restore();
}
function orb(g, x, y, r, lv = 0, a = 1) {
    if (a <= 0 || r <= 0) return;
    g.save(); g.globalAlpha *= a;
    E.glow(g, x, y, r * 3.2, PAL.accent, 0.16 + 0.22 * lv);
    for (let i = 0; i < 3; i++) { const k = (i + 1) / 3; g.strokeStyle = rgba(PAL.accent, (0.32 - i * 0.09) * (0.35 + lv)); g.lineWidth = 2; g.beginPath(); g.arc(x, y, r * (1.18 + k * 0.5 * (0.4 + lv)), 0, TAU); g.stroke(); }
    const r2 = r * (1 + 0.07 * lv), gr = g.createRadialGradient(x - r2 * 0.3, y - r2 * 0.35, r2 * 0.1, x, y, r2);
    gr.addColorStop(0, E.mix(PAL.accent, '#ffffff', 0.35)); gr.addColorStop(1, PAL.accent);
    g.fillStyle = gr; g.beginPath(); g.arc(x, y, r2, 0, TAU); g.fill();
    g.fillStyle = 'rgba(255,255,255,.92)';
    for (let i = -2; i <= 2; i++) { const hh = r * (0.16 + 0.5 * lv * (1 - Math.abs(i) * 0.22) * (0.6 + 0.4 * Math.sin(i * 1.7 + lv * 9))); rr(g, x + i * r * 0.22 - r * 0.05, y - hh / 2, r * 0.1, hh, r * 0.05); g.fill(); }
    g.restore();
}
// a document sheet: title, lines, a page count
function sheet(g, x, y, w, h, o = {}) {
    const { name = '', rot = 0, a = 1, lines = 9, tag = null } = o;
    if (a <= 0) return;
    g.save(); g.globalAlpha *= a; g.translate(x + w / 2, y + h / 2); g.rotate(rot); g.translate(-w / 2, -h / 2);
    E.panel(g, 0, 0, w, h, { r: 10, fill: PAL.surf, cheap: true });
    mono(g, name, 22, 30, 13, PAL.dim);
    g.fillStyle = PAL.line; g.fillRect(0, 54, w, 1);
    for (let i = 0; i < lines; i++) bar(g, 22, 76 + i * 24, (w - 44) * (i % 4 === 3 ? 0.55 : 0.92 - (i % 3) * 0.08), 8);
    if (tag) chip(g, tag, w - 92, h - 30, 13);
    g.restore();
}
function cursor2(g, x, y, name, a = 1) { // a co-editor's cursor: grey, with its name
    if (a <= 0) return;
    g.save(); g.globalAlpha *= a; g.translate(x, y);
    const p = new Path2D(); p.moveTo(0, 0); p.lineTo(0, 26); p.lineTo(7, 20); p.lineTo(12, 31); p.lineTo(16, 29); p.lineTo(11, 18); p.lineTo(20, 18); p.closePath();
    g.fillStyle = PAL.dim; g.fill(p); g.font = font(14, 600);
    const w = g.measureText(name).width + 16; g.fillStyle = PAL.dim; rr(g, 16, 30, w, 24, 12); g.fill();
    g.fillStyle = PAL.bg0; g.textBaseline = 'middle'; g.fillText(name, 24, 43); g.restore();
}

// ───────── 1 · the pile of versions (0–8.3) ─────────
const DOCS = [['AVOIRS.DOCX', -0.06, 600, 300], ['AVOIRS_V2.DOCX', 0.03, 760, 275], ['AVOIRS_FINAL.DOCX', -0.02, 920, 295], ['AVOIRS_FINAL_2.PDF', 0.07, 1080, 280]];
const PEOPLE = [[560, 860], [960, 860], [1360, 860]];
function pile(g, t) {
    if (t > 8.6) return;
    const gather = eio(seg(t, 7.65, 8.25));
    g.save(); g.globalAlpha *= 1 - seg(t, 8.0, 8.35);
    // « 40 pages »: the counter climbs
    const pages = Math.round(40 * eo(seg(t, 0.35, 1.2)));
    const pa = clamp(pop(t, 0.3, 0.3) * 2) * (1 - gather);
    txt(g, `${pages}`, 940, 130, 96, { wt: 600, align: 'center', a: pa });
    g.save(); g.globalAlpha *= pa; mono(g, 'PAGES', 1015, 140, 18, PAL.mute); g.restore();
    // « Trois versions »: the sheets fall in, each its own version
    DOCS.forEach(([name, rot, x, y], i) => {
        const at = i === 0 ? 0.5 : 1.45 + (i - 1) * 0.22, k = pop(t, at, 0.4);
        const gx = lerp(x, 880, gather), gy = lerp(y, 300, gather);
        sheet(g, gx, gy - (1 - k) * 60, 260, 330, { name, rot: rot * (1 - gather), a: clamp(k * 2), tag: i === 3 ? 'LAQUELLE ?' : null });
    });
    // « personne ne sait laquelle »: a question mark over each sheet
    DOCS.forEach(([, , x, y], i) => { const q = pop(t, 2.6 + i * 0.12, 0.3); if (q > 0) txt(g, '?', x + 130, y - 30 - q * 8, 46, { wt: 600, c: PAL.mute, align: 'center', a: clamp(q * 2) * (1 - gather) }); });
    // « chacun demande à son voisin, et chacun fait à sa façon »
    const floor = 860;
    g.fillStyle = PAL.faint; g.fillRect(360, floor, 1200, 2);
    PEOPLE.forEach(([x], i) => {
        const a = clamp(pop(t, 4.45 + i * 0.12, 0.3) * 2) * (1 - gather);
        figure(g, x, floor, 150, { a, look: i === 1 ? Math.sin(t * 3) : i === 0 ? 1 : -1, shrug: seg(t, 5.0, 5.4) * (1 - seg(t, 6.0, 6.3)) });
    });
    // they ask each other: arcs from one head to the next
    for (let i = 0; i < 2; i++) {
        const p = eio(seg(t, 5.0 + i * 0.25, 5.5 + i * 0.25)) * (1 - seg(t, 6.2, 6.5)) * (1 - gather);
        if (p <= 0) continue;
        const [x0] = PEOPLE[i], [x1] = PEOPLE[i + 1];
        g.save(); g.strokeStyle = rgba(PAL.text, 0.35); g.setLineDash([6, 8]); g.lineWidth = 2; g.beginPath();
        const steps = 24; for (let k = 0; k <= steps * p; k++) { const u = k / steps, px = lerp(x0 + 20, x1 - 20, u), py = floor - 175 - Math.sin(u * Math.PI) * 60; k === 0 ? g.moveTo(px, py) : g.lineTo(px, py); }
        g.stroke(); g.restore();
    }
    // and each one goes their own way: three diverging trails
    const ends = [[300, 640], [960, 560], [1640, 660]];
    PEOPLE.forEach(([x], i) => {
        const p = eio(seg(t, 6.3 + i * 0.12, 7.2 + i * 0.12)) * (1 - gather);
        if (p <= 0) return;
        const [ex, ey] = ends[i];
        g.save(); g.strokeStyle = rgba(PAL.text, 0.5); g.lineWidth = 2.5; g.setLineDash([2, 10]); g.lineCap = 'round'; g.beginPath();
        for (let k = 0; k <= 30 * p; k++) { const u = k / 30, px = lerp(x, ex, u) + Math.sin(u * 6 + i) * 30 * (1 - u), py = lerp(floor - 190, ey, u); k === 0 ? g.moveTo(px, py) : g.lineTo(px, py); }
        g.stroke(); g.restore();
        if (p > 0.95) mono(g, ['FAÇON A', 'FAÇON B', 'FAÇON C'][i], ex, ey - 26, 15, PAL.mute, 'center');
    });
    g.restore();
    // everything collapses into one point of light: the agent is coming
    if (t > 7.7) E.glow(g, 960, 460, 420 * eo(seg(t, 7.8, 8.4)), PAL.accent, 0.25 * (1 - seg(t, 8.35, 8.9)));
}

// ───────── 2 · SOP Studio: dropped, structured, corrected, published (8.3–21.5) ─────────
const WIN = { x: 240, y: 110, w: 1440, h: 780 };
const MAIN = { x: 600, y: 210, w: 1020 };
const STEPS = [
    ['Recevoir la demande', '@Commercial'], ['Vérifier la facture', '@Comptable'], ['Saisir l\'avoir', '@Comptable'],
    ['Valider l\'avoir', '@Responsable'], ['Prévenir le client', '@Commercial'],
];
const STEP_Y = (i) => MAIN.y + 24 + i * 112;
const STEP_AT = (i) => 10.35 + i * 0.2;
function studio(g, t) {
    if (t < 8.25 || t > 22.2) return;
    const open = eio(seg(t, 8.3, 8.85)), shrink = eio(seg(t, 21.35, 22.1));
    g.save(); g.globalAlpha *= open * (1 - shrink);
    const s = lerp(0.96, 1, open); g.translate(960, 500); g.scale(s, s); g.translate(-960, -500);
    E.panel(g, WIN.x, WIN.y, WIN.w, WIN.h, { r: 22, fill: PAL.surf });
    // header: the name, the procedure, its version, publish
    g.fillStyle = PAL.line; g.fillRect(WIN.x, WIN.y + 70, WIN.w, 1);
    orb(g, WIN.x + 40, WIN.y + 35, 13, level(t) * (t > 9.9 && t < 13 ? 1 : 0.3), 1);
    txt(g, 'SOP Studio', WIN.x + 66, WIN.y + 36, 20, { wt: 600 });
    mono(g, 'AVOIRS CLIENTS', WIN.x + 200, WIN.y + 37, 15, PAL.mute);
    const v2 = pop(t, 18.55, 0.35);
    chip(g, v2 > 0.05 ? 'v2 · PUBLIÉE' : 'BROUILLON', WIN.x + WIN.w - 330, WIN.y + 36, 14, { solid: v2 > 0.05 });
    // the publish button, pressed by the agent's pointer
    const press = Math.exp(-(((t - 18.25) / 0.06) ** 2));
    g.save(); const bx = WIN.x + WIN.w - 160, by = WIN.y + 16, bw = 130, bh = 40;
    g.translate(bx + bw / 2, by + bh / 2); g.scale(1 - 0.06 * press, 1 - 0.06 * press); g.translate(-bx - bw / 2, -by - bh / 2);
    g.fillStyle = PAL.accent; rr(g, bx, by, bw, bh, 10); g.fill(); txt(g, 'Publier', bx + bw / 2, by + bh / 2 + 1, 17, { wt: 600, c: '#fff', align: 'center' }); g.restore();
    // left: the outline, built with the steps
    mono(g, 'PLAN', WIN.x + 34, WIN.y + 110, 13, PAL.faint);
    STEPS.forEach(([name], i) => { const a = clamp(pop(t, STEP_AT(i) + 0.1, 0.3) * 2); txt(g, `${i + 1}. ${name}`, WIN.x + 34, WIN.y + 150 + i * 40, 17, { c: i === 3 && t > 13.5 && t < 17.4 ? PAL.accent : PAL.dim, a }); });
    g.fillStyle = PAL.line; g.fillRect(WIN.x + 330, WIN.y + 71, 1, WIN.h - 71);
    // the drop zone, until the steps take its place
    const dz = fade(t, 8.5, 10.4, 0.3, 0.35);
    if (dz > 0) {
        g.save(); g.globalAlpha *= dz; g.strokeStyle = rgba(PAL.accent, 0.7); g.setLineDash([10, 8]); g.lineWidth = 2;
        const hit = Math.exp(-(((t - 9.45) / 0.12) ** 2));
        rr(g, MAIN.x, MAIN.y, MAIN.w, 540, 20); g.stroke(); g.setLineDash([]);
        g.fillStyle = rgba(PAL.accent, 0.05 + 0.1 * hit); rr(g, MAIN.x, MAIN.y, MAIN.w, 540, 20); g.fill();
        txt(g, 'Déposez un Word ou un PDF', MAIN.x + MAIN.w / 2, MAIN.y + 400, 22, { c: PAL.dim, align: 'center', a: 1 - seg(t, 9.4, 9.6) });
        // reading the document
        const rd = seg(t, 9.55, 10.15);
        if (rd > 0) { mono(g, 'LECTURE DU DOCUMENT…', MAIN.x + MAIN.w / 2, MAIN.y + 400, 15, PAL.mute, 'center'); bar(g, MAIN.x + 310, MAIN.y + 430, 400, 6); bar(g, MAIN.x + 310, MAIN.y + 430, 400 * eio(rd), 6, PAL.accent); }
        g.restore();
    }
    // the file flies in and lands
    const fly = eio(seg(t, 8.6, 9.42));
    if (t > 8.55 && t < 9.9) {
        const fx = lerp(180, MAIN.x + MAIN.w / 2, fly), fy = lerp(60, MAIN.y + 250, fly) - Math.sin(fly * Math.PI) * 90;
        g.save(); g.globalAlpha *= 1 - seg(t, 9.55, 9.85); E.fileIcon(g, fx, fy, 2.2 * (1 - 0.15 * seg(t, 9.42, 9.6)), { name: 'AVOIRS_FINAL_2.PDF', ext: 'PDF', tint: PAL.accent }); g.restore();
    }
    ripple(g, MAIN.x + MAIN.w / 2, MAIN.y + 250, t, 9.43);
    // the steps, each with who does it
    STEPS.forEach(([name, role], i) => {
        const k = pop(t, STEP_AT(i), 0.35); if (k <= 0) return;
        const y = STEP_Y(i), focus = i === 3 ? fade(t, 13.5, 17.3) : 0;
        g.save(); g.globalAlpha *= clamp(k * 2); g.translate(0, (1 - k) * 24);
        E.panel(g, MAIN.x, y, MAIN.w, 92, { r: 14, fill: PAL.surf2, cheap: true, stroke: focus > 0 ? rgba(PAL.accent, 0.4 + 0.5 * focus) : PAL.line });
        g.fillStyle = rgba(PAL.accent, 0.14); g.beginPath(); g.arc(MAIN.x + 46, y + 46, 22, 0, TAU); g.fill();
        txt(g, `${i + 1}`, MAIN.x + 46, y + 47, 20, { wt: 700, c: PAL.accent, align: 'center' });
        txt(g, name, MAIN.x + 90, y + 34, 23, { wt: 600 });
        bar(g, MAIN.x + 90, y + 60, 360 - i * 30, 8);
        // the role arrives with « qui fait quoi »
        chip(g, role, MAIN.x + MAIN.w - 210, y + 46, 16, { a: clamp(pop(t, 11.55 + i * 0.1, 0.3) * 2) });
        // the correction typed in step 4
        if (i === 3) {
            const typed = 'au-delà de 500 000 FCFA', n = Math.floor(typed.length * seg(t, 15.2, 16.15));
            if (n > 0) { txt(g, typed.slice(0, n), MAIN.x + 90 + 250, y + 34, 21, { c: PAL.accent }); if (t < 16.6 && Math.floor(t * 4) % 2 === 0) { g.fillStyle = PAL.accent; g.fillRect(MAIN.x + 90 + 250 + n * 10.3, y + 20, 2, 28); } }
        }
        g.restore();
    });
    // the comment on step 4, then resolved
    const cm = pop(t, 14.35, 0.35), res = eio(seg(t, 16.75, 17.15));
    if (cm > 0 && res < 1) {
        const cx = MAIN.x + 400, cy = STEP_Y(3) - 100;
        g.save(); g.globalAlpha *= clamp(cm * 2) * (1 - res); g.translate(0, (1 - cm) * 14);
        E.panel(g, cx, cy, 360, 78, { r: 14, fill: PAL.surf, cheap: true });
        g.fillStyle = PAL.dim; g.beginPath(); g.arc(cx + 34, cy + 39, 16, 0, TAU); g.fill(); txt(g, 'A', cx + 34, cy + 40, 15, { wt: 700, c: PAL.bg0, align: 'center' });
        txt(g, 'Awa', cx + 62, cy + 26, 15, { wt: 600, c: PAL.dim }); txt(g, 'Il manque le seuil de validation ?', cx + 62, cy + 50, 17);
        g.restore();
    }
    if (res > 0 && res < 1 || (t > 16.75 && t < 17.6)) { const k = fade(t, 16.75, 17.6, 0.2, 0.3); chip(g, '✓ RÉSOLU', MAIN.x + MAIN.w - 210, STEP_Y(3) - 30, 14, { a: k, solid: true }); }
    // two people in the same document: Awa and you (the agent's orange pointer stands for you)
    const awa = fade(t, 13.45, 17.4);
    if (awa > 0) {
        const ax = lerp(1500, MAIN.x + 770, eio(seg(t, 13.5, 14.3))), ay = lerp(860, STEP_Y(3) - 16, eio(seg(t, 13.5, 14.3)));
        cursor2(g, ax, ay, 'Awa', awa);
    }
    const pt = [[t < 13.4 ? 1500 : lerp(1500, MAIN.x + 340, eio(seg(t, 14.6, 15.15))), t < 13.4 ? 1000 : lerp(1000, STEP_Y(3) + 40, eio(seg(t, 14.6, 15.15)))]];
    if (t > 14.5 && t < 17.5) { pointer(g, pt[0][0], pt[0][1], 1.1, 0); txt(g, 'Vous', pt[0][0] + 30, pt[0][1] + 50, 15, { wt: 600, c: PAL.accent }); }
    if (t > 17.6 && t < 18.9) { const p = eio(seg(t, 17.6, 18.2)); const x = lerp(MAIN.x + 600, WIN.x + WIN.w - 100, p), y = lerp(STEP_Y(3) + 40, WIN.y + 40, p); pointer(g, x, y, 1.1, Math.exp(-(((t - 18.25) / 0.06) ** 2))); }
    ripple(g, WIN.x + WIN.w - 95, WIN.y + 36, t, 18.27);
    // the versions: v1 → v2
    const vr = fade(t, 18.7, 21.3);
    if (vr > 0) {
        g.save(); g.globalAlpha *= vr; const vx = WIN.x + 34, vy = WIN.y + WIN.h - 60;
        mono(g, 'VERSIONS', vx, vy - 34, 13, PAL.faint);
        g.fillStyle = PAL.mute; g.beginPath(); g.arc(vx + 10, vy, 8, 0, TAU); g.fill(); txt(g, 'v1', vx + 26, vy + 1, 16, { c: PAL.mute });
        g.fillStyle = PAL.line; g.fillRect(vx + 60, vy - 1, 120 * eio(seg(t, 18.7, 19.2)), 2);
        g.fillStyle = PAL.accent; g.beginPath(); g.arc(vx + 196, vy, 9 * pop(t, 19.1, 0.3), 0, TAU); g.fill(); txt(g, 'v2', vx + 214, vy + 1, 16, { wt: 600, c: PAL.accent, a: seg(t, 19.1, 19.3) });
        g.restore();
    }
    g.restore();
}
// « tout le monde lit la même »: the teams, around the window, light up together
const TEAMS = [['COMPTABILITÉ', 80, 930], ['VENTES', 760, 960], ['DIRECTION', 1440, 930]];
function teams(g, t) {
    const a = fade(t, 19.55, 22.0, 0.4, 0.4);
    if (a <= 0) return;
    g.save(); g.globalAlpha *= a;
    TEAMS.forEach(([name, x, y], i) => {
        const on = eo(seg(t, 20.15 + i * 0.15, 20.5 + i * 0.15));
        E.panel(g, x, y, 400, 120, { r: 16, fill: PAL.surf, cheap: true, stroke: on > 0.5 ? rgba(PAL.accent, 0.6) : PAL.line });
        mono(g, name, x + 24, y + 30, 14, on > 0.5 ? PAL.accent : PAL.mute);
        for (let k = 0; k < 5; k++) { g.strokeStyle = PAL.text; g.lineWidth = 3; g.beginPath(); g.arc(x + 50 + k * 70, y + 80, 15, 0, TAU); g.stroke(); }
        if (on > 0) chip(g, 'v2', x + 330, y + 30, 13, { a: on, solid: true });
        // the line from the procedure to the team
        g.strokeStyle = rgba(PAL.accent, 0.5 * on); g.lineWidth = 2; g.beginPath(); g.moveTo(960, 890); g.lineTo(x + 200, y); g.stroke();
    });
    g.restore();
}

// ───────── 3 · produced from it: PDF guide, flowchart, filmed tutorial (21.4–27.2) ─────────
const OUT = [{ x: 330, at: 23.05 }, { x: 790, at: 24.55 }, { x: 1250, at: 26.0 }], OW = 360, OH = 470, OY = 260;
function outputs(g, t) {
    if (t < 21.3 || t > 27.5) return;
    const out = eio(seg(t, 27.0, 27.4));
    g.save(); g.globalAlpha *= 1 - out;
    // the procedure, small, at the centre top: everything comes from it
    const src = eio(seg(t, 21.4, 22.1));
    sheet(g, lerp(560, 860, src), lerp(250, 70, src), lerp(800, 200, src), lerp(560, 150, src) , { name: 'AVOIRS · V2', lines: src > 0.9 ? 2 : 9, a: 1 });
    OUT.forEach(({ x, at }, i) => {
        const k = pop(t, at - 0.25, 0.45); if (k <= 0) return;
        const y = OY + (1 - k) * 80;
        g.save(); g.globalAlpha *= clamp(k * 2);
        // a thread from the procedure
        g.strokeStyle = rgba(PAL.accent, 0.45); g.lineWidth = 2; g.setLineDash([4, 8]); g.beginPath(); g.moveTo(960, 225); g.quadraticCurveTo((960 + x + OW / 2) / 2, 240, x + OW / 2, y); g.stroke(); g.setLineDash([]);
        E.panel(g, x, y, OW, OH, { r: 18, fill: PAL.surf });
        const lt = t - at;
        if (i === 0) { // the PDF guide: a cover in the company's colour
            g.fillStyle = PAL.accent; rr(g, x + 24, y + 24, OW - 48, 150, 12); g.fill();
            mono(g, 'GUIDE PDF', x + 48, y + 60, 14, '#fff'); txt(g, 'Avoirs clients', x + 48, y + 120, 34, { fam: 'serif', c: '#fff' });
            for (let r = 0; r < 6; r++) { const a = clamp((lt - r * 0.08) * 4); bar(g, x + 36, y + 210 + r * 34, (OW - 72) * (r % 3 === 2 ? 0.6 : 0.9) * a, 9); }
            mono(g, 'V2 · 5 ÉTAPES', x + 36, y + OH - 36, 13, PAL.mute);
        } else if (i === 1) { // the flowchart, drawn box by box
            const nodes = [[0, 'Demande'], [1, 'Vérifier'], [2, 'Saisir'], [3, 'Valider ?'], [4, 'Prévenir']];
            nodes.forEach(([n, label], j) => {
                const a = clamp((lt - j * 0.15) * 4), ny = y + 46 + j * 82, nx = x + OW / 2;
                if (a <= 0) return;
                g.save(); g.globalAlpha *= a;
                if (j > 0) { g.strokeStyle = PAL.mute; g.lineWidth = 2; g.beginPath(); g.moveTo(nx, ny - 46); g.lineTo(nx, ny - 26); g.stroke(); g.beginPath(); g.moveTo(nx - 6, ny - 32); g.lineTo(nx, ny - 24); g.lineTo(nx + 6, ny - 32); g.stroke(); }
                if (j === 3) { g.fillStyle = rgba(PAL.accent, 0.14); g.strokeStyle = PAL.accent; g.lineWidth = 2; g.beginPath(); g.moveTo(nx, ny - 26); g.lineTo(nx + 96, ny + 8); g.lineTo(nx, ny + 42); g.lineTo(nx - 96, ny + 8); g.closePath(); g.fill(); g.stroke(); txt(g, label, nx, ny + 9, 17, { wt: 600, c: PAL.accent, align: 'center' }); }
                else { g.strokeStyle = PAL.line; g.fillStyle = PAL.surf2; rr(g, nx - 100, ny - 24, 200, 48, 10); g.fill(); g.lineWidth = 1.5; g.strokeStyle = PAL.mute; g.stroke(); txt(g, label, nx, ny + 1, 17, { wt: 500, align: 'center' }); }
                g.restore();
            });
            mono(g, 'LOGIGRAMME', x + 24, y + OH - 24, 13, PAL.mute);
        } else { // the filmed tutorial: a player with the agent's pointer at work
            g.fillStyle = PAL.bg1; rr(g, x + 24, y + 24, OW - 48, 240, 12); g.fill(); g.strokeStyle = PAL.line; g.lineWidth = 1; g.stroke();
            for (let r = 0; r < 5; r++) bar(g, x + 48, y + 60 + r * 34, (OW - 96) * (0.5 + (r % 2) * 0.35), 8);
            const px = x + 80 + 160 * eio(clamp(lt / 1.2)), py = y + 110 + 60 * eio(clamp(lt / 1.2));
            pointer(g, px, py, 0.8, 0);
            g.fillStyle = PAL.accent; g.beginPath(); g.arc(x + OW / 2, y + 330, 34, 0, TAU); g.fill();
            g.fillStyle = '#fff'; g.beginPath(); g.moveTo(x + OW / 2 - 10, y + 314); g.lineTo(x + OW / 2 + 16, y + 330); g.lineTo(x + OW / 2 - 10, y + 346); g.closePath(); g.fill();
            bar(g, x + 36, y + 400, OW - 72, 6); bar(g, x + 36, y + 400, (OW - 72) * clamp(lt / 1.4), 6, PAL.accent);
            mono(g, 'TUTO FILMÉ', x + 24, y + OH - 24, 13, PAL.mute);
        }
        g.restore();
    });
    g.restore();
}

// ───────── 4 · the assistant answers, with the exact step (27.1–31.1) ─────────
function assistant(g, t) {
    if (t < 27.0 || t > 31.5) return;
    const a = fade(t, 27.1, 31.3, 0.35, 0.3);
    g.save(); g.globalAlpha *= a;
    const P = { x: 560, y: 120, w: 800, h: 740 };
    E.panel(g, P.x, P.y, P.w, P.h, { r: 24, fill: PAL.surf });
    orb(g, P.x + 46, P.y + 44, 16, t > 28.9 && t < 30.8 ? level(t) : 0.15, 1);
    txt(g, 'Assistant', P.x + 76, P.y + 45, 20, { wt: 600 }); mono(g, 'RÉPOND À PARTIR DE VOS PROCÉDURES', P.x + 210, P.y + 46, 13, PAL.mute);
    g.fillStyle = PAL.line; g.fillRect(P.x, P.y + 88, P.w, 1);
    // the employee's question
    const q = pop(t, 27.5, 0.35);
    if (q > 0) {
        g.save(); g.globalAlpha *= clamp(q * 2); g.translate(0, (1 - q) * 16);
        const s = 'Qui valide un avoir au-delà de 500 000 FCFA ?'; g.font = font(22, 500); const w = g.measureText(s).width + 48;
        g.fillStyle = PAL.surf2; rr(g, P.x + P.w - 40 - w, P.y + 140, w, 64, 22); g.fill(); txt(g, s, P.x + P.w - 16 - w, P.y + 173, 22);
        g.restore();
    }
    // typing, then the answer
    if (t > 28.15 && t < 28.85) for (let i = 0; i < 3; i++) { g.fillStyle = PAL.mute; g.globalAlpha = a * (0.4 + 0.6 * Math.abs(Math.sin(t * 8 - i))); g.beginPath(); g.arc(P.x + 70 + i * 20, P.y + 270, 6, 0, TAU); g.fill(); g.globalAlpha = a; }
    const ans = 'Le responsable, à l\'étape 4 de la procédure.', n = Math.floor(ans.length * seg(t, 28.85, 29.7));
    if (n > 0) {
        g.fillStyle = rgba(PAL.accent, 0.08); rr(g, P.x + 40, P.y + 240, 640, 64, 22); g.fill();
        txt(g, ans.slice(0, n), P.x + 64, P.y + 273, 22);
    }
    // the source: the exact step, which lights up
    const src = pop(t, 29.85, 0.35);
    if (src > 0) {
        g.save(); g.globalAlpha *= clamp(src * 2);
        mono(g, 'SOURCE', P.x + 44, P.y + 350, 13, PAL.faint);
        E.panel(g, P.x + 40, P.y + 372, 640, 100, { r: 16, fill: PAL.surf2, cheap: true, stroke: rgba(PAL.accent, 0.7) });
        E.glow(g, P.x + 360, P.y + 422, 260, PAL.accent, 0.12 * src);
        g.fillStyle = rgba(PAL.accent, 0.14); g.beginPath(); g.arc(P.x + 88, P.y + 422, 22, 0, TAU); g.fill(); txt(g, '4', P.x + 88, P.y + 423, 20, { wt: 700, c: PAL.accent, align: 'center' });
        txt(g, 'Valider l\'avoir', P.x + 128, P.y + 408, 22, { wt: 600 }); txt(g, 'Avoirs clients · v2', P.x + 128, P.y + 440, 17, { c: PAL.mute });
        chip(g, '@Responsable', P.x + 500, P.y + 422, 15);
        g.restore();
    }
    g.restore();
}

// ───────── 5 · the title, over every procedure of the company (31.1–38.5) ─────────
const LIB = ['Avoirs clients', 'Clôture mensuelle', 'Accueil d\'un salarié', 'Note de frais', 'Commande fournisseur', 'Relance client', 'Inventaire', 'Congés', 'Sauvegarde', 'Recrutement', 'Paie', 'Sécurité'];
function finale(g, t) {
    if (t < 31.0) return;
    const a = seg(t, 31.1, 31.7);
    g.save(); g.globalAlpha *= a;
    LIB.forEach((name, i) => {
        const c = i % 4, r = Math.floor(i / 4), x = 150 + c * 420, y = 160 + r * 270, on = eo(seg(t, 31.3 + i * 0.07, 31.7 + i * 0.07));
        g.save(); g.globalAlpha *= 0.22 + 0.18 * on;
        E.panel(g, x, y, 360, 210, { r: 16, fill: PAL.surf, cheap: true });
        mono(g, name, x + 24, y + 34, 13, PAL.dim); for (let k = 0; k < 4; k++) bar(g, x + 24, y + 70 + k * 30, 300 * (k === 3 ? 0.5 : 0.9), 8);
        if (on > 0.5) chip(g, 'v' + (1 + (i * 7) % 4), x + 290, y + 34, 12, { solid: i === 0 });
        g.restore();
    });
    // a soft ground under the words
    const gr = g.createRadialGradient(960, 520, 50, 960, 520, 760); gr.addColorStop(0, rgba(PAL.bg0, 0.92)); gr.addColorStop(1, rgba(PAL.bg0, 0));
    g.fillStyle = gr; g.fillRect(0, 0, 1920, 1080);
    // « SOP Studio », letter by letter
    const name = 'SOP Studio';
    g.save(); g.font = serif(150); g.textBaseline = 'alphabetic';
    const w = g.measureText(name).width; let cx = 960 - w / 2;
    [...name].forEach((ch, i) => { const k = eo(seg(t, 31.45 + i * 0.04, 31.75 + i * 0.04)); g.globalAlpha = a * k; g.fillStyle = i < 3 ? PAL.text : PAL.accent; g.font = serif(150, i >= 4); g.fillText(ch, cx, 560 - (1 - k) * 20); cx += g.measureText(ch).width; });
    g.restore();
    txt(g, 'Vos procédures, écrites une fois, suivies par tous.', 960, 650, 40, { c: PAL.dim, align: 'center', a: eo(seg(t, 32.9, 33.4)) });
    g.restore();
}

// ───────── the camera: one reason per move ─────────
function cam(t) {
    let x = 960, y = 520, z = 1;
    z = lerp(z, 1.06, eio(seg(t, 0, 7.6)) * (1 - eio(seg(t, 7.7, 8.3))));                                   // the pile, closing in
    const drop = eio(seg(t, 8.5, 9.4)) * (1 - eio(seg(t, 9.8, 10.4)));                                      // into the drop zone
    x = lerp(x, 1110, drop); y = lerp(y, 470, drop); z = lerp(z, 1.14, drop);
    const steps = eio(seg(t, 10.3, 12.6)) * (1 - eio(seg(t, 12.9, 13.5)));                                  // down the steps
    y = lerp(y, 560, steps);
    const fix = eio(seg(t, 13.5, 14.4)) * (1 - eio(seg(t, 16.9, 17.6)));                                    // on step 4, where the two of you work
    x = lerp(x, 1180, fix); y = lerp(y, 500, fix); z = lerp(z, 1.32, fix);
    const pub = eio(seg(t, 17.6, 18.2)) * (1 - eio(seg(t, 18.7, 19.4)));                                    // to the publish button
    x = lerp(x, 1380, pub); y = lerp(y, 300, pub); z = lerp(z, 1.18, pub);
    const all = eio(seg(t, 19.5, 20.4)) * (1 - eio(seg(t, 21.3, 21.9)));                                    // everyone reads the same
    y = lerp(y, 620, all); z = lerp(z, 0.84, all);
    x = lerp(x, x + 80, eio(seg(t, 22.2, 27.0)) * (1 - seg(t, 27.0, 27.3)));                                // along the outputs
    z = lerp(z, 1.07, eio(seg(t, 27.3, 30.6)) * (1 - seg(t, 30.9, 31.2)));                                  // the answer
    if (t > 31.1) z = Math.exp(lerp(Math.log(1.22), 0, eio(seg(t, 31.1, 34.5))));                          // the pull-back of the title
    for (const c of CUTS) if (t >= c && t < c + 0.6) z *= 1 + 0.07 * (1 - eo(seg(t, c, c + 0.6)));        // the cut lands
    z *= 1 + 0.012 * Math.sin((t * TAU) / 9);                                                                // never still
    return E.camera({ x, y, zoom: z });
}

export function render(g, t) {
    t = clamp(t, 0, DUR);
    E.reset(g); E.bg(g, { cool: 0.5 });
    const c = cam(t), s = c.apply(g, 0);
    E.reset(g); const o = c.proj(0, 0); E.grid(g, { ox: o.x, oy: o.y, scale: s, alpha: 0.85 });
    c.apply(g, 0);
    pile(g, t); teams(g, t); studio(g, t); outputs(g, t); assistant(g, t); finale(g, t);
    E.reset(g); E.vignette(g);
    subtitles(g, t);
}

// the captions: each line from its start, held ≥ 1.8 s and the line + 0.6 s, never over the next one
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
    if (t > 31.9) out.push({ id: 'title', text: 'SOP Studio', x0: 560, y0: 420, x1: 1360, y1: 590 });
    if (t > 33.4) out.push({ id: 'sub', text: 'Vos procédures, écrites une fois, suivies par tous.', x0: 420, y0: 620, x1: 1500, y1: 680 });
    return out;
}
// the sound events, for mix.py: every visible action has its sound
export function events() {
    const ev = [], add = (t, type, k = 0) => ev.push({ t: +t.toFixed(3), type, k });
    for (let i = 0; i < 8; i++) add(0.4 + i * 0.1, 'tick', i);
    add(0.5, 'drop', 0); [1.45, 1.67, 1.89].forEach((t, k) => add(t, 'drop', k + 1));
    for (let k = 0; k < 4; k++) add(2.6 + k * 0.12, 'q', k);
    PEOPLE.forEach((_, i) => add(4.45 + i * 0.12, 'step'));
    add(5.0, 'whoosh'); add(6.3, 'flick'); add(7.7, 'shimmer'); add(8.3, 'ignite');
    add(8.6, 'whoosh'); add(9.43, 'land'); STEPS.forEach((_, i) => add(STEP_AT(i), 'drop', i + 2)); STEPS.forEach((_, i) => add(11.55 + i * 0.1, 'pop', i));
    add(13.5, 'mouse'); add(14.35, 'notif', 0); for (let i = 0; i < 18; i++) add(15.2 + i * 0.053, 'key', i); add(16.75, 'glass', 2);
    add(18.25, 'mouse'); add(18.27, 'tap'); add(18.55, 'chime'); add(19.55, 'whooshLong'); TEAMS.forEach((_, i) => add(20.15 + i * 0.15, 'light', i + 3));
    add(21.4, 'whoosh'); OUT.forEach(({ at }, i) => { add(at - 0.25, 'flick'); add(at - 0.05, 'glass', i); });
    add(27.1, 'whoosh'); add(27.5, 'notif', 1); for (let i = 0; i < 12; i++) add(28.85 + i * 0.07, 'key', i); add(29.85, 'glass', 4);
    add(31.1, 'shimmer'); for (let i = 0; i < 10; i++) add(31.45 + i * 0.04, 'key', i); add(31.5, 'chime');
    for (const id in START) ev.push({ t: START[id], type: 'voice', k: id });
    return ev.sort((a, b) => a.t - b.t);
}
