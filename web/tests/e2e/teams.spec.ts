import { expect, test, type Page } from '@playwright/test';

const setLanguage = async (page: Page, baseURL: string | undefined, language: string) => {
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const response = await page.request.put('/api/account', {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf },
    data: { language },
  });
  expect(response.ok()).toBe(true);
};

// Trou n°7 : espace → équipes (« BU » chez L'Agence X) → clients → dossiers ; une équipe n'est vue que de ses membres.
test('The owner creates a team, files a client in it and moves another one there', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await setLanguage(page, baseURL, 'fr-FR');
  await page.reload();
  const form = page.locator('form', { has: page.locator('#work-folder-name') });
  const create = async (type: string, name: string, unit?: string) => {
    await page.getByRole('button', { name: 'Nouveau dossier' }).first().click();
    await form.locator(`input[name="work-folder-type"][value="${type}"]`).check({ force: true });
    await form.locator('#work-folder-name').fill(name);
    if (unit) {
      await expect(form.locator('label[for="work-folder-unit"]')).toBeVisible();
      await form.locator('#work-folder-unit').selectOption({ label: unit }, { force: true });
    }
    const created = page.waitForResponse((r) => r.url().endsWith('/api/work-folders') && r.request().method() === 'POST');
    await form.getByRole('button', { name: 'Créer', exact: true }).click();
    const response = await created;
    expect(response.ok()).toBe(true);
    // A client opens its own page right away: its id is read from the new address.
    const id = type === 'team'
      ? (await response.json()).id
      : (await page.waitForURL(/\/app\/work-folders\/[0-9a-f-]{36}/), page.url().match(/[0-9a-f-]{36}/)![0]);
    return (await page.request.get(`/api/work-folders/${id}`)).json();
  };

  // The « Équipe » choice, then its members are chosen right away in « Qui a accès ».
  await page.getByRole('button', { name: 'Nouveau dossier' }).first().click();
  await expect(form.getByText('Un groupe de personnes et ses clients. Seuls ses membres y ont accès.')).toBeVisible();
  await expect(form.locator('input[value="team"]').locator('..')).toContainText('Équipe');
  await page.screenshot({ path: 'test-results/teams/1-type-equipe.png' });
  await page.keyboard.press('Escape');
  const unit = await create('team', 'Équipe Nord');
  await expect(page.getByRole('heading', { name: 'Qui a accès' })).toBeVisible();
  await page.screenshot({ path: 'test-results/teams/2-partage-de-l-equipe.png' });
  await page.keyboard.press('Escape');

  // A client created straight into the team.
  await page.goto('/app/work-folders');
  const acme = await create('client', 'Acme', 'Équipe Nord');
  expect(acme.parent?.id).toBe(unit.id);

  // An existing client moved into the team: the only destinations are the top and the team.
  await page.goto('/app/work-folders');
  const beta = await create('client', 'Beta');
  await page.goto('/app/work-folders');
  const row = page.locator('li', { hasText: 'Beta' }).first();
  await row.getByRole('button', { name: 'Actions' }).click();
  await row.getByRole('button', { name: 'Déplacer…' }).click();
  const destination = page.locator('#work-folder-move-destination, form select').filter({ has: page.locator('option', { hasText: 'Équipe Nord' }) }).first();
  await expect(destination.locator('option')).toHaveText(['Tout en haut, non classé', 'Équipe Nord']);
  await destination.selectOption({ label: 'Équipe Nord' }, { force: true });
  const moved = page.waitForResponse((r) => r.url().endsWith(`/api/access/work_folder/${beta.id}/move`));
  await page.getByRole('button', { name: 'Déplacer', exact: true }).click();
  expect((await moved).ok()).toBe(true);
  expect((await (await page.request.get(`/api/work-folders/${beta.id}`)).json()).parent?.id).toBe(unit.id);

  // The tree: the team on top with its own icon, its two clients inside.
  await page.goto('/app/work-folders');
  const unitRow = page.locator('li', { hasText: 'Équipe Nord' }).first();
  await unitRow.getByRole('button', { name: 'Déplier' }).first().click();
  await expect(unitRow.getByText('Équipe · 2 clients')).toBeVisible();
  await expect(page.locator('li', { hasText: 'Acme' }).first()).toBeVisible();
  await expect(page.locator('li', { hasText: 'Beta' }).first()).toBeVisible();
  await page.screenshot({ path: 'test-results/teams/3-arbre.png' });

  // The owner names the teams « BU »: Folders then says « BU » everywhere.
  await page.goto('/app/workspace');
  await page.locator('#team-label-singular').fill('BU');
  await page.locator('#team-label-plural').fill('BU');
  const saved = page.waitForResponse((r) => /\/api\/workspaces\/[0-9a-f-]{36}$/.test(r.url()) && r.request().method() === 'PATCH');
  await page.locator('#team-label-singular').locator('xpath=ancestor::form').getByRole('button').click();
  expect((await saved).ok()).toBe(true);
  await page.locator('#team-label-singular').scrollIntoViewIfNeeded();
  await page.screenshot({ path: 'test-results/teams/4-nom-des-equipes.png' });
  await page.goto('/app/work-folders');
  await expect(page.locator('li', { hasText: 'Équipe Nord' }).first().getByText('BU · 2 clients')).toBeVisible();
  await page.getByRole('button', { name: 'Nouveau dossier' }).first().click();
  await expect(form.locator('input[value="team"]').locator('..')).toContainText('BU');
  await page.screenshot({ path: 'test-results/teams/5-type-bu.png' });
  await page.keyboard.press('Escape');

  // A team stays at the top: the server refuses one inside a client.
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const refused = await page.request.post('/api/work-folders', {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf },
    data: { name: 'Nested BU', type: 'team', parent_id: acme.id },
  });
  expect(refused.ok()).toBe(false);
  expect(errors).toEqual([]);
});

// 26/10 : la page d'une équipe montre ses membres, et « Ajouter un membre » ouvre le partage qui les choisit.
test('A team page shows its members and adds one through the share window', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await setLanguage(page, baseURL, 'fr-FR');
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const headers = { Origin: baseURL ?? '', 'X-CSRF-Token': csrf };
  const created = await page.request.post('/api/work-folders', { headers, data: { name: `Équipe Membres ${Date.now()}`, type: 'team' } });
  expect(created.ok()).toBe(true);
  const team = await created.json();

  await page.goto(`/app/work-folders/${team.id}`);
  const members = page.locator('section', { has: page.getByRole('heading', { name: /^Membres/ }) });
  await expect(members).toBeVisible({ timeout: 30000 });
  await expect(members.getByText('Créateur')).toBeVisible();
  await expect(members.getByText('Personne d’autre ne voit encore cette équipe. Ajoutez ses membres.')).toBeVisible();
  await page.screenshot({ path: 'test-results/teams/5-membres.png', fullPage: true });

  await members.getByRole('button', { name: 'Ajouter un membre' }).click();
  await expect(page.getByRole('heading', { name: 'Qui a accès' })).toBeVisible();
  await page.keyboard.press('Escape');

  // Shared with the whole workspace: the block says so.
  const shared = await page.request.put(`/api/access/work_folder/${team.id}/workspace`, { headers, data: { role: 'viewer' } });
  expect(shared.ok()).toBe(true);
  await page.reload();
  await expect(members.getByText('Partagée avec tout l’espace de travail : chaque membre la voit.')).toBeVisible({ timeout: 30000 });
  await expect(members.getByText('Personne d’autre ne voit encore cette équipe. Ajoutez ses membres.')).toBeHidden();
  expect(errors).toEqual([]);
});
