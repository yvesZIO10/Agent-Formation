import { expect, test, type Page } from '@playwright/test';

const setLanguage = async (page: Page, baseURL: string | undefined, language: string) => {
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const response = await page.request.put('/api/account', {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf },
    data: { language },
  });
  expect(response.ok()).toBe(true);
};

// Trou n°3 : le propriétaire nomme les postes, en donne un à chaque membre et ouvre chaque Agent.
test('The owner names a position, gives it to a member and opens an Agent to it', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  page.on('console', (message) => { if (message.type() === 'error') errors.push(message.text()); });

  await page.goto('/app/workspace');
  await setLanguage(page, baseURL, 'fr-FR');
  await page.reload();

  const positions = page.locator('section', { has: page.getByRole('heading', { name: 'Postes', exact: true }) });
  await expect(positions).toBeVisible();
  await expect(positions.getByText('Aucun poste pour l’instant.')).toBeVisible();

  await positions.getByRole('button', { name: 'Ajouter un poste' }).click();
  await positions.getByLabel('Nom du poste').fill('Média planneur');
  await positions.getByLabel('Description').fill('Achète les espaces publicitaires des clients.');
  const saved = page.waitForResponse((r) => r.url().endsWith('/api/missions/agent-access') && r.request().method() === 'POST');
  await positions.getByRole('button', { name: 'Ajouter', exact: true }).click();
  expect((await saved).ok()).toBe(true);
  await expect(positions.getByText('Média planneur')).toBeVisible();
  await expect(positions.getByText('Achète les espaces publicitaires des clients.')).toBeVisible();

  // Trou n°5 : the member is an editor until the owner chooses another role.
  const memberRow = page.locator('li', { hasText: 'member Validation' });
  const roleMenu = memberRow.getByLabel('Rôle');
  await expect(roleMenu).toHaveValue('editor');
  await memberRow.scrollIntoViewIfNeeded();
  await page.screenshot({ path: 'test-results/workspace-positions/1-equipe-editeur.png' });
  const roled = page.waitForResponse((r) => r.url().endsWith('/api/missions/agent-access/role'));
  await roleMenu.selectOption({ label: 'Lecteur' });
  const roleBody = await (await roled).json();
  expect(roleBody.member_list.find((m: { name: string }) => m.name === 'member Validation').role).toBe('viewer');

  // The member's position, chosen in the team list.
  const assigned = page.waitForResponse((r) => r.url().endsWith('/api/missions/agent-access') && r.request().method() === 'POST');
  await memberRow.getByLabel('Poste').selectOption({ label: 'Média planneur' });
  const body = await (await assigned).json();
  expect(Object.values(body.members)).toEqual([body.positions[0].id]);
  await expect(positions.getByText('1 membre(s)')).toBeVisible();
  await memberRow.scrollIntoViewIfNeeded();
  await page.screenshot({ path: 'test-results/workspace-positions/2-equipe-lecteur-poste.png' });

  const agents = page.locator('section', { has: page.getByRole('heading', { name: 'Agents', exact: true }) });
  await expect(agents).toBeVisible();
  const firstAgent = agents.locator('li').first();
  if (await firstAgent.count()) {
    await expect(firstAgent.getByText('Caché pour tous les membres')).toBeVisible();
    await firstAgent.getByRole('button', { name: 'Choisir qui' }).click();
    await firstAgent.getByLabel('Média planneur').check();
    await expect(firstAgent.getByText('Ouvert à : Média planneur')).toBeVisible();
  }
  await page.screenshot({ path: 'test-results/workspace-positions/workspace.png', fullPage: true });

  // Reloaded, the page shows what was saved.
  await page.reload();
  await expect(positions.getByText('Média planneur')).toBeVisible();
  await expect(memberRow.getByLabel('Poste')).toHaveValue(body.positions[0].id);
  await expect(memberRow.getByLabel('Rôle')).toHaveValue('viewer');
  // The same page on a phone.
  await page.setViewportSize({ width: 390, height: 844 });
  await memberRow.scrollIntoViewIfNeeded();
  await page.screenshot({ path: 'test-results/workspace-positions/3-telephone-equipe.png' });
  await positions.scrollIntoViewIfNeeded();
  await page.screenshot({ path: 'test-results/workspace-positions/4-telephone-postes.png' });
  expect(errors).toEqual([]);
});

