import { execFile, spawn } from 'node:child_process';
import crypto from 'node:crypto';
import dns from 'node:dns/promises';
import fs from 'node:fs/promises';
import http from 'node:http';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import { promisify } from 'node:util';
import { chromium } from 'playwright-core';
import { AgentBrowser } from './agent-browser.mjs';
import { isMetadataIp, isPrivateOrLoopbackIp } from './addresses.mjs';
import { runCloudCapture } from './cloud-capture.mjs';
import { startEgressProxy } from './egress-proxy.mjs';
import { clampMaxDurationSeconds, verifyMirrorStep } from './mirror-n2.mjs';

const execFileAsync = promisify(execFile);

const PORT = Number(process.env.PORT || 3100);
const CHROMIUM_PATH = process.env.CHROMIUM_PATH || '/usr/bin/chromium';
const CONTROL_SECRET = (process.env.DEMO_BROWSER_SECRET || '').trim();
const ALLOW_PRIVATE_HOSTS = String(process.env.DEMO_BROWSER_ALLOW_PRIVATE_HOSTS || 'false').toLowerCase() === 'true';
const MAX_SESSIONS = Math.max(1, Number(process.env.DEMO_BROWSER_MAX_SESSIONS || 8));
// The other half stays for the live demos, which people are watching.
const MAX_AGENT_SESSIONS = Math.max(1, Math.floor(MAX_SESSIONS / 2));
const AGENT_SESSION_SECONDS = 3600;
const MAX_HEAVY_CONCURRENCY = Math.max(1, Number(process.env.DEMO_BROWSER_MAX_HEAVY || 4));
const MAX_HEAVY_QUEUE = Math.max(4, Number(process.env.DEMO_BROWSER_MAX_HEAVY_QUEUE || 24));
const SESSION_TTL_MS = Math.max(60_000, Number(process.env.DEMO_BROWSER_SESSION_TTL_MS || 15 * 60 * 1000));
const PROXY_URL = (process.env.DEMO_BROWSER_PROXY_URL || '').trim();
const VIEWPORT = { width: 1280, height: 720 };
// Every page chosen by a client reaches the network through this proxy only.
const EGRESS_PROXY = { server: `http://127.0.0.1:${(await startEgressProxy({ allowPrivate: ALLOW_PRIVATE_HOSTS })).address().port}` };

function parseProxyConfig(rawUrl) {
    if (!rawUrl) return undefined;
    try {
        const parsed = new URL(rawUrl);
        if (!['http:', 'https:', 'socks5:', 'socks4:'].includes(parsed.protocol)) {
            return undefined;
        }
        const cfg = { server: `${parsed.protocol}//${parsed.host}` };
        if (parsed.username) cfg.username = decodeURIComponent(parsed.username);
        if (parsed.password) cfg.password = decodeURIComponent(parsed.password);
        return cfg;
    } catch {
        return undefined;
    }
}

let heavyActive = 0;
const heavyQueue = [];

function withHeavySlot(fn) {
    return new Promise((resolve, reject) => {
        const run = async () => {
            heavyActive++;
            try {
                resolve(await fn());
            } catch (err) {
                reject(err);
            } finally {
                heavyActive--;
                const next = heavyQueue.shift();
                if (next) next();
            }
        };
        if (heavyActive < MAX_HEAVY_CONCURRENCY) {
            run();
            return;
        }
        if (heavyQueue.length >= MAX_HEAVY_QUEUE) {
            const err = new Error('Serveur de rendu occupé, réessayez dans quelques secondes.');
            err.statusCode = 503;
            reject(err);
            return;
        }
        heavyQueue.push(run);
    });
}

/** Inject into every demo page: keep links/popups in the single streamed tab and block print dialogs. */
const PAGE_GUARD_SCRIPT = `(() => {
  const stayHere = (u) => {
    if (u) {
      try { location.href = new URL(String(u), location.href).href; } catch {}
    }
    return window;
  };
  window.open = (u) => stayHere(u);
  const keepSameTab = (e) => {
    const el = e.target && e.target.closest && e.target.closest('a[target], form[target]');
    if (el && el.target && el.target !== '_self') el.target = '_self';
  };
  document.addEventListener('click', keepSameTab, true);
  document.addEventListener('submit', keepSameTab, true);
  window.print = () => {};
})();`;

const SAFE_KEYS = new Set([
    'Enter', 'Escape', 'Tab', 'Backspace', 'Delete', 'Space', ' ',
    'ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Home', 'End', 'PageUp', 'PageDown',
]);

function timingEqual(a, b) {
    const ba = Buffer.from(String(a || ''), 'utf8');
    const bb = Buffer.from(String(b || ''), 'utf8');
    if (ba.length === 0 || ba.length !== bb.length) return false;
    return crypto.timingSafeEqual(ba, bb);
}

function normalizeHost(raw) {
    return String(raw || '').trim().toLowerCase().replace(/^https?:\/\//, '').split('/')[0].split(':')[0];
}

function isHostAllowed(hostname, allowedDomains) {
    const h = normalizeHost(hostname);
    if (!h) return false;
    if (!allowedDomains || allowedDomains.length === 0) return true;
    return allowedDomains.some((d) => {
        const clean = normalizeHost(d);
        if (!clean) return false;
        return h === clean || h.endsWith(`.${clean}`);
    });
}

async function validateNavigationUrl(rawUrl, allowedDomains = []) {
    let parsed;
    try {
        parsed = new URL(String(rawUrl || '').trim());
    } catch {
        throw Object.assign(new Error('URL invalide pour la démo en direct.'), { status: 422 });
    }
    if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
        throw Object.assign(new Error('Seules les adresses http:// et https:// sont autorisées.'), { status: 422 });
    }
    if (!isHostAllowed(parsed.hostname, allowedDomains)) {
        throw Object.assign(
            new Error(`Domaine non autorisé (${parsed.hostname}). Domaines permis : ${allowedDomains.join(', ')}.`),
            { status: 403 },
        );
    }

    const host = parsed.hostname;
    if (net.isIP(host)) {
        if (isMetadataIp(host) || (!ALLOW_PRIVATE_HOSTS && isPrivateOrLoopbackIp(host))) {
            throw Object.assign(new Error('Adresse réseau privée ou métadonnée refusée.'), { status: 403 });
        }
        return parsed.href;
    }

    let records;
    try {
        records = await dns.lookup(host, { all: true });
    } catch {
        throw Object.assign(new Error(`Impossible de résoudre le domaine ${host}.`), { status: 502 });
    }
    for (const r of records) {
        if (isMetadataIp(r.address) || (!ALLOW_PRIVATE_HOSTS && isPrivateOrLoopbackIp(r.address))) {
            throw Object.assign(new Error(`Adresse cible refusée pour ${host}.`), { status: 403 });
        }
    }
    return parsed.href;
}

async function isPublicHost(host) {
    const refused = (ip) => isMetadataIp(ip) || (!ALLOW_PRIVATE_HOSTS && isPrivateOrLoopbackIp(ip));
    if (net.isIP(host)) return !refused(host);
    try {
        const records = await dns.lookup(host, { all: true });
        return records.length > 0 && !records.some((r) => refused(r.address));
    } catch {
        return false;
    }
}

// Every request of a page chosen by a client, not only its first address: a
// script redirect, a frame, an image or a fetch may not reach the private
// network or the metadata service either. One DNS answer per host and context.
function makeRequestGuard() {
    const verdicts = new Map();
    return (rawUrl) => {
        let parsed;
        try {
            parsed = new URL(String(rawUrl || ''));
        } catch {
            return Promise.resolve(false);
        }
        if (['data:', 'blob:', 'about:'].includes(parsed.protocol)) return Promise.resolve(true);
        if (!['http:', 'https:', 'ws:', 'wss:'].includes(parsed.protocol)) return Promise.resolve(false);
        const host = parsed.hostname.replace(/^\[|\]$/g, '');
        if (!verdicts.has(host)) verdicts.set(host, isPublicHost(host));
        return verdicts.get(host);
    };
}

// A server redirect is followed without a second call of the route handler:
// the address each frame finally shows is checked as well. A frame on a
// refused address blanks the page and is reported through onRefused.
function watchFrames(page, allowed, onRefused = () => {}) {
    page.on('framenavigated', (frame) => {
        const url = frame.url();
        allowed(url).then((ok) => {
            if (ok) return;
            onRefused(url);
            page.goto('about:blank').catch(() => {});
        });
    });
}

async function assertFramesAllowed(page, allowed, refusedUrl) {
    const verdicts = await Promise.all(page.frames().map((f) => allowed(f.url())));
    if (refusedUrl || verdicts.includes(false)) {
        throw Object.assign(new Error('Adresse cible refusée.'), { status: 403 });
    }
}

