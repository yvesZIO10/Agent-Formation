import process from 'node:process';
import { setTimeout as sleep } from 'node:timers/promises';

let chromium;

try {
    ({ chromium } = await import('playwright'));
} catch (error) {
    console.error(
        'Playwright is required to run tests/e2e/promptkit-chat-smoke.mjs. Install it or run the script in an environment where the "playwright" package is available.'
    );
    process.exit(1);
}

const baseUrl = requiredEnv('AVATAWORK_BASE_URL').replace(/\/+$/, '');
const email = requiredEnv('AVATAWORK_SMOKE_EMAIL');
const password = requiredEnv('AVATAWORK_SMOKE_PASSWORD');
const preferredToolsModelLabel = optionalEnv('AVATAWORK_SMOKE_TOOLS_MODEL_LABEL');
const prefix = `Smoke PromptKit Chat ${Date.now()}`;
const preferredToolsModelKeys = [
    'openrouter/google/gemini-3.1-flash-lite-preview',
    'openrouter/google/gemini-2.0-flash-001',
];

const created = {
    templates: [],
    workflows: [],
};
const sessionCookies = new Map();

function requiredEnv(name) {
    const value = process.env[name]?.trim();
    if (!value) {
        console.error(`Missing required environment variable: ${name}`);
        process.exit(1);
    }

    return value;
}

function optionalEnv(name) {
    const value = process.env[name]?.trim();
    return value ? value : null;
}

function assert(condition, message) {
    if (!condition) {
        throw new Error(message);
    }
}

async function api(path, { method = 'GET', jwt = null, body = null } = {}) {
    const headers = {
        Accept: 'application/json',
    };

    if (sessionCookies.size > 0) {
        headers.Cookie = [...sessionCookies]
            .map(([name, value]) => `${name}=${value}`)
            .join('; ');
    }

    if (!['GET', 'HEAD', 'OPTIONS'].includes(method.toUpperCase())) {
        headers.Origin = baseUrl;
        if (sessionCookies.has('csrf')) {
            headers['X-CSRF-Token'] = decodeURIComponent(sessionCookies.get('csrf'));
        }
    }

    if (body !== null) {
        headers['Content-Type'] = 'application/json';
    }

    const response = await fetch(`${baseUrl}${path}`, {
        method,
        headers,
        body: body !== null ? JSON.stringify(body) : undefined,
        signal: AbortSignal.timeout(60000),
        redirect: 'manual',
    });

    for (const cookie of response.headers.getSetCookie?.() || []) {
        const [pair] = cookie.split(';', 1);
        const separator = pair.indexOf('=');
        if (separator < 1) {
            continue;
        }
        const name = pair.slice(0, separator);
        const value = pair.slice(separator + 1);
        if (/Max-Age=0/i.test(cookie)) {
            sessionCookies.delete(name);
        } else {
            sessionCookies.set(name, value);
        }
    }

    const text = await response.text();
    let data = null;

    if (text) {
        try {
            data = JSON.parse(text);
        } catch {
            data = null;
        }
    }

    return {
        status: response.status,
        text,
        data,
    };
}

async function authenticate() {
    const response = await api('/api/auth/basic', {
        method: 'POST',
        body: {
            email,
            password,
            locale: 'fr-FR',
        },
    });

    assert(
        response.status === 200
            && response.data?.authenticated === true
            && sessionCookies.has('user')
            && sessionCookies.has('csrf'),
        `Authentication failed (${response.status}).`
    );

    return 'cookie-session';
}

async function createTemplate(jwt, title, template) {
    const response = await api('/api/promptkit/templates', {
        method: 'POST',
        jwt,
        body: {
            title,
            description: 'Smoke PromptKit chat template',
            template,
            scope: 'user',
            color: '#111827',
            image: 'sparkles',
        },
    });

    assert(response.status === 201, `Template creation failed (${response.status}).`);
    const id = response.data?.id;
    assert(id, 'Template id missing after creation.');

    created.templates.push(id);

    return response.data;
}

