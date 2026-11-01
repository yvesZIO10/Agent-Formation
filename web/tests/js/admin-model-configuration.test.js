import { describe, expect, it } from 'vitest';
import { normalizeModelConfigurationForSubmission } from '../../resources/assets/js/admin/model-configuration.js';

describe('admin model configuration submission', () => {
    it('turns blank optional specs into explicit null values', () => {
        const model = {
            specs: {
                speed: '',
                reasoning_level: '',
                context_window: '',
                max_output_tokens: '',
                knowledge_cutoff: '',
                intelligence: 4,
            },
        };

        normalizeModelConfigurationForSubmission(model);

        expect(model.specs).toEqual({
            speed: null,
            reasoning_level: null,
            context_window: null,
            max_output_tokens: null,
            knowledge_cutoff: null,
            intelligence: 4,
        });
    });

    it('leaves missing specs and configured values unchanged', () => {
        expect(normalizeModelConfigurationForSubmission({})).toEqual({});

        const model = { specs: { speed: '5', context_window: 128000 } };
        expect(normalizeModelConfigurationForSubmission(model)).toBe(model);
        expect(model.specs).toEqual({ speed: '5', context_window: 128000 });
    });
});
