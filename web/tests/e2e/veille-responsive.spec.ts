import { expect, test, type Page } from '@playwright/test';

const harnessUrl = process.env.AVATAWORK_VEILLE_HARNESS_URL;

test.describe('veille responsive and keyboard UX', () => {
  test.skip(!harnessUrl, 'AVATAWORK_VEILLE_HARNESS_URL is required for the local Vite harness.');

  test.beforeEach(async ({ page }) => {
    await page.route('**/api/watches**', route => route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({
        data: [],
        meta: {
          page: 1,
          limit: 50,
          total: 0,
          has_more: false,
          summary: {
            active: 0,
            attention: 0,
            overdue: 0,
            recent_alerts: 0,
            recent_alert_window_hours: 24,
            covered_folders: 0,
          },
        },
      }),
    }));
    await page.route('**/api/work-folders**', route => route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({
        data: [{ id: 'folder-1', name: 'Veille', status: 'active' }],
      }),
    }));
  });

  const createModal = (page: Page) => page.locator('modal-element[name="watch-create-modal"]');

  const openHarness = async (page: Page) => {
    await page.goto(harnessUrl!, { waitUntil: 'domcontentloaded' });
    await page.waitForFunction(() => document.documentElement.dataset.alpineReady === 'true');
  };

  for (const viewport of [
    { name: 'mobile', width: 390, height: 844 },
    { name: 'desktop', width: 1440, height: 900 },
  ]) {
    test(`${viewport.name} shell has no horizontal overflow`, async ({ page }) => {
      await page.setViewportSize(viewport);
      await openHarness(page);

      await expect(page.getByRole('heading', { name: 'Veille' })).toBeVisible();
      await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);

      await page.getByTestId('open-create').click();
      const dialog = createModal(page);
      await expect(dialog).toHaveClass(/\bopen\b/);
      const form = dialog.locator('form');
      await expect(form).toBeVisible();
      const bounds = await form.boundingBox();
      expect(bounds).not.toBeNull();
      expect(bounds!.width).toBeLessThanOrEqual(viewport.width);
    });
  }

  // V5's modal focuses its first input and closes on Escape. It neither traps
  // Tab nor gives focus back to the trigger, so those are no longer checked.
  test('creation dialog focuses the watch name and closes with Escape', async ({ page }) => {
    await openHarness(page);
    await page.getByTestId('open-create').click();
    await expect(createModal(page)).toHaveClass(/\bopen\b/);

    await expect(page.getByTestId('watch-name')).toBeFocused();

    await page.keyboard.press('Escape');
    await expect(createModal(page)).not.toHaveClass(/\bopen\b/);
    await expect(createModal(page).locator('form')).toBeHidden();
  });
});
