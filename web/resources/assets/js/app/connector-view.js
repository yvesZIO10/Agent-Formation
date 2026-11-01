'use strict';

import api from './api.js';
import { __ } from '../base/translate.js';

/**
 * <x-connector-view data-view="{id}"> — a connector's own interface (an MCP
 * App, SEP-1865) drawn in the chat, and the host side of its conversation
 * with the chat.
 *
 * The interface is the connector server's HTML: untrusted. It runs the way
 * <x-sandbox> runs a model's document:
 *
 *   1. `sandbox="allow-scripts"`, never with `allow-same-origin`. The frame
 *      gets an opaque origin: no cookies, no localStorage of this site (where
 *      the session token lives), no reach into this page. The spec's "sandbox
 *      proxy on another origin" exists to give the interface a foreign origin;
 *      an opaque one is foreign to every origin, this site included.
 *   2. A Content Security Policy written into the document ahead of
 *      everything else, allowing only the origins the server declared (after
 *      the server filtered them) and never this site.
 *
 * Everything the interface can do goes through postMessage to this element,
 * which answers only messages from its own frame and only the methods below.
 * Calls that reach the server go through this site's API, where the member's
 * permissions apply.
 */

const PROTOCOL_VERSION = '2026-01-26';
const MIN_HEIGHT = 48;
const MAX_INLINE_HEIGHT = 640;
const MESSAGE_INTERVAL_MS = 3000;

/** The spec's standard theme variables, from this site's own tokens. */
const STYLE_VARIABLES = {
    '--color-background-primary': '--color-main',
    '--color-background-secondary': '--color-intermediate',
    '--color-text-primary': '--color-content',
    '--color-text-secondary': '--color-content-dimmed',
    '--color-text-tertiary': '--color-content-super-dimmed',
    '--color-text-danger': '--color-failure',
    '--color-text-success': '--color-success',
    '--color-text-info': '--color-info',
    '--color-border-primary': '--color-line',
    '--color-border-secondary': '--color-line-dimmed',
    '--color-border-tertiary': '--color-line-super-dimmed',
    '--font-sans': '--font-primary',
    '--font-mono': '--font-mono',
};

/**
 * The frame's policy, from the spec's template, with one change: no 'self'.
 * The document's URL is this site's, so 'self' would let the interface load
 * from and talk to this site.
 */
function contentSecurityPolicy(csp) {
    const list = (domains) => (domains || []).join(' ');
    const or = (domains, fallback) => (domains && domains.length ? list(domains) : fallback);

    return [
        "default-src 'none'",
        `script-src 'unsafe-inline' ${list(csp.resourceDomains)}`,
        `style-src 'unsafe-inline' ${list(csp.resourceDomains)}`,
        `img-src data: blob: ${list(csp.resourceDomains)}`,
        `font-src data: ${list(csp.resourceDomains)}`,
        `media-src data: blob: ${list(csp.resourceDomains)}`,
        `connect-src ${or(csp.connectDomains, "'none'")}`,
        `frame-src ${or(csp.frameDomains, "'none'")}`,
        "object-src 'none'",
        `base-uri ${or(csp.baseUriDomains, "'none'")}`,
        "form-action 'none'",
    ].map(d => d.trim()).join('; ');
}

/**
 * The document with the policy as its very first element. Placed straight
 * after the doctype -- not after <head>, as <x-sandbox> does -- so no markup
 * the server put before its <head> runs ahead of the policy. A <meta> before
 * <html> is still parsed into the head.
 */
function withPolicy(html, policy) {
    const meta = `<meta http-equiv="Content-Security-Policy" content="${policy.replace(/"/g, '&quot;')}">`;
    const doctype = html.match(/^﻿?\s*<!doctype[^>]*>/i);

    return doctype
        ? doctype[0] + meta + html.slice(doctype[0].length)
        : '<!doctype html>' + meta + html;
}

/** "show_generations" -> "Show generations", for a tool without a title. */
function humanize(name) {
    const text = name.replace(/[_-]+/g, ' ').trim();
    return text.charAt(0).toUpperCase() + text.slice(1);
}

function isPlainObject(value) {
    return value !== null && typeof value === 'object' && !Array.isArray(value);
}

