import { expect, test } from '@playwright/test';

// Trou n°11 : une Routine chaque mois ou chaque trimestre, le jour choisi ou le dernier.
test('The routine form offers every month and every quarter, with the day, and says when it runs', async ({ page, baseURL }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));

  await page.goto('/app/routines');
  const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
  await page.request.put('/api/account', { headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf }, data: { language: 'fr-FR' } });
  await page.reload();

  await page.getByRole('button', { name: 'Nouvelle routine' }).click();
  await page.getByRole('menuitem', { name: /Routine d’Agent/ }).click();
  await page.locator('#routine-every').selectOption('month', { force: true });
  await page.locator('#routine-month-day').selectOption('5', { force: true });
  await expect(page.getByText('Le 5 de chaque mois à 09:00')).toBeVisible();
  await page.screenshot({ path: 'test-results/monthly-routines/1-chaque-mois.png' });

  await page.locator('#routine-month-day').selectOption({ label: 'Dernier jour' }, { force: true });
  await expect(page.getByText('Le dernier jour de chaque mois à 09:00')).toBeVisible();

  await page.locator('#routine-every').selectOption('quarter', { force: true });
  await expect(page.getByText('Le dernier jour de chaque trimestre (mars, juin, septembre, décembre) à 09:00')).toBeVisible();
  await page.locator('#routine-month-day').selectOption('5', { force: true });
  await expect(page.getByText('Le 5 janvier, avril, juillet et octobre à 09:00')).toBeVisible();
  await page.screenshot({ path: 'test-results/monthly-routines/2-chaque-trimestre.png' });
  expect(errors).toEqual([]);
});
