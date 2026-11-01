import { expect, it, vi } from 'vitest';

const { stores, open } = vi.hoisted(() => ({ stores: {}, open: vi.fn() }));
vi.mock('alpinejs', () => ({ default: { store: (name, value) => { stores[name] = value; }, data: vi.fn() } }));
vi.mock('../../resources/assets/js/base/translate.js', () => ({ __: text => text }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: { error: vi.fn(), success: vi.fn() } }));
vi.mock('../../resources/assets/js/base/sidebar.js', () => ({ default: { hasPane: () => true, open } }));
vi.mock('../../resources/assets/js/app/markdown.js', () => ({ markdownToHtml: text => text }));

import { canvasView } from '../../resources/assets/js/app/canvas.js';

it('previews an Agent image in the chat right panel without creating a document', () => {
    vi.stubGlobal('document', { documentElement: { dataset: {} } });
    canvasView();
    const canvas = stores.canvas;
    canvas.openMedia({ kind: 'image', name: 'plan.png', url: 'https://cdn.example.test/plan.png' });
    expect(canvas.artifact).toMatchObject({ title: 'plan.png', format: 'image', media: { kind: 'image', url: 'https://cdn.example.test/plan.png' } });
    expect(canvas.artifact.id).toBeUndefined();
    expect(open).toHaveBeenCalledWith('canvas');
    vi.unstubAllGlobals();
});