async function createWorkflow(jwt, title, templateId) {
    const createdWorkflow = await api('/api/promptkit/workflows', {
        method: 'POST',
        jwt,
        body: {
            title,
            description: 'Smoke PromptKit chat workflow',
            scope: 'user',
        },
    });

    assert(createdWorkflow.status === 201, `Workflow creation failed (${createdWorkflow.status}).`);
    const workflowId = createdWorkflow.data?.id;
    assert(workflowId, 'Workflow id missing after creation.');

    created.workflows.push(workflowId);

    const updatedWorkflow = await api(`/api/promptkit/workflows/${workflowId}`, {
        method: 'POST',
        jwt,
        body: {
            title,
            description: 'Smoke PromptKit chat workflow',
            settings: {
                final_output_step_id: 'step-1',
                document_title_template: `${title} {{topic}}`,
            },
            steps: [
                {
                    ref: 'step-1',
                    name: 'Generate content',
                    preset: templateId,
                    position: 1,
                    input_mapping: {
                        topic: {
                            source: 'workflow_input',
                            key: 'topic',
                        },
                    },
                    output_config: {},
                },
            ],
        },
    });

    assert(updatedWorkflow.status === 200, `Workflow update failed (${updatedWorkflow.status}).`);

    return updatedWorkflow.data;
}

async function deleteBestEffort(jwt, type, id) {
    if (!id) {
        return;
    }

    const route = type === 'workflow'
        ? `/api/promptkit/workflows/${id}`
        : `/api/promptkit/templates/${id}`;

    try {
        await api(route, { method: 'DELETE', jwt });
    } catch (error) {
        console.warn(`Cleanup warning for ${type} ${id}:`, error instanceof Error ? error.message : String(error));
    }
}

async function safeWaitForLoad(page) {
    await page.waitForLoadState('domcontentloaded', { timeout: 30000 });
    await page.waitForTimeout(1200);
    await page.waitForLoadState('networkidle', { timeout: 5000 }).catch(() => {});
    await page.waitForTimeout(500);
}

async function installToastRecorder(page) {
    await page.waitForFunction(() => typeof window.toast?.error === 'function', null, {
        timeout: 30000,
    });

    await page.evaluate(() => {
        if (window.__promptkitSmokeToastRecorderInstalled) {
            return;
        }

        window.__promptkitSmokeToastRecorderInstalled = true;
        window.__promptkitSmokeToasts = [];

        const capture = (kind, value) => {
            const message = typeof value === 'string'
                ? value
                : value?.message ?? String(value ?? '');

            window.__promptkitSmokeToasts.push({
                kind,
                message,
                at: Date.now(),
            });

            if (window.__promptkitSmokeToasts.length > 50) {
                window.__promptkitSmokeToasts.splice(0, window.__promptkitSmokeToasts.length - 50);
            }
        };

        for (const method of ['error', 'success', 'show', 'defer']) {
            if (typeof window.toast?.[method] !== 'function') {
                continue;
            }

            const original = window.toast[method].bind(window.toast);
            window.toast[method] = (...args) => {
                capture(method, args[0]);
                return original(...args);
            };
        }
    });
}

async function clearToasts(page) {
    await page.evaluate(() => {
        window.__promptkitSmokeToasts = [];
    });
}

async function waitForToast(page, matcher, timeout = 10000) {
    const deadline = Date.now() + timeout;

    while (Date.now() < deadline) {
        const toasts = await page.evaluate(() => window.__promptkitSmokeToasts ?? []);
        const match = toasts.find(entry => matcher.test(entry.message));

        if (match) {
            return match.message;
        }

        await sleep(250);
    }

    throw new Error(`Expected toast not found within ${timeout}ms.`);
}

async function openChat(page) {
    await page.goto(`${baseUrl}/app/chat`, {
        waitUntil: 'commit',
        timeout: 60000,
    });

    await safeWaitForLoad(page);
    await page.locator('[data-testid="chat-compose-input"]').waitFor({
        state: 'visible',
        timeout: 30000,
    });
}

