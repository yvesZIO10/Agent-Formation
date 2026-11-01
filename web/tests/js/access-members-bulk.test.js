import { beforeEach, describe, expect, it, vi } from 'vitest';

const mocks = vi.hoisted(() => ({
  data: vi.fn(),
  get: vi.fn(),
  put: vi.fn(),
  success: vi.fn(),
  error: vi.fn(),
}));

vi.mock('alpinejs', () => ({ default: { data: mocks.data } }));
vi.mock('../../resources/assets/js/app/api', () => ({ default: { get: mocks.get, put: mocks.put } }));
vi.mock('../../resources/assets/js/base/toast', () => ({ toast: { success: mocks.success, error: mocks.error } }));

import { accessView } from '../../resources/assets/js/app/access.js';

const people = [
  { id: 'u1', name: 'Florencia KY', email: 'florencia@example.test' },
  { id: 'u2', name: 'Hussein Sow', email: 'dembel@example.test' },
  { id: 'u3', name: 'Sora X', email: 'sora@example.test' },
];

const panel = () => {
  globalThis.window = { dispatchEvent: vi.fn(), modal: { open: vi.fn() } };
  globalThis.CustomEvent = class { constructor(type, init) { this.type = type; this.detail = init?.detail; } };
  accessView();
  const factory = mocks.data.mock.calls.find(([name]) => name === 'resourceAccessPanel')[1];
  const state = factory('work_folder', 'team-1');
  state.state = {
    owner: { id: 'me' },
    access: { capabilities: ['SHARE'] },
    grants: { members: [] },
    workspace_members: [{ id: 'me', name: 'Moi' }, ...people],
  };
  state.can = () => true;
  return state;
};

// 27/10: several members ticked, then one « Add » gives them all the chosen role.
describe('share panel: several members at once', () => {
  beforeEach(() => vi.clearAllMocks());

  it('searches by name or email, ticks and names the choice', () => {
    const state = panel();
    state.memberQuery = 'dembel';
    expect(state.searchedMembers().map((m) => m.id)).toEqual(['u2']);
    state.memberQuery = '';
    state.toggleMember('u1');
    state.toggleMember('u3');
    expect(state.pickedLabel()).toBe('Florencia KY, Sora X');
    state.toggleMember('u2');
    expect(state.pickedLabel()).toBe('3 members selected');
    state.toggleMember('u2');
    expect(state.memberIds).toEqual(['u1', 'u3']);
  });

  it('adds every ticked member with the same role, and keeps those that failed ticked', async () => {
    const state = panel();
    mocks.get.mockResolvedValue({ data: { ...state.state, grants: { members: [{ user: people[0], role: 'EDITOR' }] } } });
    mocks.put.mockImplementation((url) => (url.endsWith('/u3') ? Promise.reject(new Error('no')) : Promise.resolve({})));
    state.memberRole = 'EDITOR';
    state.memberIds = ['u1', 'u3'];

    await state.addMembers();

    expect(mocks.put).toHaveBeenCalledWith('/access/work_folder/team-1/members/u1', { role: 'editor' }, { errorHandler: false });
    expect(mocks.put).toHaveBeenCalledWith('/access/work_folder/team-1/members/u3', { role: 'editor' }, { errorHandler: false });
    expect(state.memberIds).toEqual(['u3']);
    expect(mocks.success).toHaveBeenCalledWith('Member added.');
    expect(mocks.error).toHaveBeenCalledWith('Some members could not be added. They are still ticked: try again.');
    expect(state.saving).toBe(false);
  });
});
