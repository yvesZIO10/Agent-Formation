import { expect, test, type Page } from '@playwright/test';

// The account's own language decides the interface; the French checks ask for
// French first so they never depend on how the bench account was created.
const setLanguage = async (page: Page, baseURL: string | undefined, language: string) => {
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  const response = await page.request.put('/api/account', {
    headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf },
    data: { language },
  });
  expect(response.ok()).toBe(true);
};

// La Veille devient « Routines », sur le modèle des Routines de Claude : un
// seul endroit pour ce qui tourne sans la personne.
test.describe('Routines', () => {
  test.beforeEach(async ({ page, baseURL }) => {
    await page.goto('/app/routines');
    await setLanguage(page, baseURL, 'fr-FR');
  });

  test('Routines replaces Veille and Automatismes, with its tabs and its choices', async ({ page, request }) => {
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('console', (message) => { if (message.type() === 'error') errors.push(message.text()); });

    // The former addresses lead here, links included.
    const veille = await request.get('/app/veille?watch_id=abc', { maxRedirects: 0 });
    expect(veille.status()).toBe(302);
    expect(veille.headers().location).toBe('/app/routines?watch_id=abc');
    const missions = await request.get('/app/missions', { maxRedirects: 0 });
    expect(missions.status()).toBe(302);
    expect(missions.headers().location).toBe('/app/routines');

    // The public API route answers without a session, and a wrong token reveals nothing.
    const fired = await request.fetch('/api/routines/01a0cf89-5751-7230-972a-7a3a5c16e1c3/fire', {
      method: 'POST', headers: { Authorization: 'Bearer awr_wrong', Cookie: '' }, data: { text: 'x' },
    });
    expect(fired.status()).toBe(404);
    expect(await fired.json()).toEqual({ code: 'routine_not_found' });

    await page.goto('/app/routines');
    await expect(page.getByRole('heading', { level: 1, name: 'Routines' })).toBeVisible();
    await expect(page.getByRole('tab', { name: 'Les vôtres' })).toHaveAttribute('aria-selected', 'true');

    await page.getByRole('button', { name: 'Nouvelle routine' }).click();
    await expect(page.getByRole('menuitem', { name: /Veille/ })).toBeVisible();
    await expect(page.getByRole('menuitem', { name: /Routine d’Agent/ })).toBeVisible();
    await page.screenshot({ path: 'test-results/routines/new-menu.png' });
    await page.keyboard.press('Escape');

    await page.getByRole('tab', { name: 'Modèles' }).click();
    await expect(page.getByText('Surveiller un sujet', { exact: true }).first()).toBeVisible();
    await page.screenshot({ path: 'test-results/routines/templates.png' });

    // The Agent routine form, laid out as Claude's « Nouvelle routine ».
    await page.getByRole('button', { name: 'Nouvelle routine' }).click();
    await page.getByRole('menuitem', { name: /Routine d’Agent/ }).click();
    await expect(page.locator('#routine-name')).toBeVisible();
    await expect(page.locator('#routine-task')).toBeVisible();
    await expect(page.locator('#routine-every')).toHaveValue('weekdays');
    await expect(page.getByText('En semaine à 09:00')).toBeVisible();
    // Connecteurs comes first, as on Claude's form; the bench has no Agent, so none is offered.
    await expect(page.getByRole('tab', { name: /Connecteurs/ })).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByText('Cet Agent n’a aucun connecteur.', { exact: false })).toBeVisible();
    await page.getByRole('tab', { name: 'Notifications' }).click();
    await expect(page.getByText('Me notifier lorsque cette routine se termine')).toBeVisible();
    await page.getByRole('tab', { name: 'Comportement' }).click();
    // « Ajouter un autre déclencheur » : a folder event waits for a folder, the API does not.
    await page.getByRole('button', { name: 'Ajouter un autre déclencheur' }).click();
    await expect(page.getByRole('button', { name: /Document ajouté au dossier/ })).toBeDisabled();
    await expect(page.getByRole('button', { name: /Appeler via l’API/ })).toBeEnabled();
    await page.keyboard.press('Escape');
    await page.locator('#routine-every').selectOption('once');
    await expect(page.locator('input#routine-date')).toBeVisible();
    await page.screenshot({ path: 'test-results/routines/form.png', fullPage: true });
    await page.getByRole('button', { name: 'Annuler' }).click();
    await expect(page.getByRole('heading', { level: 1, name: 'Routines' })).toBeVisible();

    expect(errors).toEqual([]);
  });

  test('Routines: an admin prepares a template that appears in Modèles', async ({ page }) => {
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('console', (message) => { if (message.type() === 'error') errors.push(message.text()); });

    const admin = await page.goto('/admin/routine-templates');
    expect(admin?.status() ?? 500).toBeLessThan(500);
    // Only the showcase bench signs in an administrator; otherwise the page is refused.
    if (!page.url().includes('/admin/routine-templates')) { return; }

    await expect(page.getByRole('heading', { level: 1, name: 'Modèles de routine' })).toBeVisible();
    await page.getByRole('button', { name: 'Nouveau modèle' }).click();
    await page.locator('#template-name').fill('Briefing du matin');
    await page.locator('#template-description').fill('Vos e-mails et votre agenda en un résumé.');
    await page.locator('#template-task').fill('Résume ma matinée en cinq lignes.');
    await page.locator('#template-icon').selectOption('sun');
    await page.getByRole('button', { name: 'Enregistrer' }).click();
    await expect(page.getByText('Briefing du matin')).toBeVisible();
    await page.screenshot({ path: 'test-results/routines/admin-templates.png' });

    await page.goto('/app/routines');
    await page.getByRole('tab', { name: 'Modèles' }).click();
    await expect(page.getByText('Briefing du matin')).toBeVisible();
    await page.screenshot({ path: 'test-results/routines/templates-admin.png' });
    await page.getByText('Briefing du matin').click();
    await expect(page.locator('#routine-name')).toHaveValue('Briefing du matin');
    await expect(page.locator('#routine-task')).toHaveValue('Résume ma matinée en cinq lignes.');

    expect(errors).toEqual([]);
  });

  // 24/09 : les textes sont écrits en anglais et le français vient du catalogue.
  test('an English account reads Routines in English, a French one still in French', async ({ page, baseURL }) => {
    try {
      await setLanguage(page, baseURL, 'en-US');
      await page.goto('/app/routines');
      await expect(page.getByRole('tab', { name: 'Yours' })).toHaveAttribute('aria-selected', 'true');
      await page.getByRole('button', { name: 'New routine' }).click();
      await expect(page.getByRole('menuitem', { name: /Agent routine/ })).toBeVisible();
      await page.keyboard.press('Escape');
      await page.getByRole('tab', { name: 'Templates' }).click();
      await expect(page.getByText('Monitor a topic', { exact: true }).first()).toBeVisible();
      await page.screenshot({ path: 'test-results/routines/templates-en.png' });
    } finally {
      await setLanguage(page, baseURL, 'fr-FR');
    }

    await page.goto('/app/routines');
    await expect(page.getByRole('tab', { name: 'Les vôtres' })).toHaveAttribute('aria-selected', 'true');
    await page.getByRole('tab', { name: 'Modèles' }).click();
    await expect(page.getByText('Surveiller un sujet', { exact: true }).first()).toBeVisible();
  });
});
