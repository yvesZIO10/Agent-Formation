import { expect, test, type Page } from '@playwright/test';

const api = async (page: Page, baseURL: string | undefined, method: 'post' | 'put' | 'patch', url: string, data: object) => {
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const response = await page.request[method](url, { headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf }, data });
  expect(response.ok(), `${response.status()} ${await response.text()}`).toBe(true);
  return response.json();
};

// Trou n°14 : une veille de page peut signaler tout changement, case décochée par défaut.
test('A page watch can report every change, off until someone ticks it', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));

  await page.goto('/app/routines');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const stamp = Date.now();
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client tarifs ${stamp}`, type: 'client' });
  const project = await api(page, baseURL, 'post', '/api/work-folders', { name: `Tarifs ${stamp}`, type: 'project', parent_id: client.id });
  const watch = await api(page, baseURL, 'post', `/api/work-folders/${project.id}/watches`, {
    name: `Page tarifs ${stamp}`, mode: 'url', urls: ['https://example.com/tarifs'], frequency_minutes: 1440, timezone: 'UTC',
  });
  expect(watch.every_change).toBe(false);

  await page.goto(`/app/routines?watch_id=${watch.id}`);
  await page.waitForFunction(() => (window as any).Alpine?.$data(document.querySelector('[x-data]'))?.selectedWatch);
  await page.evaluate(() => (window as any).Alpine.$data(document.querySelector('[x-data]')).openSettings());
  const modal = page.locator('form', { has: page.locator('#watch-settings-name') });
  const option = modal.locator('label', { hasText: 'Signaler tout changement de la page' });
  await expect(option).toBeVisible();
  await expect(option.getByText('Les dates, heures et compteurs sont ignorés.')).toBeVisible();
  await option.click();
  await option.scrollIntoViewIfNeeded();
  await page.screenshot({ path: 'test-results/watch-every-change/1-case-cochee.png' });

  const saved = page.waitForResponse((r) => r.url().endsWith(`/api/watches/${watch.id}`) && r.request().method() === 'PATCH');
  await modal.getByRole('button', { name: 'Enregistrer les réglages' }).click();
  expect((await (await saved).json()).every_change).toBe(true);
  expect(errors).toEqual([]);
});
