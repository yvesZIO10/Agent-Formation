import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({
  data: vi.fn(),
  get: vi.fn(),
}));

vi.mock('alpinejs', () => ({
  default: { data: mocks.data },
}));

vi.mock('../../resources/assets/js/app/api.js', () => ({
  default: { get: mocks.get },
}));

vi.mock('../../resources/assets/js/base/toast.js', () => ({
  toast: { success: vi.fn(), error: vi.fn() },
}));

vi.mock('../../resources/assets/js/base/translate.js', () => ({
  __: (message) => message,
}));

import { workFolderView } from '../../resources/assets/js/app/work-folder.js';

const folder = { id: 'folder-1', type: 'project', name: 'Launch' };

const response = (taskTitle) => ({
  data: {
    collections: {
      items: { data: [], has_more: false, next_cursor: null },
      folder_links: { data: [], has_more: false, next_cursor: null },
      children: { data: [], has_more: false, next_cursor: null },
      child_open_tasks: { data: [], has_more: false, next_cursor: null },
      siblings: { data: [folder], has_more: false, next_cursor: null },
      contacts: { data: [], has_more: false, next_cursor: null },
      tasks: {
        data: [{ id: `task-${taskTitle}`, title: taskTitle, links: [{ id: 'link-1' }] }],
        has_more: true,
        next_cursor: 'opaque',
      },
      visual_studio_projects: { data: [], has_more: false, next_cursor: null },
    },
  },
});

const component = () => {
  workFolderView();
  const registration = mocks.data.mock.calls.find(([name]) => name === 'workFolderDetail');
  return registration[1](folder, { overviewEnabled: true, visualStudioEnabled: true });
};

describe('work folder overview loading', () => {
  beforeEach(() => {
    mocks.data.mockClear();
    mocks.get.mockReset();
  });

  it('hydrates the first screen and task links with one request', async () => {
    mocks.get.mockResolvedValue(response('Current'));
    const state = component();

    await state.fetchOverview();

    expect(mocks.get).toHaveBeenCalledTimes(1);
    expect(mocks.get).toHaveBeenCalledWith(
      '/work-folders/folder-1/overview',
      { limit: 20 },
      expect.objectContaining({ signal: expect.any(AbortSignal) }),
    );
    expect(state.tasks[0].title).toBe('Current');
    expect(state.taskLinks['task-Current']).toEqual([{ id: 'link-1' }]);
    expect(state.collectionMeta.tasks).toEqual({ hasMore: true, nextCursor: 'opaque' });
  });

  it('aborts and ignores an older response', async () => {
    const pending = [];
    mocks.get.mockImplementation(() => new Promise((resolve) => pending.push(resolve)));
    const state = component();

    const first = state.fetchOverview();
    const firstSignal = mocks.get.mock.calls[0][2].signal;
    const second = state.fetchOverview();

    expect(firstSignal.aborted).toBe(true);

    pending[1](response('Newest'));
    await second;
    pending[0](response('Stale'));
    await first;

    expect(state.tasks[0].title).toBe('Newest');
  });
});
