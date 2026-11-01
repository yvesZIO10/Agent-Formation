import { describe, expect, it } from 'vitest';
import { inlineAiStreamDelta } from '../../resources/assets/js/app/editor-inline-ai.js';

describe('editor inline AI stream protocol', () => {
    it('reads current structured text deltas', () => {
        expect(inlineAiStreamDelta('text-delta', JSON.stringify({ delta: 'Bonjour' })))
            .toBe('Bonjour');
    });

    it('remains compatible with legacy token events', () => {
        expect(inlineAiStreamDelta('token', JSON.stringify({ data: ' monde' })))
            .toBe(' monde');
    });

    it('ignores unrelated or malformed events', () => {
        expect(inlineAiStreamDelta('finish', JSON.stringify({ delta: 'non' }))).toBe('');
        expect(inlineAiStreamDelta('text-delta', '{')).toBe('');
    });
});