class RpcError extends Error {
    constructor(code, message) {
        super(message);
        this.code = code;
    }
}

export class ConnectorViewElement extends HTMLElement {
    constructor() {
        super();
        this.data = null;
        this.frame = null;
        this.initialized = false;
        this.displayMode = 'inline';
        this.inlineHeight = null;
        this.lastMessageAt = 0;
        this.pending = new Map();
        this.nextId = 1;
        this.onMessage = this.onMessage.bind(this);
        this.onKeydown = this.onKeydown.bind(this);
    }

    connectedCallback() {
        if (this.observer || this.frame) {
            return;
        }

        // Drawn only once it scrolls near view: a long conversation should
        // not fetch every interface it has ever shown at once.
        this.observer = new IntersectionObserver((entries) => {
            if (entries.some(e => e.isIntersecting)) {
                this.observer.disconnect();
                this.observer = null;
                this.load();
            }
        }, { rootMargin: '400px' });

        this.observer.observe(this);
    }

    disconnectedCallback() {
        this.observer?.disconnect();
        this.observer = null;
        this.modeObserver?.disconnect();
        window.removeEventListener('message', this.onMessage);
        document.removeEventListener('keydown', this.onKeydown);

        if (this.initialized) {
            // Best effort: the frame is going away with this element.
            this.request('ui/resource-teardown', { reason: 'The message is no longer shown.' }).catch(() => { });
        }
    }

    async load() {
        const id = this.dataset.view;

        if (!id) {
            return;
        }

        this.renderStatus(__('Loading interface…'));

        try {
            const response = await api.get(`/connectors/views/${id}`, {}, { errorHandler: false });
            this.data = response.data;
        } catch (error) {
            // Not this member's -- a conversation shared with them -- or no
            // longer usable: nothing to draw, and nothing worth a message.
            if (error?.response?.status === 404) {
                this.innerHTML = '';
                this.hidden = true;
                return;
            }

            this.renderStatus(error?.message || __('The interface could not be loaded.'), true);
            return;
        }

        this.render();
    }

    renderStatus(text, failed = false) {
        this.innerHTML = '';

        const body = document.createElement('div');
        body.className = 'connector-view-body';

        const status = document.createElement('div');
        status.className = 'connector-view-status' + (failed ? ' is-failed' : '');

        const label = document.createElement('span');
        label.className = failed ? '' : 'shimmer';
        label.textContent = text;

        status.appendChild(label);
        body.appendChild(status);
        this.appendChild(body);
    }

    render() {
        const { connector, resource, tool } = this.data;

        this.innerHTML = '';

        const bar = document.createElement('div');
        bar.className = 'connector-view-bar';

        // The connector's icon, or its initial -- as on the connector pages.
        const icon = document.createElement('x-avatar');
        icon.className = 'avatar-sm connector-view-icon';
        icon.setAttribute('title', connector.name);

        if (connector.icon_url) {
            icon.setAttribute('src', connector.icon_url);
        }

        bar.appendChild(icon);

        // Names the sandbox boundary: what is below is the connector's, not
        // this site's (spec: "clearly indicate sandboxed UI boundaries").
        const name = document.createElement('h3');
        name.className = 'connector-view-title';
        name.textContent = connector.name;
        bar.appendChild(name);

        const toolName = tool?.title || humanize(tool?.name || '');

        if (toolName) {
            const label = document.createElement('span');
            label.className = 'connector-view-tool';
            label.textContent = toolName;
            bar.appendChild(label);
        }

        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'connector-view-toggle';
        toggle.addEventListener('click', () => {
            this.setDisplayMode(this.displayMode === 'fullscreen' ? 'inline' : 'fullscreen');
        });
        bar.appendChild(toggle);
        this.toggle = toggle;
        this.updateToggle();

        const body = document.createElement('div');
        body.className = 'connector-view-body';

        const frame = document.createElement('iframe');
        frame.className = 'connector-view-frame';
        frame.setAttribute('sandbox', 'allow-scripts');
        frame.setAttribute('referrerpolicy', 'no-referrer');
        frame.setAttribute('title', connector.name);

        // An interface that styles itself by prefers-color-scheme reads the
        // frame's color-scheme, not the device's: this keeps it on the mode
        // the member picked here.
        frame.style.colorScheme = this.theme();

        if (resource.permissions && resource.permissions.clipboardWrite) {
            frame.setAttribute('allow', 'clipboard-write');
        }

        frame.style.height = `${MIN_HEIGHT * 4}px`;

        // Listening before the document exists: the interface's first
        // message can come before any load event.
        window.addEventListener('message', this.onMessage);
        frame.srcdoc = withPolicy(resource.html, contentSecurityPolicy(resource.csp || {}));

        body.appendChild(frame);
        this.appendChild(bar);
        this.appendChild(body);
        this.frame = frame;

        this.modeObserver = new MutationObserver(() => {
            frame.style.colorScheme = this.theme();

            if (this.initialized) {
                this.notify('ui/notifications/host-context-changed', {
                    theme: this.theme(),
                    styles: this.styles(),
                });
            }
        });

        this.modeObserver.observe(document.documentElement, { attributes: true, attributeFilter: ['data-mode'] });
    }

