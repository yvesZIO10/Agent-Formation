import { mkdir } from 'node:fs/promises';
import path from 'node:path';

import { expect, test } from '@playwright/test';

/**
 * The share panel's member picker (23/10): each member as a person -- picture
 * or initials, name, then email dimmed (the search by email is in tests/js). The bench
 * workspace has one member, so the panel's list is filled in from here.
 */
const outputDir = path.join('test-results', 'share-members');

const members = [
    { id: '00000000-0000-4000-8000-000000000101', name: 'Florencia KY', email: 'florencia@example.test', avatar: null },
    { id: '00000000-0000-4000-8000-000000000102', name: 'Hussein Sow', email: 'dembel@example.test', avatar: null },
    { id: '00000000-0000-4000-8000-000000000103', name: 'Marc-Aurèle AGLEBE', email: 'marc.aurele@example.test', avatar: null },
    { id: '00000000-0000-4000-8000-000000000104', name: 'Sora X', email: 'sora@example.test', avatar: null },
];

test.describe.serial('share members', () => {
    test.skip(process.env.AVATAWORK_E2E_SHOWCASE !== '1', 'showcase bench only');

    test('lists workspace members as people', async ({ page }) => {
        await mkdir(outputDir, { recursive: true });
        const errors: string[] = [];
        page.on('pageerror', error => errors.push(error.message));

        await page.goto('/app/work-folders', { waitUntil: 'domcontentloaded' });
        const baseURL = new URL(page.url()).origin;
        const csrf = decodeURIComponent((await page.context().cookies()).find(c => c.name === 'csrf')?.value ?? '');
        // A team (27/10): the panel opens from its « Add a member » button.
        const created = await page.request.post('/api/work-folders', {
            headers: { Origin: baseURL, 'X-CSRF-Token': csrf },
            data: { name: `Share members ${Date.now()}`, type: 'team' },
        });
        expect(created.ok(), await created.text()).toBe(true);
        const id = (await created.json()).id;

        await page.route('**/api/access/**', async route => {
            if (route.request().method() !== 'GET') return route.continue();
            const response = await route.fetch();
            const state = await response.json();
            await route.fulfill({ response, json: { ...state, workspace_members: [...(state.workspace_members || []), ...members] } });
        });

        for (const [file, size] of [['01-members-desktop', { width: 1440, height: 900 }], ['02-members-phone', { width: 412, height: 915 }]] as const) {
            await page.setViewportSize(size);
            await page.goto(`/app/work-folders/${id}`, { waitUntil: 'domcontentloaded' });
            await page.getByRole('button', { name: 'Add a member' }).click({ timeout: 30_000 });

            // 27/10: a list to tick, searched by name or email, several added at once.
            const picker = page.getByRole('button', { name: 'Workspace member' });
            await expect(picker).toBeVisible({ timeout: 15_000 });
            await expect(picker).toContainText('Select members');
            await picker.click();

            const menu = page.locator('.menu[data-open="true"]', { has: page.locator('input[type="search"]') });
            await expect(menu.getByText('sora@example.test')).toBeVisible();
            // Little room under the field, near the window's bottom: the list opens upward, inside the screen.
            await expect(menu).toHaveClass(/menu-tl/);
            const box = await menu.boundingBox();
            expect(box!.y + box!.height).toBeLessThanOrEqual(size.height);
            await expect(menu.locator('x-avatar').first()).toBeVisible();
            await menu.locator('label', { hasText: 'Florencia KY' }).click();
            await menu.locator('label', { hasText: 'Sora X' }).click();
            await expect(picker).toContainText('Florencia KY, Sora X');
            await menu.locator('input[type="search"]').fill('dembel');
            await expect(menu.locator('label', { hasText: 'Hussein Sow' })).toBeVisible();
            await expect(menu.locator('label', { hasText: 'Sora X' })).toBeHidden();
            await page.screenshot({ path: path.join(outputDir, `${file}.png`) });

            await page.keyboard.press('Escape');
        }

        expect(errors).toEqual([]);
    });
});
