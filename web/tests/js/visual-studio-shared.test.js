import { describe, expect, it } from 'vitest';
import {
    getNodeMedia,
    normalizeReviewComments,
    normalizeSharedFlow,
} from '../../resources/assets/js/visual-studio-shared/flow.js';

describe('getNodeMedia', () => {
    it('reads the published output_file.url and cover_image.url', () => {
        expect(getNodeMedia({ output: { type: 'image', output_file: { url: '/img.png' } } }))
            .toEqual({ type: 'image', url: '/img.png' });
        expect(getNodeMedia({ video: { output_file: { url: '/clip.mp4' }, cover_image: { url: '/cover.jpg' } } }))
            .toEqual({ type: 'video', url: '/clip.mp4', poster: '/cover.jpg' });
    });

    it('tolerates the legacy output.url shape', () => {
        expect(getNodeMedia({ output: { type: 'image', url: '/old.png' } }))
            .toEqual({ type: 'image', url: '/old.png' });
        expect(getNodeMedia({})).toBeNull();
    });
});

describe('normalizeSharedFlow', () => {
    it('drops an edge pointing to a missing node', () => {
        const flow = normalizeSharedFlow({
            nodes: [{ id: 'a' }, { id: 'b' }, { noId: true }],
            edges: [
                { id: 'ok', source: 'a', target: 'b' },
                { id: 'dangling', source: 'a', target: 'ghost' },
            ],
        });

        expect(flow.nodes.map((node) => node.id)).toEqual(['a', 'b']);
        expect(flow.edges.map((edge) => edge.id)).toEqual(['ok']);
        expect(flow.viewport).toEqual({ x: 40, y: 40, zoom: 0.72 });
    });
});

describe('normalizeReviewComments', () => {
    it('truncates bodies to 240 characters and keeps the last 50 comments', () => {
        const comments = Array.from({ length: 60 }, (_, i) => ({ id: `c${i}`, body: 'x'.repeat(300) }));
        const result = normalizeReviewComments([...comments, { body: '   ' }, null]);

        expect(result).toHaveLength(50);
        expect(result[0].id).toBe('c10');
        expect(result[0].body).toHaveLength(240);
        expect(result[0].author).toBe('Relecteur');
        expect(normalizeReviewComments('nope')).toEqual([]);
    });
});
