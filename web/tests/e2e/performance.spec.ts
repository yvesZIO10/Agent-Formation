import { expect, test, type Page } from '@playwright/test';

const baseUrl = process.env.AVATAWORK_E2E_BASE_URL ?? 'http://avatawork.localhost';
const authJwt = process.env.AVATAWORK_E2E_JWT;
const authCookieName = process.env.AVATAWORK_E2E_COOKIE_NAME ?? 'user';
const workFolderId = process.env.AVATAWORK_E2E_WORK_FOLDER_ID;
const secondWorkFolderId = process.env.AVATAWORK_E2E_SECOND_WORK_FOLDER_ID;

test.beforeEach(async ({ context }) => {
  if (!authJwt) {
    return;
  }

  await context.addCookies([{
    name: authCookieName,
    value: authJwt,
    url: baseUrl,
    httpOnly: true,
    sameSite: 'Lax',
  }]);
});

async function gotoAppOrSkip(page: Page, path: string) {
  try {
    const response = await page.goto(new URL(path, baseUrl).href, { waitUntil: 'domcontentloaded' });
    if (!response || response.status() >= 500 || page.url().includes('/login')) {
      test.skip(true, `Authenticated application unavailable for ${path}.`);
    }
  } catch {
    test.skip(true, `Application unavailable at ${baseUrl}.`);
  }
}

function overviewPayload(folder: string, marker: string) {
  const collection = (data: unknown[] = []) => ({ data, has_more: false, next_cursor: null });
  return {
    object: 'work_folder_overview',
    folder_id: folder,
    collections: {
      items: collection([{ id: marker, title: marker, type: 'note' }]),
      folder_links: collection(),
      children: collection(),
      child_open_tasks: collection(),
      siblings: collection(),
      contacts: collection(),
      tasks: collection(),
      visual_studio_projects: collection(),
    },
  };
}

