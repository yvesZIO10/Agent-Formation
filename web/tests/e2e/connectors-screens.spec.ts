import { mkdir } from 'node:fs/promises';
import path from 'node:path';

import { expect, test, type Page } from '@playwright/test';

/**
 * The connector screens, on a desk and on a phone, with six Composio
 * toolkits opened by the showcase bench (hubspot the newest). What is
 * checked is what a thousand toolkits would break: the chat invites to four
 * at most, and no screen scrolls sideways.
 */
const outputDir = process.env.AVATAWORK_CONNECTOR_SHOTS ?? path.join('test-results', 'connectors-screens');

const sizes = [
  { name: 'desktop', viewport: { width: 1440, height: 900 } },
  { name: 'mobile', viewport: { width: 390, height: 844 } },
];

const overflow = (page: Page) =>
  page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);

async function shoot(page: Page, file: string) {
  await page.waitForTimeout(800);
  await page.screenshot({ path: path.join(outputDir, `${file}.png`), fullPage: true });
}

test.describe.serial('connector screens', () => {
  test.skip(process.env.AVATAWORK_E2E_SHOWCASE !== '1', 'showcase bench only');

  test.beforeAll(async () => {
    await mkdir(outputDir, { recursive: true });
  });

  for (const size of sizes) {
    test(`the chat invites to the four newest toolkits only (${size.name})`, async ({ page }) => {
      await page.setViewportSize(size.viewport);
      await page.goto('/app/chat');

      const invitations = page.locator('a[href^="composio/connexion/"]');
      await expect(invitations.first()).toBeVisible({ timeout: 60_000 });
      await expect(invitations).toHaveCount(4);
      const slugs = await invitations.evaluateAll(links => links.map(link => link.getAttribute('href')!.split('/').pop()));
      expect(slugs).toEqual(['hubspot', 'github', 'slack', 'notion']);
      // The two older ones wait on the Connectors page, behind one link.
      await expect(page.locator('a[href="app/settings/connections"]').filter({ has: page.locator('.ti-arrow-right') })).toBeVisible();

      for (const link of await invitations.all()) {
        const box = (await link.boundingBox())!;
        expect(box.x).toBeGreaterThanOrEqual(0);
        expect(box.x + box.width).toBeLessThanOrEqual(size.viewport.width + 1);
      }
      expect(await overflow(page), 'no sideways scroll').toBeLessThanOrEqual(1);
      await shoot(page, `chat-${size.name}`);
    });

    test(`the Connectors page lists them two per line, one per line on a phone (${size.name})`, async ({ page }) => {
      await page.setViewportSize(size.viewport);
      await page.goto('/app/settings/connections');

      const browse = page.locator('#connectors-browse').locator('xpath=..').locator('ul > li');
      await expect(browse.first()).toBeVisible({ timeout: 60_000 });
      await expect(browse).toHaveCount(6);
      const lefts = new Set(await browse.evaluateAll(items => items.map(item => Math.round(item.getBoundingClientRect().left))));
      expect(lefts.size, 'columns').toBe(size.name === 'desktop' ? 2 : 1);

      await page.locator('#connectors-search').fill('spot');
      await expect(browse).toHaveCount(1);
      await page.locator('#connectors-search').fill('');

      expect(await overflow(page), 'no sideways scroll').toBeLessThanOrEqual(1);
      await shoot(page, `connections-${size.name}`);
    });

    test(`the Composio settings hold on the screen (${size.name})`, async ({ page }) => {
      await page.setViewportSize(size.viewport);
      await page.goto('/admin/settings/composio');

      await expect(page.locator('h1')).toBeVisible({ timeout: 60_000 });
      await expect(page.locator('#composio-api-key')).toBeVisible();
      const open = page.locator('[x-data^="composioToolkits"] ul').first().locator('> li');
      await expect(open).toHaveCount(6);

      expect(await overflow(page), 'no sideways scroll').toBeLessThanOrEqual(1);
      await shoot(page, `composio-settings-${size.name}`);
    });

    test(`the agent editor's capabilities and usage hold on the screen (${size.name})`, async ({ page }) => {
      await page.setViewportSize(size.viewport);
      await page.goto('/admin/agents/new');

      await expect(page.locator('#agent-capabilities-title')).toBeVisible({ timeout: 60_000 });
      await expect(page.locator('#agent-usage-title')).toBeVisible();
      // The bench has no agent engine: the connector picker shows its empty state.
      await expect(page.locator('section[aria-labelledby="agent-capabilities-title"]')).toContainText('Composio');

      expect(await overflow(page), 'no sideways scroll').toBeLessThanOrEqual(1);
      await page.locator('#agent-capabilities-title').scrollIntoViewIfNeeded();
      await shoot(page, `agent-editor-${size.name}`);
    });
  }
});
