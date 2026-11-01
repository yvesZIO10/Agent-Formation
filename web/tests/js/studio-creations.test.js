import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/app/api', () => ({ default: { get: vi.fn(() => new Promise(() => {})) } }));
vi.mock('../../resources/assets/js/base/toast.js', () => ({ toast: { show: vi.fn(), error: vi.fn() } }));

const { toolTemplates } = await import('../../resources/assets/js/app/templates.js');
const studioBatch = (await import('../../resources/assets/js/app/studio-batch.js')).studioBatchBindings();

/** The mixin as a studio holds it, with the tool's own select() stubbed. */
function studio(activeTab) {
    return {
        ...toolTemplates,
        activeTab,
        creations: [{ id: 'old', object: 'image', state: 3 }],
        creationsKind: 'images',
        _itemType: 'images',
        paging: { creations: { cursor: null, more: true } },
        $itemState: { inFlight: state => state === 2 },
        select: vi.fn(),
    };
}

describe('the Créations tab', () => {
    it('keeps a generation sent from the feed in the feed, on top', () => {
        const s = studio('creations');

        s.showGenerated({ id: 'new', object: 'image', state: 2 });

        expect(s.select).not.toHaveBeenCalled();
        expect(s.creations.map(i => i.id)).toEqual(['new', 'old']);
        s.stopFollowingCreations();
    });

    it('opens it as version 5 does anywhere else', () => {
        const s = studio(null);
        const item = { id: 'new', object: 'image', state: 2 };

        s.showGenerated(item);

        expect(s.select).toHaveBeenCalledWith(item);
        expect(s.creations.map(i => i.id)).toEqual(['old']);
    });

    it('replaces a row in place and ignores another kind', () => {
        const s = studio('creations');

        s.upsertCreation({ id: 'old', object: 'image', state: 4 });
        s.upsertCreation({ id: 'clip', object: 'video', state: 3 });

        expect(s.creations).toEqual([{ id: 'old', object: 'image', state: 4 }]);
    });
});

describe('a model the studio does not know', () => {
    it('reads a name off its key', () => {
        const s = studio(null);
        s.findAdapter = () => null;

        expect(s.creationModelLabel({ model: 'fal-ai/ideogram/v4' })).toBe('Ideogram V4');
        expect(s.creationModelLabel({ model: 'nano-banana-pro' })).toBe('Nano Banana Pro');
    });
});

// 22/10: a batch of the studios (studio-batch.js) reads as one row, in launch order.
describe('a batch in the Créations tab', () => {
    it('puts the creations of one batch side by side, and leaves the others alone', () => {
        const s = studio('creations');
        s.creations = [
            { id: 'b2', created_at: '2026-10-22T10:00:02Z', params: { batch: 'x', aspect_ratio: '9:16' } },
            { id: 'b1', created_at: '2026-10-22T10:00:01Z', params: { batch: 'x', aspect_ratio: '1:1' } },
            { id: 'solo', created_at: '2026-10-22T09:00:00Z', params: { aspect_ratio: '1:1' } },
        ];

        const rows = s.creationRows();

        expect(rows.map(row => row.items.map(item => item.id))).toEqual([['b1', 'b2'], ['solo']]);
        expect(rows[0].head.id).toBe('b1');
        expect(rows[0].ratios).toBe('1:1, 9:16');
    });

    it('lays a batch of pictures in lines of four, each as wide as its format asks', () => {
        const s = studio('creations');
        const formats = ['1:1', '16:9', '1:1', '16:9', '1:1', '16:9'];
        s.creations = formats.map((ratio, i) => ({ id: `b${i}`, object: 'image', created_at: `2026-10-22T10:00:0${i}Z`, params: { batch: 'x', aspect_ratio: ratio } }));
        s.creations[0].output_file = { width: 1024, height: 1024 };

        const [row] = s.creationRows();

        expect(row.justify).toBe(true);
        expect(row.lines.map(line => line.items.length)).toEqual([4, 2]);
        expect(row.lines[0].spacer).toBe(0);
        expect(row.lines[1].spacer).toBeCloseTo(2 * (3 + 3 * 16 / 9) / 6);
        expect(s.creationRatio(s.creations[1])).toBeCloseTo(16 / 9);
    });

    it('opens the tab on the batch instead of the first result alone', () => {
        const s = studio(null);
        s.selectTab = vi.fn(tab => { s.activeTab = tab; });
        s.$store = { recents: { add: vi.fn() } };
        Object.assign(s, { showBatch: studioBatch.showBatch });

        s.showBatch([{ id: 'r1', object: 'image', state: 2 }, { id: 'r2', object: 'image', state: 2 }]);

        expect(s.select).not.toHaveBeenCalled();
        expect(s.selectTab).toHaveBeenCalledWith('creations');
        expect(s.creations.map(i => i.id)).toEqual(['r1', 'r2', 'old']);
        expect(s.$store.recents.add).toHaveBeenCalledTimes(2);
        s.stopFollowingCreations();
    });
});

