`use strict`;

import { width } from './scrollbar.js';

// Import custom HTML elements
import helper from '../redirect.js';
import { Modal, ModalController } from './modal.js';
import { Toast } from './toast.js';
import { ModeSwitcher } from './mode-switcher.js';
import { Uuid } from './uuid.js';
import { CopyElement } from './copy-element.js';
import { TimeElement } from './time-element.js';
import { MoneyElement } from './money-element.js';
import { CreditElement } from './credit-element.js';
import { FormElement } from './form-element.js';
import { BlurHash } from './blurhash.js';
import { FilesizeElement } from './filesize-element.js';
import { AvatarElement } from './avatar-element.js';
import sc from './sidebar.js';
import { pins } from './pin.js';
import { HumanHash, humanhash } from './humanhash.js';
import { IpService } from '../ip.js';
import { getCsrfToken } from '../helpers.js';
import { initIntentPrefetch } from './navigation.js';
import shortcuts from './shortcuts.js';
import { bindShortcuts } from './shortcut-bindings.js';

// Remove credentials left by releases that exposed JWTs to JavaScript.
localStorage.removeItem('jwt');
const currentUrl = new URL(window.location.href);
if (currentUrl.searchParams.has('jwt')) {
    currentUrl.searchParams.delete('jwt');
    window.history.replaceState({}, '', currentUrl);
}

window.avataworkLogout = async (redirect = '/') => {
    const csrf = getCsrfToken();
    const response = await fetch(
        `/logout?redirect=${encodeURIComponent(redirect)}`,
        {
            method: 'POST',
            credentials: 'same-origin',
            redirect: 'follow',
            headers: csrf
                ? { 'X-CSRF-Token': decodeURIComponent(csrf) }
                : {},
        }
    );

    window.location.assign(response.redirected ? response.url : '/');
};

document.addEventListener('click', (event) => {
    const link = event.target.closest?.('a[href="logout"], a[href="/logout"]');
    if (!link) {
        return;
    }

    event.preventDefault();
    window.avataworkLogout(link.dataset.redirect || '/');
});

const lazyDefinitions = [
    {
        selector: 'x-connector-view',
        define: () => import('../app/connector-view.js').then(({ ConnectorViewElement }) => {
            defineCustomElement('x-connector-view', ConnectorViewElement);
        }),
    },
    {
        selector: 'x-preview',
        define: () => import('./preview-element.js').then(({ PreviewElement }) => {
            defineCustomElement('x-preview', PreviewElement);
        }),
    },
    {
        selector: 'x-dropzone',
        define: () => import('./dropzone-element.js').then(({ DropzoneElement }) => {
            defineCustomElement('x-dropzone', DropzoneElement);
        }),
    },
    {
        selector: 'x-datepicker',
        define: () => import('./datepicker-element.js').then(({ DatePickerElement }) => {
            defineCustomElement('x-datepicker', DatePickerElement);
        }),
    },
    {
        // Defines itself, and comes with the calendar for its time.
        selector: 'x-timepicker',
        define: () => import('./timepicker-element.js'),
    },
    {
        selector: 'x-wave',
        define: () => import('./wave.js').then(({ WaveElement }) => {
            defineCustomElement('x-wave', WaveElement);
        }),
    },
    {
        selector: 'x-chart',
        define: () => import('./chart.js').then(({ ChartElement }) => {
            defineCustomElement('x-chart', ChartElement);
        }),
    },
    {
        selector: 'x-markdown',
        define: () => import('./markdown-element.js').then(({ MarkdownElement }) => {
            defineCustomElement('x-markdown', MarkdownElement);
        }),
    },
    {
        selector: 'x-code, x-markdown',
        define: () => import('./code-element.js').then(({ CodeElement }) => {
            defineCustomElement('x-code', CodeElement);
        }),
    },
    {
        selector: 'canvas[is="x-orb"]',
        define: () => import('./orb-element.js').then(({ OrbElement }) => {
            defineCustomElement('x-orb', OrbElement, { extends: 'canvas' });
        }),
    },
    {
        selector: 'x-sandbox',
        define: () => import('./sandbox-element.js').then(({ SandboxElement }) => {
            defineCustomElement('x-sandbox', SandboxElement);
        }),
    },
    {
        selector: 'x-composer-input',
        define: () => import('./composer-input-element.js').then(({ ComposerInputElement }) => {
            defineCustomElement('x-composer-input', ComposerInputElement);
        }),
    },
    {
        selector: 'x-phone-input',
        define: () => import('./phone-input-element.js').then(({ PhoneInputElement }) => {
            defineCustomElement('x-phone-input', PhoneInputElement);
        }),
    },
    {
        selector: 'select:not([multiple]):not([data-select-native])',
        define: () => import('./select-enhancer.js').then(({ initEnhancedSelects }) => {
            initEnhancedSelects();
        }),
    },
];

const lazyDefinitionPromises = new Map();

function defineCustomElement(name, element, options) {
    if (!customElements.get(name)) {
        customElements.define(name, element, options);
    }
}

