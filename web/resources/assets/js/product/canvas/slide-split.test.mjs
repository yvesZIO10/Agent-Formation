// node --test resources/assets/js/product/canvas/slide-split.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { joinSlides, splitSlides } from './slide-split.js';

test('a slide after each rule and each level-1 heading', () => {
    assert.deepEqual(splitSlides('# Un\n\nTexte\n\n---\n\nDeux\n\n# Trois\n\n## Pas une nouvelle'), ['# Un\n\nTexte', 'Deux', '# Trois\n\n## Pas une nouvelle']);
});

test('code blocks and setext headings stay whole', () => {
    assert.deepEqual(splitSlides('Titre\n---\n\n```\n---\n# pas un titre\n```'), ['Titre\n---\n\n```\n---\n# pas un titre\n```']);
});

test('empty slides vanish, and joining reads back the same slides', () => {
    const slides = splitSlides('# A\n\n---\n\n---\n\n# B');
    assert.deepEqual(slides, ['# A', '# B']);
    assert.deepEqual(splitSlides(joinSlides(slides)), slides);
    assert.deepEqual(splitSlides(''), ['']);
});
