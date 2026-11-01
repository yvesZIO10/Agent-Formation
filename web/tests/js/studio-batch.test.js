import { describe, expect, it, vi } from 'vitest';

vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));

import api from '../../resources/assets/js/app/api.js';
import { modelParamBindings } from '../../resources/assets/js/app/model-params.js';
import { batchBody, studioBatchBindings } from '../../resources/assets/js/app/studio-batch.js';

const ratio = { key: 'aspect_ratio', type: 'string', options: [{ value: '1:1' }, { value: '16:9' }, { value: '9:16' }] };
const count = { key: 'num_images', type: 'integer', min: 1, max: 4 };

// 22/10: one prompt, several times and in several formats, each run an ordinary creation.
function studio(left = null) {
    const component = { ...modelParamBindings(), ...studioBatchBindings() };
    component.params = {};
    component.paramsList = [ratio];
    component.adapter = {
        model: {
            estimation: 10,
            config: { params: [ratio, count] },
            estimations: { by: ['aspect_ratio'], prices: { '1:1': 10, '16:9': 20, '9:16': 20, '': 10 } },
        },
    };
    component.$store = { workspace: { total_credit_count: left } };
    return component;
}

describe('a batch of creations', () => {
    it('runs the prompt times × formats, each run in its own format', () => {
        const s = studio();
        s.toggleFormat(ratio, '1:1');
        s.toggleFormat(ratio, '16:9');
        s.batchTimes = 4;

        expect(s.params.aspect_ratio).toBe('1:1');
        expect(s.batchSize()).toBe(8);
        expect(s.batchRuns().map(run => run.aspect_ratio)).toEqual(['1:1', '16:9', '1:1', '16:9', '1:1', '16:9', '1:1', '16:9']);
        expect(s.formatsLabel(ratio)).toContain('1:1');
    });

    it('prices each run in its format and hides the model own image count', () => {
        const s = studio();
        s.toggleFormat(ratio, '1:1');
        s.toggleFormat(ratio, '16:9');
        s.batchTimes = 2;

        expect(s.generationEstimate()).toBe(60);
        expect(s.shouldShowModelParam(count)).toBe(false);
    });

    it('never goes beyond sixteen creations', () => {
        const s = studio();
        s.batchTimes = 8;
        s.toggleFormat(ratio, '1:1');
        s.toggleFormat(ratio, '16:9');
        s.toggleFormat(ratio, '9:16');

        expect(s.chosenFormats()).toEqual(['1:1', '16:9']);
        expect(s.batchTimesAllowed(8)).toBe(true);
        s.batchTimes = 4;
        s.toggleFormat(ratio, '9:16');
        expect(s.batchTimesAllowed(8)).toBe(false);
    });

    it('refuses a batch dearer than the credits left, before sending anything', async () => {
        const s = studio(50);
        s.toggleFormat(ratio, '1:1');
        s.batchTimes = 8;

        expect(s.creditShortfall()).not.toBe('');
        await expect(s.postBatch('/ai/images', new FormData())).rejects.toThrow();
        expect(api.post).not.toHaveBeenCalled();
    });

    it('sends one request per run, without the model image count', async () => {
        const s = studio(1000);
        s.toggleFormat(ratio, '1:1');
        s.toggleFormat(ratio, '16:9');
        api.post.mockImplementation(async (url, body) => ({ json: async () => ({ id: body.get('aspect_ratio') }) }));

        const body = new FormData();
        body.append('prompt', 'a bottle');
        body.append('aspect_ratio', '1:1');
        body.append('num_images', '4');

        const results = await s.postBatch('/ai/images', body);

        expect(results.map(item => item.id)).toEqual(['1:1', '16:9']);
        const marks = api.post.mock.calls.map(call => call[1].get('batch'));
        expect(marks[0]).toBeTruthy();
        expect(marks[1]).toBe(marks[0]);
        expect(api.post.mock.calls[1][1].get('prompt')).toBe('a bottle');
        expect(api.post.mock.calls[1][1].has('num_images')).toBe(false);
        expect(s.$store.workspace.total_credit_count).toBe(970);
    });

    it('stays one plain creation where the host launches on its own', () => {
        const s = studio();
        s.batchOffered = false;
        s.batchTimes = 4;

        expect(s.batchSize()).toBe(1);
        expect(s.isFormatField(ratio)).toBe(false);
        expect(s.shouldShowModelParam(count)).toBe(true);
        expect(batchBody({ prompt: 'x', num_images: 2 }, {}, s)).toEqual({ prompt: 'x' });
    });
});
