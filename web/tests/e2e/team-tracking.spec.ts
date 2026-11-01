import { expect, test, type Page } from '@playwright/test';

const api = async (page: Page, baseURL: string | undefined, method: 'post' | 'put' | 'patch', url: string, data: object) => {
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const response = await page.request[method](url, { headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf }, data });
  expect(response.ok(), await response.text()).toBe(true);
  return response.json();
};

const day = (offset: number) => new Date(Date.now() + offset * 86400000).toISOString().slice(0, 10);

// Trou n°10 : le Suivi d'une équipe descend jusqu'aux projets de ses clients.
test('A team opens on its tracking: its clients, the late and this week’s tasks, and who holds them', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));

  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const stamp = Date.now();
  const team = await api(page, baseURL, 'post', '/api/work-folders', { name: `Équipe suivi ${stamp}`, type: 'team' });
  const acme = await api(page, baseURL, 'post', '/api/work-folders', { name: `Acme ${stamp}`, type: 'client', parent_id: team.id });
  const beta = await api(page, baseURL, 'post', '/api/work-folders', { name: `Beta ${stamp}`, type: 'client', parent_id: team.id });
  const site = await api(page, baseURL, 'post', '/api/work-folders', { name: `Site Acme ${stamp}`, type: 'project', parent_id: acme.id });
  const launch = await api(page, baseURL, 'post', '/api/work-folders', { name: `Lancement Beta ${stamp}`, type: 'project', parent_id: beta.id });
  await api(page, baseURL, 'post', `/api/work-folders/${site.id}/tasks`, { title: 'Maquette en retard', due_at: day(-3) });
  await api(page, baseURL, 'post', `/api/work-folders/${site.id}/tasks`, { title: 'Textes de la semaine', due_at: day(2) });
  await api(page, baseURL, 'post', `/api/work-folders/${launch.id}/tasks`, { title: 'Plan média', due_at: day(20) });

  const report = await (await page.request.get(`/api/work-folders/${team.id}/tracking`)).json();
  expect(report.rows.map((r: { name: string }) => r.name)).toEqual(expect.arrayContaining([`Acme ${stamp}`, `Beta ${stamp}`]));
  expect(report.totals).toMatchObject({ open: 3, late: 1, week: 1 });

  // The team opens on « Suivi », its first tab.
  await page.goto(`/app/work-folders/${team.id}`);
  await expect(page.getByRole('button', { name: 'Suivi', exact: true })).toBeVisible();
  const acmeRow = page.locator('li', { hasText: `Acme ${stamp}` }).filter({ hasText: 'Ouvertes :' });
  // The bench is slow: the folder's overview, then its tracking, can take a while.
  await expect(acmeRow.getByText('Ouvertes : 2')).toBeVisible({ timeout: 30000 });
  await expect(acmeRow.getByText('En retard : 1')).toBeVisible();
  await expect(page.locator('a', { hasText: 'Maquette en retard' })).toBeVisible();
  await expect(page.locator('a', { hasText: 'Textes de la semaine' })).toBeVisible();
  await expect(page.getByRole('heading', { name: 'Charge par personne' })).toBeVisible();
  await page.screenshot({ path: 'test-results/team-tracking/1-suivi-equipe.png', fullPage: true });
  await page.getByRole('heading', { name: 'Charge par personne' }).scrollIntoViewIfNeeded();
  await page.screenshot({ path: 'test-results/team-tracking/1b-retards-et-charge.png' });

  // A client's tracking lists its projects.
  await page.goto(`/app/work-folders/${acme.id}`);
  await expect(page.locator('li', { hasText: `Site Acme ${stamp}` }).filter({ hasText: 'Ouvertes :' }).getByText('Cette semaine : 1')).toBeVisible({ timeout: 30000 });
  await page.screenshot({ path: 'test-results/team-tracking/2-suivi-client.png', fullPage: true });

  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(`/app/work-folders/${team.id}`);
  await expect(page.locator('a', { hasText: 'Maquette en retard' })).toBeVisible({ timeout: 30000 });
  await page.screenshot({ path: 'test-results/team-tracking/3-telephone.png', fullPage: true });
  expect(errors).toEqual([]);
});