// Screenshots and clips: the guard above on every request, main-frame
// navigations kept inside the allowed domains, and nothing written in a form
// ever sent: there is nobody here to say yes.
async function openGuardedPage(context, allowedDomains) {
    const allowed = makeRequestGuard();
    let lock = null;
    await context.route('**/*', async (route) => {
        const req = route.request();
        try {
            if (!(await allowed(req.url()))) throw new Error('blocked');
            if (req.isNavigationRequest() && req.frame() === context.pages()[0]?.mainFrame()) {
                await validateNavigationUrl(req.url(), allowedDomains);
            }
        } catch {
            await route.abort('blockedbyclient');
            return;
        }
        if (await lock?.keeps(route)) return;
        await route.continue();
    });
    const page = await context.newPage();
    lock = new AgentBrowser(page, (url) => validateNavigationUrl(url, allowedDomains));
    return { allowed, page, lock };
}

// Two Chromiums: a headed one (under Xvfb) for live sessions and Cloud Capture, so a human can
// pass a site's own challenge in the stream; a headless one for PDF (page.pdf is headless-only),
// screenshots and clips.
const browsers = { headed: null, headless: null };
const launching = { headed: null, headless: null };

async function getBrowser({ headless = true } = {}) {
    const key = headless ? 'headless' : 'headed';
    if (browsers[key] && browsers[key].isConnected()) {
        return browsers[key];
    }
    if (!launching[key]) {
        const proxy = parseProxyConfig(PROXY_URL);
        const launchArgs = [
            '--no-sandbox',
            '--disable-dev-shm-usage',
            '--disable-gpu',
            '--disable-extensions',
            '--disable-background-timer-throttling',
            '--disable-backgrounding-occluded-windows',
            '--disable-renderer-backgrounding',
            '--hide-scrollbars',
            '--window-size=1280,720',
            ...(!headless ? ['--disable-blink-features=AutomationControlled'] : []),
        ];
        launching[key] = chromium.launch({
            executablePath: CHROMIUM_PATH,
            headless,
            ...(proxy && !headless ? { proxy } : {}),
            args: launchArgs,
        }).then((b) => {
            browsers[key] = b;
            b.on('disconnected', () => {
                if (browsers[key] === b) browsers[key] = null;
            });
            return b;
        }).finally(() => {
            launching[key] = null;
        });
    }
    return launching[key];
}

/** @type {Map<string, any>} */
const sessions = new Map();

function broadcastEvent(session, type, payload = {}) {
    const data = JSON.stringify({ type, ts: Date.now(), ...payload });
    const msg = `event: ${type}\ndata: ${data}\n\n`;
    for (const res of session.sseClients) {
        try {
            res.write(msg);
        } catch {
            session.sseClients.delete(res);
        }
    }
}

function pushMjpegFrame(session, jpegBuffer) {
    session.lastFrame = jpegBuffer;
    session.lastFrameAt = Date.now();
    session.frameSeq += 1;
    if (session.mjpegClients.size === 0) return;
    const header = Buffer.from(
        `--demoframe\r\nContent-Type: image/jpeg\r\nContent-Length: ${jpegBuffer.length}\r\n\r\n`,
        'ascii',
    );
    const tail = Buffer.from('\r\n', 'ascii');
    for (const res of session.mjpegClients) {
        try {
            if (!res.writableEnded) {
                res.write(header);
                res.write(jpegBuffer);
                res.write(tail);
            }
        } catch {
            session.mjpegClients.delete(res);
        }
    }
}

async function captureFallbackFrame(session) {
    if (session.closed) return;
    try {
        const buf = await session.page.screenshot({ type: 'jpeg', quality: 74, timeout: 5000 });
        if (buf && buf.length > 0) {
            pushMjpegFrame(session, buf);
        }
    } catch {
        // Ignore transient navigation screenshot errors.
    }
}

async function observePage(session) {
    session.lastActivity = Date.now();
    const page = session.page;
    const data = await page.evaluate(() => {
        const vw = window.innerWidth || 1280;
        const vh = window.innerHeight || 720;
        const selector = [
            'a[href]',
            'button',
            'input:not([type="hidden"])',
            'textarea',
            'select',
            '[role="button"]',
            '[role="link"]',
            '[role="tab"]',
            '[role="menuitem"]',
            '[role="checkbox"]',
            '[role="switch"]',
            '[role="option"]',
            '[contenteditable="true"]',
            '[onclick]',
        ].join(',');

        const isVisible = (el) => {
            const style = window.getComputedStyle(el);
            if (!style || style.display === 'none' || style.visibility === 'hidden' || Number(style.opacity) === 0) {
                return false;
            }
            const rect = el.getBoundingClientRect();
            if (rect.width < 6 || rect.height < 6) return false;
            if (rect.bottom < 0 || rect.top > vh || rect.right < 0 || rect.left > vw) return false;
            return true;
        };

        const clean = (s, max = 90) => String(s || '').replace(/\s+/g, ' ').trim().slice(0, max);

        const nodes = Array.from(document.querySelectorAll(selector));
        const seen = new Set();
        const elements = [];
        for (const el of nodes) {
            if (elements.length >= 60) break;
            if (!isVisible(el)) continue;
            const rect = el.getBoundingClientRect();
            const key = `${Math.round(rect.left / 8)}:${Math.round(rect.top / 8)}:${Math.round(rect.width / 8)}`;
            if (seen.has(key)) continue;
            seen.add(key);

            const tag = el.tagName.toLowerCase();
            const role = el.getAttribute('role') || (tag === 'a' ? 'link' : tag === 'button' ? 'button' : tag);
            const inputType = tag === 'input' ? (el.getAttribute('type') || 'text') : null;
            const label = clean(
                el.getAttribute('aria-label')
                || el.getAttribute('title')
                || el.getAttribute('placeholder')
                || (el.labels && el.labels[0] ? el.labels[0].innerText : '')
                || el.innerText
                || el.textContent
                || (el.getAttribute('name') || ''),
            );
            const value = (tag === 'input' || tag === 'textarea' || tag === 'select')
                ? (inputType === 'password' ? '••••••' : clean(el.value, 60))
                : '';

            if (!label && tag !== 'input' && tag !== 'textarea' && tag !== 'select') continue;

            elements.push({
                id: elements.length + 1,
                tag,
                role,
                type: inputType,
                label: label || `${role} #${elements.length + 1}`,
                value,
                disabled: Boolean(el.disabled || el.getAttribute('aria-disabled') === 'true'),
                rect: {
                    x: Math.max(0, Math.round(rect.left)),
                    y: Math.max(0, Math.round(rect.top)),
                    w: Math.round(rect.width),
                    h: Math.round(rect.height),
                    cx: Math.max(1, Math.min(vw - 1, Math.round(rect.left + rect.width / 2))),
                    cy: Math.max(1, Math.min(vh - 1, Math.round(rect.top + rect.height / 2))),
                },
            });
        }

        const headings = Array.from(document.querySelectorAll('h1, h2, h3'))
            .filter(isVisible)
            .slice(0, 8)
            .map((h) => clean(h.innerText || h.textContent, 110))
            .filter(Boolean);

        const bodyText = clean(document.body?.innerText || '', 1100);
        const maxScroll = Math.max(1, (document.documentElement.scrollHeight || vh) - vh);
        const scrollPct = Math.min(100, Math.max(0, Math.round((window.scrollY / maxScroll) * 100)));

        return {
            url: location.href,
            title: clean(document.title, 140),
            headings,
            text_excerpt: bodyText,
            scroll_pct: scrollPct,
            elements,
        };
    });

    session.url = data.url;
    session.title = data.title;
    session.elementMap = new Map(data.elements.map((el) => [el.id, el]));
    broadcastEvent(session, 'state', {
        url: session.url,
        title: session.title,
        cursor: session.cursor,
        highlight: session.highlight,
        action_label: session.actionLabel,
        status: session.status,
    });

    // Return compact element list (without raw rect internals needed only server-side)
    return {
        url: data.url,
        title: data.title,
        headings: data.headings,
        scroll_pct: data.scroll_pct,
        text_excerpt: data.text_excerpt,
        elements: data.elements.map(({ id, role, type, label, value, disabled }) => ({
            id,
            role,
            ...(type ? { type } : {}),
            label,
            ...(value ? { value } : {}),
            ...(disabled ? { disabled: true } : {}),
        })),
    };
}