// 27/10: ← → page through the creations while one is open.
describe('the arrows while a creation is open', () => {
    function opened(id) {
        const s = studio('creations');
        s.creations = [{ id: 'c1' }, { id: 'c2' }, { id: 'c3' }];
        s.creationsLoaded = true;
        s.preview = { id };
        s.form = false;
        s.openCreation = vi.fn(item => { s.preview = item; });
        return s;
    }

    it('→ goes to the older one, ← to the newer one', async () => {
        const s = opened('c2');

        await s.stepCreation(1);
        expect(s.preview.id).toBe('c3');

        await s.stepCreation(-1);
        await s.stepCreation(-1);
        expect(s.preview.id).toBe('c1');

        await s.stepCreation(-1);
        expect(s.preview.id).toBe('c1');
    });

    it('opens the creation large in the viewer, paging through the feed of its kind', () => {
        const s = opened('c2');
        s.creations = [
            { id: 'c1', object: 'image', output_file: { url: 'https://cdn.test/1.png' } },
            { id: 'c2', object: 'image', output_file: { url: 'https://cdn.test/2.png' }, params: { prompt: 'vase' } },
            { id: 'v1', object: 'video', output_file: { url: 'https://cdn.test/v.mp4' } },
        ];
        s.preview = s.creations[1];
        globalThis.window = { preview: { open: vi.fn() } };

        s.viewCreation();

        const { items, index } = window.preview.open.mock.calls[0][0];
        expect(items.map(item => item.src)).toEqual(['https://cdn.test/1.png', 'https://cdn.test/2.png']);
        expect(index).toBe(1);
        expect(items[1]).toMatchObject({ title: 'vase', type: 'image' });
        delete globalThis.window;
    });

    it('shows ‹ and › only where they lead somewhere', () => {
        const s = opened('c1');
        s.hasMore = () => false;

        expect(s.creationStepAvailable(-1)).toBe(false);
        expect(s.creationStepAvailable(1)).toBe(true);

        s.preview = { id: 'c3' };
        expect(s.creationStepAvailable(1)).toBe(false);
        s.hasMore = () => true;
        expect(s.creationStepAvailable(1)).toBe(true);

        s.creationsLoaded = false;
        expect(s.creationStepAvailable(-1)).toBe(true);
    });

    it('leaves the arrows alone while typing, in a modal, or with the box open', () => {
        let modalOpen = false;
        globalThis.document = { querySelector: () => (modalOpen ? {} : null) };
        const s = opened('c2');
        s.stepCreation = vi.fn();
        const key = (target, extra = {}) => ({ key: 'ArrowRight', target, preventDefault: vi.fn(), ...extra });
        const field = { closest: () => ({}) };
        const page = { closest: () => null };

        s.stepCreationByKey(key(field));
        s.form = true;
        s.stepCreationByKey(key(page));
        s.form = false;
        s.stepCreationByKey(key(page, { metaKey: true }));
        modalOpen = true;
        s.stepCreationByKey(key(page));
        modalOpen = false;
        expect(s.stepCreation).not.toHaveBeenCalled();

        s.stepCreationByKey(key(page));
        expect(s.stepCreation).toHaveBeenCalledWith(1);
        delete globalThis.document;
    });
});
