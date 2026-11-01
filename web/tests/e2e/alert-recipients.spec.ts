import { expect, test, type Page } from '@playwright/test';

const api = async (page: Page, baseURL: string | undefined, method: 'post' | 'put' | 'patch', url: string, data: object) => {
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const response = await page.request[method](url, { headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf }, data });
  expect(response.ok(), await response.text()).toBe(true);
  return response.json();
};

// Trou n°9 : les alertes d'une veille vont aussi aux membres et équipes choisis, qui voient le dossier ; chacun peut se retirer.
test('The owner also tells a member and a team about a watch, and someone can leave the list', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));

  await page.goto('/app/routines');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const stamp = Date.now();
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client alertes ${stamp}`, type: 'client' });
  const project = await api(page, baseURL, 'post', '/api/work-folders', { name: `Lancement ${stamp}`, type: 'project', parent_id: client.id });
  const watch = await api(page, baseURL, 'post', `/api/work-folders/${project.id}/watches`, {
    name: `Veille concurrents ${stamp}`, mode: 'url', urls: ['https://example.com/concurrents'], frequency_minutes: 1440, timezone: 'UTC',
  });

  // Before the folder is shared, nobody else is offered, and the block says why.
  await page.goto(`/app/routines?watch_id=${watch.id}`);
  await page.waitForFunction(() => (window as any).Alpine?.$data(document.querySelector('[x-data]'))?.selectedWatch);
  await page.evaluate(() => (window as any).Alpine.$data(document.querySelector('[x-data]')).openSettings());
  const nobody = page.getByText('Personne d’autre n’a accès à ce dossier : partagez-le, ou créez une équipe, pour prévenir quelqu’un.');
  // The list arrives behind the page's other calls; on the bench's single server that can take a while.
  await expect(nobody).toBeVisible({ timeout: 30_000 });
  await nobody.scrollIntoViewIfNeeded();
  await page.screenshot({ path: 'test-results/alert-recipients/0-personne-a-prevenir.png' });

  // Then a team, and the folder shared with a member.
  const team = await api(page, baseURL, 'post', '/api/work-folders', { name: `Équipe alertes ${stamp}`, type: 'team' });
  const access = await (await page.request.get(`/api/access/work_folder/${project.id}`)).json();
  const member = access.workspace_members.find((m: { name: string }) => m.name === 'member Validation');
  await api(page, baseURL, 'put', `/api/access/work_folder/${project.id}/members/${member.id}`, { role: 'viewer' });

  // Only those who see the folder are offered, and the teams.
  const offered = await (await page.request.get(`/api/alert-recipients?folder_id=${project.id}`)).json();
  expect(offered.people.map((p: { id: string }) => p.id)).toContain(member.id);
  expect(offered.teams.map((t: { id: string }) => t.id)).toContain(team.id);

  await page.goto(`/app/routines?watch_id=${watch.id}`);
  await expect(page.getByText(`Veille concurrents ${stamp}`).first()).toBeVisible();
  // The settings, as « Options › Modifier les réglages » opens them.
  await page.waitForFunction(() => (window as any).Alpine?.$data(document.querySelector('[x-data]'))?.selectedWatch);
  await page.evaluate(() => (window as any).Alpine.$data(document.querySelector('[x-data]')).openSettings());
  const modal = page.locator('form', { has: page.locator('#watch-settings-name') });
  await expect(modal.getByText('Prévenir aussi', { exact: true })).toBeVisible();
  const pick = modal.getByLabel('Prévenir aussi');
  await pick.selectOption({ label: 'member Validation' }, { force: true });
  await modal.getByRole('button', { name: 'Ajouter', exact: true }).click();
  await pick.selectOption({ label: `Équipe alertes ${stamp}` }, { force: true });
  await modal.getByRole('button', { name: 'Ajouter', exact: true }).click();
  await expect(modal.locator('li', { hasText: 'member Validation' })).toBeVisible();
  await expect(modal.locator('li', { hasText: `Équipe alertes ${stamp}` })).toBeVisible();
  await modal.locator('li', { hasText: 'member Validation' }).scrollIntoViewIfNeeded();
  await page.screenshot({ path: 'test-results/alert-recipients/1-prevenir-aussi.png' });

  const saved = page.waitForResponse((r) => r.url().endsWith(`/api/watches/${watch.id}`) && r.request().method() === 'PATCH');
  await modal.getByRole('button', { name: 'Enregistrer les réglages' }).click();
  const body = await (await saved).json();
  expect(body.alert_recipients).toEqual([`user:${member.id}`, `team:${team.id}`]);

  // Someone outside the list's shape is refused.
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const refused = await page.request.patch(`/api/watches/${watch.id}`, {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf }, data: { alert_recipients: ['someone@example.test'] },
  });
  expect(refused.ok()).toBe(false);

  // The e-mail's « Ne plus recevoir ces alertes »: one confirmation, then out.
  await page.goto(`/app/alerts/stop?watch=${watch.id}`);
  await expect(page.getByRole('heading', { name: 'Ne plus recevoir ces alertes' })).toBeVisible();
  await page.screenshot({ path: 'test-results/alert-recipients/2-se-retirer.png' });
  await page.getByRole('button', { name: 'Ne plus les recevoir' }).click();
  await expect(page.getByText(`Vous ne recevrez plus les alertes de « Veille concurrents ${stamp} ».`)).toBeVisible();
  await page.screenshot({ path: 'test-results/alert-recipients/3-retire.png' });
  const after = await (await page.request.get(`/api/watches/${watch.id}`)).json();
  expect(after.muted_recipients.length).toBe(1);

  // A routine tells others only from a folder: without one, the block asks for it.
  await page.goto('/app/routines');
  await page.getByRole('button', { name: 'Nouvelle routine' }).click();
  await page.getByRole('menuitem', { name: /Routine d’Agent/ }).click();
  await page.getByRole('tab', { name: 'Notifications' }).click();
  await expect(page.getByText('Prévenir aussi', { exact: true })).toBeVisible();
  await expect(page.getByText('Choisissez d’abord un dossier : seules les personnes qui y ont accès peuvent être prévenues.')).toBeVisible();
  await page.screenshot({ path: 'test-results/alert-recipients/4-routine-sans-dossier.png' });
  expect(errors).toEqual([]);
});