async function resolveTargetRect(session, { element_id, target_text, x, y }) {
    if (element_id !== undefined && element_id !== null) {
        const hit = session.elementMap.get(Number(element_id));
        if (hit && hit.rect) {
            return { ...hit.rect, label: hit.label };
        }
    }
    if (typeof target_text === 'string' && target_text.trim() !== '') {
        const q = target_text.trim();
        for (const el of session.elementMap.values()) {
            if (el.label.toLowerCase().includes(q.toLowerCase())) {
                return { ...el.rect, label: el.label };
            }
        }
        try {
            const loc = session.page.getByText(q, { exact: false }).first();
            const box = await loc.boundingBox({ timeout: 2000 });
            if (box) {
                return {
                    x: Math.round(box.x),
                    y: Math.round(box.y),
                    w: Math.round(box.width),
                    h: Math.round(box.height),
                    cx: Math.round(box.x + box.width / 2),
                    cy: Math.round(box.y + box.height / 2),
                    label: q,
                };
            }
        } catch {
            // Fall through to coordinate fallback.
        }
    }
    if (Number.isFinite(Number(x)) && Number.isFinite(Number(y))) {
        const cx = Math.max(2, Math.min(VIEWPORT.width - 2, Math.round(Number(x))));
        const cy = Math.max(2, Math.min(VIEWPORT.height - 2, Math.round(Number(y))));
        return { x: cx - 24, y: cy - 16, w: 48, h: 32, cx, cy, label: '' };
    }
    return null;
}

async function attemptAutoLogin(session, { login_url, target_url, demo_username, demo_password }) {
    if (!demo_username || !demo_password) return;
    const entry = login_url || target_url;
    try {
        const safeUrl = await validateNavigationUrl(entry, session.allowedDomains);
        await session.page.goto(safeUrl, { waitUntil: 'domcontentloaded', timeout: 15000 });
        await session.page.waitForTimeout(700);

        const userSel = 'input[type="email"], input[name*="email" i], input[name*="user" i], input[name*="login" i], input[autocomplete="username"], input[type="text"]';
        const passSel = 'input[type="password"]';
        const userInput = session.page.locator(userSel).first();
        const passInput = session.page.locator(passSel).first();

        if (await passInput.count() > 0 && await userInput.count() > 0) {
            await userInput.fill(String(demo_username), { timeout: 4000 });
            await passInput.fill(String(demo_password), { timeout: 4000 });
            const submitBtn = session.page.locator('button[type="submit"], input[type="submit"], button:has-text("Sign in"), button:has-text("Log in"), button:has-text("Connexion"), button:has-text("Se connecter")').first();
            if (await submitBtn.count() > 0) {
                await submitBtn.click({ timeout: 4000 });
            } else {
                await passInput.press('Enter');
            }
            await session.page.waitForLoadState('domcontentloaded', { timeout: 8000 }).catch(() => {});
            await session.page.waitForTimeout(900);
        }
    } catch {
        // Never leak credentials or crash session creation if login selectors differ.
    }
}

/** The browser an agent left alone the longest gives its place: one with nothing waiting for a click first. */
async function makeRoom(forAgent) {
    const agents = [...sessions.values()].filter((s) => s.agent);
    if (sessions.size < MAX_SESSIONS && !(forAgent && agents.length >= MAX_AGENT_SESSIONS)) return;
    const [idle] = agents.filter((s) => Date.now() - s.lastActivity > 60_000)
        .sort((a, b) => Math.sign(a.agent.kept.size) - Math.sign(b.agent.kept.size) || a.lastActivity - b.lastActivity);
    if (idle) {
        await closeSession(idle.id);
    } else if (forAgent) {
        throw Object.assign(new Error('Tous les navigateurs sont pris pour l’instant. Réessaie dans une minute, ou lis la page avec web_fetch.'), { status: 429 });
    }
}