    /** The bar's full screen button, for the mode the view is in. */
    updateToggle() {
        const full = this.displayMode === 'fullscreen';
        const label = full ? __('Exit full screen') : __('Full screen');

        this.toggle.title = label;
        this.toggle.setAttribute('aria-label', label);
        this.toggle.innerHTML = `<i class="ti ${full ? 'ti-x' : 'ti-arrows-maximize'}"></i>`;
    }

    theme() {
        return document.documentElement.dataset.mode === 'dark' ? 'dark' : 'light';
    }

    styles() {
        const computed = getComputedStyle(document.documentElement);
        const variables = {};

        for (const [spec, own] of Object.entries(STYLE_VARIABLES)) {
            const value = computed.getPropertyValue(own).trim();

            if (value) {
                variables[spec] = value;
            }
        }

        return { variables };
    }

    hostContext() {
        const { tool, id } = this.data;

        return {
            toolInfo: {
                id,
                tool: {
                    name: tool.name,
                    title: tool.title || undefined,
                    description: tool.description || undefined,
                    inputSchema: tool.input_schema,
                },
            },
            theme: this.theme(),
            styles: this.styles(),
            displayMode: this.displayMode,
            availableDisplayModes: ['inline', 'fullscreen'],
            containerDimensions: this.displayMode === 'inline'
                ? { width: this.frame.clientWidth, maxHeight: MAX_INLINE_HEIGHT }
                : { width: window.innerWidth, height: window.innerHeight },
            locale: document.documentElement.lang || navigator.language,
            timeZone: Intl.DateTimeFormat().resolvedOptions().timeZone,
            userAgent: 'avatawork',
            platform: 'web',
            deviceCapabilities: {
                touch: matchMedia('(pointer: coarse)').matches,
                hover: matchMedia('(hover: hover)').matches,
            },
        };
    }

    // --- Messaging ---------------------------------------------------------

    onMessage(event) {
        if (!this.frame || event.source !== this.frame.contentWindow) {
            return;
        }

        const message = event.data;

        if (!isPlainObject(message) || message.jsonrpc !== '2.0') {
            return;
        }

        // A response to one of our requests.
        if (!('method' in message)) {
            const pending = this.pending.get(message.id);

            if (pending) {
                this.pending.delete(message.id);
                'error' in message ? pending.reject(message.error) : pending.resolve(message.result);
            }

            return;
        }

        if (typeof message.method !== 'string') {
            return;
        }

        const params = isPlainObject(message.params) ? message.params : {};
        const isRequest = typeof message.id === 'string' || typeof message.id === 'number';

        if (!isRequest) {
            this.handleNotification(message.method, params);
            return;
        }

        Promise.resolve()
            .then(() => this.handleRequest(message.method, params))
            .then(
                (result) => this.post({ jsonrpc: '2.0', id: message.id, result: result ?? {} }),
                (error) => this.post({
                    jsonrpc: '2.0',
                    id: message.id,
                    error: {
                        code: error instanceof RpcError ? error.code : -32000,
                        message: error?.message || __('The request failed.'),
                    },
                })
            );
    }