function cssTimeListMaxMilliseconds(value: string): number {
  const durations = value.split(',').map((duration) => {
    const match = /^([+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?)(ms|s)$/i.exec(duration.trim());
    if (!match) {
      throw new Error(`Unsupported CSS duration: ${duration}`);
    }

    const milliseconds = Number(match[1]);
    return match[2].toLowerCase() === 's' ? milliseconds * 1_000 : milliseconds;
  });

  return Math.max(...durations);
}

test.describe('performance-critical journeys', () => {
  test('Work Folder keeps its SSR shell usable while one overview request resolves', async ({ page }) => {
    test.skip(!workFolderId, 'AVATAWORK_E2E_WORK_FOLDER_ID is required.');

    const businessRequests: string[] = [];
    let releaseOverview = () => {};
    const overviewGate = new Promise<void>((resolve) => {
      releaseOverview = resolve;
    });

    page.on('request', (request) => {
      const url = new URL(request.url());
      if (url.pathname.startsWith(`/api/work-folders/${workFolderId}`)) {
        businessRequests.push(url.pathname);
      }
    });
    await page.route(`**/api/work-folders/${workFolderId}/overview**`, async (route) => {
      await overviewGate;
      await route.continue();
    });

    await gotoAppOrSkip(page, `/app/work-folders/${workFolderId}`);
    const island = page.locator('[x-data^="workFolderDetail"]');
    await expect(island).toBeVisible();
    await expect(island.locator('h1')).toBeVisible();
    await expect(island.locator('[data-work-folder-skeleton]')).toBeVisible();

    releaseOverview();
    await expect(island.locator('[data-work-folder-skeleton]')).toBeHidden({ timeout: 15_000 });
    expect(businessRequests.length).toBeLessThanOrEqual(2);
    expect(businessRequests.filter((url) => url.endsWith('/overview'))).toHaveLength(1);
  });

  test('a late Work Folder response can never replace the latest selection', async ({ page }) => {
    test.skip(!workFolderId || !secondWorkFolderId, 'Two Work Folder ids are required.');
    await gotoAppOrSkip(page, `/app/work-folders/${workFolderId}`);
    // The folder page's component is the page's own (V5 tool page), started
    // with Alpine rather than hydrated later as an island.
    await expect.poll(() => page.evaluate(() => {
      const root = document.querySelector('[x-data^="workFolderDetail"]') as HTMLElement | null;
      return Boolean(root && (window as any).Alpine?.$data(root)?.folder);
    })).toBe(true);

    await page.route(`**/api/work-folders/${workFolderId}/overview**`, async (route) => {
      await new Promise((resolve) => setTimeout(resolve, 300));
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(overviewPayload(workFolderId!, 'older-response')) });
    });
    await page.route(`**/api/work-folders/${secondWorkFolderId}/overview**`, async (route) => {
      await new Promise((resolve) => setTimeout(resolve, 20));
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(overviewPayload(secondWorkFolderId!, 'latest-response')) });
    });

    await page.evaluate(({ first, second }) => {
      const root = document.querySelector('[x-data^="workFolderDetail"]') as HTMLElement;
      const state = (window as any).Alpine.$data(root);
      state.folder.id = first;
      void state.fetchOverview();
      state.folder.id = second;
      void state.fetchOverview();
    }, { first: workFolderId, second: secondWorkFolderId });

    await expect.poll(() => page.evaluate(() => {
      const root = document.querySelector('[x-data^="workFolderDetail"]') as HTMLElement;
      return (window as any).Alpine.$data(root).items[0]?.title;
    })).toBe('latest-response');
  });

  test('reduced motion removes decorative durations', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    try {
      await page.goto(new URL('/login', baseUrl).href, { waitUntil: 'domcontentloaded' });
    } catch {
      test.skip(true, `Application unavailable at ${baseUrl}.`);
    }

    const durations = await page.evaluate(() => {
      const probe = document.createElement('div');
      probe.style.transition = 'transform 2s';
      probe.style.animation = 'avatawork-view-fade-in 2s';
      document.body.appendChild(probe);
      const style = getComputedStyle(probe);
      return { transition: style.transitionDuration, animation: style.animationDuration };
    });
    const maxDurationMilliseconds = Math.max(
      cssTimeListMaxMilliseconds(durations.transition),
      cssTimeListMaxMilliseconds(durations.animation),
    );
    expect(maxDurationMilliseconds).toBeLessThanOrEqual(0.1);
  });

  test('dashboard startup does not request heavy feature chunks', async ({ page }) => {
    const scripts: string[] = [];
    page.on('request', (request) => {
      if (request.resourceType() === 'script') {
        scripts.push(request.url());
      }
    });
    await gotoAppOrSkip(page, '/app');
    await page.waitForLoadState('networkidle');

    expect(scripts.join('\n')).not.toMatch(/(?:editor|visual-studio|chat|apexcharts)[^/]*\.js/i);
  });

  test('marked navigation links prefetch after user intent', async ({ page }) => {
    await page.addInitScript(() => {
      (window as any).__avataworkPrefetches = [];
      document.addEventListener('DOMContentLoaded', () => {
        new MutationObserver((mutations) => {
          for (const mutation of mutations) {
            for (const node of mutation.addedNodes) {
              if (node instanceof HTMLLinkElement && node.rel === 'prefetch') {
                (window as any).__avataworkPrefetches.push(node.href);
              }
            }
          }
        }).observe(document.head, { childList: true });
      });
    });
    await gotoAppOrSkip(page, '/app');

    const link = page.locator('a[data-prefetch]').filter({ visible: true }).first();
    if (await link.count() === 0) {
      test.skip(true, 'No visible prefetch link on this shell.');
    }
    const target = await link.evaluate((element) => (element as HTMLAnchorElement).href);
    await link.hover();
    await expect.poll(() => page.evaluate(() => (window as any).__avataworkPrefetches)).toContain(target);
  });

  test('same-origin navigation preserves the page in the back-forward cache', async ({ page }) => {
    await gotoAppOrSkip(page, '/app');
    const originalUrl = page.url();
    const links = page.locator('a[data-prefetch]:visible');
    let destination: ReturnType<Page['locator']> | null = null;
    for (let index = 0; index < await links.count(); index += 1) {
      const candidate = links.nth(index);
      const href = await candidate.evaluate((element) => (element as HTMLAnchorElement).href);
      if (href !== originalUrl && new URL(href).origin === new URL(originalUrl).origin) {
        destination = candidate;
        break;
      }
    }
    if (!destination) {
      test.skip(true, 'No distinct same-origin navigation link is visible.');
    }

    const marker = `bfcache-${Date.now()}`;
    await page.evaluate((value) => {
      (window as any).__avataworkBfcacheProbe = value;
    }, marker);
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
      destination!.click(),
    ]);
    await page.goBack({ waitUntil: 'domcontentloaded' });
    await expect(page).toHaveURL(originalUrl);
    await expect.poll(() => page.evaluate(() => (window as any).__avataworkBfcacheProbe)).toBe(marker);
  });
});
