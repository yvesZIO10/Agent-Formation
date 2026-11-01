import { mkdir } from 'node:fs/promises';
import path from 'node:path';

import { expect, test, type Page } from '@playwright/test';

/**
 * A batch in the Image studio (22/10): « 4× » and two formats show the total
 * cost, a batch dearer than the credits left does not start, and one that fits
 * sends eight ordinary requests, one per creation, each in its format.
 *
 * The generation endpoint answers from here: the bench has no image provider,
 * and each request is the one the studio has always sent, already covered by
 * the server's own tests.
 */
const outputDir = path.join('test-results', 'studio-batch');

async function studio(page: Page) {
    await page.goto('/app/imagine', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('form [contenteditable]').first()).toBeVisible({ timeout: 20_000 });
    await page.waitForTimeout(800);
}

/** The Alpine data of the Image studio. */
const data = `Alpine.$data(document.querySelector('form [contenteditable]').closest('[x-data]'))`;

test.describe.serial('studio batch', () => {
    test.skip(process.env.AVATAWORK_E2E_SHOWCASE !== '1', 'showcase bench only');

    test.beforeAll(async () => {
        await mkdir(outputDir, { recursive: true });
    });

    test('4 times in two formats: total cost, refusal, then eight creations', async ({ page }) => {
        const errors: string[] = [];
        page.on('pageerror', error => errors.push(error.message));

        const sent: Array<string | null> = [];
        await page.route('**/api/ai/images', async route => {
            const body = route.request().postData() || '';
            const ratio = body.match(/name="aspect_ratio"\r\n\r\n([^\r]+)/)?.[1] ?? null;
            const batch = body.match(/name="batch"\r\n\r\n([^\r]+)/)?.[1] ?? null;
            sent.push(ratio);
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({
                    id: `00000000-0000-4000-8000-${String(sent.length).padStart(12, '0')}`,
                    object: 'image', state: 1, params: { aspect_ratio: ratio, prompt: 'bottle', batch },
                    output_file: null, output_files: [], created_at: new Date().toISOString(),
                }),
            });
        });

        // The simulated creations are not in the bench's database: once opened,
        // the studio asks for them again, and gets them, finished, from here.
        await page.route('**/api/library/images/00000000-0000-4000-8000-*', async route => {
            const id = new URL(route.request().url()).pathname.split('/')[4];
            const picture = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="160" height="90"><rect width="160" height="90" fill="#8a9"/></svg>');
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({
                    id, object: 'image', state: 3, params: { prompt: 'bottle' }, meta: {}, input_files: [],
                    output_file: { url: picture, width: 160, height: 90 }, output_files: [], created_at: new Date().toISOString(),
                }),
            });
        });

        await page.route('**/api/generation-feedback/00000000-0000-4000-8000-*', route => route.fulfill({
            status: 200, contentType: 'application/json', body: JSON.stringify({ feedback: null }),
        }));

        await page.setViewportSize({ width: 1440, height: 900 });
        await studio(page);

        const field = await page.evaluate(`${data}.formatField()?.key || null`);
        expect(field, 'the default model offers a format').toBeTruthy();
        const options = await page.evaluate(`${data}.paramOptions(${data}.formatField()).map(o => o.value).slice(0, 2)`) as string[];

        // Typed until the studio holds it: on a busy machine the box may still be settling.
        await expect(async () => {
            if (await page.evaluate(`${data}.prompt`) !== 'A perfume bottle on black sand') {
                await page.evaluate(`${data}.prompt = null`);
                await page.locator('form [contenteditable]').first().click();
                await page.keyboard.type('A perfume bottle on black sand');
            }
            expect(await page.evaluate(`${data}.prompt`)).toBe('A perfume bottle on black sand');
        }).toPass({ timeout: 20_000 });

        // Two formats from the format chip, whose menu stays open.
        const chip = page.locator(`form button[aria-label="${await page.evaluate(`${data}.paramName(${data}.formatField())`)}"]`);
        await chip.click();
        const menu = page.locator('.menu[data-open="true"]');
        for (const value of options) {
            const label = await page.evaluate(`${data}.paramOptions(${data}.formatField()).find(o => o.value == ${JSON.stringify(value)}).label`) as string;
            await menu.getByRole('button', { name: label, exact: true }).click();
        }
        await expect(menu).toBeVisible();
        await page.screenshot({ path: path.join(outputDir, '01-formats-desktop.png') });
        await page.keyboard.press('Escape');
        await page.mouse.click(10, 10);

        // Four times.
        await page.getByRole('button', { name: 'Number of times' }).click();
        await page.locator('.menu[data-open="true"]').getByRole('button', { name: '4 times' }).click();
        await expect(page.getByText('· 8 creations')).toBeVisible();
        expect(await page.evaluate(`${data}.batchSize()`)).toBe(8);

        // The bench workspace holds one credit: the batch does not start.
        await page.evaluate(`Alpine.store('workspace').total_credit_count = 1`);
        await expect(page.locator('form button[type="submit"].size-8')).toBeDisabled();
        await page.screenshot({ path: path.join(outputDir, '02-refused-desktop.png') });
        expect(sent).toEqual([]);

        // With enough credits it sends eight requests, each in its format.
        await page.evaluate(`Alpine.store('workspace').total_credit_count = 1000000`);
        await page.locator('form button[type="submit"].size-8').click();
        await expect.poll(() => sent.length, { timeout: 20_000 }).toBe(8);
        expect(sent).toEqual([...options, ...options, ...options, ...options]);
        await expect(page.getByText('8 creations started.')).toBeVisible();
        // The box keeps its prompt, ready for another model (27/10).
        await expect(page.locator('form [contenteditable]').first()).toContainText('A perfume bottle on black sand');

        // The page stays put: the Créations tab shows the batch on one row.
        const row = page.locator('article').filter({ hasText: '8 creations' });
        await expect(row).toHaveCount(1);
        await expect(row.locator('button.rounded-2xl')).toHaveCount(8);
        // Two lines of four, each picture on the same line at the same height.
        const tops = await row.locator('button.rounded-2xl').evaluateAll(tiles => tiles.map(tile => Math.round(tile.getBoundingClientRect().top)));
        expect(new Set(tops).size).toBe(2);
        await page.screenshot({ path: path.join(outputDir, '03-launched-desktop.png') });

        // Once done, two of them picked for a montage: V5's rounded square, numbered.
        await page.evaluate(`${data}.creations.forEach((item, i) => {
            item.state = 3;
            item.output_file = { url: 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="1024" height="1024"><rect width="1024" height="1024" fill="hsl(' + i * 40 + ',45%,55%)"/></svg>'), width: 1024, height: 1024 };
        })`);
        const picks = row.locator('button[role="checkbox"]');
        await row.locator('button.rounded-2xl').first().hover();
        await expect(picks.first()).toBeVisible();
        await picks.nth(0).click();
        await picks.nth(2).click();
        await expect(picks.nth(0).locator('i')).toHaveClass(/ti-square-rounded-number-1-filled/);
        await expect(picks.nth(2).locator('i')).toHaveClass(/ti-square-rounded-number-2-filled/);
        await expect(picks.nth(1).locator('i')).toHaveClass(/ti-square-rounded(?!-)/);
        await page.mouse.move(5, 5);
        await page.screenshot({ path: path.join(outputDir, '05-montage-pick-desktop.png') });

        // An open creation shows ‹ › to page through the feed (27/10).
        await page.evaluate(`${data}.$store.montagePick.ids.splice(0)`);
        await row.locator('button.rounded-2xl').nth(1).click();
        const previous = page.getByRole('button', { name: 'Previous creation' });
        const next = page.getByRole('button', { name: 'Next creation' });
        await expect(previous).toBeVisible();
        await expect(next).toBeVisible();
        // The picture fits the screen, whole; a click opens it large (28/10).
        const picture = page.locator('main img.cursor-zoom-in').first();
        const box = await picture.boundingBox();
        expect(box && box.y + box.height).toBeLessThanOrEqual(900);
        await page.screenshot({ path: path.join(outputDir, '06-arrows-desktop.png') });
        await picture.click();
        await expect(page.locator('x-preview.open')).toBeVisible();
        await page.screenshot({ path: path.join(outputDir, '07-viewer-desktop.png') });

        // Zoom as far as one wants (28/10), and the page behind keeps still.
        const large = page.locator('x-preview.open .img');
        const at = await large.boundingBox();
        await page.mouse.move(at!.x + at!.width * 0.7, at!.y + at!.height * 0.4);
        for (let i = 0; i < 6; i++) await page.mouse.wheel(0, -300);
        await expect.poll(async () => parseInt(await page.locator('x-preview .zoom [data-zoom="reset"]').textContent() || '0', 10)).toBeGreaterThan(300);
        await page.screenshot({ path: path.join(outputDir, '08-viewer-zoom-desktop.png') });
        const behind = page.url();
        await page.keyboard.press('ArrowRight');
        await page.waitForTimeout(500);
        expect(page.url()).toBe(behind);
        await page.keyboard.press('Escape');
        await expect(page.locator('x-preview.open')).toHaveCount(0);
        const before = page.url();
        await next.click();
        await expect.poll(() => page.url()).not.toBe(before);

        // On a phone the same choices sit in the settings.
        await page.setViewportSize({ width: 412, height: 915 });
        await studio(page);
        await page.locator('form button i.ti-settings').first().click();
        await expect(page.getByText('Number of times').first()).toBeVisible();
        await expect(page.getByText('One or more formats').first()).toBeVisible();
        await page.screenshot({ path: path.join(outputDir, '04-settings-phone.png') });

        expect(errors).toEqual([]);
    });
});