    post(message) {
        // The frame's origin is opaque ("null"), so there is no origin to
        // target; the frame itself is the only recipient.
        this.frame?.contentWindow?.postMessage(message, '*');
    }

    notify(method, params) {
        this.post({ jsonrpc: '2.0', method, params });
    }

    request(method, params) {
        const id = `host-${this.nextId++}`;

        return new Promise((resolve, reject) => {
            this.pending.set(id, { resolve, reject });
            this.post({ jsonrpc: '2.0', id, method, params });
            setTimeout(() => {
                if (this.pending.delete(id)) {
                    reject(new Error('timeout'));
                }
            }, 3000);
        });
    }

    handleNotification(method, params) {
        switch (method) {
            case 'ui/notifications/initialized':
                if (this.initialized) {
                    return;
                }

                // Nothing is sent to the interface before this point.
                this.initialized = true;
                this.notify('ui/notifications/tool-input', { arguments: this.data.input || {} });
                this.notify('ui/notifications/tool-result', this.data.result || {});
                return;

            case 'ui/notifications/size-changed':
                if (this.displayMode === 'inline' && Number.isFinite(params.height)) {
                    const height = Math.min(MAX_INLINE_HEIGHT, Math.max(MIN_HEIGHT, Math.ceil(params.height)));
                    this.frame.style.height = `${height}px`;
                }
                return;

            case 'notifications/message':
                console.debug(`[${this.data.connector.name}]`, params.level || 'info', params.data);
                return;
        }
    }

    async handleRequest(method, params) {
        switch (method) {
            case 'ui/initialize':
                return {
                    protocolVersion: PROTOCOL_VERSION,
                    hostInfo: { name: 'avatawork', version: '1.0.0' },
                    hostCapabilities: {
                        openLinks: {},
                        serverTools: {},
                        serverResources: {},
                        logging: {},
                        sandbox: {
                            permissions: this.data.resource.permissions || {},
                            csp: this.data.resource.csp || {},
                        },
                    },
                    hostContext: this.hostContext(),
                };

            case 'ping':
                return {};

            case 'tools/call':
                return this.callTool(params);

            case 'resources/read':
                return this.readResource(params);

            case 'ui/open-link':
                return this.openLink(params);

            case 'ui/request-display-mode':
                return { mode: this.setDisplayMode(params.mode) };

            case 'ui/message':
                return this.sendMessage(params);

            case 'ui/update-model-context':
                return this.updateContext(params);
        }

        throw new RpcError(-32601, 'Method not found');
    }

    // --- Requests ----------------------------------------------------------

    async callTool(params, confirmed = false) {
        if (typeof params.name !== 'string') {
            throw new RpcError(-32602, 'A tool name is required.');
        }

        const body = {
            name: params.name,
            arguments: isPlainObject(params.arguments) ? params.arguments : {},
        };

        if (confirmed) {
            body.confirmed = true;
        }

        try {
            const response = await api.post(`/connectors/views/${this.data.id}/tools`, body, { errorHandler: false });
            return response.data;
        } catch (error) {
            if (error?.response?.status === 409 && !confirmed) {
                const title = error.response.data?.tool?.title || params.name;

                if (await this.confirmCall(title, body.arguments)) {
                    return this.callTool(params, true);
                }

                throw new RpcError(-32000, 'The user declined this call.');
            }

            throw new RpcError(-32000, error?.message || 'The call failed.');
        }
    }

    async readResource(params) {
        if (typeof params.uri !== 'string') {
            throw new RpcError(-32602, 'A resource address is required.');
        }

        try {
            const response = await api.post(`/connectors/views/${this.data.id}/resources`, { uri: params.uri }, { errorHandler: false });
            return response.data;
        } catch (error) {
            throw new RpcError(-32000, error?.message || 'The resource could not be read.');
        }
    }

    openLink(params) {
        let url;

        try {
            url = new URL(params.url);
        } catch (error) {
            throw new RpcError(-32602, 'Invalid URL');
        }

        if (url.protocol !== 'https:' && url.protocol !== 'http:') {
            throw new RpcError(-32000, 'Policy violation');
        }

        window.open(url.href, '_blank', 'noopener,noreferrer');
        return {};
    }

