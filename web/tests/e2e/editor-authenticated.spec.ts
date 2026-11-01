import { mkdir } from 'node:fs/promises';
import path from 'node:path';

import { expect, test, type Page } from '@playwright/test';

/**
 * The document editor, used the way a person uses it: type, insert a block
 * with "/", format a selection, comment it, take an AI draft, undo, reload.
 * What is asserted is what reaches the server and what comes back from it.
 */
const outputDir = process.env.AVATAWORK_EDITOR_SHOTS
  ?? path.join('test-results', 'editor-authenticated');

const surface = '.avata-editor-surface .ProseMirror';

async function shot(page: Page, name: string) {
  await page.waitForTimeout(350);
  await page.screenshot({ path: path.join(outputDir, `${name}.png`), fullPage: false });
}

async function selectText(page: Page, text: string) {
  // A real selection, made in the page as a drag would.
  await page.evaluate(({ root, needle }) => {
    const walker = document.createTreeWalker(document.querySelector(root)!, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) {
      const node = walker.currentNode as Text;
      const at = node.data.indexOf(needle);
      if (at >= 0) {
        const range = document.createRange();
        range.setStart(node, at);
        range.setEnd(node, at + needle.length);
        (document.querySelector(root) as HTMLElement).focus();
        const selection = window.getSelection()!;
        selection.removeAllRanges();
        selection.addRange(range);
        return;
      }
    }
    throw new Error(`Text not found: ${needle}`);
  }, { root: surface, needle: text });
  await page.waitForTimeout(250);
}