function rootHasSelector(root, selector) {
    return Boolean(
        root?.querySelector?.(selector)
        || (root instanceof Element && root.matches(selector))
    );
}

/**
 * Each template's content is searched once, and the search stops at the first
 * match (27/09): the walk used to revisit nested templates once per ancestor and
 * never stop, which cost the chat page seconds of main thread on every render.
 */
function rootHasSelectorDeep(root, selector) {
    if (rootHasSelector(root, selector)) {
        return true;
    }

    for (const template of root.querySelectorAll?.('template') ?? []) {
        if (rootHasSelectorDeep(template.content, selector)) {
            return true;
        }
    }

    return false;
}

/** Only what is still to load is looked for: a loaded component needs no search. */
function pendingLazyDefinitions() {
    return lazyDefinitions.filter((definition) => !lazyDefinitionPromises.has(definition));
}

function documentHasSelector(selector) {
    return rootHasSelectorDeep(document, selector);
}

function ensureLazyDefinition(definition) {
    if (!lazyDefinitionPromises.has(definition)) {
        lazyDefinitionPromises.set(definition, definition.define());
    }

    return lazyDefinitionPromises.get(definition);
}

function ensureLazyDefinitionsForRoot(root) {
    return Promise.all(
        pendingLazyDefinitions()
            .filter((definition) => rootHasSelectorDeep(root, definition.selector))
            .map(ensureLazyDefinition)
    );
}

function ensureInitialLazyDefinitions() {
    return Promise.all(
        pendingLazyDefinitions()
            .filter((definition) => documentHasSelector(definition.selector))
            .map(ensureLazyDefinition)
    );
}

function observeLazyDefinitions() {
    const target = document.querySelector('#content') || document.body;
    if (!target) {
        return;
    }

    const pending = new Set();
    let scheduled = false;
    const flush = () => {
        scheduled = false;
        const roots = [...pending];
        pending.clear();
        // Every component loaded: nothing left to watch for.
        if (pendingLazyDefinitions().length === 0) {
            observer.disconnect();
            return;
        }

        Promise.all(roots.map(ensureLazyDefinitionsForRoot)).catch((error) => {
            console.error('Unable to load lazy base component.', error);
        });
    };

    const observer = new MutationObserver((mutations) => {
        mutations.forEach((mutation) => {
            mutation.addedNodes.forEach((node) => {
                if (!(node instanceof Element)) {
                    return;
                }

                pending.add(node);
            });
        });

        if (pending.size > 0 && !scheduled) {
            scheduled = true;
            queueMicrotask(flush);
        }
    });

    observer.observe(target, { childList: true, subtree: true });
}

// Define lightweight custom elements synchronously.
defineCustomElement('mode-switcher', ModeSwitcher);
defineCustomElement('toast-message', Toast);
defineCustomElement('modal-element', Modal);
defineCustomElement('x-uuid', Uuid)
defineCustomElement('x-copy', CopyElement);
defineCustomElement('x-time', TimeElement);
defineCustomElement('x-money', MoneyElement);
defineCustomElement('x-credit', CreditElement);
defineCustomElement('x-form', FormElement);
defineCustomElement('x-blurhash', BlurHash, { extends: 'canvas' });
defineCustomElement('x-filesize', FilesizeElement);
defineCustomElement('x-avatar', AvatarElement);
defineCustomElement('x-humanhash', HumanHash);

window.avataworkBaseReady = ensureInitialLazyDefinitions().catch((error) => {
    console.error('Unable to load lazy base components.', error);
});
observeLazyDefinitions();

// Define shell singletons.
window.modal = new ModalController();
let previewControllerPromise = null;
const getPreviewController = () => {
    if (!previewControllerPromise) {
        previewControllerPromise = import('./preview-element.js').then(({ PreviewElement, PreviewController }) => {
            defineCustomElement('x-preview', PreviewElement);
            const element = document.createElement('x-preview');
            document.body.appendChild(element);
            return new PreviewController(element);
        });
    }

    return previewControllerPromise;
};
window.preview = {
    open: (input) => getPreviewController().then((controller) => controller.open(input)),
    close: () => getPreviewController().then((controller) => controller.close()),
    download: () => getPreviewController().then((controller) => controller.download()),
    copy: () => getPreviewController().then((controller) => controller.copy()),
    share: () => getPreviewController().then((controller) => controller.share()),
};
window.sidebar = sc;
initIntentPrefetch();
window.pins = pins
window.humanhash = humanhash;
window.ips = IpService;
window.shortcuts = shortcuts;

// After the singletons above: the chrome shortcuts reach for window.sidebar
// and window.modal.
bindShortcuts();

// Set scrollbar width
document.body.style.setProperty(`--scrollbar-width`, `0px`);

if (document.body.scrollHeight > document.body.clientHeight) {
    document.body.style.setProperty(`--scrollbar-width`, `${width}px`);
}

helper.checkRedirectPath();
