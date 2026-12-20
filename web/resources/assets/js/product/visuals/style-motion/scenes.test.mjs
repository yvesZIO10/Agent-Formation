import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { drawSample, sampleFor, samples } from './scenes.mjs';
import { posterPalette } from './palette.mjs';

const styles = JSON.parse(readFileSync(new URL('../../../../../styles/film_styles.json', import.meta.url)));
const fallback = { paper: 'paper', ink: 'ink', accent: 'mark', second: 'line' };

test('one motion profile for every style, company styles inherit their base', () => {
    assert.deepEqual([...samples.keys()].sort(), styles.map(s => s.slug).sort());
    for (const { slug } of styles) assert.ok(sampleFor(slug).description);
    assert.equal(sampleFor('company-brief', 'ink-wash'), sampleFor('ink-wash'));
    assert.equal(sampleFor('unlisted').family, 'shapes');
});

test('drawing uses finite coordinates, balances state and moves in each of the library styles', () => {
    function render(slug, at) {
        const calls = [];
        let depth = 0;
        const ctx = new Proxy({}, { get: (_, key) => (...args) => {
            assert.ok(args.every(a => typeof a !== 'number' || Number.isFinite(a)), slug + ' ' + key);
            if (key === 'save') depth++;
            if (key === 'restore') assert.ok(--depth >= 0);
            if (key === 'arc') assert.ok(args[2] >= 0, slug);
            calls.push([key, ...args]);
        }});
        drawSample(ctx, sampleFor(slug), at, fallback);
        assert.equal(depth, 0);
        return JSON.stringify(calls);
    }
    for (const style of styles) {
        const first = render(style.slug, 0);
        const mid = render(style.slug, 0.54);
        const end = render(style.slug, 1);
        assert.notEqual(first, mid, style.slug);
        assert.notEqual(mid, end, style.slug);
        assert.equal(render(style.slug, 0.54), mid, style.slug + ' must seek deterministically');
    }
});

test('poster palette keeps legible neutral values for empty, flat and contrasted inputs', () => {
    assert.deepEqual(posterPalette([], fallback), fallback);
    assert.deepEqual(posterPalette([10, 10, 10, 255], fallback), fallback);
    const pixel = [22, 23, 24, 255, 230, 230, 228, 255, 220, 60, 21, 255, 1, 0, 0, 0];
    const palette = posterPalette([...pixel, ...pixel], fallback);
    assert.notEqual(palette.paper, palette.ink);
    assert.match(palette.accent, /220 60 21/);
});
