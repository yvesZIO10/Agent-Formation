import { readFileSync } from 'node:fs';

import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({
  data: vi.fn(),
  get: vi.fn(),
  post: vi.fn(),
  toastError: vi.fn(),
  toastSuccess: vi.fn(),
}));

vi.mock('alpinejs', () => ({
  default: { data: mocks.data },
}));

vi.mock('../../resources/assets/js/app/api.js', () => ({
  default: {
    get: mocks.get,
    post: mocks.post,
  },
}));

vi.mock('../../resources/assets/js/base/toast.js', () => ({
  toast: {
    error: mocks.toastError,
    success: mocks.toastSuccess,
  },
}));

vi.mock('../../resources/assets/js/base/translate.js', () => ({
  __: (message) => message,
}));

import {
  isWebImportJobActive,
  webImportRequestFingerprint,
  workFolderView,
} from '../../resources/assets/js/app/work-folder.js';

const folder = { id: 'folder-1', type: 'project', name: 'Launch' };
const uuids = [
  '00000000-0000-4000-8000-000000000001',
  '00000000-0000-4000-8000-000000000002',
  '00000000-0000-4000-8000-000000000003',
  '00000000-0000-4000-8000-000000000004',
  '00000000-0000-4000-8000-000000000005',
];

const storage = () => {
  const values = new Map();

  return {
    getItem: vi.fn((key) => values.get(key) ?? null),
    setItem: vi.fn((key, value) => values.set(key, String(value))),
    removeItem: vi.fn((key) => values.delete(key)),
  };
};

const component = () => {
  workFolderView();
  const registration = mocks.data.mock.calls.find(
    ([name]) => name === 'workFolderDetail'
  );
  const state = registration[1](
    folder,
    { overviewEnabled: true, visualStudioEnabled: true }
  );
  state.fetchLinks = vi.fn();

  return state;
};