async function createSession(body) {
    const forAgent = body.agent === true;
    if (sessions.size >= MAX_SESSIONS) {
        reapExpiredSessions();
    }
    await makeRoom(forAgent);
    if (sessions.size >= MAX_SESSIONS) {
        throw Object.assign(new Error('Capacité maximale de navigateurs de démo atteinte. Réessayez dans un instant.'), { status: 429 });
    }

    const rawUrl = String(body.target_url || '').trim();
    if (!rawUrl) {
        throw Object.assign(new Error('Une URL d’application est requise pour démarrer une démo live.'), { status: 422 });
    }

    let targetParsed;
    try {
        targetParsed = new URL(rawUrl);
    } catch {
        throw Object.assign(new Error('URL produit invalide.'), { status: 422 });
    }

    const allowAuthRedirects = forAgent || body.allow_auth_redirects === true;
    const allowedDomains = allowAuthRedirects
        ? []
        : Array.from(new Set([
            normalizeHost(targetParsed.hostname),
            ...(Array.isArray(body.allowed_domains) ? body.allowed_domains.map(normalizeHost) : []),
        ].filter(Boolean)));

    const safeUrl = await validateNavigationUrl(rawUrl, allowedDomains);
    const browser = await getBrowser({ headless: false });
    const locale = typeof body.locale === 'string' && /^[a-z]{2}(-[A-Z]{2})?$/.test(body.locale) ? body.locale : 'fr-FR';

    const contextOptions = {
        viewport: VIEWPORT,
        // A service worker's requests would escape the request guard.
        serviceWorkers: 'block',
        proxy: EGRESS_PROXY,
        locale,
        acceptDownloads: false,
        ignoreHTTPSErrors: false,
        ...(forAgent ? {} : { userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/133.0.0.0 Safari/537.36' }),
    };
    // The agent browses as nobody: never with the saved sign-ins of a company.
    if (!forAgent && body.storage_state && typeof body.storage_state === 'object') {
        contextOptions.storageState = body.storage_state;
    }
    const context = await browser.newContext(contextOptions);

    await context.addInitScript(PAGE_GUARD_SCRIPT);

    // Block top-level navigations that escape allowedDomains (prevents redirect/link escapes),
    // and any request of the page that would reach the private network.
    const allowedRequest = makeRequestGuard();
    await context.route('**/*', async (route) => {
        const req = route.request();
        if (!(await allowedRequest(req.url()))) {
            await route.abort('blockedbyclient');
            return;
        }
        if (req.isNavigationRequest() && req.frame() === context.pages()[0]?.mainFrame()) {
            try {
                await validateNavigationUrl(req.url(), allowedDomains);
            } catch {
                await route.abort('blockedbyclient');
                return;
            }
        }
        if (await agent?.keeps(route)) return;
        await route.continue();
    });

    const page = await context.newPage();
    watchFrames(page, allowedRequest);
    const agent = forAgent ? new AgentBrowser(page, (url) => validateNavigationUrl(url)) : null;
    if (agent) {
        await context.routeWebSocket(/.*/, (socket) => {
            const site = socket.connectToServer();
            socket.onMessage((line) => agent.keepsLine(socket.url(), line, () => site.send(line)) || site.send(line));
        });
        context.on('page', (other) => {
            agent.notes.push(`Une autre fenêtre s’est ouverte, et a été refermée : ${other.url().slice(0, 500)}`);
            other.close().catch(() => {});
        });
    } else {
        page.on('dialog', async (dialog) => {
            try { await dialog.accept(); } catch {}
        });
    }

    const sessionId = crypto.randomUUID();
    const streamToken = crypto.randomBytes(24).toString('hex');
    const cdp = await context.newCDPSession(page);
    const isMirrorN2 = body.mirror_n2 === true;
    const maxDurationSec = forAgent ? AGENT_SESSION_SECONDS : clampMaxDurationSeconds(
        body.max_duration_seconds,
        Math.round(SESSION_TTL_MS / 1000),
        isMirrorN2,
    );
    const createdAt = Date.now();
    const expiresAt = createdAt + maxDurationSec * 1000;

    const session = {
        id: sessionId,
        streamToken,
        context,
        page,
        agent,
        cdp,
        allowedDomains,
        url: safeUrl,
        title: '',
        status: 'ready',
        actionLabel: 'Ouverture de l’application…',
        cursor: { x: 640, y: 360, clicking: false, visible: false, label: '' },
        highlight: null,
        elementMap: new Map(),
        lastFrame: null,
        lastFrameAt: 0,
        frameSeq: 0,
        mjpegClients: new Set(),
        sseClients: new Set(),
        createdAt,
        expiresAt,
        maxDurationSec,
        hardTimer: null,
        lastActivity: createdAt,
        closed: false,
        busy: Promise.resolve(),
    };

    session.hardTimer = setTimeout(() => {
        closeSession(sessionId).catch(() => {});
    }, maxDurationSec * 1000);
    if (typeof session.hardTimer.unref === 'function') {
        session.hardTimer.unref();
    }

    sessions.set(sessionId, session);

    if (agent) {
        try {
            return { session_id: sessionId, stream_token: streamToken, ...await executeAction(session, { action: 'open', url: safeUrl }) };
        } catch (error) {
            await closeSession(sessionId);
            throw error;
        }
    }

    const syncPageMeta = async (alsoCapture = false) => {
        if (session.closed) return;
        try {
            const nextUrl = page.url();
            if (nextUrl && nextUrl !== 'about:blank') {
                session.url = nextUrl;
            }
            session.title = String(await page.title().catch(() => session.title || '')).slice(0, 140);
            broadcastEvent(session, 'state', {
                url: session.url,
                title: session.title,
                status: session.status,
            });
            if (alsoCapture) {
                await captureFallbackFrame(session);
            }
        } catch {
            // Ignore transient navigation races.
        }
    };

    page.on('framenavigated', (frame) => {
        if (frame === page.mainFrame()) {
            syncPageMeta(false).catch(() => {});
        }
    });
    page.on('load', () => {
        syncPageMeta(true).catch(() => {});
    });

    cdp.on('Page.screencastFrame', async (evt) => {
        if (session.closed) return;
        try {
            await cdp.send('Page.screencastFrameAck', { sessionId: evt.sessionId });
        } catch {}
        if (evt.data) {
            pushMjpegFrame(session, Buffer.from(evt.data, 'base64'));
        }
    });

    await cdp.send('Page.startScreencast', {
        format: 'jpeg',
        quality: 74,
        maxWidth: VIEWPORT.width,
        maxHeight: VIEWPORT.height,
        everyNthFrame: 1,
    });

    if (body.auto_login && body.demo_username && body.demo_password) {
        await attemptAutoLogin(session, {
            login_url: body.login_url,
            target_url: safeUrl,
            demo_username: body.demo_username,
            demo_password: body.demo_password,
        });
    }

    try {
        if (!body.auto_login || !session.page.url().startsWith(safeUrl.split('?')[0])) {
            await page.goto(safeUrl, { waitUntil: 'domcontentloaded', timeout: 18000 });
        }
    } catch (err) {
        // Keep session open even if a slow SPA times out on domcontentloaded, unless page is completely empty.
        if (page.url() === 'about:blank') {
            await closeSession(sessionId);
            throw Object.assign(new Error(`Impossible d’ouvrir ${safeUrl} : ${err?.message || 'timeout'}`), { status: 502 });
        }
    }

    await page.waitForTimeout(550);
    await captureFallbackFrame(session);
    session.actionLabel = '';
    const observation = await observePage(session);

    return {
        session_id: sessionId,
        stream_token: streamToken,
        url: session.url,
        title: session.title,
        viewport: VIEWPORT,
        allowed_domains: allowedDomains,
        max_duration_seconds: maxDurationSec,
        expires_at: new Date(expiresAt).toISOString(),
        observation,
    };
}

function enqueueAction(session, fn) {
    const next = session.busy.then(fn, fn);
    session.busy = next.catch(() => {});
    return next;
}

async function executeAction(session, body) {
    return enqueueAction(session, async () => {
        if (session.closed) {
            throw Object.assign(new Error('Session navigateur fermée.'), { status: 410 });
        }
        if (session.expiresAt && Date.now() >= session.expiresAt) {
            await closeSession(session.id);
            throw Object.assign(new Error('Session expirée (plafond de durée atteint).'), { status: 410 });
        }
        session.lastActivity = Date.now();
        session.status = 'acting';
        const action = String(body.action || '').trim();
        const page = session.page;

        if (session.agent) {
            try {
                return { ok: true, action, ...await session.agent.act({ ...body, action }) };
            } catch (error) {
                throw AgentBrowser.explain(error);
            } finally {
                session.status = 'ready';
                session.lastActivity = Date.now();
                // What the creator sees of it.
                await captureFallbackFrame(session);
            }
        }

        // A person signing in through the full-screen cloud browser: act at once, no animated
        // cursor, no full DOM scan. The CDP screencast refreshes `lastFrame` continuously.
        if (body.human === true && ['click', 'dblclick', 'type', 'press_key', 'scroll', 'back', 'forward', 'reload', 'navigate'].includes(action)) {
            try {
                let needsFrame = false;
                if (action === 'click' || action === 'dblclick') {
                    const x = Math.max(0, Math.min(VIEWPORT.width - 1, Number(body.x) || 0));
                    const y = Math.max(0, Math.min(VIEWPORT.height - 1, Number(body.y) || 0));
                    if (action === 'dblclick') {
                        await page.mouse.dblclick(x, y);
                    } else {
                        await page.mouse.click(x, y);
                    }
                } else if (action === 'type') {
                    await page.keyboard.type(String(body.text ?? '').slice(0, 500));
                } else if (action === 'press_key') {
                    const key = String(body.key || 'Enter');
                    if (!SAFE_KEYS.has(key)) {
                        throw Object.assign(new Error(`Touche non autorisée : ${key}`), { status: 422 });
                    }
                    await page.keyboard.press(key);
                } else if (action === 'scroll') {
                    if (Number.isFinite(Number(body.x)) && Number.isFinite(Number(body.y))) {
                        const x = Math.max(0, Math.min(VIEWPORT.width - 1, Number(body.x)));
                        const y = Math.max(0, Math.min(VIEWPORT.height - 1, Number(body.y)));
                        await page.mouse.move(x, y);
                    }
                    const dx = Math.max(-1800, Math.min(1800, Number(body.delta_x) || 0));
                    const dy = Math.max(-1800, Math.min(1800, Number(body.delta_y) || 0));
                    await page.mouse.wheel(dx, dy === 0 && dx === 0 ? 460 : dy);
                } else if (action === 'back') {
                    await page.goBack({ waitUntil: 'domcontentloaded', timeout: 10000 }).catch(() => {});
                    needsFrame = true;
                } else if (action === 'forward') {
                    await page.goForward({ waitUntil: 'domcontentloaded', timeout: 10000 }).catch(() => {});
                    needsFrame = true;
                } else if (action === 'reload') {
                    await page.reload({ waitUntil: 'domcontentloaded', timeout: 14000 }).catch(() => {});
                    needsFrame = true;
                } else if (action === 'navigate') {
                    const rawTarget = String(body.url || '').trim();
                    const withScheme = /^https?:\/\//i.test(rawTarget) ? rawTarget : `https://${rawTarget}`;
                    const safeUrl = await validateNavigationUrl(withScheme, session.allowedDomains);
                    await page.goto(safeUrl, { waitUntil: 'domcontentloaded', timeout: 16000 });
                    needsFrame = true;
                }

                const currentUrl = page.url();
                if (currentUrl && currentUrl !== 'about:blank') {
                    session.url = currentUrl;
                }
                session.title = String(await page.title().catch(() => session.title || '')).slice(0, 140);
                broadcastEvent(session, 'state', {
                    url: session.url,
                    title: session.title,
                    status: 'ready',
                });
                if (needsFrame) {
                    await page.waitForTimeout(250);
                    await captureFallbackFrame(session);
                }
                return { ok: true, action, url: session.url, title: session.title };
            } finally {
                session.status = 'ready';
            }
        }

        try {
            if (action === 'observe') {
                session.actionLabel = 'Lecture de l’écran…';
                broadcastEvent(session, 'state', { action_label: session.actionLabel, status: 'acting' });
                await captureFallbackFrame(session);
                session.status = 'ready';
                session.actionLabel = '';
                const extra = body.include_screenshot && session.lastFrame
                    ? { screenshot_jpeg_base64: session.lastFrame.toString('base64') }
                    : {};
                return { ok: true, action, observation: await observePage(session), ...extra };
            }

            if (action === 'navigate') {
                const rawTarget = String(body.url || '').trim();
                const resolved = rawTarget.startsWith('/') ? new URL(rawTarget, session.url).href : rawTarget;
                const safeUrl = await validateNavigationUrl(resolved, session.allowedDomains);
                session.highlight = null;
                session.actionLabel = `Navigation vers ${new URL(safeUrl).pathname || safeUrl}`;
                broadcastEvent(session, 'state', { action_label: session.actionLabel, highlight: null, status: 'acting' });
                await page.goto(safeUrl, { waitUntil: 'domcontentloaded', timeout: 16000 });
                await page.waitForTimeout(550);
                await captureFallbackFrame(session);
                session.status = 'ready';
                session.actionLabel = '';
                return { ok: true, action, navigated_to: page.url(), observation: await observePage(session) };
            }

            if (action === 'click') {
                const rect = await resolveTargetRect(session, body);
                if (!rect) {
                    throw Object.assign(new Error('Élément cible introuvable sur l’écran actuel. Appelez browser_observe pour voir les éléments visibles.'), { status: 422 });
                }
                const humanLabel = String(body.label || rect.label || '').slice(0, 60);
                session.highlight = null;
                session.actionLabel = humanLabel ? `Clic sur « ${humanLabel} »` : 'Clic sur l’interface';
                session.cursor = { x: rect.cx, y: rect.cy, clicking: false, visible: true, label: humanLabel };
                broadcastEvent(session, 'cursor', { cursor: session.cursor, highlight: null, action_label: session.actionLabel });
                await page.mouse.move(rect.cx, rect.cy, { steps: 10 });
                await page.waitForTimeout(160);
                session.cursor = { x: rect.cx, y: rect.cy, clicking: true, visible: true, label: humanLabel };
                broadcastEvent(session, 'cursor', { cursor: session.cursor, action_label: session.actionLabel });
                await page.mouse.click(rect.cx, rect.cy);
                await page.waitForTimeout(550);
                session.cursor = { x: rect.cx, y: rect.cy, clicking: false, visible: true, label: '' };
                await captureFallbackFrame(session);
                session.status = 'ready';
                session.actionLabel = '';
                return { ok: true, action, clicked: humanLabel || `${rect.cx},${rect.cy}`, observation: await observePage(session) };
            }

            if (action === 'type') {
                const text = String(body.text ?? '').slice(0, 400);
                const rect = await resolveTargetRect(session, body);
                const humanLabel = String(body.label || rect?.label || 'champ').slice(0, 60);
                session.highlight = null;
                session.actionLabel = `Saisie dans « ${humanLabel} »`;
                if (rect) {
                    session.cursor = { x: rect.cx, y: rect.cy, clicking: true, visible: true, label: humanLabel };
                    broadcastEvent(session, 'cursor', { cursor: session.cursor, highlight: null, action_label: session.actionLabel });
                    await page.mouse.move(rect.cx, rect.cy, { steps: 8 });
                    await page.mouse.click(rect.cx, rect.cy);
                    await page.waitForTimeout(140);
                }
                if (body.clear !== false) {
                    await page.keyboard.press('Control+a').catch(() => {});
                    await page.keyboard.press('Backspace').catch(() => {});
                }
                if (text) {
                    await page.keyboard.type(text, { delay: 18 });
                }
                if (body.submit) {
                    await page.keyboard.press('Enter');
                }
                await page.waitForTimeout(450);
                session.cursor = { ...session.cursor, clicking: false, label: '' };
                await captureFallbackFrame(session);
                session.status = 'ready';
                session.actionLabel = '';
                return { ok: true, action, typed_into: humanLabel, observation: await observePage(session) };
            }

            if (action === 'scroll') {
                const dir = String(body.direction || 'down').toLowerCase();
                const amount = Math.max(120, Math.min(1800, Number(body.amount || 460)));
                session.highlight = null;
                session.actionLabel = dir === 'up' || dir === 'top' ? 'Défilement vers le haut' : 'Défilement vers le bas';
                broadcastEvent(session, 'state', { action_label: session.actionLabel, highlight: null, status: 'acting' });
                if (dir === 'top') {
                    await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'smooth' }));
                } else if (dir === 'bottom') {
                    await page.evaluate(() => window.scrollTo({ top: document.body.scrollHeight, behavior: 'smooth' }));
                } else {
                    await page.mouse.wheel(0, dir === 'up' ? -amount : amount);
                }
                await page.waitForTimeout(420);
                await captureFallbackFrame(session);
                session.status = 'ready';
                session.actionLabel = '';
                return { ok: true, action, direction: dir, observation: await observePage(session) };
            }

            if (action === 'press_key') {
                const key = String(body.key || 'Enter');
                if (!SAFE_KEYS.has(key)) {
                    throw Object.assign(new Error(`Touche non autorisée : ${key}`), { status: 422 });
                }
                session.actionLabel = `Touche ${key}`;
                broadcastEvent(session, 'state', { action_label: session.actionLabel, status: 'acting' });
                await page.keyboard.press(key);
                await page.waitForTimeout(350);
                await captureFallbackFrame(session);
                session.status = 'ready';
                session.actionLabel = '';
                return { ok: true, action, key, observation: await observePage(session) };
            }

            if (action === 'back') {
                session.highlight = null;
                session.actionLabel = 'Retour à la page précédente';
                broadcastEvent(session, 'state', { action_label: session.actionLabel, highlight: null, status: 'acting' });
                await page.goBack({ waitUntil: 'domcontentloaded', timeout: 10000 }).catch(() => {});
                await page.waitForTimeout(450);
                await captureFallbackFrame(session);
                session.status = 'ready';
                session.actionLabel = '';
                const extra = body.include_screenshot && session.lastFrame
                    ? { screenshot_jpeg_base64: session.lastFrame.toString('base64') }
                    : {};
                return { ok: true, action, observation: await observePage(session), ...extra };
            }

            if (action === 'highlight') {
                const rect = await resolveTargetRect(session, body);
                if (!rect) {
                    throw Object.assign(new Error('Élément à mettre en avant introuvable sur l’écran actuel.'), { status: 422 });
                }
                const note = String(body.label || rect.label || '').slice(0, 90);
                session.cursor = { x: rect.cx, y: rect.cy, clicking: false, visible: true, label: note };
                session.highlight = {
                    x: rect.x,
                    y: rect.y,
                    w: rect.w,
                    h: rect.h,
                    label: note,
                    expires_at: Date.now() + 7000,
                };
                session.actionLabel = note ? `Focus : ${note}` : 'Mise en avant sur l’écran';
                broadcastEvent(session, 'highlight', {
                    cursor: session.cursor,
                    highlight: session.highlight,
                    action_label: session.actionLabel,
                });
                session.status = 'ready';
                return { ok: true, action, highlighted: note || `${rect.x},${rect.y}`, observation: await observePage(session) };
            }

            throw Object.assign(new Error(`Action navigateur inconnue : ${action}`), { status: 422 });
        } finally {
            session.status = 'ready';
        }
    });
}