// The bench has no agent engine: two sample Agents join the server's real answer, to see the block on screen.
test('The owner opens an Agent to a position and to a person', async ({ page, baseURL }) => {
  const samples = [
    { id: 'sample-media', name: 'Agent Média', usage: 'Plans média et bilans de campagne' },
    { id: 'sample-budget', name: 'Agent Budget', usage: 'Suivi des budgets clients' },
  ];
  await page.route('**/api/missions/agent-access', async (route) => {
    const response = await route.fetch();
    const body = await response.json();
    await route.fulfill({ response, json: { ...body, agent_list: samples } });
  });
  // Saving needs Agents the server knows: the sample audience is kept on the screen only.
  await page.route('**/api/missions/agent-access', async (route) => {
    if (route.request().method() !== 'POST') return route.fallback();
    const sent = route.request().postDataJSON();
    const response = await route.fetch({ postData: JSON.stringify({ ...sent, agents: {} }) });
    const body = await response.json();
    await route.fulfill({ response, json: { ...body, agents: sent.agents, agent_list: samples } });
  });

  await page.goto('/app/workspace');
  await setLanguage(page, baseURL, 'fr-FR');
  await page.reload();

  const positions = page.locator('section', { has: page.getByRole('heading', { name: 'Postes', exact: true }) });
  if (!(await positions.getByText('Chargé de compte').count())) {
    await positions.getByRole('button', { name: 'Ajouter un poste' }).click();
    await positions.getByLabel('Nom du poste').fill('Chargé de compte');
    await positions.getByRole('button', { name: 'Ajouter', exact: true }).click();
    await expect(positions.getByText('Chargé de compte')).toBeVisible();
  }

  const agents = page.locator('section', { has: page.getByRole('heading', { name: 'Agents', exact: true }) });
  const media = agents.locator('li', { hasText: 'Agent Média' });
  const budget = agents.locator('li', { hasText: 'Agent Budget' });
  await expect(media.getByText('Caché pour tous les membres')).toBeVisible();
  await expect(budget.getByText('Caché pour tous les membres')).toBeVisible();

  await media.getByRole('button', { name: 'Choisir qui' }).click();
  await media.getByLabel('Chargé de compte').check();
  await media.getByLabel('member Validation').check();
  await expect(media.getByText('Ouvert à : Chargé de compte, member Validation')).toBeVisible();
  await expect(budget.getByText('Caché pour tous les membres')).toBeVisible();
  await agents.scrollIntoViewIfNeeded();
  await page.screenshot({ path: 'test-results/workspace-positions/agents.png' });

  await media.getByLabel('member Validation').uncheck();
  await expect(media.getByText('Ouvert à : Chargé de compte')).toBeVisible();

  // « Tous les membres » opens the Agent to everyone, even people who join later.
  await budget.getByRole('button', { name: 'Choisir qui' }).click();
  await budget.getByLabel('Tous les membres').check();
  await expect(budget.getByText('Ouvert à : Tous les membres')).toBeVisible();
  await expect(budget.getByLabel('member Validation')).toBeHidden();
  await budget.scrollIntoViewIfNeeded();
  await page.screenshot({ path: 'test-results/workspace-positions/5-tous-les-membres.png' });
  await page.unrouteAll({ behavior: 'wait' });
});

// Trou n°6 : le propriétaire relit ce que les administrateurs ont ouvert, et l'exporte.
test('The owner reads the administrator access journal and exports it', async ({ page, baseURL }) => {
  await page.goto('/app/workspace');
  await setLanguage(page, baseURL, 'fr-FR');
  const answer = page.waitForResponse((r) => r.url().includes('/api/missions/admin-access'));
  await page.reload();
  expect((await answer).status()).toBe(200);

  const block = page.locator('section', { has: page.getByRole('heading', { name: 'Accès des administrateurs', exact: true }) });
  await expect(block).toBeVisible();
  await expect(block.getByText('Aucun accès d’administrateur enregistré.')).toBeVisible();
  await block.scrollIntoViewIfNeeded();
  await page.screenshot({ path: 'test-results/workspace-positions/6-acces-admins.png' });

  const csv = await page.request.get('/api/missions/admin-access?format=csv');
  expect(csv.status()).toBe(200);
  expect(csv.headers()['content-type']).toContain('text/csv');
  expect(await csv.text()).toContain('Administrateur');
});
