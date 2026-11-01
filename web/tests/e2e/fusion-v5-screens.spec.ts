import { mkdir } from 'node:fs/promises';
import path from 'node:path';

import { expect, test, type Page } from '@playwright/test';

/**
 * Screenshots of the merged screens, so the version 5 design can be looked at
 * rather than deduced from diffs. It asserts the page actually rendered — a
 * blank screen is a pass for a camera and a failure for a reader.
 */
const screens: Array<{ file: string; url: string; expect: RegExp }> = [
  { file: '01-chat', url: '/app/chat', expect: /Chat/ },
  { file: '02-imagine', url: '/app/imagine', expect: /imagine|studio/i },
  { file: '03-video', url: '/app/video', expect: /video|studio/i },
  { file: '04-library', url: '/app/library', expect: /library|bibliothèque/i },
  { file: '05-presets', url: '/app/presets', expect: /preset|promptkit|template|chat/i },
  { file: '06-transcriber', url: '/app/transcriber', expect: /transcri/i },
  { file: '07-settings', url: '/app/settings', expect: /settings|réglages/i },
  { file: '08-settings-security', url: '/app/settings/security', expect: /security|sécurité/i },
  { file: '08b-settings-general', url: '/app/settings/general', expect: /general|général/i },
  { file: '09-connections', url: '/app/account/connections', expect: /connect/i },
  { file: '10-admin-settings', url: '/admin/settings', expect: /settings|réglages/i },
  { file: '11-admin-plans', url: '/admin/plans', expect: /plan/i },
];

const outputDir = process.env.AVATAWORK_V5_SHOTS
  ?? path.join('test-results', 'fusion-v5-screens');

async function capture(page: Page, file: string, url: string, pattern: RegExp) {
  const response = await page.goto(url, { waitUntil: 'domcontentloaded' });
  expect.soft(response?.status(), url).toBeLessThan(400);
  await expect.soft(page.locator('main').first(), url).toBeVisible({ timeout: 15_000 });
  await expect.soft(page.locator('body'), url).toContainText(pattern, { timeout: 15_000 });
  await expect.soft(page.locator('body'), url).not.toContainText(/Exception|Stack trace|Twig\Error/);
  // The shell fades in; settle before the shutter.
  await page.waitForTimeout(1_200);
  await page.screenshot({ path: path.join(outputDir, `${file}.png`), fullPage: false });
}

test.describe.serial('fusion v5 screens', () => {
  // Studios and admin pages only open on a bench bootstrapped with
  // AVATAWORK_E2E_SHOWCASE=1; the release run leaves them closed.
  test.skip(process.env.AVATAWORK_E2E_SHOWCASE !== '1', 'showcase bench only');

  test.beforeAll(async () => {
    await mkdir(outputDir, { recursive: true });
  });

  test('captures every merged screen without a console error', async ({ page }) => {
    test.setTimeout(240_000);
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(`${page.url()}: ${error.message}`));
    page.on('console', message => {
      if (message.type() === 'error') {
        errors.push(`${page.url()}: ${message.text()}`);
      }
    });

    await page.setViewportSize({ width: 1440, height: 900 });

    for (const screen of screens) {
      await capture(page, screen.file, screen.url, screen.expect);
    }

    // Dark mode on the busiest screen, where the token merge shows most.
    await page.emulateMedia({ colorScheme: 'dark' });
    await capture(page, '12-chat-dark', '/app/chat', /Chat/);
    await page.emulateMedia({ colorScheme: 'light' });

    // The document editor needs a document with some structure to show.
    const baseURL = new URL(page.url()).origin;
    const csrf = decodeURIComponent(
      (await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '',
    );
    const created = await page.request.post('/api/editor/documents', {
      headers: { Origin: baseURL, 'X-CSRF-Token': csrf },
      data: {
        title: 'Note de cadrage',
        content: [
          '# Objectifs', '',
          'Un paragraphe de contexte pour voir la typographie du document.', '',
          '## Livrables', '',
          '- Premier livrable', '- Second livrable', '',
          '> Une citation pour le filet.',
        ].join('\n'),
      },
    });
    expect(created.status(), await created.text()).toBe(201);
    const documentId = (await created.json()).id;
    await capture(page, '13-editor', `/app/editor/${documentId}`, /Objectifs/);
    // Stacking: a toast must sit above the editor bars, the menu open.
    await page.locator('.avata-editor-topbar-actions .ti-dots-vertical').first().click();
    await page.evaluate(() => (window as any).toast?.show('Copié', 'ti ti-copy'));
    await page.waitForTimeout(400);
    await page.screenshot({ path: path.join(outputDir, '13b-editor-menu-toast.png'), fullPage: false });
    await page.keyboard.press('Escape');
    await page.locator('.avata-editor-topbar-actions .ti-history').first().click();
    await page.waitForTimeout(600);
    await page.screenshot({ path: path.join(outputDir, '13d-editor-revisions.png'), fullPage: false });
    await page.locator('.avata-editor-surface .ProseMirror p').first().click();
    await page.locator('.avata-editor-surface .avata-editor-gutter-button').first().click();
    await page.waitForTimeout(400);
    await page.screenshot({ path: path.join(outputDir, '13e-editor-toolbox.png'), fullPage: false });
    await page.emulateMedia({ colorScheme: 'dark' });
    await capture(page, '13c-editor-dark', `/app/editor/${documentId}`, /Objectifs/);
    await page.emulateMedia({ colorScheme: 'light' });

    expect.soft(errors, errors.join('\n')).toEqual([]);
  });
});
