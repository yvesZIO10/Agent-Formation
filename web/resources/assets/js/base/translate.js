`use strict`;

/*
 * Chargement paresseux du dictionnaire.
 *
 * Le dictionnaire V5 (`app:locale:build`, balise <script> dans base.twig) n'est
 * produit que si le catalogue .po porte des références .js, ce qui suppose
 * `app:locale:extract` — commande qui perd des traductions. En
 * attendant, les chaînes JS viennent des JSON de `npm run assets:locales`
 * (resources/assets/locales/generated), chargés à la demande et fusionnés dans
 * `window.locale.messages`. Le moteur V5 ci-dessous lit les deux formes.
 */
const catalogUrls = import.meta.glob('../../locales/generated/*.json', {
    eager: true,
    import: 'default',
    query: '?url',
});

let activeLocale = null;
const loadedScopes = new Set();
const inflightScopes = new Map();

export function isLocaleScopeLoaded(locale = globalThis.document?.documentElement.lang || 'en-US', scope = 'app') {
    if (activeLocale !== locale || !window.locale?.messages) {
        return false;
    }
    return loadedScopes.has('app') || loadedScopes.has(scope);
}

export async function loadLocaleCatalog(locale = globalThis.document?.documentElement.lang || 'en-US', scope = 'app') {
    if (activeLocale !== locale) {
        loadedScopes.clear();
        inflightScopes.clear();
    }

    if (isLocaleScopeLoaded(locale, scope)) {
        return window.locale.messages;
    }

    const inflightKey = `${locale}:${scope}`;
    if (inflightScopes.has(inflightKey)) {
        return inflightScopes.get(inflightKey);
    }

    const wantedSuffix = scope === 'public' ? `/${locale}.public.json` : `/${locale}.json`;
    const entry = Object.entries(catalogUrls).find(([path]) => path.endsWith(wantedSuffix))
        || Object.entries(catalogUrls).find(([path]) => path.endsWith(`/${locale}.json`));

    if (!entry) {
        window.locale = { ...(window.locale || {}), code: locale, messages: window.locale?.messages || {} };
        activeLocale = locale;
        loadedScopes.add(scope);
        return window.locale.messages;
    }

    const promise = fetch(entry[1], { credentials: 'same-origin', cache: 'force-cache' })
        .then((response) => (response.ok ? response.json() : {}))
        .catch(() => ({}))
        .then((messages) => {
            window.locale = {
                ...(window.locale || {}),
                code: locale,
                messages: { ...(window.locale?.messages || {}), ...messages },
            };
            activeLocale = locale;
            loadedScopes.add(scope);
            if (scope === 'app') {
                loadedScopes.add('public');
            }
            return window.locale.messages;
        })
        .finally(() => {
            inflightScopes.delete(inflightKey);
        });

    inflightScopes.set(inflightKey, promise);
    return promise;
}

/**
 * The gettext runtime for the browser.
 *
 * Mirrors the Twig and PHP side: the same nine functions, the same argument
 * shapes, and the same formatting rules as `Gettext\Formatter` — an object
 * argument replaces `:name` style placeholders, an array (or loose arguments)
 * fills `%s` style ones.
 *
 * The dictionary is `window.locale`, written by the file `app:locale:build`
 * generates. When it is missing — English, or a catalog that was never built
 * — every lookup falls through to the source string, which is already
 * English.
 */

/** gettext's own separator between a context and its message. */
const GLUE = '\u0004';

const DEFAULT_DOMAIN = 'messages';

function catalog() {
    // `globalThis` keeps the helper usable from modules that are also loaded
    // outside a browser document, such as unit tests.
    return globalThis.locale || {};
}

function lookup(domain, context, original, allowFlat = true) {
    let domains = catalog().domains;
    let messages = domains ? domains[domain || DEFAULT_DOMAIN] : null;
    let forms = messages
        ? messages[context == null ? original : context + GLUE + original]
        : null;

    if (Array.isArray(forms) && forms.length) {
        return forms;
    }

    // The flat dictionary, core domain only. A string is a singular
    // message without context; plural and context entries (keyed like the
    // domains above) carry their forms as an array.
    let flat = catalog().messages;

    if (flat && (domain || DEFAULT_DOMAIN) === DEFAULT_DOMAIN) {
        let text = flat[context == null ? original : context + GLUE + original];

        if (Array.isArray(text) && text.length) {
            return text;
        }

        if (allowFlat && context == null && typeof text === 'string' && text !== '') {
            return [text];
        }
    }

    return null;
}

/**
 * Evaluate the locale's Plural-Forms expression.
 *
 * The expression is a small C-like grammar and is parsed rather than handed
 * to `new Function`, so a page with a strict script policy still works.
 */
function pluralIndex(count) {
    let rule = catalog().plural;

    if (!rule || !rule.expr) {
        return count === 1 ? 0 : 1;
    }

    let value = evaluate(rule.expr, count);
    let index = value === true ? 1 : value === false ? 0 : Number(value) || 0;

    return index >= 0 && index < (rule.n || 2) ? index : 0;
}