async function closeSession(sessionId) {
    const session = sessions.get(sessionId);
    if (!session) return false;
    session.closed = true;
    if (session.hardTimer) {
        clearTimeout(session.hardTimer);
        session.hardTimer = null;
    }
    sessions.delete(sessionId);
    broadcastEvent(session, 'closed', { reason: 'session_closed' });
    for (const res of session.sseClients) {
        try { res.end(); } catch {}
    }
    for (const res of session.mjpegClients) {
        try { res.end(); } catch {}
    }
    session.sseClients.clear();
    session.mjpegClients.clear();
    try { await session.cdp.send('Page.stopScreencast'); } catch {}
    try { await session.context.close(); } catch {}
    return true;
}

function reapExpiredSessions() {
    const now = Date.now();
    for (const [id, s] of sessions.entries()) {
        // What waits for the click of the creator stays, up to the end of the session.
        if (now - s.lastActivity > SESSION_TTL_MS && !s.agent?.kept.size) {
            closeSession(id).catch(() => {});
        }
    }
}

setInterval(reapExpiredSessions, 60_000).unref();

async function readJsonBody(req, maxBytes = 256 * 1024) {
    const chunks = [];
    let total = 0;
    for await (const chunk of req) {
        total += chunk.length;
        if (total > maxBytes) {
            throw Object.assign(new Error('Payload trop volumineux.'), { status: 413 });
        }
        chunks.push(chunk);
    }
    const raw = Buffer.concat(chunks).toString('utf8').trim();
    if (!raw) return {};
    try {
        return JSON.parse(raw);
    } catch {
        throw Object.assign(new Error('JSON invalide.'), { status: 400 });
    }
}

const APP_DIR = path.dirname(new URL(import.meta.url).pathname);
const MERMAID_BUNDLE_CANDIDATES = [
    path.resolve(APP_DIR, 'node_modules/mermaid/dist/mermaid.min.js'),
    path.resolve(APP_DIR, 'vendor/mermaid.min.js'),
];

async function findMermaidBundle() {
    for (const candidate of MERMAID_BUNDLE_CANDIDATES) {
        try {
            await fs.access(candidate);
            return candidate;
        } catch {
            // Try next candidate
        }
    }
    return null;
}

/**
 * Renders self-contained editorial HTML (plus offline vector Mermaid SVGs) into a crisp PDF via headless Chromium.
 * Network-isolated: all http(s) requests are aborted so untrusted document content cannot make outbound calls.
 */
