import { expect, test } from '@playwright/test';

// Trou n°12 : de nouveaux déclencheurs de Routine, dans le dossier de la Routine ou en dessous.
test('A routine can start on a transcript, the client’s answer, a task done or a new folder', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));

  await page.goto('/app/routines');
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const headers = { Origin: baseURL ?? '', 'X-CSRF-Token': csrf };
  await page.request.put('/api/account', { headers, data: { language: 'fr-FR' } });
  const stamp = Date.now();
  const client = await (await page.request.post('/api/work-folders', { headers, data: { name: `Client déclencheurs ${stamp}`, type: 'client' } })).json();
  await page.reload();

  await page.getByRole('button', { name: 'Nouvelle routine' }).click();
  await page.getByRole('menuitem', { name: /Routine d’Agent/ }).click();
  await page.getByRole('tab', { name: 'Comportement' }).click();

  // Without a folder, every folder event waits for one.
  await page.getByRole('button', { name: 'Ajouter un autre déclencheur' }).click();
  for (const label of ['Une réunion transcrite arrive', 'Le client approuve une présentation', 'Le client demande des modifications', 'Une tâche est terminée', 'Un dossier est créé']) {
    await expect(page.getByRole('button', { name: new RegExp(label) })).toBeDisabled();
  }
  await page.screenshot({ path: 'test-results/routine-triggers/1-menu-sans-dossier.png' });
  // The menu closes on a second click (or a click outside), not on Escape.
  await page.getByRole('button', { name: 'Ajouter un autre déclencheur' }).click();

  // With the client's folder, « Une tâche est terminée » is added and says what the run gets.
  // The bench has no Agent module, so its folder list is empty: the folder is set as picking it would.
  await page.evaluate(({ id, name }) => {
    const app = (window as any).Alpine.$data(document.querySelector('[x-data]'));
    app.routineFolders = [{ id, name }];
    app.routineForm.folder_id = id;
  }, { id: client.id, name: client.name });
  await page.getByRole('button', { name: 'Ajouter un autre déclencheur' }).click();
  await page.getByRole('button', { name: /Une tâche est terminée/ }).click();
  await expect(page.getByText('Une tâche du dossier de la routine ou d’un dossier en dessous. Son document est joint à l’exécution.')).toBeVisible();
  await page.getByRole('button', { name: 'Ajouter un autre déclencheur' }).click();
  await page.getByRole('button', { name: /Appeler via l’API/ }).click();
  await expect(page.getByText('Pour la lancer à l’arrivée d’un e-mail, appelez cette adresse depuis Power Automate.')).toBeVisible();
  await page.getByText('Une tâche est terminée').first().scrollIntoViewIfNeeded();
  await page.screenshot({ path: 'test-results/routine-triggers/2-tache-terminee.png' });
  expect(errors).toEqual([]);
});
