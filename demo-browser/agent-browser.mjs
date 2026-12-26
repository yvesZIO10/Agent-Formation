/**
 * The browser of the creators' agent. It opens, reads and clicks as it likes, in a new profile that no account knows.
 * What it writes in a form does not leave by itself: the request is kept here, whole, until the creator has read it and
 * said yes; then that very request goes. The same on a page opened with a personal link (a quote to accept, a survey, a
 * signature), where a click alone engages someone.
 *
 * ponytail: a hostile page can still encode what is typed in it and send it as something else. This keeps the agent from
 * engaging the creator on an honest site; against a hostile one, there is only what the agent agrees to type.
 */
import { randomUUID } from 'node:crypto';
import { aboutFields, isSearch, isSensitiveDomInput } from './cloud-capture.mjs';

const PAGE_CHARS = 20_000;
const CHANGE_CHARS = 8_000;
const FIELDS_SHOWN = 40;
const VALUE_SHOWN = 2_000;
const ANSWER_MS = 15_000;
const GESTURE_MS = 6_000;
const KEYS = new Set(['Enter', 'Escape', 'Tab', 'Backspace', 'Delete', 'Space', 'ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Home', 'End', 'PageUp', 'PageDown']);
const PAYMENT_RE = /\bcc-|card.?(num|no\b)|(num[eé]ro|n[°o]).{0,6}carte|carte.{0,6}(bancaire|bleue|cr[eé]dit)|cvv|cvc|cryptogramme|\biban\b/i;
const TRACKING_RE = /^(utm_|[a-z]*clid$|srsltid$|_g[al]$)/i;
// A link that answers for someone as soon as it is opened.
const ANSWERS_RE = /(?<![a-z])(accept|approv|confirm|respond|rsvp|valid|verif|activat|refus|declin|reject|unsubscri|opt-?(in|out)|d[eé]sabonn|d[eé]sinscri)/i;
const READS_RE = /^(get|load|list|search|query|fetch|find|read|filter|suggest|autocomplete|count|preview|sync|track|log|events?|metrics?|collect|beacon|ping|analytics|telemetry|rum)(?![a-z])/;
const FILE_RE = /\.(pdf|docx?|xlsx?|pptx?|odt|ods|csv|zip|rar|exe|msi|apk|dmg)$/i;
const ACTS_RE = /^\s*- (link|button|textbox|searchbox|combobox|listbox|option|checkbox|radio|switch|slider|spinbutton|tab|menuitem\w*|treeitem)\b/;
const COOKIES_RE = /cookie|consent|onetrust|didomi|axeptio|tarteaucitron|\bcmp\b|gdpr|rgpd/i;
// The browser writes these itself.
const OWN_HEADERS_RE = /^(accept-encoding|connection|content-length|cookie|host|origin|referer|user-agent|sec-|proxy-|upgrade)/i;

const refuse = (message, status = 422) => Object.assign(new Error(message), { status });
const flat = (text) => String(text ?? '').normalize('NFC').toLowerCase().replace(/\s+/g, ' ').trim();
const digits = (text) => String(text ?? '').replace(/\D/g, '');

/** The words of a form, on a page of today or of 1998. */
function decoded(bytes) {
    try {
        return new TextDecoder('utf-8', { fatal: true }).decode(bytes);
    } catch {
        return new TextDecoder('windows-1252').decode(bytes);
    }
}

/** example.com for www.example.com; example.co.uk, example.com.ci for theirs. */
export function siteOf(url) {
    const parts = new URL(url).hostname.split('.');
    return parts.slice(/^(co|com|org|net|gouv|gov|go|edu|ac|or|ne)$/.test(parts.at(-2) ?? '') && parts.at(-1).length === 2 ? -3 : -2).join('.');
}