test.describe('document editor', () => {
  test.beforeAll(async () => {
    await mkdir(outputDir, { recursive: true });
  });

  // The account's language is shared with the French scenarios that run
  // before: these checks ask for English first.
  test.beforeEach(async ({ page, baseURL }) => {
    await page.goto('/app/library/documents', { waitUntil: 'domcontentloaded' });
    const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
    const response = await page.request.put('/api/account', {
      headers: { Origin: baseURL ?? '', 'X-CSRF-Token': csrf },
      data: { language: 'en-US' },
    });
    expect(response.ok()).toBe(true);
  });

  test('writes, formats, comments and saves a document on the new engine', async ({ page }) => {
    test.setTimeout(180_000);
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));
    page.on('console', (message) => {
      if (message.type() === 'error') {
        errors.push(message.text());
      }
    });

    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/app/library/documents', { waitUntil: 'domcontentloaded' });

    const baseURL = new URL(page.url()).origin;
    const csrf = decodeURIComponent(
      (await page.context().cookies()).find(cookie => cookie.name === 'csrf')?.value ?? '',
    );
    const headers = { Origin: baseURL, 'X-CSRF-Token': csrf };
    const created = await page.request.post('/api/editor/documents', {
      headers,
      data: {
        title: 'Note de cadrage',
        content: [
          '# Objectifs', '',
          'Un paragraphe de contexte pour voir la typographie du document.', '',
          '## Livrables', '',
          '- Premier livrable', '- Second livrable', '',
          '- [x] Brief validé', '- [ ] Maquettes à livrer', '',
          '> Une citation pour le filet.',
        ].join('\n'),
      },
    });
    expect(created.status(), await created.text()).toBe(201);
    const documentId = (await created.json()).id;
    // The save that writes a given text, not whichever one is in flight. Only
    // what it writes: the body also carries the text it was based on, so after
    // an undo the undo's own save still holds the text the redo brings back.
    const saved = (text: string) => page.waitForResponse(response => (
      response.url().endsWith(`/api/editor/documents/${documentId}`)
      && response.request().method() === 'PATCH'
      && JSON.stringify(response.request().postDataJSON().editor_value).includes(text)
    ), { timeout: 20_000 });

    await page.goto(`/app/editor/${documentId}`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator(surface)).toContainText('Objectifs', { timeout: 20_000 });
    await expect(page.locator(`${surface} h1`)).toHaveText('Objectifs');
    await expect(page.locator(`${surface} ul[data-type="taskList"] li[data-checked="true"] > div`)).toHaveText('Brief validé');
    await shot(page, '01-document');

    // Typing saves, and what is saved is the block format the server knows.
    await page.locator(`${surface} p`, { hasText: 'Un paragraphe de contexte' }).click();
    await page.waitForTimeout(150);
    await page.keyboard.press('End');
    const firstSave = saved('Une phrase ajoutée.');
    await page.keyboard.type(' Une phrase ajoutée.');
    const payload = (await firstSave).request().postDataJSON();
    expect(payload.editor_value.blocks.map((block: any) => block.type)).toEqual([
      'header', 'paragraph', 'header', 'list', 'checklist', 'quote',
    ]);
    expect(payload.editor_value.blocks.every((block: any) => typeof block.id === 'string' && block.id !== '')).toBe(true);
    expect(payload.editor_value.blocks[4].data.items).toEqual([
      { text: 'Brief validé', checked: true },
      { text: 'Maquettes à livrer', checked: false },
    ]);
    expect(payload.content).toContain('Une phrase ajoutée.');

    // "/" lists the blocks, filtered as one types; Enter inserts.
    await page.keyboard.press('Enter');
    await page.keyboard.type('/');
    await expect(page.locator('.avata-editor-menu')).toBeVisible();
    await shot(page, '02-slash-menu');
    await page.keyboard.type('tabl');
    await expect(page.locator('.avata-editor-menu .avata-editor-menu-item')).toHaveCount(1);
    const tableSave = saved('Montant');
    await page.keyboard.press('Enter');
    await expect(page.locator(`${surface} table`)).toBeVisible();
    await page.keyboard.type('Poste');
    await page.keyboard.press('Tab');
    await page.keyboard.type('Montant');
    const withTable = await tableSave;
    expect(withTable.status()).toBe(200);
    expect(
      withTable.request().postDataJSON().editor_value.blocks
        .find((block: any) => block.type === 'table').data.content[0],
    ).toEqual(['Poste', 'Montant', '']);
    await shot(page, '03-table');

    // A selection brings the toolbar; Bold marks the text.
    await selectText(page, 'typographie');
    await expect(page.locator('.avata-editor-bubble')).toBeVisible();
    await shot(page, '04-selection-toolbar');
    await page.locator('.avata-editor-bubble .ti-bold').click();
    await expect(page.locator(`${surface} strong`)).toHaveText('typographie');

    // A comment anchors on the selection and shows in the rail.
    await selectText(page, 'Premier livrable');
    await page.locator('.avata-editor-bubble .ti-message-plus').click();
    await expect(page.locator('.avata-editor-comment-composer')).toBeVisible();
    await page.locator('.avata-editor-comment-composer textarea').fill('À préciser avec le client.');
    await page.locator('.avata-editor-comment-composer .avata-editor-comment-submit').click();
    await expect(page.locator(`${surface} .avata-editor-comment-marker`)).toHaveText('Premier livrable');
    await expect(page.locator('.avata-editor-comment-bubble .avata-editor-comment-count')).toHaveText('1');
    await shot(page, '05-comment');
    await page.keyboard.press('Escape');

    // The marker is paint, not content: it follows the text and is never saved.
    await page.locator(`${surface} li`, { hasText: 'Premier livrable' }).click();
    await page.waitForTimeout(150);
    await page.keyboard.press('Home');
    const markerSave = saved('Tout Premier livrable');
    await page.keyboard.type('Tout ');
    const afterComment = (await markerSave).request().postDataJSON();
    expect(JSON.stringify(afterComment.editor_value)).not.toContain('avata-editor-comment-marker');
    await expect(page.locator(`${surface} .avata-editor-comment-marker`)).toHaveText('Premier livrable');
    await page.keyboard.press('Escape');

    // The block handle opens the block's menu.
    await page.locator(`${surface} h2`).hover();
    await page.locator('.avata-editor-gutter-button[draggable="true"]').click();
    await expect(page.locator('.avata-editor-menu')).toBeVisible();
    await shot(page, '06-block-menu');
    await page.keyboard.press('Escape');

    // The same handle drags the block: the quote goes above the first heading and back.
    // (The table sits in its scrolling wrapper, a div.)
    const order = () => page.locator(`${surface} > *`).evaluateAll(
      nodes => nodes.map(node => node.tagName.toLowerCase()).filter(tag => tag !== 'p'),
    );
    expect(await order()).toEqual(['h1', 'div', 'h2', 'ul', 'ul', 'blockquote']);
    await page.locator(`${surface} blockquote`).hover();
    await page.locator('.avata-editor-gutter-button[draggable="true"]').dragTo(
      page.locator(`${surface} h1`),
      { targetPosition: { x: 40, y: 2 } },
    );
    await expect.poll(order).toEqual(['blockquote', 'h1', 'div', 'h2', 'ul', 'ul']);
    await page.locator('button[\\@click="undo()"]').click();
    await expect.poll(order).toEqual(['h1', 'div', 'h2', 'ul', 'ul', 'blockquote']);

    // Ask AI keeps the selection in view; a draft shows in place and is
    // written only when accepted, as one step undo takes back.
    await selectText(page, 'Une citation pour le filet.');
    await page.locator('.avata-editor-bubble .avata-editor-bubble-lead').click();
    await expect(page.locator('.avata-editor-ai-popover')).toBeVisible();
    await expect(page.locator(`${surface} .avata-editor-ai-selection`)).toHaveText('Une citation pour le filet.');
    await page.evaluate(() => {
      let element: any = document.querySelector('.avata-editor');
      while (element && !element._x_dataStack?.[0]?.renderAiDraft) {
        element = element.parentElement;
      }
      const component = element._x_dataStack[0];
      component.aiAction = 'improve';
      component.aiResult = 'Une citation **réécrite** par le brouillon.';
      component.aiStatus = 'done';
      // The draft opens on its word-by-word changes (e17): read it as it will be written.
      component.aiShowChanges = false;
      component.renderAiDraft(component.aiResult);
    });
    await expect(page.locator(`${surface} .avata-editor-ai-draft`)).toHaveText('Une citation réécrite par le brouillon.');
    await expect(page.locator(`${surface} blockquote`)).toContainText('Une citation pour le filet.');
    await shot(page, '07-ai-draft');
    const draftSave = saved('brouillon');
    await page.locator('.avata-editor-ai-draft-action.primary').click();
    await expect(page.locator(`${surface} blockquote`)).toHaveText('Une citation réécrite par le brouillon.');
    await expect(page.locator(`${surface} blockquote strong`)).toHaveText('réécrite');
    expect((await draftSave).status()).toBe(200);

    const undo = page.locator('button[\\@click="undo()"]');
    await expect(undo).toBeEnabled();
    await undo.click();
    await expect(page.locator(`${surface} blockquote`)).toHaveText('Une citation pour le filet.');
    const redoSave = saved('brouillon');
    await page.locator('button[\\@click="redo()"]').click();
    await expect(page.locator(`${surface} blockquote`)).toHaveText('Une citation réécrite par le brouillon.');
    expect((await redoSave).status()).toBe(200);

    // Everything comes back from the server as it was left.
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.locator(surface)).toContainText('Une phrase ajoutée.', { timeout: 20_000 });
    await expect(page.locator(`${surface} strong`).first()).toHaveText('typographie');
    await expect(page.locator(`${surface} table td`).first()).toHaveText('Poste');
    await expect(page.locator(`${surface} blockquote`)).toHaveText('Une citation réécrite par le brouillon.');
    await expect(page.locator(`${surface} ul[data-type="taskList"] li[data-checked="true"] > div`)).toHaveText('Brief validé');
    await expect(page.locator(`${surface} .avata-editor-comment-marker`)).toHaveText('Premier livrable');
    await shot(page, '08-reloaded');

    // Leaving right after writing loses nothing, whether the save was still
    // waiting or on its way: the next page takes the writing back, and the
    // server ends up with it.
    await page.locator(`${surface} blockquote`).click();
    await page.keyboard.press('End');
    await page.keyboard.type(' Gardée.');
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.locator(`${surface} blockquote`)).toHaveText('Une citation réécrite par le brouillon. Gardée.', { timeout: 20_000 });
    await expect.poll(async () => JSON.stringify(
      (await (await page.request.get(`/api/editor/documents/${documentId}`)).json()).editor.value,
    ), { timeout: 20_000 }).toContain('Gardée.');

    await page.emulateMedia({ colorScheme: 'dark' });
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.locator(surface)).toContainText('Objectifs', { timeout: 20_000 });
    await selectText(page, 'typographie');
    await shot(page, '09-dark');

    // On a phone the text keeps most of the width.
    await page.setViewportSize({ width: 375, height: 812 });
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.locator(surface)).toContainText('Objectifs', { timeout: 20_000 });
    const column = await page.locator(`${surface} p`).first().boundingBox();
    expect(column!.width).toBeGreaterThan(260);
    await shot(page, '09b-phone');

    // The side chat waits behind a button, and opens as a sheet.
    await expect(page.locator('.avata-editor-chat')).toBeHidden();
    await page.locator('.avata-editor-chat-toggle').click();
    await expect(page.locator('.avata-editor-chat')).toBeVisible();
    await page.waitForTimeout(400);
    await shot(page, '09c-phone-chat');
    await page.locator('.avata-editor-chat-close').click();
    await expect(page.locator('.avata-editor-chat')).toBeHidden();

    // A reload cuts the presence call in flight: that one is the test's doing.
    const real = errors.filter(error => !error.includes('Failed to fetch'));
    expect(real, real.join('\n')).toEqual([]);
  });

  test('document editor: a client presentation only offers what its readers can show', async ({ page }) => {
    test.setTimeout(120_000);
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));
    page.on('console', (message) => {
      if (message.type() === 'error') {
        errors.push(message.text());
      }
    });

    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/app/library/documents', { waitUntil: 'domcontentloaded' });

    const baseURL = new URL(page.url()).origin;
    const csrf = decodeURIComponent(
      (await page.context().cookies()).find(cookie => cookie.name === 'csrf')?.value ?? '',
    );
    const headers = { Origin: baseURL, 'X-CSRF-Token': csrf };
    const folder = await page.request.post('/api/work-folders', {
      headers,
      data: { name: 'Client éditeur', type: 'client' },
    });
    expect(folder.ok(), await folder.text()).toBe(true);
    // The folder shows its "Present" button in the head bar.
    await page.goto(`/app/work-folders/${(await folder.json()).id}`, { waitUntil: 'domcontentloaded' });
    await page.locator('button:has(.ti-presentation):visible').first().click();
    await page.waitForURL(/\/app\/presentations\//, { timeout: 30_000 });
    const presentationId = page.url().split('/app/presentations/')[1].split(/[?#]/)[0];
    await expect(page.locator(`${surface} h1, ${surface} h2`).first()).toBeVisible({ timeout: 20_000 });

    // A new presentation offers a way to start.
    await expect(page.locator('.avata-editor-start')).toBeVisible();
    await expect(page.locator('.avata-editor-start-card').first()).toBeVisible();
    await shot(page, '10a-presentation-start');

    // The caret at the end of the heading, as a click there would leave it.
    await page.evaluate((root) => {
      const heading = document.querySelector(root)!.querySelector('h1, h2')!;
      (document.querySelector(root) as HTMLElement).focus();
      const range = document.createRange();
      range.selectNodeContents(heading);
      range.collapse(false);
      window.getSelection()!.removeAllRanges();
      window.getSelection()!.addRange(range);
    }, surface);
    await page.waitForTimeout(250);
    await page.keyboard.press('Enter');
    await page.keyboard.type('/');
    const menu = page.locator('.avata-editor-menu');
    await expect(menu).toBeVisible();
    // The folder's assets and the AI, then text, three headings, two lists
    // and quote: no table, code, checklist or divider.
    await expect(menu.locator('.avata-editor-menu-item')).toHaveCount(9);
    await expect(menu.locator('.avata-editor-menu-item .ti-photo')).toHaveCount(1);
    await expect(menu.locator('.avata-editor-menu-item .ti-sparkles')).toHaveCount(1);
    await expect(menu.locator('.ti-table, .ti-code, .ti-list-check, .ti-separator')).toHaveCount(0);
    await shot(page, '10-presentation-slash');

    const save = page.waitForResponse(response => (
      response.url().endsWith(`/api/presentations/${presentationId}`)
      && response.request().method() === 'PATCH'
      && JSON.stringify(response.request().postDataJSON()).includes('Une remarque pour le client.')
    ), { timeout: 20_000 });
    await menu.locator('.avata-editor-menu-item', { has: page.locator('.ti-quote') }).click();
    await page.keyboard.type('Une remarque pour le client.');
    const response = await save;
    expect(response.status()).toBe(200);
    const blocks = response.request().postDataJSON().content.blocks;
    expect(blocks[blocks.length - 1]).toMatchObject({
      type: 'quote',
      data: { text: 'Une remarque pour le client.' },
    });
    expect(blocks.every((block: any) => typeof block.id === 'string' && block.id !== '')).toBe(true);

    // The head bar's undo is the editor's own.
    const undo = page.locator('button[\\@click="undo()"]');
    await expect(undo).toBeEnabled();
    await shot(page, '11-presentation');

    // A template adds its parts under the title, one title only, with grey
    // hints where the example text used to be.
    const applied = await page.request.post(`/api/presentations/${presentationId}/template`, {
      headers,
      data: { template: 'project_presentation' },
    });
    expect(applied.ok(), await applied.text()).toBe(true);
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.locator(`${surface} p[data-hint]`).first()).toBeVisible({ timeout: 20_000 });
    await expect(page.locator(`${surface} h1`)).toHaveCount(1);
    await shot(page, '11b-presentation-template');

    // "/ Ask AI" opens its request under the line, the caret in it.
    await page.locator(`${surface} p[data-hint]`).first().click();
    await page.keyboard.type('/');
    await expect(menu).toBeVisible();
    await menu.locator('.avata-editor-menu-item', { has: page.locator('.ti-sparkles') }).click();
    const writer = page.locator('.avata-editor-ai-popover.is-anchored');
    await expect(writer).toBeVisible();
    await expect(writer.locator('input')).toBeFocused();
    await shot(page, '11c-presentation-ask-ai');
    await page.keyboard.press('Escape');
    await expect(writer).toBeHidden();

    // The client's page, seen before anything is published or sent.
    await page.goto(`/app/presentations/${presentationId}?preview=1`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('#client-presentation-public-root h1')).toHaveCount(1, { timeout: 20_000 });
    // The template's parts are there: leaving the editor did not write its
    // older text back. Their unwritten hints are not.
    await expect(page.locator('.client-presentation-body h2')).toHaveCount(3);
    await expect(page.locator('.client-presentation-body p:empty')).toHaveCount(0);
    await expect(page.locator('main .ti-eye').first()).toBeVisible();
    await shot(page, '11d-client-preview');

    expect(errors, errors.join('\n')).toEqual([]);
  });

  test('document editor: a blank page offers the AI, a file or a template', async ({ page }) => {
    test.setTimeout(120_000);
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));

    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/app/library/documents', { waitUntil: 'domcontentloaded' });
    const baseURL = new URL(page.url()).origin;
    const csrf = decodeURIComponent(
      (await page.context().cookies()).find(cookie => cookie.name === 'csrf')?.value ?? '',
    );
    const created = await page.request.post('/api/editor/documents', {
      headers: { Origin: baseURL, 'X-CSRF-Token': csrf },
      data: { title: null, content: '' },
    });
    expect(created.status(), await created.text()).toBe(201);
    const documentId = (await created.json()).id;

    await page.goto(`/app/editor/${documentId}`, { waitUntil: 'domcontentloaded' });
    const start = page.locator('.avata-editor-start');
    await expect(start).toBeVisible({ timeout: 20_000 });
    await expect(start.locator('.avata-editor-start-card')).toHaveCount(5);
    await shot(page, '14-document-start');

    // A template: its headings, and grey hints that saving keeps.
    const saved = page.waitForResponse(response => (
      response.url().endsWith(`/api/editor/documents/${documentId}`)
      && response.request().method() === 'PATCH'
    ), { timeout: 20_000 });
    // The project brief can fill itself from the folder: it says so, with its price, before anything runs (e15).
    await start.locator('.avata-editor-start-card').nth(2).click();
    const fill = page.locator('modal-element[name="editor-template-fill"]');
    await expect(fill.getByText('What the AI will do')).toBeVisible();
    await shot(page, '15a-document-template-fill');
    await fill.getByRole('button', { name: 'Just the structure' }).click();
    await expect(start).toBeHidden();
    await expect(page.locator(`${surface} h1[data-hint]`)).toBeVisible();
    await expect(page.locator(`${surface} p[data-hint]`).first()).toBeVisible();
    const blocks = (await saved).request().postDataJSON().editor_value.blocks;
    expect(blocks.some((block: any) => block.data.text === '' && block.data.hint)).toBe(true);
    await shot(page, '15-document-template');

    // The title typed over its hint names the document.
    const named = page.waitForResponse(response => (
      response.url().endsWith(`/api/editor/documents/${documentId}`)
      && response.request().method() === 'PATCH'
      && response.request().postDataJSON().title === 'Lancement Dunia'
    ), { timeout: 20_000 });
    await page.keyboard.type('Lancement Dunia');
    expect((await named).status()).toBe(200);

    expect(errors, errors.join('\n')).toEqual([]);
  });

  test('document editor: a media of the Library shows in the Presenter\'s card and "/" offers the Library', async ({ page }) => {
    test.setTimeout(120_000);
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));

    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/app/library/documents', { waitUntil: 'domcontentloaded' });
    const baseURL = new URL(page.url()).origin;
    const csrf = decodeURIComponent(
      (await page.context().cookies()).find(cookie => cookie.name === 'csrf')?.value ?? '',
    );
    const headers = { Origin: baseURL, 'X-CSRF-Token': csrf };
    const created = await page.request.post('/api/editor/documents', {
      headers,
      data: { title: 'Médias du brief', content: 'Avant les médias.' },
    });
    expect(created.status(), await created.text()).toBe(201);
    const documentId = (await created.json()).id;
    const current = await (await page.request.get(`/api/editor/documents/${documentId}`)).json();

    // Two media blocks as the editor stores them; the image's file is gone.
    // No content sent: the server writes the Markdown the agent reads.
    const written = await page.request.patch(`/api/editor/documents/${documentId}`, {
      headers,
      data: {
        editor_value: {
          time: Date.now(),
          version: '2.0.0',
          blocks: [
            { id: 'intro', type: 'paragraph', data: { text: 'Avant les médias.' } },
            { id: 'voice', type: 'avataworkAsset', data: { asset_id: 'library:e2e-voice', asset_type: 'audio', presentation_mode: 'media', title: 'Voix off', preview_url: '/e2e-missing/voix.mp3' } },
            { id: 'visual', type: 'avataworkAsset', data: { asset_id: 'library:e2e-visual', asset_type: 'image', presentation_mode: 'media', title: 'Visuel', preview_url: '/e2e-missing/visuel.png', snapshot: { secret: 'not kept' } } },
          ],
        },
        editor_version: current.editor.version,
      },
    });
    expect(written.status(), await written.text()).toBe(200);
    const stored = await (await page.request.get(`/api/editor/documents/${documentId}`)).json();
    expect(stored.editor.value.blocks.map((block: any) => block.type)).toEqual(['paragraph', 'avataworkAsset', 'avataworkAsset']);
    expect(JSON.stringify(stored.editor.value)).not.toContain('not kept');
    // What the agent reads: the media by name.
    expect(stored.content).toContain('[Voix off](/e2e-missing/voix.mp3)');
    expect(stored.content).toContain('![Visuel](/e2e-missing/visuel.png)');

    await page.goto(`/app/editor/${documentId}`, { waitUntil: 'domcontentloaded' });
    // Files that are gone show as quiet cards, never a broken image or a
    // player spinning forever.
    const voice = page.locator(`${surface} .avata-presentation-asset--audio`);
    await expect(voice.locator('.ti-music-off')).toBeVisible({ timeout: 20_000 });
    await expect(voice.locator('x-wave')).toHaveCount(0);
    const visual = page.locator(`${surface} .avata-presentation-asset--image`);
    await expect(visual.locator('.ti-photo-off')).toBeVisible();
    await expect(visual.locator('img')).toHaveCount(0);
    await shot(page, '16-document-media');

    // "/" in a new line offers the Library, in the studios' picker.
    await page.locator(`${surface} p`).first().click();
    await page.keyboard.press('End');
    await page.keyboard.press('Enter');
    // The bench account reads English: « From the Library ».
    await page.keyboard.type('/library');
    await page.keyboard.press('Enter');
    await expect(page.locator('modal-element[name="editor-library"] form')).toBeVisible();
    await shot(page, '17-document-library-picker');

    expect(errors, errors.join('\n')).toEqual([]);
  });

  test('document editor: what the assistant writes shows at once and undoes in one step', async ({ page }) => {
    test.setTimeout(120_000);
    const errors: string[] = [];
    page.on('pageerror', error => errors.push(error.message));

    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/app/library/documents', { waitUntil: 'domcontentloaded' });
    const baseURL = new URL(page.url()).origin;
    const csrf = decodeURIComponent(
      (await page.context().cookies()).find(cookie => cookie.name === 'csrf')?.value ?? '',
    );
    const headers = { Origin: baseURL, 'X-CSRF-Token': csrf };
    const created = await page.request.post('/api/editor/documents', {
      headers,
      // No title: the document takes the one of its opening heading.
      data: { title: null, content: '# Plan\n\nUne introduction terne.\n\n## Budget\n\nÀ définir.' },
    });
    expect(created.status(), await created.text()).toBe(201);
    const documentId = (await created.json()).id;

    await page.goto(`/app/editor/${documentId}`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator(surface)).toContainText('Une introduction terne.', { timeout: 20_000 });
    // The page names its blocks and saves them once, as it does on the first edit.
    await page.locator(`${surface} h2`).click();
    await page.keyboard.press('End');
    const named = page.waitForResponse(response => response.request().method() === 'PATCH'
      && response.url().endsWith(`/api/editor/documents/${documentId}`));
    await page.keyboard.type(' prévisionnel');
    const firstSave = await named;
    expect(firstSave.status()).toBe(200);
    expect(firstSave.request().postDataJSON().title).toBe('Plan');
    await page.waitForTimeout(300);

    // Renaming the heading renames the document, until the person names it.
    await page.locator(`${surface} h1`).click();
    await page.keyboard.press('End');
    const renamed = page.waitForResponse(response => response.request().method() === 'PATCH'
      && response.url().endsWith(`/api/editor/documents/${documentId}`)
      && response.request().postDataJSON().title === 'Plan de lancement');
    await page.keyboard.type(' de lancement');
    expect((await renamed).status()).toBe(200);
    await page.waitForTimeout(300);

    // The assistant's tool writes on the server (here, the same write made
    // through the API), then the side chat tells the page what it changed.
    const current = await (await page.request.get(`/api/editor/documents/${documentId}`)).json();
    const blocks = current.editor.value.blocks;
    const intro = blocks[1];
    const rewritten = [
      blocks[0],
      { ...intro, data: { text: 'Dunia arrive en novembre : une gamme qui <b>réveille</b> les sens.' } },
      ...blocks.slice(2),
      { id: 'next-steps', type: 'header', data: { text: 'Prochaines étapes', level: 2 } },
    ];
    const written = await page.request.patch(`/api/editor/documents/${documentId}`, {
      headers,
      data: {
        content: '',
        editor_value: { time: Date.now(), blocks: rewritten, version: '2.0.0' },
        editor_version: current.editor.version,
      },
    });
    expect(written.status(), await written.text()).toBe(200);
    await page.evaluate(({ id, changed }) => window.dispatchEvent(new CustomEvent('editor-document-agent-edit', {
      detail: { success: true, document_id: id, changed_block_ids: changed, summary: 'Introduction réécrite, prochaines étapes ajoutées.' },
    })), { id: documentId, changed: [intro.id, 'next-steps'] });

    await expect(page.locator(`${surface} p`).first()).toHaveText('Dunia arrive en novembre : une gamme qui réveille les sens.');
    await expect(page.locator(`${surface} h2`).last()).toHaveText('Prochaines étapes');
    await expect(page.locator(`${surface} .avata-editor-agent-written`)).toHaveCount(2);
    await expect(page.getByText('Introduction réécrite, prochaines étapes ajoutées.')).toBeVisible();
    await shot(page, '12-agent-wrote');

    // Who wrote what. The write above went through the API as this person,
    // so the server names them; the assistant's own tool names the assistant,
    // which is what the page is given here.
    await page.locator(`${surface} h2`).first().hover();
    // The reader's own block: no mark beside it.
    await expect(page.locator('.avata-editor-gutter-mark')).toBeHidden();
    await page.locator('.avata-editor-gutter-button[draggable="true"]').click();
    await expect(page.locator('.avata-editor-menu-caption')).toContainText('Release');
    await page.keyboard.press('Escape');
    await page.evaluate((ids) => {
      let element: any = document.querySelector('.avata-editor');
      while (element && !element._x_dataStack?.[0]?.renderAttribution) {
        element = element.parentElement;
      }
      const component = element._x_dataStack[0];
      ids.forEach((id: string) => {
        component.document.editor.authors[id] = { kind: 'agent', name: null, at: new Date(Date.now() - 300000).toISOString() };
      });
      // And a block someone else wrote.
      const budget = component.editor.allBlocks().find(({ node }: any) => node.textContent.startsWith('Budget'));
      component.document.editor.authors[budget.node.attrs.blockId] = {
        kind: 'user', user_id: 'someone-else', name: 'Marie Dupont', at: new Date(Date.now() - 7200000).toISOString(),
      };
      component.renderCommentBubbles();
    }, [intro.id, 'next-steps']);
    await expect(page.locator(`${surface} .avata-editor-by-agent`)).toHaveCount(2);
    // Hovered, a block says who wrote it: someone else's initials, the assistant's mark.
    await page.locator(`${surface} h2`, { hasText: 'Budget' }).hover();
    await expect(page.locator('.avata-editor-gutter-mark')).toHaveText('MD');
    await page.locator('.avata-editor-gutter-mark').hover();
    await expect(page.locator('[data-tippy-root]')).toContainText('Written by Marie Dupont · 2 hours ago');
    await shot(page, '13b-author-initials');
    await page.locator(`${surface} p`).first().hover();
    await expect(page.locator('.avata-editor-gutter-mark .ti-sparkles')).toBeVisible();
    await page.mouse.move(1200, 600);
    await page.waitForTimeout(3_000);
    await shot(page, '13a-margin-marks');
    await page.locator(`${surface} p`).first().hover();
    await page.locator('.avata-editor-gutter-button[draggable="true"]').click();
    await expect(page.locator('.avata-editor-menu-caption')).toHaveText(/^Written by the assistant · 5 minutes ago$/);
    await page.waitForTimeout(3_000);
    await shot(page, '13-written-by-assistant');
    await page.keyboard.press('Escape');

    // One step back takes the whole of the assistant's change away, and that is saved.
    const reverted = page.waitForResponse(response => response.request().method() === 'PATCH'
      && response.url().endsWith(`/api/editor/documents/${documentId}`)
      && JSON.stringify(response.request().postDataJSON()).includes('Une introduction terne.'));
    await page.locator('button[\\@click="undo()"]').click();
    await expect(page.locator(`${surface} p`).first()).toHaveText('Une introduction terne.');
    await expect(page.locator(`${surface} h2`)).toHaveCount(1);
    expect((await reverted).status()).toBe(200);
    // The person's own save now names them: the margin mark goes.
    await expect(page.locator(`${surface} .avata-editor-by-agent`)).toHaveCount(0);

    expect(errors, errors.join('\n')).toEqual([]);
  });
});