function evaluate(expression, n) {
    let tokens = expression.match(/\d+|n|&&|\|\||[<>=!]=|[<>%?:()]/g);

    if (!tokens) {
        return 0;
    }

    let position = 0;
    let peek = () => tokens[position];
    let next = () => tokens[position++];

    // One function per precedence level, lowest first.
    function ternary() {
        let condition = or();

        if (peek() !== '?') {
            return condition;
        }

        next();
        let truthy = ternary();
        next(); // ':'
        let falsy = ternary();

        return condition ? truthy : falsy;
    }

    function or() {
        let left = and();

        while (peek() === '||') {
            next();
            let right = and();
            left = Boolean(left) || Boolean(right);
        }

        return left;
    }

    function and() {
        let left = equality();

        while (peek() === '&&') {
            next();
            let right = equality();
            left = Boolean(left) && Boolean(right);
        }

        return left;
    }

    function equality() {
        let left = comparison();

        while (peek() === '==' || peek() === '!=') {
            let operator = next();
            let right = comparison();
            left = operator === '==' ? left === right : left !== right;
        }

        return left;
    }

    function comparison() {
        let left = modulo();

        while (['<', '>', '<=', '>='].indexOf(peek()) !== -1) {
            let operator = next();
            let right = modulo();

            left = operator === '<' ? left < right
                : operator === '>' ? left > right
                    : operator === '<=' ? left <= right
                        : left >= right;
        }

        return left;
    }

    function modulo() {
        let left = primary();

        while (peek() === '%') {
            next();
            left = Number(left) % Number(primary());
        }

        return left;
    }

    function primary() {
        let token = next();

        if (token === '(') {
            let value = ternary();
            next(); // ')'

            return value;
        }

        return token === 'n' ? n : Number(token);
    }

    // A malformed expression must not take the page down with it.
    try {
        return ternary();
    } catch (e) {
        return n === 1 ? 0 : 1;
    }
}

/**
 * Interpolate, the way `Gettext\Formatter` does on the server.
 *
 * An object replaces named placeholders; anything else is treated as
 * positional sprintf arguments.
 */
function format(text, args) {
    if (!args.length) {
        return text;
    }

    let first = args[0];

    if (first && typeof first === 'object' && !Array.isArray(first)) {
        return replace(text, first);
    }

    return sprintf(text, Array.isArray(first) ? first : args);
}

function replace(text, replacements) {
    // Longest key first, so `:count` never eats the front of `:count_total`.
    let keys = Object.keys(replacements).sort((a, b) => b.length - a.length);

    for (let key of keys) {
        text = text.split(key.startsWith(':') ? key : `:${key}`).join(String(replacements[key]));
    }

    return text;
}

function sprintf(text, args) {
    let position = 0;

    return text.replace(
        /%(?:(\d+)\$)?([bcdeEfFgGosuxX%])/g,
        (match, index, type) => {
            if (type === '%') {
                return '%';
            }

            let value = index ? args[index - 1] : args[position++];

            if (value === undefined) {
                return match;
            }

            switch (type) {
                case 'd':
                case 'u':
                    return String(parseInt(value, 10));
                case 'f':
                case 'F':
                    return String(parseFloat(value));
                case 'x':
                    return Number(value).toString(16);
                case 'X':
                    return Number(value).toString(16).toUpperCase();
                case 'o':
                    return Number(value).toString(8);
                case 'b':
                    return Number(value).toString(2);
                default:
                    return String(value);
            }
        }
    );
}

function translate(domain, context, original, ...args) {
    let forms = lookup(domain, context, original);

    return format(forms ? forms[0] : original, args);
}

function translatePlural(domain, context, original, plural, count, ...args) {
    let forms = lookup(domain, context, original, false);
    let text;

    if (forms) {
        text = forms[pluralIndex(count)] || forms[0];
    } else {
        text = count === 1 ? original : plural;
    }

    return format(text, args);
}

/** Translate a string. */
export function __(original, ...args) {
    return translate(null, null, original, ...args);
}

/** Mark a string for extraction without translating it here. */
export function noop__(original) {
    return original;
}

/** Translate a string, choosing the form that fits `count`. */
export function n__(original, plural, count, ...args) {
    return translatePlural(null, null, original, plural, count, ...args);
}

/** Translate a string used in a particular place — button, heading, label. */
export function p__(context, original, ...args) {
    return translate(null, context, original, ...args);
}

/** Translate a string belonging to a plugin or theme catalog. */
export function d__(domain, original, ...args) {
    return translate(domain, null, original, ...args);
}

export function dp__(domain, context, original, ...args) {
    return translate(domain, context, original, ...args);
}

export function dn__(domain, original, plural, count, ...args) {
    return translatePlural(domain, null, original, plural, count, ...args);
}

export function np__(context, original, plural, count, ...args) {
    return translatePlural(null, context, original, plural, count, ...args);
}

export function dnp__(domain, context, original, plural, count, ...args) {
    return translatePlural(domain, context, original, plural, count, ...args);
}

/** The locale being rendered, e.g. "de-DE". */
export function localeCode() {
    return catalog().code || globalThis.document?.documentElement.lang || 'en-US';
}

/** "ltr" or "rtl". */
export function localeDir() {
    return catalog().dir || globalThis.document?.documentElement.dir || 'ltr';
}