async function renderPdfDocument(body = {}) {
    const html = typeof body.html === 'string' ? body.html : '';
    if (!html.trim()) {
        throw Object.assign(new Error('HTML requis pour le rendu PDF.'), { status: 422 });
    }
    const accent = typeof body.accent === 'string' && /^#[0-9a-f]{6}$/i.test(body.accent) ? body.accent : '#fa5d19';
    const format = typeof body.format === 'string' ? body.format : 'A4';
    const landscape = Boolean(body.landscape);
    const preferCSSPageSize = body.prefer_css_page_size !== false;
    const displayHeaderFooter = Boolean(body.display_header_footer);
    const headerTemplate = typeof body.header_template === 'string' ? body.header_template : '<span></span>';
    const footerTemplate = typeof body.footer_template === 'string' ? body.footer_template : '<span></span>';
    const margin = (body.margin && typeof body.margin === 'object') ? body.margin : undefined;

    const browser = await getBrowser();
    let context = null;
    try {
        context = await browser.newContext({
            viewport: { width: 1200, height: 1697 },
            deviceScaleFactor: 2,
            javaScriptEnabled: true,
        });
        const page = await context.newPage();
        // Air-gap the PDF renderer: zero external/internal network fetches; only inline HTML/data URIs allowed.
        await page.route('**/*', (route) => {
            const reqUrl = route.request().url();
            if (reqUrl.startsWith('data:') || reqUrl.startsWith('blob:') || reqUrl === 'about:blank') {
                return route.continue();
            }
            return route.abort('blockedbyclient');
        });

        await page.setContent(html, { waitUntil: 'load', timeout: 15_000 });

        // Render any Mermaid flowchart/sequence/state blocks into crisp inline vector SVGs offline!
        const mermaidCount = await page.locator('.mermaid-source').count();
        if (mermaidCount > 0) {
            const mermaidPath = await findMermaidBundle();
            if (mermaidPath) {
                await page.addScriptTag({ path: mermaidPath });
                await page.evaluate(async (accentHex) => {
                    const m = window.mermaid;
                    if (!m) return;
                    m.initialize({
                        startOnLoad: false,
                        securityLevel: 'strict',
                        theme: 'base',
                        flowchart: { htmlLabels: true, curve: 'basis', padding: 13, nodeSpacing: 36, rankSpacing: 36 },
                        themeVariables: {
                            fontFamily: 'Inter, "DejaVu Sans", system-ui, sans-serif',
                            fontSize: '14px',
                            background: '#faf8f5',
                            primaryColor: '#ffffff',
                            primaryTextColor: '#141413',
                            primaryBorderColor: '#d4d0c7',
                            secondaryColor: '#ffffff',
                            secondaryTextColor: '#141413',
                            secondaryBorderColor: accentHex,
                            tertiaryColor: '#ffffff',
                            tertiaryTextColor: '#141413',
                            tertiaryBorderColor: accentHex,
                            lineColor: '#73726c',
                            textColor: '#141413',
                            edgeLabelBackground: '#faf8f5',
                            clusterBkg: '#faf8f5',
                            clusterBorder: '#e6e3dc',
                        },
                    });
                    const nodes = Array.from(document.querySelectorAll('.mermaid-source'));
                    for (let i = 0; i < nodes.length; i++) {
                        const el = nodes[i];
                        const src = (el.getAttribute('data-mermaid') || el.textContent || '').trim();
                        if (!src) continue;
                        try {
                            const { svg } = await m.render(`pdf-mmd-${i}-${Date.now()}`, src);
                            el.innerHTML = svg;
                            const svgEl = el.querySelector('svg');
                            if (svgEl) {
                                // Refine node shapes for modern editorial look (crisp rounded rects + accent-tinted decisions)
                                svgEl.querySelectorAll('.node rect').forEach((r) => {
                                    r.setAttribute('rx', '8');
                                    r.setAttribute('ry', '8');
                                    r.style.stroke = '#d4d0c7';
                                    r.style.strokeWidth = '1.25px';
                                    r.style.fill = '#ffffff';
                                });
                                svgEl.querySelectorAll('.node polygon').forEach((p) => {
                                    p.style.stroke = accentHex;
                                    p.style.strokeWidth = '1.4px';
                                    p.style.fill = '#ffffff';
                                });
                                svgEl.querySelectorAll('.edgePath path.path').forEach((ep) => {
                                    ep.style.stroke = '#73726c';
                                    ep.style.strokeWidth = '1.35px';
                                });
                                const vb = (svgEl.getAttribute('viewBox') || '').trim().split(/[\s,]+/).map(Number);
                                if (vb.length === 4 && vb[2] > 0 && vb[3] > 0) {
                                    const maxW = 540;
                                    const maxH = 395;
                                    const scale = Math.min(1, maxW / vb[2], maxH / vb[3]);
                                    const targetW = Math.max(120, Math.round(vb[2] * scale));
                                    const targetH = Math.max(80, Math.round(vb[3] * scale));
                                    svgEl.setAttribute('width', String(targetW));
                                    svgEl.setAttribute('height', String(targetH));
                                    svgEl.style.width = `${targetW}px`;
                                    svgEl.style.height = `${targetH}px`;
                                }
                                svgEl.style.maxWidth = '100%';
                                svgEl.style.display = 'block';
                                svgEl.style.margin = '0 auto';
                            }
                            el.classList.add('mermaid-rendered');
                        } catch {
                            el.innerHTML = `<pre class="pdf-code"><code>${src.replace(/[&<>]/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' }[ch]))}</code></pre>`;
                        }
                    }
                }, accent);
            }
        }

        // Wait for self-hosted webfonts & base64 images to decode completely before printing
        await page.evaluate(async () => {
            if (document.fonts && document.fonts.ready) {
                try { await document.fonts.ready; } catch {}
            }
            const imgs = Array.from(document.images || []);
            await Promise.all(imgs.map((im) => (im.complete ? Promise.resolve() : new Promise((r) => { im.onload = r; im.onerror = r; }))));
        });

        await page.emulateMedia({ media: 'print' });
        const pdfOpts = {
            printBackground: true,
            preferCSSPageSize,
            displayHeaderFooter,
            headerTemplate,
            footerTemplate,
        };
        if (!preferCSSPageSize) {
            pdfOpts.format = format;
            pdfOpts.landscape = landscape;
        }
        if (margin) {
            pdfOpts.margin = margin;
        }
        return await page.pdf(pdfOpts);
    } finally {
        if (context) {
            await context.close().catch(() => {});
        }
    }
}

function sendJson(res, status, data) {
    const body = JSON.stringify(data);
    res.writeHead(status, {
        'Content-Type': 'application/json; charset=utf-8',
        'Cache-Control': 'no-store',
        'Content-Length': Buffer.byteLength(body),
    });
    res.end(body);
}

function requireControlAuth(req) {
    // Fails closed: without DEMO_BROWSER_SECRET nobody may drive the browser.
    const provided = req.headers['x-demo-browser-secret'];
    return timingEqual(provided, CONTROL_SECRET);
}

/**
 * Executes a short, bounded sequence of safe Playwright interactions on an ephemeral capture page
 * (scroll, click, fill, hover, wait, press_key, navigate) with full SSRF validation on every URL.
 */
async function runCaptureActions(page, lock, actions = [], allowedDomains = []) {
    const list = Array.isArray(actions) ? actions.slice(0, 12) : [];
    for (const act of list) {
        if (!act || typeof act !== 'object') continue;
        const type = String(act.type || '').toLowerCase().trim();
        try {
            if (type === 'wait') {
                const ms = Math.max(100, Math.min(4000, Number(act.ms || 600)));
                await page.waitForTimeout(ms);
            } else if (type === 'scroll') {
                const dy = Math.max(-2400, Math.min(2400, Number(act.dy ?? act.delta_y ?? 420)));
                const smooth = act.smooth !== false;
                await page.evaluate(({ y, sm }) => {
                    window.scrollBy({ top: y, behavior: sm ? 'smooth' : 'instant' });
                }, { y: dy, sm: smooth });
                await page.waitForTimeout(450);
            } else if (type === 'click') {
                lock.clicked = true;
                if (typeof act.selector === 'string' && act.selector.trim()) {
                    await page.locator(act.selector.trim()).first().click({ timeout: 5000 });
                } else if (typeof act.text === 'string' && act.text.trim()) {
                    await page.getByText(act.text.trim(), { exact: false }).first().click({ timeout: 5000 });
                } else if (typeof act.x === 'number' && typeof act.y === 'number') {
                    await page.mouse.click(act.x, act.y);
                }
                await page.waitForTimeout(350);
            } else if (type === 'hover') {
                if (typeof act.selector === 'string' && act.selector.trim()) {
                    await page.locator(act.selector.trim()).first().hover({ timeout: 4000 });
                } else if (typeof act.x === 'number' && typeof act.y === 'number') {
                    await page.mouse.move(act.x, act.y, { steps: 10 });
                }
                await page.waitForTimeout(250);
            } else if (type === 'fill' && typeof act.selector === 'string' && act.selector.trim()) {
                const field = page.locator(act.selector.trim()).first();
                const text = String(act.value ?? '').slice(0, 200);
                await lock.watch(field, text);
                await field.fill(text, { timeout: 5000 });
                await page.waitForTimeout(250);
            } else if (type === 'press_key' && typeof act.key === 'string' && SAFE_KEYS.has(act.key)) {
                lock.clicked = true;
                await page.keyboard.press(act.key);
                await page.waitForTimeout(250);
            } else if (type === 'navigate' && typeof act.url === 'string') {
                const safeNext = await validateNavigationUrl(act.url, allowedDomains);
                await page.goto(safeNext, { waitUntil: 'domcontentloaded', timeout: 15_000 });
                await page.waitForLoadState('networkidle', { timeout: 3500 }).catch(() => {});
            }
            const currentUrl = page.url();
            if (currentUrl && currentUrl !== 'about:blank') {
                await validateNavigationUrl(currentUrl, allowedDomains);
            }
        } catch (err) {
            if (err && Number(err.status) === 403) {
                throw err;
            }
            // Individual non-security UI actions fail softly so capture still succeeds.
        }
    }
}

