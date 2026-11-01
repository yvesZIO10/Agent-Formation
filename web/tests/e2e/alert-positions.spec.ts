import { expect, test, type Page } from '@playwright/test';

const api = async (page: Page, baseURL: string | undefined, method: 'post' | 'put', url: string, data: object) => {
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const response = await page.request[method](url, { headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf }, data });
  expect(response.ok(), `${response.status()} ${await response.text()}`).toBe(true);
  return response.json();
};

// Trou n°9 (commentaire d'Yves du 21/10) : une veille ou une Routine peut aussi prévenir un poste.
test('A watch can also tell a position, chosen in the list of positions', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/workspace');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  await page.reload();
  const stamp = Date.now();
  const positionName = `Chef de projet ${stamp}`;

  const positions = page.locator('section', { has: page.getByRole('heading', { name: 'Postes', exact: true }) });
  await positions.getByRole('button', { name: 'Ajouter un poste' }).click({ timeout: 30000 });
  await positions.getByLabel('Nom du poste').fill(positionName);
  const saved = page.waitForResponse((r) => r.url().endsWith('/api/missions/agent-access') && r.request().method() === 'POST');
  await positions.getByRole('button', { name: 'Ajouter', exact: true }).click();
  expect((await saved).ok()).toBe(true);

  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client postes ${stamp}`, type: 'client' });
  const project = await api(page, baseURL, 'post', '/api/work-folders', { name: `Lancement ${stamp}`, type: 'project', parent_id: client.id });
  const watch = await api(page, baseURL, 'post', `/api/work-folders/${project.id}/watches`, {
    name: `Veille postes ${stamp}`, mode: 'url', urls: ['https://example.com/postes'], frequency_minutes: 1440, timezone: 'UTC',
  });

  await page.goto(`/app/routines?watch_id=${watch.id}`);
  await page.waitForFunction(() => (window as any).Alpine?.$data(document.querySelector('[x-data]'))?.selectedWatch);
  await page.evaluate(() => (window as any).Alpine.$data(document.querySelector('[x-data]')).openSettings());
  const modal = page.locator('form', { has: page.locator('#watch-settings-name') });
  const pick = modal.getByLabel('Prévenir aussi');
  await pick.selectOption({ label: positionName }, { force: true, timeout: 30000 });
  await modal.getByRole('button', { name: 'Ajouter', exact: true }).click();
  await expect(modal.locator('li', { hasText: positionName })).toBeVisible();
  await modal.locator('li', { hasText: positionName }).scrollIntoViewIfNeeded();
  await page.screenshot({ path: 'test-results/alert-positions/1-poste-ajoute.png' });

  const patched = page.waitForResponse((r) => r.url().endsWith(`/api/watches/${watch.id}`) && r.request().method() === 'PATCH');
  await modal.getByRole('button', { name: 'Enregistrer les réglages' }).click();
  const body = await (await patched).json();
  expect(body.alert_recipients).toHaveLength(1);
  expect(body.alert_recipients[0]).toMatch(/^position:[a-z0-9-]{8,64}$/);
  expect(errors).toEqual([]);
});
