import { expect, test } from '@playwright/test';

/**
 * Un parcours authentifié sur un téléphone.
 *
 * Ce que le bureau ne montre pas : la barre latérale du suivi est masquée
 * sous `xl`, et un sélecteur de repli prend sa place. Un composeur hors de
 * l'écran, une commande inatteignable au pouce, une page qui déborde — rien
 * de cela ne se voit dans un navigateur large.
 *
 * Ce projet passe avant les autres scénarios authentifiés : ceux-ci dépensent
 * le crédit de l'espace, et un refus de crédits ne dirait rien de l'écran.
 */
test.describe.serial('parcours mobile authentifié', () => {
  /** Ce qui déborde à l'horizontale se voit tout de suite sur un téléphone. */
  const overflow = (page: import('@playwright/test').Page) =>
    page.evaluate(
      () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
    );

  // Le compte du banc est créé en anglais ; les libellés vérifiés ici sont
  // ceux du catalogue français, donc on demande le français d'abord, et on
  // rend l'anglais ensuite : les scénarios suivants partagent ce compte.
  const setLanguage = async (page: import('@playwright/test').Page, baseURL: string | undefined, language: string) => {
    const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
    const response = await page.request.put('/api/account', {
      headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf },
      data: { language },
    });
    expect(response.ok()).toBe(true);
  };
  test.beforeEach(async ({ page, baseURL }) => {
    await page.goto('/app/chat');
    await setLanguage(page, baseURL, 'fr-FR');
  });
  test.afterEach(async ({ page, baseURL }) => setLanguage(page, baseURL, 'en-US'));

  test('le chat se tient dans un écran de téléphone et répond', async ({ page }) => {
    await page.goto('/app/chat');

    const composer = page.getByTestId('chat-compose-input');
    const send = page.getByTestId('chat-compose-submit');
    await expect(composer).toBeVisible({ timeout: 60_000 });

    // Au pouce : le champ et le bouton d'envoi sont dans l'écran, pas au-delà.
    const viewport = page.viewportSize()!;
    for (const control of [composer, send]) {
      const box = await control.boundingBox();
      expect(box, 'la commande doit exister à l’écran').not.toBeNull();
      expect(box!.x).toBeGreaterThanOrEqual(0);
      expect(box!.x + box!.width).toBeLessThanOrEqual(viewport.width + 1);
    }

    expect(await overflow(page), 'la page ne doit pas défiler latéralement')
      .toBeLessThanOrEqual(1);

    // V5's x-composer-input mounts its editor on demand; `data-idle` says it has.
    await expect(composer).toHaveAttribute('data-idle', '', { timeout: 30_000 });
    await composer.getByRole('textbox').fill('Bonjour depuis un téléphone.');
    await expect(composer).toHaveJSProperty('value', 'Bonjour depuis un téléphone.');
    await send.click();

    // Le fournisseur déterministe du banc répond toujours la même phrase.
    await expect(page.getByText('Release E2E assistant response.', { exact: false }))
      .toBeVisible({ timeout: 90_000 });

    expect(await overflow(page), 'la réponse ne doit pas élargir la page')
      .toBeLessThanOrEqual(1);

    // Le suivi prend tout l'écran sur téléphone puis rend exactement le fil.
    const chatPath = new URL(page.url()).pathname;
    expect(chatPath).toMatch(/^\/app\/chat\/[0-9a-f-]{36}$/i);
    // Sa seule porte est la pile des Agents de l'en-tête, qui n'apparaît
    // qu'avec un Agent dans la conversation (25/09) ; le fournisseur du banc
    // ne répond que du texte, donc on ouvre le panneau comme le fait la pile.
    // ponytail: la porte elle-même n'est pas touchée ; à ajouter quand le banc saura lancer un Agent depuis le chat.
    await page.evaluate(() => (window as any).sidebar.open('work'));
    const workPane = page.locator('#sidebar');
    await expect(workPane).toBeVisible();
    const paneBox = await workPane.boundingBox();
    expect(paneBox).not.toBeNull();
    expect(paneBox!.x).toBeGreaterThanOrEqual(-1);
    expect(paneBox!.width).toBeGreaterThanOrEqual(viewport.width - 1);
    await workPane.getByRole('button', { name: 'Fermer' }).click();
    await expect(workPane).toBeHidden();
    await expect(composer).toBeVisible();

    // Chaque Studio garde une sortie explicite vers la conversation d'origine.
    // Le banc de release ferme les Studios (son budget de crédits reste exact) ;
    // seul le banc vitrine ouvre Image et Vidéo, et aucun n'ouvre le Studio visuel.
    const studios = process.env.AVATAWORK_E2E_SHOWCASE === '1' ? ['imagine', 'video'] : [];
    for (const studio of studios) {
      await page.goto(`/app/${studio}?return=${chatPath.split('/').pop()}`);
      const returnLink = page.getByRole('link', { name: 'Retour au chat' });
      await expect(returnLink).toBeVisible({ timeout: 60_000 });
      const returnBox = await returnLink.boundingBox();
      expect(returnBox).not.toBeNull();
      expect(returnBox!.height).toBeGreaterThanOrEqual(44);
      await returnLink.click();
      await expect(page).toHaveURL(new RegExp(`${chatPath}$`));
      await expect(composer).toBeVisible();
    }
  });

  test('les automatismes restent ouvrables sans la barre latérale', async ({ page }) => {
    await page.goto('/app/missions');

    // Le panneau de droite de la coque (Details) est masqué sous `lg`.
    await expect(page.locator('#sidebar')).toBeHidden();

    // Le menu mobile de V5, où les lancements sont les Recents.
    await page.getByTestId('mobile-nav-toggle').click();
    await expect(page.locator('html')).toHaveAttribute('data-mobile-menu', 'nav', { timeout: 30_000 });

    expect(await overflow(page), 'la page ne doit pas défiler latéralement')
      .toBeLessThanOrEqual(1);
  });
});