async function chooseModel(page, { label = null, requiresTools }) {
    await page.locator('[data-testid="chat-model-picker-open"]').click();
    await page.locator('[data-testid="chat-model-more"]').click();
    await page.locator('[data-testid="chat-model-picker-all"]').click();
    await page.locator('[data-testid="chat-model-picker-modal"]').waitFor({
        state: 'visible',
        timeout: 30000,
    });

    const search = page.locator('[data-testid="chat-model-picker-search"]');
    await search.fill(label ?? '');

    let option;

    if (label) {
        option = page.locator(
            `[data-testid="chat-model-option"][data-model-key="${label}"]`
        ).first();

        if (await option.count() === 0) {
            option = page.locator('[data-testid="chat-model-option"]', {
                hasText: label,
            }).first();
        }

        await option.waitFor({ state: 'visible', timeout: 30000 });
        const hasTools = await option.getAttribute('data-model-tools');
        const granted = await option.getAttribute('data-model-granted');

        assert(granted === 'true', `Model "${label}" is not granted in this workspace.`);
        assert(
            hasTools === (requiresTools ? 'true' : 'false'),
            `Model "${label}" does not match requiresTools=${requiresTools}.`
        );
    } else {
        option = null;

        if (requiresTools) {
            for (const key of preferredToolsModelKeys) {
                const candidate = page.locator(
                    `[data-testid="chat-model-option"][data-model-key="${key}"][data-model-granted="true"][data-model-tools="true"]`
                ).first();

                if (await candidate.count() > 0) {
                    option = candidate;
                    break;
                }
            }
        }

        if (!option) {
            option = page.locator(
                `[data-testid="chat-model-option"][data-model-granted="true"][data-model-tools="${requiresTools ? 'true' : 'false'}"]`
            ).first();
        }

        const count = await option.count();
        assert(
            count > 0,
            requiresTools
                ? 'No granted chat model with tool support is available for the smoke test.'
                : 'No granted chat model without tool support is available for the smoke test.'
        );
    }

    const name = await option.getAttribute('data-model-name');
    await option.click();

    if (name) {
        await page.waitForFunction(expected => {
            const button = document.querySelector('[data-testid="chat-model-picker-open"]');
            return button && button.textContent?.includes(expected);
        }, name, { timeout: 30000 });
    }

    const modelModal = page.locator('[data-testid="chat-model-picker-modal"]');
    if (await modelModal.isVisible().catch(() => false)) {
        await page.locator('[data-testid="chat-model-picker-close"]').click();
        await modelModal.waitFor({
            state: 'hidden',
            timeout: 30000,
        });
    }

    return name;
}

async function selectPromptKitResource(page, { type, title }) {
    await page.locator('[data-testid="promptkit-picker-open"]').click();
    await page.locator('[data-testid="promptkit-picker-modal"]').waitFor({
        state: 'visible',
        timeout: 30000,
    });

    if (type === 'workflow') {
        await page.locator('[data-testid="promptkit-picker-tab-workflows"]').click();
    } else {
        await page.locator('[data-testid="promptkit-picker-tab-templates"]').click();
    }

    const search = page.locator('[data-testid="promptkit-picker-search"]');
    await search.fill(title);

    const option = page.locator(
        `[data-testid="promptkit-resource-option"][data-resource-type="${type}"]`,
        { hasText: title }
    ).first();

    await option.waitFor({ state: 'visible', timeout: 30000 });
    await option.click();

    await page.locator('[data-testid="promptkit-picker-modal"]').waitFor({
        state: 'hidden',
        timeout: 30000,
    });

    const badge = page.locator('[data-testid="promptkit-selected-resource"]');
    await badge.waitFor({ state: 'visible', timeout: 30000 });
    await page.waitForFunction(expected => {
        const badge = document.querySelector('[data-testid="promptkit-selected-resource"]');
        return badge && badge.textContent?.includes(expected);
    }, title, { timeout: 30000 });
}

async function fillAndSubmit(page, prompt) {
    await page.locator('[data-testid="chat-compose-input"]').fill(prompt);
    await page.locator('[data-testid="chat-compose-submit"]').click();
}

async function waitForAssistantCount(page, minimumCount, timeout = 45000) {
    await page.waitForFunction(count => {
        return document.querySelectorAll('[data-testid="chat-message"][data-role="assistant"]').length >= count;
    }, minimumCount, { timeout });
}

async function getLastAssistantText(page) {
    return page.locator('[data-testid="chat-message"][data-role="assistant"]').last().innerText();
}

async function waitForAssistantText(page, previousCount, timeout = 45000) {
    await waitForAssistantCount(page, previousCount + 1, timeout);

    const deadline = Date.now() + timeout;
    while (Date.now() < deadline) {
        const text = (await getLastAssistantText(page))
            .replace(/\s+/g, ' ')
            .trim();

        if (text.length >= 12) {
            return text;
        }

        await sleep(400);
    }

    throw new Error('Assistant response did not become readable in time.');
}

