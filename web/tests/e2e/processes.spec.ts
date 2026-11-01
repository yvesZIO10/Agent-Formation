import { expect, test, type Page } from '@playwright/test';

const api = async (page: Page, baseURL: string | undefined, method: 'post' | 'put' | 'patch', url: string, data: object) => {
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const response = await page.request[method](url, { headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf }, data });
  expect(response.ok(), `${response.status()} ${await response.text()}`).toBe(true);
  return response.json();
};

const launcher = { type: 'launcher' };

// Trou n°13 : un processus dessiné, lancé sur un client, qui avance avec ses tâches et sa validation.
test('A process drawn by the owner runs on a client: a task, a refusal that loops back, an approval, the end', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));

  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const stamp = Date.now();
  const name = `Nouveau prospect ${stamp}`;

  // A drawing that cannot run is refused, in French.
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const refused = await page.request.post('/api/processes', {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf },
    data: { name, nodes: [{ id: 'start', type: 'start' }], edges: [] },
  });
  expect(refused.status()).toBe(400);
  expect((await refused.json()).message).toBe('Un processus a besoin d’une fin.');

  await api(page, baseURL, 'post', '/api/processes', {
    name,
    description: 'Du premier contact au lancement',
    nodes: [
      { id: 'start', type: 'start', x: 0, y: 120 },
      { id: 'brief', type: 'task', label: 'Rédiger la proposition', config: { who: launcher, due_days: 3 }, x: 260, y: 120 },
      { id: 'check', type: 'approval', label: 'Valider la proposition', config: { who: launcher }, x: 560, y: 120 },
      { id: 'tell', type: 'notify', label: 'Prévenir l’équipe', config: { who: launcher, message: 'Projet lancé' }, x: 860, y: 40 },
      { id: 'end', type: 'end', x: 1160, y: 120 },
    ],
    edges: [
      { from: 'start', to: 'brief' },
      { from: 'brief', to: 'check' },
      { from: 'check', to: 'tell', port: 'yes' },
      { from: 'check', to: 'brief', port: 'no' },
      { from: 'tell', to: 'end' },
    ],
  });

  // The list, then the drawing.
  await page.goto('/app/processes');
  await expect(page.getByText(name)).toBeVisible({ timeout: 30000 });
  await page.screenshot({ path: 'test-results/processes/1-liste.png', fullPage: true });
  await page.getByText(name).click();
  await expect(page.locator('.react-flow__node', { hasText: 'Valider la proposition' })).toBeVisible({ timeout: 30000 });
  await page.getByRole('button', { name: 'Attendre' }).click();
  await expect(page.getByText('Attend le temps indiqué, ou un événement du dossier, puis continue.')).toBeVisible();
  // The new block waits a time by default; it may wait for an event of the folder instead (26/10).
  await page.getByRole('button', { name: 'Une durée' }).click();
  await page.getByRole('button', { name: 'Une tâche terminée' }).click();
  await expect(page.getByText('Jours', { exact: true })).toHaveCount(0);
  await page.screenshot({ path: 'test-results/processes/2-dessin.png' });

  // Launched on a client: its tasks go in a project made for it.
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Prospect ${stamp}`, type: 'client' });
  await page.goto(`/app/work-folders/${client.id}`);
  await page.getByRole('button', { name: 'Processus', exact: true }).click();
  await page.getByRole('button', { name: 'Lancer', exact: true }).click();
  const run = page.locator('section', { hasText: 'Lancé le' }).first();
  await expect(run.getByText('Rédiger la proposition')).toBeVisible({ timeout: 30000 });
  await expect(run.getByText(/^Chez /)).toBeVisible();
  await page.screenshot({ path: 'test-results/processes/3-lance.png', fullPage: true });

  const runs = (await (await page.request.get(`/api/work-folders/${client.id}/processes`)).json()).runs;
  const taskId = runs[0].steps.brief.task_id;
  await api(page, baseURL, 'patch', `/api/work-folder-tasks/${taskId}`, { status: 'done' });

  // The approval: a refusal needs a reason and loops back to the task.
  await page.reload();
  await page.getByRole('button', { name: 'Processus', exact: true }).click();
  await expect(run.getByRole('button', { name: 'Refuser' })).toBeVisible({ timeout: 30000 });
  await page.screenshot({ path: 'test-results/processes/4-validation.png', fullPage: true });
  await run.getByPlaceholder('Raison (obligatoire pour refuser)').fill('Le budget manque');
  await run.getByRole('button', { name: 'Refuser' }).click();
  await expect(run.getByRole('button', { name: 'Refuser' })).toHaveCount(0, { timeout: 30000 });

  let state = (await (await page.request.get(`/api/work-folders/${client.id}/processes`)).json()).runs[0];
  expect(state.steps.brief).toMatchObject({ status: 'active', count: 2 });
  await api(page, baseURL, 'patch', `/api/work-folder-tasks/${state.steps.brief.task_id}`, { status: 'done' });

  // The approval answered from « My tasks » this time, as from the folder's tab (26/10).
  await page.goto('/app/tasks');
  const approval = page.locator('li', { hasText: 'Valider la proposition' }).filter({ hasText: name });
  await expect(approval.getByRole('button', { name: 'Refuser' })).toBeVisible({ timeout: 30000 });
  await page.screenshot({ path: 'test-results/processes/4b-mes-taches.png', fullPage: true });
  await approval.getByRole('button', { name: 'Refuser' }).click();
  await expect(page.getByText('Dites pourquoi vous refusez : la personne qui reprend l’étape le lira.')).toBeVisible();
  await approval.getByRole('button', { name: 'Approuver' }).click();
  await expect(page.getByText('Approuvé.')).toBeVisible({ timeout: 30000 });
  await expect(approval).toHaveCount(0);

  await page.goto(`/app/work-folders/${client.id}`);
  await page.getByRole('button', { name: 'Processus', exact: true }).click();
  await expect(run.getByText('Terminé')).toBeVisible({ timeout: 30000 });
  await page.screenshot({ path: 'test-results/processes/5-termine.png', fullPage: true });

  state = (await (await page.request.get(`/api/work-folders/${client.id}/processes`)).json()).runs[0];
  expect(state.status).toBe('done');
  expect(state.history.map((entry: { node: string; port: string }) => `${entry.node}:${entry.port}`)).toEqual([
    'start:next', 'brief:next', 'check:no', 'brief:next', 'check:yes', 'tell:next', 'end:end',
  ]);
  expect(errors).toEqual([]);
});

// Trou n°13, lot 4 : « Nouveau processus » propose un dessin vide, le modèle prospect, ou l'IA.
test('A new process can start from the lead-to-kick-off model, which asks for its Agent before it is saved', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });

  await page.goto('/app/processes');
  await page.getByRole('button', { name: 'Nouveau processus' }).click({ timeout: 30000 });
  await expect(page.getByText('Ou décrivez-le, et l’IA le dessine')).toBeVisible();
  await page.screenshot({ path: 'test-results/processes/6-trois-departs.png', fullPage: true });
  await page.getByRole('button', { name: /Nouveau prospect → lancement du projet/ }).click();

  for (const label of ['Qualifier le prospect', 'Préparer la note de découverte', 'Valider la proposition en interne', 'Réponse du client', 'Organiser la réunion de lancement']) {
    await expect(page.locator('.react-flow__node', { hasText: label })).toBeVisible({ timeout: 30000 });
  }
  await expect(page.getByPlaceholder('Nom du processus')).toHaveValue('Nouveau prospect → lancement du projet');
  await page.screenshot({ path: 'test-results/processes/7-modele-prospect.png' });

  // This bench has no Agent that may work alone: saving says which block needs one.
  await page.getByRole('button', { name: 'Enregistrer' }).click();
  await expect(page.getByText('Choisissez l’Agent et sa consigne pour « Préparer la note de découverte ».')).toBeVisible({ timeout: 30000 });
  expect(errors).toEqual([]);
});