describe('work folder Web import durability', () => {
  let localStorage;
  let nextUuid;

  beforeEach(() => {
    Object.values(mocks).forEach((mock) => mock.mockReset());
    localStorage = storage();
    nextUuid = [...uuids];
    vi.stubGlobal('crypto', {
      randomUUID: vi.fn(() => nextUuid.shift()),
    });
    vi.stubGlobal('window', {
      localStorage,
      modal: {
        close: vi.fn(),
        open: vi.fn(),
      },
    });
  });

  it('uses a stable compact fingerprint without retaining request URLs', () => {
    const first = webImportRequestFingerprint('preview', {
      url: 'https://example.com/private?token=secret',
      limit: 25,
    });
    const reordered = webImportRequestFingerprint('preview', {
      limit: 25,
      url: 'https://example.com/private?token=secret',
    });
    const changed = webImportRequestFingerprint('preview', {
      limit: 50,
      url: 'https://example.com/private?token=secret',
    });

    expect(first).toBe(reordered);
    expect(first).not.toBe(changed);
    expect(first).not.toContain('example.com');
    expect(first).not.toContain('secret');
  });

  it('reuses a preview UUID after a network failure and rotates it after success', async () => {
    const state = component();
    state.webImportModel.url = 'https://example.com';
    mocks.post
      .mockRejectedValueOnce(new Error('network down'))
      .mockResolvedValueOnce({ data: { links: [] } })
      .mockResolvedValueOnce({ data: { links: [] } });

    await expect(state.previewWebImport()).rejects.toThrow('network down');
    const firstKey = mocks.post.mock.calls[0][2]
      .headers['Idempotency-Key'];

    await state.previewWebImport();
    const retryKey = mocks.post.mock.calls[1][2]
      .headers['Idempotency-Key'];
    expect(retryKey).toBe(firstKey);

    await state.previewWebImport();
    const nextOperationKey = mocks.post.mock.calls[2][2]
      .headers['Idempotency-Key'];
    expect(nextOperationKey).not.toBe(firstKey);
  });

  it('keeps a crawl UUID and job through blocked credits, then clears both only on completion', async () => {
    const state = component();
    state.webImportModel.url = 'https://example.com';
    state.pollWebImportJob = vi.fn();
    mocks.post
      .mockRejectedValueOnce(new Error('response lost'))
      .mockResolvedValueOnce({
        data: { id: 'job-1', status: 'launching' },
      })
      .mockResolvedValueOnce({
        data: { id: 'job-2', status: 'running' },
      });

    await expect(state.startBackgroundWebImport())
      .rejects.toThrow('response lost');
    const firstKey = mocks.post.mock.calls[0][2]
      .headers['Idempotency-Key'];

    await state.startBackgroundWebImport();
    const retryKey = mocks.post.mock.calls[1][2]
      .headers['Idempotency-Key'];
    expect(retryKey).toBe(firstKey);
    expect(state.pollWebImportJob).toHaveBeenCalledOnce();

    mocks.toastSuccess.mockReset();
    state.applyWebImportJobState({
      id: 'job-1',
      status: 'blocked_credits',
    });
    expect(mocks.toastSuccess).not.toHaveBeenCalled();
    expect(mocks.toastError).toHaveBeenCalledOnce();
    expect(
      localStorage.getItem(state.webImportJobKey())
    ).not.toBeNull();
    expect(
      localStorage.getItem(
        state.webImportIdempotencyStorageKey('crawl')
      )
    ).not.toBeNull();

    state.pollWebImportJob.mockReset();
    mocks.get.mockResolvedValueOnce({
      data: { id: 'job-1', status: 'running' },
    });
    await state.resumeBlockedWebImport();
    expect(state.pollWebImportJob).toHaveBeenCalledOnce();

    state.applyWebImportJobState({
      id: 'job-1',
      status: 'completed',
      imported_count: 1,
    });
    expect(localStorage.getItem(state.webImportJobKey())).toBeNull();
    expect(
      localStorage.getItem(
        state.webImportIdempotencyStorageKey('crawl')
      )
    ).toBeNull();

    await state.startBackgroundWebImport();
    const nextOperationKey = mocks.post.mock.calls[2][2]
      .headers['Idempotency-Key'];
    expect(nextOperationKey).not.toBe(firstKey);
  });

  it('gives selected imports their own UUID and completes it on a durable response', async () => {
    const state = component();
    state.webImportModel.url = 'https://example.com';
    state.webImportSelectedUrls = ['https://example.com/page'];
    mocks.post.mockResolvedValue({
      data: {
        results: [{
          url: 'https://example.com/page',
          status: 'skipped',
          error_code: 'insufficient_credits',
        }],
      },
    });

    await state.importSelectedWebUrls();
    const firstKey = mocks.post.mock.calls[0][2]
      .headers['Idempotency-Key'];
    await state.importSelectedWebUrls();
    const nextKey = mocks.post.mock.calls[1][2]
      .headers['Idempotency-Key'];

    expect(firstKey).not.toBe(nextKey);
    expect(firstKey).toMatch(
      /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-8[0-9a-f]{3}-[0-9a-f]{12}$/
    );
  });

  it('treats launching as active and exposes the blocked-credit resume control', () => {
    expect(isWebImportJobActive({ status: 'pending' })).toBe(true);
    expect(isWebImportJobActive({ status: 'launching' })).toBe(true);
    expect(isWebImportJobActive({ status: 'running' })).toBe(true);
    expect(isWebImportJobActive({ status: 'blocked_credits' })).toBe(false);

    const template = readFileSync(
      new URL(
        '../../resources/views/templates/app/work-folder.twig',
        import.meta.url
      ),
      'utf8'
    );
    expect(template).toContain('@click="resumeBlockedWebImport()"');
    expect(template).toContain(
      'webImportJob?.status === \'blocked_credits\''
    );
    expect(template).toContain('webImportJobBlocksNewStart()');
  });
});