async function waitForPromptKitProcessing(page, type, timeout = 45000) {
    const selector = type === 'workflow'
        ? '[data-testid="promptkit-tool-processing-workflow"]'
        : '[data-testid="promptkit-tool-processing-template"]';

    await page.locator(selector).last().waitFor({
        state: 'visible',
        timeout,
    });

    await page.waitForFunction(sel => !document.querySelector(sel), selector, {
        timeout,
    });
}

async function assertSelectionCleared(page, timeout = 30000) {
    await page.locator('[data-testid="promptkit-selected-resource"]').waitFor({
        state: 'hidden',
        timeout,
    });
}

async function assertSelectionStillVisible(page, title) {
    const badge = page.locator('[data-testid="promptkit-selected-resource"]');
    await badge.waitFor({ state: 'visible', timeout: 10000 });
    const text = await badge.innerText();
    assert(text.includes(title), `Expected selected PromptKit badge to still mention "${title}".`);
}

async function assertSelectedResourceLabel(page, type) {
    const text = await page.locator('[data-testid="promptkit-selected-resource"]').innerText();

    if (type === 'workflow') {
        assert(
            /workflow s[eé]lectionn[eé]/i.test(text),
            'Expected the selected PromptKit workflow label to be visible in French.'
        );
        return;
    }

    assert(
        /mod[eè]le s[eé]lectionn[eé]/i.test(text),
        'Expected the selected PromptKit template label to be visible in French.'
    );
}

async function assertPromptMentionedLibrary(text, context) {
    assert(
        /biblioth|library/i.test(text),
        `${context}: assistant response did not mention the PromptKit library.`
    );
}

