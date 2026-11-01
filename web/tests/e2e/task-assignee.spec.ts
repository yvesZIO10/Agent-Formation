import { expect, test, type Page } from '@playwright/test';

const api = async (page: Page, baseURL: string | undefined, method: 'post' | 'put' | 'patch', url: string, data: object) => {
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const response = await page.request[method](url, { headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf }, data });
  expect(response.ok(), await response.text()).toBe(true);
  return response.json();
};

// Trou n°8 : une tâche a un responsable, qui voit le dossier ; « Mes tâches » réunit les siennes.
test('The owner gives a task to a member who sees the folder, then finds their own in My tasks', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));

  await page.goto('/app/work-folders');
  await api(page, baseURL, 'put', '/api/account', { language: 'fr-FR' });
  const stamp = Date.now();
  const client = await api(page, baseURL, 'post', '/api/work-folders', { name: `Client tâches ${stamp}`, type: 'client' });
  const project = await api(page, baseURL, 'post', '/api/work-folders', { name: `Refonte du site ${stamp}`, type: 'project', parent_id: client.id });

  // The member does not see the folder yet: they cannot be chosen.
  const access = await (await page.request.get(`/api/access/work_folder/${project.id}`)).json();
  const member = access.workspace_members.find((m: { name: string }) => m.name === 'member Validation');
  expect(member).toBeTruthy();
  let people = await (await page.request.get(`/api/work-folders/${project.id}/tasks/assignees`)).json();
  expect(people.data.map((p: { id: string }) => p.id)).not.toContain(member.id);

  await api(page, baseURL, 'put', `/api/access/work_folder/${project.id}/members/${member.id}`, { role: 'editor' });
  people = await (await page.request.get(`/api/work-folders/${project.id}/tasks/assignees`)).json();
  expect(people.data.map((p: { id: string }) => p.id)).toContain(member.id);

  // A new task is yours by default; the owner gives it to the member.
  await page.goto(`/app/work-folders/${project.id}`);
  await page.getByRole('button', { name: /Tâche$/ }).click();
  const composer = page.locator('.box', { has: page.getByPlaceholder('Relancer Yves demain p1') });
  const assignee = composer.getByLabel('Responsable');
  await expect(assignee).not.toHaveValue('');
  await composer.getByPlaceholder('Relancer Yves demain p1').fill('Maquette de la page d’accueil');
  await assignee.selectOption({ label: 'member Validation' }, { force: true });
  await page.screenshot({ path: 'test-results/task-assignee/1-choix-du-responsable.png' });
  const created = page.waitForResponse((r) => r.url().endsWith(`/api/work-folders/${project.id}/tasks`) && r.request().method() === 'POST');
  await composer.getByRole('button', { name: 'Ajouter', exact: true }).click();
  const task = await (await created).json();
  expect(task.assignee.id).toBe(member.id);

  const row = page.locator('li', { hasText: 'Maquette de la page d’accueil' });
  await expect(row.getByText('member Validation')).toBeVisible();
  await page.screenshot({ path: 'test-results/task-assignee/2-tache-confiee.png' });

  // « Mes tâches » in the folder: not the owner's.
  await page.getByRole('button', { name: 'Mes tâches', exact: true }).click();
  await expect(row).toHaveCount(0);
  await expect(page.getByText('Aucune tâche ouverte ne vous est confiée dans ce dossier.')).toBeVisible();

  // Given back to the owner, with a date: it shows in their « Mes tâches » page, folder named.
  const me = await (await page.request.get('/api/account')).json();
  const mine = await api(page, baseURL, 'patch', `/api/work-folder-tasks/${task.id}`, { assignee_id: me.id, due_at: '2026-12-01' });
  expect(mine.assignee.id).toBe(me.id);

  // Someone who cannot see the folder is refused.
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const refused = await page.request.patch(`/api/work-folder-tasks/${task.id}`, {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf },
    data: { assignee_id: '00000000-0000-4000-8000-000000000000' },
  });
  expect(refused.ok()).toBe(false);

  await page.goto('/app/tasks');
  await expect(page.getByRole('heading', { name: 'Mes tâches' })).toBeVisible();
  const line = page.locator('li', { hasText: 'Maquette de la page d’accueil' });
  await expect(line.getByText(`Refonte du site ${stamp}`)).toBeVisible();
  await page.screenshot({ path: 'test-results/task-assignee/3-page-mes-taches.png' });
  await page.setViewportSize({ width: 390, height: 844 });
  await page.screenshot({ path: 'test-results/task-assignee/4-telephone.png' });

  // Completed from the page, it leaves the list.
  await line.getByRole('button', { name: 'Terminer' }).click();
  await expect(line).toHaveCount(0);
  expect(errors).toEqual([]);
});
