import { expect, test } from '@playwright/test';

test.describe('release-public', () => {
  test('serves the public shell and rejects invalid credentials generically', async ({
    page,
    request,
  }) => {
    const home = await request.get('/', { maxRedirects: 0 });
    expect([200, 302]).toContain(home.status());

    const login = await page.goto('/login', {
      waitUntil: 'domcontentloaded',
    });
    expect(login?.status()).toBe(200);
    await expect(page.locator('#password')).toHaveAttribute(
      'type',
      'password',
    );

    const invalid = await request.post('/api/auth/basic', {
      headers: {
        Origin: process.env.AVATAWORK_E2E_BASE_URL ?? '',
      },
      data: {
        email: 'unknown-release-user@example.test',
        password: 'Invalid-release-password-9!',
      },
    });
    expect(invalid.status()).toBe(401);
    expect(await invalid.text()).not.toContain('unknown-release-user');
  });

  test('reduced motion removes decorative durations', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    const response = await page.goto('/login', {
      waitUntil: 'domcontentloaded',
    });
    expect(response?.status()).toBe(200);

    const durations = await page.evaluate(() => {
      const probe = document.createElement('div');
      probe.style.transition = 'transform 2s';
      probe.style.animation = 'avatawork-view-fade-in 2s';
      document.body.appendChild(probe);
      const style = getComputedStyle(probe);

      return {
        transition: style.transitionDuration,
        animation: style.animationDuration,
      };
    });
    const maxDurationMilliseconds = Math.max(
      cssTimeListMaxMilliseconds(durations.transition),
      cssTimeListMaxMilliseconds(durations.animation),
    );

    expect(maxDurationMilliseconds).toBeLessThanOrEqual(0.1);
  });
});

function cssTimeListMaxMilliseconds(value: string): number {
  const durations = value.split(',').map((duration) => {
    const match = /^([+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?)(ms|s)$/i
      .exec(duration.trim());
    if (!match) {
      throw new Error(`Unsupported CSS duration: ${duration}`);
    }

    const milliseconds = Number(match[1]);

    return match[2].toLowerCase() === 's'
      ? milliseconds * 1_000
      : milliseconds;
  });

  return Math.max(...durations);
}
