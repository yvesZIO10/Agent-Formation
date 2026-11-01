import { readFile } from 'node:fs/promises';

import { describe, expect, it, vi } from 'vitest';

import NoSkippedPlaywrightReporter
  from '../../scripts/no-skipped-playwright-reporter.mjs';

describe('release E2E gates', () => {
  it('contains no static skip or fixme in the mandatory release specs', async () => {
    const sources = await Promise.all([
      readFile('tests/e2e/release-public.spec.ts', 'utf8'),
      readFile('tests/e2e/release-authenticated.setup.ts', 'utf8'),
      readFile('tests/e2e/release-authenticated.spec.ts', 'utf8'),
    ]);

    for (const source of sources) {
      expect(source).not.toMatch(
        /\b(?:test|describe)\s*\.\s*(?:skip|fixme)\b/,
      );
    }
  });

  it('turns a runtime skip into a failed Playwright run', () => {
    const reporter = new NoSkippedPlaywrightReporter();
    const write = vi.spyOn(process.stderr, 'write').mockReturnValue(true);

    reporter.onTestEnd(
      { titlePath: () => ['release', 'mandatory check'] },
      { status: 'skipped' },
    );

    expect(reporter.onEnd()).toEqual({ status: 'failed' });
    expect(write).toHaveBeenCalledWith(
      expect.stringContaining('mandatory check'),
    );
    write.mockRestore();
  });

  it('keeps reduced motion in the mandatory browser suite', async () => {
    const source = await readFile(
      'tests/e2e/release-public.spec.ts',
      'utf8',
    );

    expect(source).toContain(
      "page.emulateMedia({ reducedMotion: 'reduce' })",
    );
    expect(source).toContain(
      'cssTimeListMaxMilliseconds(durations.transition)',
    );
    expect(source).toContain(
      'expect(maxDurationMilliseconds).toBeLessThanOrEqual(0.1)',
    );
  });

  it('does not alter a run without skipped tests', () => {
    const reporter = new NoSkippedPlaywrightReporter();

    expect(reporter.onEnd()).toBeUndefined();
  });
});