async function main() {
    const jwt = await authenticate();

    const template = await createTemplate(
        jwt,
        `${prefix} Template`,
        [
            'Redige un paragraphe clair et professionnel sur {{topic}}.',
            'Reponse finale uniquement.',
        ].join('\n')
    );

    const workflow = await createWorkflow(
        jwt,
        `${prefix} Workflow`,
        template.id
    );

    const deletedTemplate = await createTemplate(
        jwt,
        `${prefix} Deleted`,
        [
            'Redige un court texte sur {{topic}}.',
            'Reponse finale uniquement.',
        ].join('\n')
    );

    const browser = await chromium.launch({
        headless: true,
    });

    const context = await browser.newContext({
        viewport: { width: 1600, height: 1200 },
        locale: 'fr-FR',
    });

    await context.addCookies([
        ...[...sessionCookies].map(([name, value]) => ({
            name,
            value: decodeURIComponent(value),
            url: baseUrl,
        })),
    ]);

    const page = await context.newPage();

    try {
        await openChat(page);
        await installToastRecorder(page);
        await clearToasts(page);

        const toolsModelName = await chooseModel(page, {
            label: preferredToolsModelLabel,
            requiresTools: true,
        });
        console.log(`Using tools-capable chat model: ${toolsModelName ?? preferredToolsModelLabel ?? 'auto-detected'}`);

        const assistantBeforePlain = await page.locator('[data-testid="chat-message"][data-role="assistant"]').count();
        await fillAndSubmit(page, 'Dis bonjour en une phrase.');
        const plainAssistant = await waitForAssistantText(page, assistantBeforePlain);
        assert(plainAssistant.length >= 12, 'Plain chat flow did not return a readable assistant response.');
        assert(
            await page.locator('[data-testid="promptkit-tool-processing-template"]').count() === 0
            && await page.locator('[data-testid="promptkit-tool-processing-workflow"]').count() === 0,
            'Plain chat flow should not show PromptKit processing states.'
        );
        console.log('Plain chat flow OK');

        const assistantBeforeTemplate = await page.locator('[data-testid="chat-message"][data-role="assistant"]').count();
        await selectPromptKitResource(page, {
            type: 'template',
            title: template.title,
        });
        await assertSelectedResourceLabel(page, 'template');
        await fillAndSubmit(page, 'Redige quelque chose sur la gestion de tresorerie des PME africaines.');
        await waitForPromptKitProcessing(page, 'template');
        const templateAssistant = await waitForAssistantText(page, assistantBeforeTemplate);
        await assertPromptMentionedLibrary(templateAssistant, 'template flow');
        await assertSelectionCleared(page);
        console.log('Template flow OK');

        const assistantBeforeWorkflow = await page.locator('[data-testid="chat-message"][data-role="assistant"]').count();
        await selectPromptKitResource(page, {
            type: 'workflow',
            title: workflow.title,
        });
        await assertSelectedResourceLabel(page, 'workflow');
        await fillAndSubmit(page, 'Prepare un texte sur l adoption de l IA dans les PME en Afrique de l Ouest.');
        await waitForPromptKitProcessing(page, 'workflow');
        const workflowAssistant = await waitForAssistantText(page, assistantBeforeWorkflow);
        await assertPromptMentionedLibrary(workflowAssistant, 'workflow flow');
        await assertSelectionCleared(page);
        console.log('Workflow flow OK');

        const assistantBeforeMissing = await page.locator('[data-testid="chat-message"][data-role="assistant"]').count();
        await selectPromptKitResource(page, {
            type: 'template',
            title: template.title,
        });
        await assertSelectedResourceLabel(page, 'template');
        await fillAndSubmit(page, 'Utilise le modele selectionne.');
        const followUpAssistant = await waitForAssistantText(page, assistantBeforeMissing);
        assert(/\?/.test(followUpAssistant), 'Missing-input flow did not produce a follow-up question.');
        await assertSelectionStillVisible(page, template.title);
        await page.waitForTimeout(1500);
        assert(
            await page.locator('[data-testid="promptkit-tool-processing-template"]').count() === 0,
            'Template tool should not run before the missing input is provided.'
        );
        const assistantBeforeFollowUp = await page.locator('[data-testid="chat-message"][data-role="assistant"]').count();
        await fillAndSubmit(page, 'Le sujet est l optimisation de la relation client avec l IA.');
        await waitForPromptKitProcessing(page, 'template');
        const followUpResolvedAssistant = await waitForAssistantText(page, assistantBeforeFollowUp);
        await assertPromptMentionedLibrary(followUpResolvedAssistant, 'follow-up flow');
        await assertSelectionCleared(page);
        console.log('Missing-input follow-up flow OK');

        const nonToolsModelName = await chooseModel(page, {
            requiresTools: false,
        });
        console.log(`Using non-tools chat model for guard test: ${nonToolsModelName}`);
        await clearToasts(page);
        const userCountBeforeGuard = await page.locator('[data-testid="chat-message"][data-role="user"]').count();
        await selectPromptKitResource(page, {
            type: 'template',
            title: template.title,
        });
        await fillAndSubmit(page, 'Ce message ne doit pas partir tant que le modèle ne supporte pas les tools.');
        await waitForToast(
            page,
            /compatible avec les outils|supports tools/i,
            10000
        );
        await page.waitForTimeout(1000);
        const userCountAfterGuard = await page.locator('[data-testid="chat-message"][data-role="user"]').count();
        assert(userCountAfterGuard === userCountBeforeGuard, 'Front guard failed: a user message was still sent with a non-tools model.');
        await assertSelectionStillVisible(page, template.title);
        await chooseModel(page, {
            label: preferredToolsModelLabel ?? toolsModelName,
            requiresTools: true,
        });
        console.log('Non-tools guard OK');

        await clearToasts(page);
        await selectPromptKitResource(page, {
            type: 'template',
            title: deletedTemplate.title,
        });
        await deleteBestEffort(jwt, 'template', deletedTemplate.id);
        created.templates = created.templates.filter(id => id !== deletedTemplate.id);
        await fillAndSubmit(page, 'Essaie malgré tout de lancer cette ressource supprimée.');
        await waitForToast(
            page,
            /plus disponible|not accessible|no longer available|n'est pas accessible/i,
            15000
        );
        await page.waitForTimeout(1000);
        assert(
            await page.locator('[data-testid="promptkit-tool-processing-template"]').count() === 0,
            'Deleted-resource flow should not reach the PromptKit template tool-processing state.'
        );
        console.log('Deleted resource guard OK');

        console.log('PromptKit chat smoke test passed.');
    } finally {
        await browser.close().catch(() => {});

        for (const workflowId of [...created.workflows].reverse()) {
            await deleteBestEffort(jwt, 'workflow', workflowId);
        }

        for (const templateId of [...created.templates].reverse()) {
            await deleteBestEffort(jwt, 'template', templateId);
        }
    }
}

await main();