/** An address made for one person carries a key: whoever holds it answers in their name. */
export function isPersonal(url) {
    const { pathname, searchParams } = new URL(url);
    return [pathname, ...[...searchParams].filter(([name]) => !TRACKING_RE.test(name)).map(([, value]) => value)].some((part) => /[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-/i.test(part)
        || (part.match(/[a-z0-9]{16,}/gi) ?? []).some((key) => /\d/.test(key) && /[a-z]/i.test(key)));
}

function leaves(value, name, into) {
    if (value !== null && typeof value === 'object') {
        Object.entries(value).forEach(([key, inner]) => leaves(inner, name ? `${name}.${key}` : key, into));
    } else if (value !== null && value !== undefined) {
        into.push({ name, value: String(value) });
    }
}

/** The page without what says nothing: the boxes around the boxes, and the references of what is neither clicked nor filled. */
export function lighter(page) {
    const gone = [];
    const lines = [];
    for (const line of page.split('\n')) {
        const depth = line.search(/\S/);
        while (gone.length > 0 && gone.at(-1) >= depth) gone.pop();
        const kept = line.includes('[cursor=pointer]') || ACTS_RE.test(line) ? line.replace(' [cursor=pointer]', '') : line.replace(/ \[ref=\w+\]/, '');
        if (/^\s*- (generic|paragraph|list|listitem|strong|emphasis)( \[active\])?:$/.test(kept)) {
            gone.push(depth);
        } else {
            lines.push(kept.slice(2 * gone.length).replace(/^(\s*- )generic: /, '$1text: ').replace(/^(\s*- \/url: .{300}).+/, '$1…'));
        }
    }
    return lines.join('\n');
}

/** What a request carries, field by field, whatever its encoding. */
export async function fieldsOf({ url, type = '', body = null }) {
    const fields = [...new URL(url).searchParams].map(([name, value]) => ({ name, value, query: true }));
    if (!body || body.length === 0) return fields;
    if (/x-www-form-urlencoded/i.test(type)) {
        const plain = (part) => decoded(Buffer.from(part.replaceAll('+', ' ').replace(/%([0-9a-f]{2})/gi, (_, hex) => String.fromCharCode(parseInt(hex, 16))), 'latin1'));
        for (const pair of Buffer.from(body).toString('latin1').split('&').filter(Boolean)) {
            const at = pair.indexOf('=');
            fields.push({ name: plain(at < 0 ? pair : pair.slice(0, at)), value: at < 0 ? '' : plain(pair.slice(at + 1)) });
        }
        return fields;
    }
    const text = decoded(body);
    if (/multipart\/form-data/i.test(type)) {
        try {
            for (const [name, value] of await new Response(text, { headers: { 'content-type': type } }).formData()) {
                fields.push(typeof value === 'string' ? { name, value } : { name, value: value.name, file: true });
            }
            return fields;
        } catch {
            // Not what its type says: read as text.
        }
    }
    try {
        const json = JSON.parse(text);
        if (json !== null && typeof json === 'object') {
            leaves(json, '', fields);
            return fields;
        }
    } catch {
        // Not JSON.
    }
    fields.push({ name: '', value: text });
    return fields;
}

/** Whether a field carries these words. An address repeats a short one by chance, a page title for instance: there, it must be the whole value. */
function carries({ value, query }, text) {
    const [has, wanted] = [flat(value), flat(text)];
    if (has === wanted) return true;
    const number = digits(text);
    if (number.length >= 8 && number.length > wanted.length / 2) return digits(value).includes(number);
    if (query && wanted.length < 12) return false;
    for (let at = has.indexOf(wanted); at >= 0; at = has.indexOf(wanted, at + 1)) {
        if (![has[at - 1], has[at + wanted.length]].some((next) => next !== undefined && /[\p{L}\p{N}]/u.test(next))) return true;
    }
    return false;
}

/** Among the words the agent wrote, those these fields carry. */
export const carried = (fields, words) => words.filter(({ text }) => fields.some((field) => carries(field, text)));

/** A site also reads with POST: a list to fill, a page to load, a visit to count. Never asked of a request that carries the agent's words. */
export function onlyReads({ url, fields }) {
    const queries = fields.filter(({ name }) => /(^|\.)query$/.test(name)).map(({ value }) => value);
    if (queries.length > 0 && /graphql|gql/i.test(url)) return !queries.some((query) => /\bmutation\b/.test(query));
    const operation = fields.find(({ name }) => /(^|\.)operationName$/.test(name))?.value ?? new URL(url).pathname.split('/').filter(Boolean).at(-1) ?? '';
    return READS_RE.test(operation.charAt(0).toLowerCase() + operation.slice(1));
}

/** In the page: how a form names what it sends, and what its lists and boxes say for « CI » or « on ». */
function namesOnPage(fields) {
    const clean = (text) => (text || '').replace(/\s+/g, ' ').replace(/[\s:*]+$/, '').trim().slice(0, 80);
    const own = (el) => clean(el.getAttribute('aria-label') || [...(el.labels || [])].map((label) => {
        const words = label.cloneNode(true);
        words.querySelectorAll('select, textarea, input, button').forEach((inner) => inner.remove());
        return words.textContent;
    }).join(' ') || el.getAttribute('placeholder'));
    return fields.map(({ name, value }) => {
        const all = name ? [...document.getElementsByName(name)].filter((el) => el.type !== 'hidden') : [];
        if (all.length === 0) return null;
        if (all[0].tagName === 'SELECT') return { label: own(all[0]), says: clean([...all[0].options].find((option) => option.value === value)?.text) };
        if (!['radio', 'checkbox'].includes(all[0].type)) return { label: own(all[0]) };
        const group = all[0].closest('fieldset, [role=radiogroup], [role=group]');
        const box = all.find((el) => el.value === value);
        return { label: clean(group?.querySelector('legend')?.textContent || group?.getAttribute('aria-label')), says: box ? own(box) : '' };
    });
}

export class AgentBrowser {
    /** @param {(url: string) => Promise<string>} check Refuses an address that is not a public page. */
    constructor(page, check) {
        this.page = page;
        this.check = check;
        this.words = [];
        // Something was written or ticked in this document; it was clicked; the link that led here is personal.
        this.wrote = this.clicked = this.personal = false;
        this.kept = new Map();
        this.agreed = null;
        this.lines = [];
        this.notes = [];
        page.on('requestfailed', (request) => {
            // The site did not wait for the answer of the creator: the request is made again when it comes.
            for (const one of this.kept.values()) if (one.request === request) one.release = one.drop = null;
            if (request.isNavigationRequest()) this.leaving = false;
        });
        page.on('framenavigated', (frame) => {
            if (frame !== page.mainFrame() || !this.leaving) return;
            this.leaving = this.wrote = this.clicked = false;
            this.kept.clear();
            this.personal ||= isPersonal(page.url());
        });
        page.on('response', (response) => {
            const kind = response.headers()['content-type'] ?? '';
            if (response.request().isNavigationRequest() && /pdf|octet-stream|zip|msword|officedocument/i.test(kind)) this.gives(response.url());
        });
        page.on('dialog', async (dialog) => {
            // Yes to all: what engages someone is a request, and waits below.
            this.notes.push(`Le site a affiché : « ${dialog.message().slice(0, 300)} »`);
            await dialog.accept().catch(() => {});
        });
        page.on('download', (download) => {
            this.leaving = false;
            this.gives(download.url());
            download.cancel().catch(() => {});
        });
    }

    gives(url) {
        const note = `Ce lien donne un fichier, pas une page. Lis-le avec web_fetch : ${url.slice(0, 500)}`;
        if (!this.notes.includes(note)) this.notes.push(note);
    }

    /** Whether this request waits for the creator. */
    mustKeep({ method, url, fields, navigation = false, from = this.page.url() }) {
        const words = carried(fields, this.words);
        if (this.agreed && this.agreed.sites.has(siteOf(url)) && words.every((word) => this.agreed.words.includes(word))) return false;
        if (words.length > 0) return true;
        if (['GET', 'HEAD', 'OPTIONS'].includes(method)) {
            const { pathname, search } = new URL(url);
            return navigation && isPersonal(url) && ANSWERS_RE.test(pathname + search);
        }
        return (this.wrote || (this.personal && this.clicked)) && !onlyReads({ url, fields })
            && [from, this.page.url()].some((page) => !/^https?:/.test(page) || siteOf(url) === siteOf(page));
    }

    /** Called for every request of the page. True: it was kept, or dropped. */
    async keeps(route) {
        const request = route.request();
        const sent = { method: request.method(), url: request.url() };
        if (!/^https?:/.test(sent.url)) return false;
        const type = request.headers()['content-type'] ?? '';
        const body = request.postDataBuffer();
        const navigation = request.isNavigationRequest();
        let frame = this.page.mainFrame();
        try {
            // A window it opened is closed at once: its form is sent from the page.
            if (request.frame().page() === this.page) frame = request.frame();
        } catch {
            // A worker of the page has no frame.
        }
        sent.fields = await fieldsOf({ url: sent.url, type, body });
        if (!this.mustKeep({ ...sent, navigation, from: frame.url() })) {
            if (navigation && frame === this.page.mainFrame()) {
                if (FILE_RE.test(new URL(sent.url).pathname)) {
                    this.gives(sent.url);
                    await route.fulfill({ status: 204 });
                    return true;
                }
                this.leaving = true;
            }
            return false;
        }
        if (request.resourceType() === 'ping') {
            await route.abort();
        } else if (navigation) {
            // A page waiting for the next one can be neither read nor clicked: it is told to stay, and its form goes again later.
            await route.fulfill({ status: 204 });
            this.keep(sent, { frame, form: type });
        } else {
            this.keep(sent, { frame, request, body, headers: request.headers(), release: () => route.continue(), drop: () => route.abort('failed').catch(() => {}) });
        }
        return true;
    }

    /** A line of a live chat, when it carries what the agent wrote. */
    keepsLine(url, message, release) {
        const sent = { method: 'WEBSOCKET', url, fields: [{ name: 'message', value: String(message) }] };
        if (carried(sent.fields, this.words).length === 0 || !this.mustKeep(sent)) return false;
        this.keep(sent, { release });
        return true;
    }

    /** The same request made twice, by two clicks or a page that tries again, waits once. */
    keep(sent, how) {
        const alike = (one) => one.method === sent.method && one.url === sent.url && JSON.stringify(one.fields) === JSON.stringify(sent.fields);
        const id = [...this.kept.values()].find(alike)?.id ?? `envoi-${randomUUID()}`; // Never the same twice: a card that is left behind sends nothing else.
        this.kept.set(id, { id, by: this.by, ...sent, ...how });
        this.noticed?.();
    }

    /** What waits, as the creator reads it: what they can see on the page first, under the name it has there. */
    async waiting() {
        return Promise.all([...this.kept.values()].map(async ({ id, by, method, url, fields, frame }) => {
            const named = await frame?.evaluate(namesOnPage, fields).catch(() => null) ?? [];
            const shown = fields.filter((field) => !field.file || field.value).map((field) => {
                const seen = named[fields.indexOf(field)];
                const word = carried([field], this.words)[0];
                const says = seen?.says && flat(seen.says) !== flat(field.value) ? seen.says : null;
                return {
                    name: seen?.label || word?.label || field.name.slice(0, 80),
                    value: field.value.slice(0, VALUE_SHOWN),
                    ...(says ? { says } : {}),
                    ...(field.value.length > VALUE_SHOWN ? { cut: field.value.length } : {}),
                    hidden: !seen && !word,
                };
            }).sort((a, b) => Number(a.hidden) - Number(b.hidden));
            const { hostname, pathname } = new URL(url);
            return { id, ...(by ? { by } : {}), method, site: hostname, path: pathname.slice(0, 200), fields: shown.slice(0, FIELDS_SHOWN), ...(shown.length > FIELDS_SHOWN ? { more: shown.length - FIELDS_SHOWN } : {}) };
        }));
    }

    /** Another gesture gives up what was waiting. */
    giveUp() {
        for (const one of this.kept.values()) one.drop?.();
        this.kept.clear();
    }

    /** Sends what the creator agreed to, and says how the site answered. */
    async send(ids) {
        const chosen = (Array.isArray(ids) ? ids : []).map((id) => this.kept.get(String(id)));
        if (chosen.length === 0 || chosen.includes(undefined)) {
            throw refuse('Cet envoi n’attend plus : la page a changé, ou le site s’est lassé d’attendre. Rien n’est parti.', 409);
        }
        this.agreed = {
            sites: new Set([this.page.url(), ...chosen.map((one) => one.url)].filter((url) => /^https?:/.test(url)).map(siteOf)),
            words: [...new Set(chosen.flatMap((one) => carried(one.fields, this.words)))],
        };
        const answers = [];
        for (const one of chosen) {
            this.kept.delete(one.id);
            const answer = one.form !== undefined ? this.submit(one) : (one.release ? this.release(one) : this.again(one));
            answers.push({ site: new URL(one.url).hostname, status: await answer });
        }
        return answers;
    }

    async release({ request, release }) {
        await release();
        const answer = await Promise.race([request?.response().catch(() => null), this.page.waitForTimeout(ANSWER_MS)]);
        return answer?.status() ?? null;
    }

    /** The page gave up waiting: the same request, made from it. */
    async again({ frame, url, method, headers, body }) {
        const answer = await frame.evaluate(async (it) => {
            try {
                const response = await fetch(it.url, {
                    method: it.method,
                    headers: it.headers,
                    body: it.body === null ? undefined : Uint8Array.from(atob(it.body), (c) => c.charCodeAt(0)),
                    credentials: it.credentials,
                    signal: AbortSignal.timeout(it.ms),
                });
                return { status: response.status, text: (await response.text()).slice(0, 600) };
            } catch {
                return { status: null, text: '' };
            }
        }, {
            url,
            method,
            headers: Object.fromEntries(Object.entries(headers).filter(([name]) => !OWN_HEADERS_RE.test(name))),
            body: body ? body.toString('base64') : null,
            credentials: siteOf(url) === siteOf(frame.url()) ? 'include' : 'omit',
            ms: ANSWER_MS,
        });
        this.notes.push(`La page n'attendait plus : elle peut ne pas montrer que c'est parti.${answer.text ? ` Réponse du site : ${answer.text}` : ''}`);
        return answer.status;
    }

    /** The form again, field for field: the browser sends it as it would have. */
    async submit({ frame, url, method, fields, form }) {
        if (method === 'GET') return (await frame.goto(url, { waitUntil: 'domcontentloaded', timeout: ANSWER_MS, referer: frame.url() }))?.status() ?? null;
        if (!/urlencoded|multipart/i.test(form)) throw refuse('Ce formulaire est écrit d’une façon que ce navigateur ne sait pas renvoyer. Rien n’est parti.');
        const answered = this.page.waitForEvent('response', {
            predicate: (response) => response.request().isNavigationRequest() && response.request().method() === method && response.url() === url,
            timeout: ANSWER_MS,
        }).catch(() => null);
        await frame.evaluate((it) => {
            const el = document.createElement('form');
            Object.assign(el, { method: it.method, action: it.url, enctype: it.type, hidden: true });
            for (const field of it.fields) {
                const input = document.createElement('input');
                Object.assign(input, { type: field.file ? 'file' : 'hidden', name: field.name });
                if (!field.file) input.value = field.value;
                el.append(input);
            }
            document.documentElement.append(el);
            HTMLFormElement.prototype.submit.call(el);
        }, { method, url, type: form.split(';')[0], fields: fields.filter((field) => !field.query) });
        return (await answered)?.status() ?? null;
    }

    async settle() {
        const kept = new Promise((resolve) => { this.noticed = resolve; });
        await this.page.waitForTimeout(300);
        await this.page.waitForLoadState('domcontentloaded', { timeout: 10_000 }).catch(() => {});
        if (this.kept.size === 0) {
            await Promise.race([kept, this.page.waitForLoadState('networkidle', { timeout: 2_500 }).catch(() => {})]);
        }
        await this.page.waitForTimeout(200);
    }

    async text() {
        return lighter(await this.page.ariaSnapshot({ mode: 'ai', timeout: 10_000 }));
    }

    /** « Tarifs », for the reference e10 of the last reading. */
    nameOf(ref) {
        const line = this.lines.find((l) => l.includes(`[ref=${ref}]`)) ?? '';
        return (/^\s*- [\w-]+ "((?:[^"\\]|\\.)*)"/.exec(line)?.[1] ?? '').replaceAll('\\"', '"').slice(0, 80);
    }

    element(ref) {
        if (!/^(f\d+)?e\d+$/.test(String(ref ?? ''))) throw refuse('Donne la référence de l’élément, comme e12, prise dans la dernière lecture de la page.');
        return this.page.locator(`aria-ref=${ref}`);
    }

    /** The page, from a place in it; or only what a gesture changed there, when it is still the same one. */
    async observe({ from = 0, gesture = false } = {}) {
        const text = await this.text();
        const lines = text.split('\n');
        const known = new Set(this.lines);
        const changed = lines.filter((line) => !known.has(line));
        const same = gesture && this.url === this.page.url() && changed.length < lines.length * 0.6;
        this.lines = lines;
        this.url = this.page.url();
        const start = Math.min(Math.max(0, Math.floor(Number(from) || 0)), text.length);
        const end = Math.min(start + PAGE_CHARS, text.length);
        return {
            url: this.url,
            title: (await this.page.title().catch(() => '')).slice(0, 200),
            ...(same
                ? { changed: changed.join('\n').slice(0, CHANGE_CHARS) || '(rien de visible n’a changé)' }
                : { page: text.slice(start, end), ...(start > 0 || end < text.length ? { part: { from: start, to: end, total: text.length } } : {}) }),
            ...(this.notes.length > 0 ? { notes: this.notes.splice(0) } : {}),
            ...(this.kept.size > 0 ? { waiting: await this.waiting() } : {}),
        };
    }

    /** Before anything is written: a secret is refused, and what is not a search is remembered. True for a search. */
    async watch(field, text) {
        const [about] = await field.evaluate(aboutFields, null, { timeout: GESTURE_MS });
        if (isSensitiveDomInput(about) || /mot de passe|password|code (pin|secret|re[cç]u|de s[eé]curit[eé])/i.test(about.label) || PAYMENT_RE.test([about.autocomplete, about.name, about.id, about.ariaLabel, about.placeholder, about.label].join(' '))) {
            throw refuse('Un mot de passe, un code ou un moyen de paiement ne s’écrit pas ici : c’est au créateur de le faire, dans son propre navigateur.', 403);
        }
        // A page of false orders can have anything looked for: nobody searches for two hundred characters.
        const searches = text.length <= 200 && isSearch(about);
        if (!searches) {
            this.wrote = true;
            text.split(/\n+/).filter((line) => flat(line).length >= 3).forEach((line) => this.words.push({ text: line, label: about.label }));
        }
        return searches;
    }

    /** A box ticked or a line chosen in a form says something, like a word written in it. Not in a cookie banner. */
    async tick(field) {
        this.clicked = true;
        this.wrote ||= await field.evaluate((el, cookies) => {
            const box = el.control ?? el;
            if (!box.matches('select, input[type=radio], input[type=checkbox], [role=radio], [role=checkbox], [role=switch], [role=option]')) return false;
            for (let at = box; at; at = at.parentElement) {
                if (new RegExp(cookies, 'i').test(`${at.id} ${at.getAttribute('class') || ''}`)) return false;
            }
            return true;
        }, COOKIES_RE.source, { timeout: GESTURE_MS });
    }

    async write(ref, text, submit) {
        const field = this.element(ref);
        // The suggestions of a search come with the keys.
        const typed = await this.watch(field, text) && text.length <= 80;
        await field.fill(typed ? '' : text, { timeout: GESTURE_MS });
        if (typed) await field.pressSequentially(text, { delay: 15, timeout: GESTURE_MS });
        if (submit) {
            this.clicked = true;
            await field.press('Enter', { timeout: GESTURE_MS });
        }
    }

    async act(body) {
        const { action, element, text = '', value = '' } = body;
        const name = element ? this.nameOf(element) : '';
        const named = name ? ` « ${name} »` : '';
        if (!['read', 'look', 'scroll', 'waiting', 'send'].includes(action)) {
            this.giveUp();
            this.by = action === 'click' ? name : ''; // What the page calls what was clicked, sometimes all there is to read.
        }
        switch (action) {
            case 'open': {
                const url = await this.check(/^[a-z][a-z0-9+.-]*:/i.test(String(body.url).trim()) ? body.url : `https://${String(body.url ?? '').trim()}`);
                this.personal = isPersonal(url);
                this.leaving = true;
                const answer = await this.page.goto(url, { waitUntil: 'domcontentloaded', timeout: 20_000 }).catch((error) => {
                    // A link that answers for the creator waits for them: the page did not open.
                    if (this.kept.size === 0) throw error;
                });
                await this.settle();
                if (answer && answer.status() >= 400) this.notes.push(`Le site a répondu par une erreur ${answer.status()}.`);
                return { did: `Ouvre ${new URL(url).hostname}`, ...await this.observe() };
            }
            case 'read':
                return { did: 'Lit la page', ...await this.observe({ from: body.from }) };
            case 'look': {
                if (element) await this.element(element).scrollIntoViewIfNeeded({ timeout: GESTURE_MS });
                const picture = await this.page.screenshot({ type: 'jpeg', quality: 72, timeout: 10_000 });
                return { did: 'Regarde la page', url: this.page.url(), title: (await this.page.title().catch(() => '')).slice(0, 200), picture: picture.toString('base64') };
            }
            case 'click':
                await this.tick(this.element(element));
                await this.element(element).click({ timeout: GESTURE_MS });
                await this.settle();
                return { did: `Clique${named ? ' sur' : ''}${named}`, ...await this.observe({ gesture: true }) };
            case 'type':
                await this.write(element, String(text).slice(0, 5_000), body.submit === true);
                await this.settle();
                return { did: `Écrit${named ? ' dans' : ''}${named}`, ...await this.observe({ gesture: true }) };
            case 'choose':
                await this.tick(this.element(element));
                await this.element(element).selectOption(String(value), { timeout: GESTURE_MS });
                await this.settle();
                return { did: `Choisit « ${String(value).slice(0, 60)} »`, ...await this.observe({ gesture: true }) };
            case 'press':
                if (!KEYS.has(body.key)) throw refuse(`Touche inconnue. Celles d’ici : ${[...KEYS].join(', ')}.`);
                this.clicked = true;
                await this.page.keyboard.press(body.key);
                await this.settle();
                return { did: `Appuie sur ${body.key}`, ...await this.observe({ gesture: true }) };
            case 'scroll':
                await this.page.mouse.wheel(0, body.direction === 'up' ? -650 : 650);
                await this.settle();
                return { did: 'Fait défiler la page', ...await this.observe({ gesture: true }) };
            case 'back':
                this.leaving = true;
                await this.page.goBack({ waitUntil: 'domcontentloaded', timeout: 10_000 });
                await this.settle();
                return { did: 'Revient à la page d’avant', ...await this.observe() };
            case 'waiting':
                return { waiting: await this.waiting() };
            case 'send':
                try {
                    const sent = await this.send(body.ids);
                    await this.settle();
                    return { did: 'Envoie', sent, ...await this.observe({ gesture: true }) };
                } finally {
                    this.agreed = null;
                }
            default:
                throw refuse(`Action inconnue : ${action}`);
        }
    }

    /** What went wrong, in words the agent can act on. */
    static explain(error) {
        const said = String(error?.message ?? '');
        if (error?.status) return error;
        const [message, status] = [
            [/Download is starting|ERR_ABORTED/, 'Cette adresse donne un fichier, pas une page : lis-le avec web_fetch.', 422],
            [/ERR_CERT|SSL/, 'Le certificat de ce site n’est pas valable : la page n’a pas été ouverte.', 422],
            [/ERR_/, 'Le site n’a pas répondu.', 502],
            [/intercepts pointer events/, 'Un autre élément couvre celui-ci, souvent un bandeau ou une fenêtre : ferme-le d’abord, ou regarde la page (look).', 409],
            [/not an? .*select|did not find some options/i, 'Ce choix n’est pas dans la liste, ou l’élément n’est pas une liste : relis la page, ou clique.', 422],
            [/not an <input>|not editable|Element is not/i, 'On ne peut pas écrire dans cet élément : relis la page et prends le champ lui-même.', 422],
            [/Timeout|waiting for|aria-ref/i, 'L’élément n’est plus là, ou la page met trop de temps : relis-la.', 409],
        ].find(([pattern]) => pattern.test(said))?.slice(1) ?? ['Le navigateur n’a pas pu faire cette action. Relis la page et essaie autrement.', 500];
        return Object.assign(refuse(message, status), { cause: error });
    }
}