    setDisplayMode(mode) {
        if (mode !== 'inline' && mode !== 'fullscreen') {
            return this.displayMode;
        }

        if (mode !== this.displayMode) {
            // A class on this element, never moving the frame: an iframe
            // moved in the document reloads, losing the interface's state.
            this.displayMode = mode;
            this.classList.toggle('is-fullscreen', mode === 'fullscreen');
            this.updateToggle();

            // Back inline at the height the interface last asked for.
            if (mode === 'fullscreen') {
                this.inlineHeight = this.frame.style.height;
                this.frame.style.height = '';
            } else {
                this.frame.style.height = this.inlineHeight || `${MAX_INLINE_HEIGHT}px`;
            }

            if (mode === 'fullscreen') {
                document.addEventListener('keydown', this.onKeydown);
            } else {
                document.removeEventListener('keydown', this.onKeydown);
            }

            if (this.initialized) {
                this.notify('ui/notifications/host-context-changed', {
                    displayMode: mode,
                    containerDimensions: this.hostContext().containerDimensions,
                });
            }
        }

        return this.displayMode;
    }

    onKeydown(event) {
        if (event.key === 'Escape') {
            this.setDisplayMode('inline');
        }
    }

    sendMessage(params) {
        // One content block, or -- as interfaces actually send it -- a list
        // of them. Only the text is taken.
        const blocks = Array.isArray(params.content) ? params.content : [params.content];
        const text = blocks
            .filter(b => isPlainObject(b) && b.type === 'text' && typeof b.text === 'string')
            .map(b => b.text)
            .join('\n\n')
            .trim();

        if (params.role !== 'user' || !text) {
            throw new RpcError(-32602, 'Invalid message format');
        }

        if (Date.now() - this.lastMessageAt < MESSAGE_INTERVAL_MS) {
            throw new RpcError(-32000, 'Message sending denied');
        }

        this.lastMessageAt = Date.now();

        // Back inline, so the composer the message lands in is in view.
        this.setDisplayMode('inline');

        // chat.js puts it in the composer for the member to send -- or
        // refuses while a reply is being written.
        return new Promise((resolve, reject) => {
            window.dispatchEvent(new CustomEvent('connector-view:message', {
                detail: {
                    text,
                    resolve: () => resolve({}),
                    reject: (reason) => reject(new RpcError(-32000, reason || 'Message sending denied')),
                },
            }));
        });
    }

    async updateContext(params) {
        try {
            await api.put(`/connectors/views/${this.data.id}/context`, {
                content: Array.isArray(params.content) ? params.content : null,
                structuredContent: isPlainObject(params.structuredContent) ? params.structuredContent : null,
            }, { errorHandler: false });
        } catch (error) {
            throw new RpcError(-32000, error?.message || 'Context update denied');
        }

        return {};
    }

    /**
     * Ask the member before the interface runs a tool set to "needs
     * approval": drawn in this element, over the interface, with the exact
     * arguments -- the interface cannot draw over it or answer it.
     */
    confirmCall(title, args) {
        return new Promise((resolve) => {
            const overlay = document.createElement('div');
            overlay.className = 'connector-view-confirm';

            const box = document.createElement('div');
            box.className = 'connector-view-confirm-box';

            const heading = document.createElement('div');
            heading.className = 'font-medium';
            heading.textContent = __('Allow :connector to run :tool?')
                .replace(':connector', this.data.connector.name)
                .replace(':tool', title);

            const pre = document.createElement('pre');
            pre.textContent = JSON.stringify(args, null, 2);

            const actions = document.createElement('div');
            actions.className = 'connector-view-confirm-actions';

            const done = (answer) => {
                overlay.remove();
                resolve(answer);
            };

            const deny = document.createElement('button');
            deny.type = 'button';
            deny.className = 'button button-outline button-sm';
            deny.textContent = __('Deny');
            deny.addEventListener('click', () => done(false));

            const allow = document.createElement('button');
            allow.type = 'button';
            allow.className = 'button button-sm';
            allow.textContent = __('Allow');
            allow.addEventListener('click', () => done(true));

            actions.append(deny, allow);
            box.append(heading, pre, actions);
            overlay.appendChild(box);
            this.appendChild(overlay);
            allow.focus();
        });
    }
}