/**
 * Ephemeral high-res PNG capture of a live web product URL (Chantier 3).
 * Used by `capture_product_visual` (both 2D Video Studio and SOP Studio).
 */
async function captureScreenshot(body) {
    const allowedDomains = Array.isArray(body.allowed_domains) ? body.allowed_domains : [];
    const targetUrl = await validateNavigationUrl(body.url, allowedDomains);
    const width = Math.max(360, Math.min(1920, Number(body.width || 1280))) & ~1;
    const height = Math.max(360, Math.min(1920, Number(body.height || 720))) & ~1;
    const waitMs = Math.max(0, Math.min(5000, Number(body.wait_ms ?? 600)));
    const fullPage = Boolean(body.full_page);
    const selector = typeof body.selector === 'string' ? body.selector.trim() : '';

    const browser = await getBrowser();
    const context = await browser.newContext({
        viewport: { width, height },
        deviceScaleFactor: 1,
        locale: 'fr-FR',
        ignoreHTTPSErrors: false,
        serviceWorkers: 'block',
        proxy: EGRESS_PROXY,
    });
    try {
        const { allowed, page, lock } = await openGuardedPage(context, allowedDomains);
        let refusedUrl = null;
        watchFrames(page, allowed, (url) => { refusedUrl = url; });
        await page.addInitScript(PAGE_GUARD_SCRIPT);
        await page.goto(targetUrl, { waitUntil: 'domcontentloaded', timeout: 20_000 });
        await page.waitForLoadState('networkidle', { timeout: 4500 }).catch(() => {});
        const landedUrl = page.url();
        if (landedUrl && landedUrl !== 'about:blank') {
            await validateNavigationUrl(landedUrl, allowedDomains);
        }
        if (Array.isArray(body.actions) && body.actions.length > 0) {
            await runCaptureActions(page, lock, body.actions, allowedDomains);
        }
        if (waitMs > 0) {
            await page.waitForTimeout(waitMs);
        }

        let buf;
        if (selector) {
            const loc = page.locator(selector).first();
            buf = await loc.screenshot({ type: 'png', timeout: 6000 });
        } else {
            buf = await page.screenshot({ type: 'png', fullPage });
        }
        await assertFramesAllowed(page, allowed, refusedUrl);
        const title = await page.title().catch(() => '');
        return {
            ok: true,
            png_base64: buf.toString('base64'),
            width,
            height,
            title,
            final_url: page.url(),
            size_bytes: buf.length,
            not_sent: lock.kept.size > 0,
        };
    } finally {
        await context.close().catch(() => {});
    }
}

/**
 * Ephemeral live web product clip capture (CDP Screencast -> direct single-pass H.264 MP4 via system FFmpeg).
 * Zero dependency on Playwright's bundled ffmpeg binary; guaranteed CFR 25fps H.264 yuv420p output.
 */
async function captureClip(body) {
    const allowedDomains = Array.isArray(body.allowed_domains) ? body.allowed_domains : [];
    const targetUrl = await validateNavigationUrl(body.url, allowedDomains);
    const width = Math.max(480, Math.min(1920, Number(body.width || 1280))) & ~1;
    const height = Math.max(360, Math.min(1920, Number(body.height || 720))) & ~1;
    const durationMs = Math.max(1500, Math.min(15_000, Number(body.duration_ms || 5000)));
    const fps = 25;

    const tmpDir = await fs.mkdtemp(path.join(os.tmpdir(), 'af-clip-'));
    const outMp4 = path.join(tmpDir, 'clip.mp4');
    const browser = await getBrowser();
    let context = null;
    let cdp = null;
    try {
        context = await browser.newContext({
            viewport: { width, height },
            deviceScaleFactor: 1,
            locale: 'fr-FR',
            ignoreHTTPSErrors: false,
            serviceWorkers: 'block',
            proxy: EGRESS_PROXY,
        });
        const { allowed, page, lock } = await openGuardedPage(context, allowedDomains);
        let refusedUrl = null;
        watchFrames(page, allowed, (url) => { refusedUrl = url; });
        await page.addInitScript(PAGE_GUARD_SCRIPT);
        await page.goto(targetUrl, { waitUntil: 'domcontentloaded', timeout: 20_000 });
        await page.waitForLoadState('networkidle', { timeout: 4500 }).catch(() => {});
        const landedUrl = page.url();
        if (landedUrl && landedUrl !== 'about:blank') {
            await validateNavigationUrl(landedUrl, allowedDomains);
        }

        const posterBuf = await page.screenshot({ type: 'png' });
        let latestJpeg = await page.screenshot({ type: 'jpeg', quality: 90 });

        cdp = await context.newCDPSession(page);
        cdp.on('Page.screencastFrame', async (ev) => {
            try {
                if (ev.data) {
                    latestJpeg = Buffer.from(ev.data, 'base64');
                }
                await cdp.send('Page.screencastFrameAck', { sessionId: ev.sessionId }).catch(() => {});
            } catch {}
        });
        await cdp.send('Page.startScreencast', {
            format: 'jpeg',
            quality: 90,
            maxWidth: width,
            maxHeight: height,
            everyNthFrame: 1,
        });

        // Start FFmpeg direct MJPEG -> H.264 MP4 encoder
        const ff = spawn('ffmpeg', [
            '-hide_banner', '-loglevel', 'error', '-y',
            '-f', 'image2pipe', '-vcodec', 'mjpeg', '-r', String(fps), '-i', 'pipe:0',
            '-vf', `scale=${width}:${height}:force_original_aspect_ratio=decrease,pad=${width}:${height}:(ow-iw)/2:(oh-ih)/2`,
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '19',
            '-pix_fmt', 'yuv420p', '-an', '-movflags', '+faststart',
            outMp4,
        ]);
        let ffErr = '';
        ff.stderr.on('data', (d) => { ffErr += d.toString(); });
        const ffDone = new Promise((resolve, reject) => {
            ff.on('close', (code) => (code === 0 ? resolve() : reject(new Error(`ffmpeg clip failed (${code}): ${ffErr}`))));
        });

        const totalFrames = Math.max(25, Math.round((durationMs / 1000) * fps));
        const frameIntervalMs = Math.round(1000 / fps);
        let framesWritten = 0;
        const ticker = setInterval(() => {
            if (framesWritten >= totalFrames) return;
            if (latestJpeg && !ff.stdin.destroyed) {
                ff.stdin.write(latestJpeg);
                framesWritten += 1;
            }
        }, frameIntervalMs);

        const startedAt = Date.now();
        try {
            if (Array.isArray(body.actions) && body.actions.length > 0) {
                await runCaptureActions(page, lock, body.actions, allowedDomains);
            } else {
                await page.waitForTimeout(Math.min(900, Math.round(durationMs * 0.25)));
                await page.evaluate(() => window.scrollBy({ top: 360, behavior: 'smooth' })).catch(() => {});
            }
            const elapsed = Date.now() - startedAt;
            if (elapsed < durationMs) {
                await page.waitForTimeout(durationMs - elapsed);
            }
        } finally {
            clearInterval(ticker);
        }

        // Pad any remaining frames to match exact requested duration
        while (framesWritten < totalFrames && latestJpeg) {
            ff.stdin.write(latestJpeg);
            framesWritten += 1;
        }
        ff.stdin.end();

        const title = await page.title().catch(() => '');
        const finalUrl = page.url();
        await cdp.send('Page.stopScreencast').catch(() => {});
        await ffDone;
        await assertFramesAllowed(page, allowed, refusedUrl);

        const mp4Buf = await fs.readFile(outMp4);
        return {
            ok: true,
            mp4_base64: mp4Buf.toString('base64'),
            poster_png_base64: posterBuf.toString('base64'),
            width,
            height,
            duration_ms: durationMs,
            title,
            final_url: finalUrl,
            size_bytes: mp4Buf.length,
            not_sent: lock.kept.size > 0,
        };
    } finally {
        if (cdp) {
            await cdp.detach().catch(() => {});
        }
        if (context) {
            await context.close().catch(() => {});
        }
        await fs.rm(tmpDir, { recursive: true, force: true }).catch(() => {});
    }
}

