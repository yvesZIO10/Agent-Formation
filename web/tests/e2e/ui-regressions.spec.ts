import { expect, test, type Page } from '@playwright/test';

const baseUrl = process.env.AVATAWORK_E2E_BASE_URL ?? 'http://avatawork.localhost';
const authJwt = process.env.AVATAWORK_E2E_JWT;
const authCookieName = process.env.AVATAWORK_E2E_COOKIE_NAME ?? 'user';
const editorDocumentId = process.env.AVATAWORK_E2E_EDITOR_DOCUMENT_ID;

test.beforeEach(async ({ context }) => {
  if (!authJwt) {
    return;
  }

  await context.addCookies([{
    name: authCookieName,
    value: authJwt,
    url: baseUrl,
    httpOnly: true,
    sameSite: 'Lax',
  }]);
});

async function gotoAppOrSkip(page: Page, path: string) {
  try {
    const response = await page.goto(new URL(path, baseUrl).href, { waitUntil: 'domcontentloaded' });
    if (!response || response.status() >= 500 || page.url().includes('/login')) {
      test.skip(true, `Authenticated application unavailable for ${path}.`);
    }
  } catch {
    test.skip(true, `Application unavailable at ${baseUrl}.`);
  }
}

/** V5's appearance control, on the General settings page. */
async function expectThemePicker(page: Page) {
  const light = page.getByTestId('theme-light');
  const dark = page.getByTestId('theme-dark');
  const mode = () => page.evaluate(() => document.documentElement.dataset.mode);

  await light.click();
  await expect.poll(mode).toBe('light');
  await expect(light).toHaveClass(/\bbg-main\b/);
  await expect(dark).not.toHaveClass(/\bbg-main\b/);

  await dark.click();
  await expect.poll(mode).toBe('dark');
  await expect(dark).toHaveClass(/\bbg-main\b/);
  await expect(light).not.toHaveClass(/\bbg-main\b/);

  const hiddenDisplay = await page.evaluate(() => {
    const icon = document.createElement('i');
    icon.className = 'ti ti-moon hidden';
    document.body.append(icon);
    const display = getComputedStyle(icon).display;
    icon.remove();
    return display;
  });
  expect(hiddenDisplay).toBe('none');
}

test.describe('UI regression hotfix', () => {
  test('workspace modal renders every shell workspace exactly once', async ({ page }) => {
    await gotoAppOrSkip(page, '/app');

    const shell = await page.evaluate(() => {
      const state = (window as any).state?.shell || {};
      return {
        currentId: String(state.workspace?.id || ''),
        currentName: String(state.workspace?.name || ''),
        workspaces: Array.isArray(state.workspaces?.data) ? state.workspaces.data : [],
      };
    });
    test.skip(shell.workspaces.length < 2, 'A multi-workspace authenticated fixture is required.');

    await page.evaluate(() => (window as any).modal.open('workspace-switch'));
    const modal = page.locator('modal-element[name="workspace-switch"]');
    await expect(modal).toHaveClass(/\bopen\b/);

    const rendered = await modal.locator('button').evaluateAll((buttons) => buttons
      .map((button) => {
        const action = button.getAttribute('@click') || '';
        const match = action.match(/^switchWorkspace\(`([^`]+)`\)$/);
        return match ? match[1] : null;
      })
      .filter((id): id is string => id !== null));
    const expected = shell.workspaces
      .map((workspace: { id: string }) => String(workspace.id))
      .filter((id: string) => id !== shell.currentId);

    expect(shell.workspaces.filter((workspace: { id: string }) => String(workspace.id) === shell.currentId)).toHaveLength(1);
    expect(rendered).toEqual(expected);
    expect(rendered).toHaveLength(shell.workspaces.length - 1);
    expect(new Set(rendered).size).toBe(rendered.length);
    await expect(modal.locator('.badge-success')).toHaveCount(1);
    await expect(modal.locator('.badge-success').locator('..')).toContainText(shell.currentName);
  });

  test('desktop theme picker marks only the active mode', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 800 });
    await gotoAppOrSkip(page, '/app/settings/general');
    await expectThemePicker(page);
  });

  test('mobile theme picker marks only the active mode', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await gotoAppOrSkip(page, '/app/settings/general');
    await expectThemePicker(page);
  });

  test('Editor starts one conversation request without blocking the document', async ({ page }) => {
    test.skip(!editorDocumentId, 'AVATAWORK_E2E_EDITOR_DOCUMENT_ID is required.');

    let requestCount = 0;
    let releaseConversation = () => {};
    const conversationGate = new Promise<void>((resolve) => {
      releaseConversation = resolve;
    });

    page.on('request', (request) => {
      const url = new URL(request.url());
      if (request.method() === 'POST' && url.pathname === `/api/editor/documents/${editorDocumentId}/conversation`) {
        requestCount += 1;
      }
    });
    await page.route(`**/api/editor/documents/${editorDocumentId}/conversation`, async (route) => {
      await conversationGate;
      await route.continue();
    });

    await gotoAppOrSkip(page, `/app/editor/${editorDocumentId}`);
    await expect.poll(() => requestCount).toBe(1);
    await expect(page.locator('.avata-editor-surface [contenteditable="true"]').first()).toBeVisible();

    await page.evaluate(() => {
      const state = (window as any).Alpine.$data(document.body);
      void state.openAiPopover('custom', { source: 'e2e' });
    });
    await page.waitForTimeout(100);
    expect(requestCount).toBe(1);

    releaseConversation();
    await expect(page.locator('#editor-chat-content')).toBeVisible({ timeout: 15_000 });
    expect(requestCount).toBe(1);
  });

  test('Editor exposes retry after a conversation error and stays editable', async ({ page }) => {
    test.skip(!editorDocumentId, 'AVATAWORK_E2E_EDITOR_DOCUMENT_ID is required.');

    let requestCount = 0;
    await page.route(`**/api/editor/documents/${editorDocumentId}/conversation`, async (route) => {
      requestCount += 1;
      if (requestCount === 1) {
        await route.fulfill({ status: 503, contentType: 'application/json', body: '{"message":"temporary failure"}' });
        return;
      }
      await route.continue();
    });

    await gotoAppOrSkip(page, `/app/editor/${editorDocumentId}`);
    await expect(page.locator('.avata-editor-surface [contenteditable="true"]').first()).toBeVisible();
    const retry = page.getByRole('button', { name: /r(?:é|Ã©)essayer/i });
    await expect(retry).toBeVisible();
    await retry.click();
    await expect.poll(() => requestCount).toBe(2);
    await expect(page.locator('#editor-chat-content')).toBeVisible({ timeout: 15_000 });
  });
});