const server = http.createServer(async (req, res) => {
    const url = new URL(req.url || '/', `http://127.0.0.1:${PORT}`);
    const pathname = url.pathname;
    const method = req.method || 'GET';

    try {
        if (method === 'GET' && pathname === '/health') {
            return sendJson(res, 200, { ok: true, sessions: sessions.size, max_sessions: MAX_SESSIONS });
        }

        // Public viewer MJPEG video stream (authenticated by per-session 256-bit stream_token)
        const streamMatch = pathname.match(/^\/stream\/([0-9a-f-]+)$/i);
        if (method === 'GET' && streamMatch) {
            const session = sessions.get(streamMatch[1]);
            const token = url.searchParams.get('t') || '';
            if (!session || !timingEqual(token, session.streamToken)) {
                return sendJson(res, 403, { error: 'Stream non autorisé ou expiré.' });
            }
            session.lastActivity = Date.now();
            res.writeHead(200, {
                'Content-Type': 'multipart/x-mixed-replace; boundary=demoframe',
                'Cache-Control': 'no-store, no-cache, must-revalidate, private',
                Pragma: 'no-cache',
                Connection: 'keep-alive',
                'X-Accel-Buffering': 'no',
            });
            session.mjpegClients.add(res);
            if (session.lastFrame) {
                const header = Buffer.from(
                    `--demoframe\r\nContent-Type: image/jpeg\r\nContent-Length: ${session.lastFrame.length}\r\n\r\n`,
                    'ascii',
                );
                res.write(header);
                res.write(session.lastFrame);
                res.write(Buffer.from('\r\n', 'ascii'));
            }
            const keepAlive = setInterval(() => {
                if (session.closed || res.writableEnded) {
                    clearInterval(keepAlive);
                    return;
                }
                if (session.lastFrame && Date.now() - session.lastFrameAt > 3000) {
                    try {
                        const header = Buffer.from(
                            `--demoframe\r\nContent-Type: image/jpeg\r\nContent-Length: ${session.lastFrame.length}\r\n\r\n`,
                            'ascii',
                        );
                        res.write(header);
                        res.write(session.lastFrame);
                        res.write(Buffer.from('\r\n', 'ascii'));
                    } catch {
                        clearInterval(keepAlive);
                        session.mjpegClients.delete(res);
                    }
                }
            }, 3500);
            req.on('close', () => {
                clearInterval(keepAlive);
                session.mjpegClients.delete(res);
            });
            return;
        }

        // Single JPEG snapshot fallback for viewers
        const frameMatch = pathname.match(/^\/frame\/([0-9a-f-]+)$/i);
        if (method === 'GET' && frameMatch) {
            const session = sessions.get(frameMatch[1]);
            const token = url.searchParams.get('t') || '';
            if (!session || !timingEqual(token, session.streamToken)) {
                return sendJson(res, 403, { error: 'Accès refusé.' });
            }
            session.lastActivity = Date.now();
            if (!session.lastFrame) {
                await captureFallbackFrame(session);
            }
            if (!session.lastFrame) {
                return sendJson(res, 503, { error: 'Image non prête.' });
            }
            res.writeHead(200, {
                'Content-Type': 'image/jpeg',
                'Cache-Control': 'no-store',
                'Content-Length': session.lastFrame.length,
            });
            res.end(session.lastFrame);
            return;
        }

        // SSE overlay channel (real URL, live AI cursor coordinates, highlight boxes, action pill)
        const eventsMatch = pathname.match(/^\/events\/([0-9a-f-]+)$/i);
        if (method === 'GET' && eventsMatch) {
            const session = sessions.get(eventsMatch[1]);
            const token = url.searchParams.get('t') || '';
            if (!session || !timingEqual(token, session.streamToken)) {
                return sendJson(res, 403, { error: 'Flux d’événements non autorisé.' });
            }
            session.lastActivity = Date.now();
            res.writeHead(200, {
                'Content-Type': 'text/event-stream; charset=utf-8',
                'Cache-Control': 'no-store, no-cache',
                Connection: 'keep-alive',
                'X-Accel-Buffering': 'no',
            });
            session.sseClients.add(res);
            const init = JSON.stringify({
                type: 'state',
                ts: Date.now(),
                url: session.url,
                title: session.title,
                cursor: session.cursor,
                highlight: session.highlight,
                action_label: session.actionLabel,
                status: session.status,
                viewport: VIEWPORT,
            });
            res.write(`event: state\ndata: ${init}\n\n`);
            const ping = setInterval(() => {
                if (session.closed || res.writableEnded) {
                    clearInterval(ping);
                    return;
                }
                try { res.write(': keepalive\n\n'); } catch { clearInterval(ping); }
            }, 15_000);
            req.on('close', () => {
                clearInterval(ping);
                session.sseClients.delete(res);
            });
            return;
        }

        // Internal control plane (PHP backend only)
        if (!requireControlAuth(req)) {
            return sendJson(res, 401, { error: 'Secret de contrôle invalide.' });
        }

        if (method === 'POST' && pathname === '/capture/screenshot') {
            const body = await readJsonBody(req);
            const result = await withHeavySlot(() => captureScreenshot(body));
            return sendJson(res, 200, result);
        }

        if (method === 'POST' && pathname === '/capture/clip') {
            const body = await readJsonBody(req);
            const result = await withHeavySlot(() => captureClip(body));
            return sendJson(res, 200, result);
        }

        if (method === 'POST' && pathname === '/cloud-capture/run') {
            const body = await readJsonBody(req, 10 * 1024 * 1024);
            const result = await withHeavySlot(() => runCloudCapture({
                body,
                getBrowser: () => getBrowser({ headless: false }),
                validateNavigationUrl,
                makeRequestGuard,
                watchFrames,
                egressProxy: EGRESS_PROXY,
                pageGuardScript: PAGE_GUARD_SCRIPT,
                safeKeys: SAFE_KEYS,
            }));
            return sendJson(res, 200, result);
        }

        if (method === 'POST' && pathname === '/render/pdf') {
            const body = await readJsonBody(req, 25 * 1024 * 1024);
            const pdfBuf = await withHeavySlot(() => renderPdfDocument(body));
            res.writeHead(200, {
                'Content-Type': 'application/pdf',
                'Cache-Control': 'no-store',
                'Content-Length': pdfBuf.length,
            });
            res.end(pdfBuf);
            return;
        }

        if (method === 'POST' && pathname === '/sessions') {
            const body = await readJsonBody(req);
            const created = await createSession(body);
            return sendJson(res, 201, created);
        }

        const actionMatch = pathname.match(/^\/sessions\/([0-9a-f-]+)\/action$/i);
        if (method === 'POST' && actionMatch) {
            const session = sessions.get(actionMatch[1]);
            if (!session) {
                return sendJson(res, 404, { error: 'Session navigateur introuvable ou expirée.' });
            }
            const body = await readJsonBody(req);
            const result = await executeAction(session, body);
            return sendJson(res, 200, result);
        }

        const verifyMatch = pathname.match(/^\/sessions\/([0-9a-f-]+)\/verify-step$/i);
        if (method === 'POST' && verifyMatch) {
            const session = sessions.get(verifyMatch[1]);
            if (!session) {
                return sendJson(res, 404, { error: 'Session navigateur introuvable ou expirée.' });
            }
            if (session.expiresAt && Date.now() >= session.expiresAt) {
                await closeSession(session.id);
                return sendJson(res, 410, { error: 'Session expirée (plafond 10 minutes atteint).' });
            }
            const body = await readJsonBody(req);
            const result = await verifyMirrorStep(session, body, captureFallbackFrame);
            return sendJson(res, 200, result);
        }

        const storageMatch = pathname.match(/^\/sessions\/([0-9a-f-]+)\/storage-state$/i);
        if (method === 'GET' && storageMatch) {
            const session = sessions.get(storageMatch[1]);
            if (!session) {
                return sendJson(res, 404, { error: 'Session navigateur introuvable ou expirée.' });
            }
            const storageState = await session.context.storageState();
            const cookies = Array.isArray(storageState?.cookies) ? storageState.cookies : [];
            return sendJson(res, 200, {
                storage_state: storageState,
                cookie_count: cookies.length,
                url: session.url,
                title: session.title,
            });
        }

        const closeMatch = pathname.match(/^\/sessions\/([0-9a-f-]+)$/i);
        if (method === 'DELETE' && closeMatch) {
            await closeSession(closeMatch[1]);
            return sendJson(res, 200, { closed: true });
        }

        return sendJson(res, 404, { error: 'Route inconnue.' });
    } catch (err) {
        const status = Number(err?.status) || 500;
        return sendJson(res, status, { error: err?.message || 'Erreur interne du navigateur de démo.' });
    }
});

server.listen(PORT, '0.0.0.0', () => {
    console.log(`[demo-browser] listening on :${PORT} (max_sessions=${MAX_SESSIONS}, allow_private=${ALLOW_PRIVATE_HOSTS})`);
});

const shutdown = async () => {
    for (const id of Array.from(sessions.keys())) {
        await closeSession(id);
    }
    for (const b of Object.values(browsers)) {
        if (b) await b.close().catch(() => {});
    }
    server.close(() => process.exit(0));
};

process.on('SIGTERM', shutdown);
process.on('SIGINT', shutdown);
