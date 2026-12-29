import assert from 'node:assert/strict';
import { test } from 'node:test';
import * as Y from 'yjs';
import { deckFromHtml, deckText, deckToHtml, drawDeck, isSharedDeck, readDeck, redrawDeck, sharedFromDeck, withoutDeck, writeDeck } from './shared-deck.js';
import { mergeElements } from './scene-geometry.js';
import { frameOps, opsToSvg, slideOps } from './slide-ops.js';
import { createSlideFromLayout, inheritLook } from './slide-deck.js';

const CHUNKS = [
    '# Bilan de l’année\n\nCe que nous avons fait',
    '## Les ventes\n\n|  |  |\n| --- | --- |\n| Mai | 10 % |\n| Juin | 25 % |',
    '## La suite\n\n- Recruter **deux** personnes\n- Ouvrir un magasin & un dépôt',
];
const measure = (text, run, size) => text.length * size * 0.5;
const change = (deck, i, j, patch) => ({ ...deck, slides: deck.slides.map((s, n) => (n === i ? { ...s, elements: s.elements.map((e, m) => (m === j ? { ...e, ...patch } : e)) } : s)) });
const pair = () => {
    const a = sharedFromDeck(drawDeck(CHUNKS));
    const b = new Y.Doc();
    Y.applyUpdate(b, Y.encodeStateAsUpdate(a));
    const meet = () => { Y.applyUpdate(a, Y.encodeStateAsUpdate(b)); Y.applyUpdate(b, Y.encodeStateAsUpdate(a)); };
    return { a, b, meet };
};

test('a presentation comes back whole from the shared document and from its HTML', () => {
    const deck = drawDeck(CHUNKS);
    assert.equal(deck.slides.length, 3);
    assert.ok(deck.slides[1].elements.some((e) => e.chart && e.rows.length === 2), 'a table of values is a chart');
    assert.deepEqual(readDeck(sharedFromDeck(deck)), deck);
    const html = deckToHtml(deck);
    assert.deepEqual(deckFromHtml(html), deck);
    assert.match(withoutDeck(html), /<h2>Les ventes<\/h2>.*<td><p>Juin<\/p><\/td>/);
    assert.match(withoutDeck(html), /<strong>deux<\/strong>.*magasin &amp; un/);
    assert.match(deckText(deck), /Ouvrir un magasin & un dépôt/);
});

test('two people change two elements of one slide, and both keep their work', () => {
    const { a, b, meet } = pair();
    const [da, db] = [readDeck(a), readDeck(b)];
    writeDeck(a, change(da, 2, 0, { x: 300 }), da);
    writeDeck(b, change(db, 2, 1, { html: '<p>Réécrit</p>' }), db);
    meet();
    const deck = readDeck(a);
    assert.deepEqual(deck, readDeck(b));
    assert.equal(deck.slides[2].elements[0].x, 300);
    assert.equal(deck.slides[2].elements[1].html, '<p>Réécrit</p>');
});

test('a long gesture does not take back what the other person did meanwhile', () => {
    const [one, two, gone] = [{ id: '1', x: 0, html: 'a' }, { id: '2', x: 0 }, { id: '3' }];
    const from = [one, two, gone];
    const current = [{ ...one, html: 'écrit' }, { id: '4' }, { ...two, x: 8 }];
    assert.deepEqual(mergeElements(current, from, [{ ...one, x: 50 }, two, gone, { id: '5' }]), [{ id: '1', x: 50, html: 'écrit' }, { id: '4' }, { id: '2', x: 8 }, { id: '5' }]);
});

test('slides moved, removed and added at once: none twice, none back', () => {
    const { a, b, meet } = pair();
    const [da, db] = [readDeck(a), readDeck(b)];
    writeDeck(a, { ...da, slides: [da.slides[2], da.slides[0], da.slides[1]] }, da);
    writeDeck(b, { ...db, slides: [db.slides[2], db.slides[1]] }, db);
    meet();
    const ids = readDeck(a).slides.map((s) => s.id);
    assert.deepEqual(ids, readDeck(b).slides.map((s) => s.id));
    assert.equal(new Set(ids).size, ids.length);
    assert.equal(ids.includes(da.slides[0].id), false);
    // A stale screen that writes one element does not bring back the slide the other removed.
    writeDeck(a, change(da, 0, 0, { x: 5 }), da);
    assert.equal(readDeck(a).slides.length, 2);
});

test('undoing takes back our change, not the one of the other person', () => {
    const { a, b, meet } = pair();
    const undo = new Y.UndoManager(a.getXmlFragment('default'), { trackedOrigins: new Set(['deck']) });
    const [da, db] = [readDeck(a), readDeck(b)];
    writeDeck(a, change(da, 0, 0, { x: 7 }), da);
    writeDeck(b, change(db, 2, 0, { x: 9 }), db);
    meet();
    undo.undo();
    assert.equal(readDeck(a).slides[0].elements[0].x, da.slides[0].elements[0].x);
    assert.equal(readDeck(a).slides[2].elements[0].x, 9);
});

test('a text changed elsewhere enters the slides, whose look stays', () => {
    const deck = change(drawDeck(CHUNKS), 2, 0, { x: 222, color: '#123456' });
    const after = [CHUNKS[0], CHUNKS[1], CHUNKS[2].replace('La suite', 'Nos projets'), '## Merci\n\nÀ bientôt'];
    const next = redrawDeck(deck, CHUNKS, after);
    assert.equal(next.slides.length, 4);
    assert.deepEqual(next.slides.slice(0, 2), deck.slides.slice(0, 2));
    const title = next.slides[2].elements[0];
    assert.match(title.html, /Nos projets/);
    assert.equal(title.x, 222);
    assert.equal(title.color, '#123456');
    assert.match(deckText(next), /À bientôt/);
    assert.deepEqual(redrawDeck(deck, CHUNKS, CHUNKS).slides, deck.slides, 'nothing changed: the same slides');
});

test('no picture, table nor sign is lost when a text becomes slides', () => {
    const deck = drawDeck(['## Titre\n\nUn \\* deux \\* trois\n\n![A](/pictures/a)\n\n![B](/pictures/b)\n\n| x | y |\n| --- | --- |\n| 1 | 2 |\n\n| z |\n| --- |\n| 3 |']);
    const html = withoutDeck(deckToHtml(deck));
    for (const part of ['<h2>Titre</h2>', 'Un * deux * trois', '/pictures/a', '/pictures/b', '<p>y</p>', '<p>z</p>']) assert.ok(html.includes(part), part);
});

test('a long text stays in its slide', () => {
    const [slide] = drawDeck([`## Titre\n\n${Array.from({ length: 14 }, (_, i) => `- Une ligne assez longue pour prendre de la place, numéro ${i}`).join('\n')}`]).slides;
    for (const el of slide.elements) assert.ok(el.y + el.h <= 720 && el.fontSize >= 14, JSON.stringify(el));
    for (const op of slideOps(slide, 'minimal', measure)) if (op.type === 'text') assert.ok(op.y < 720, op.runs[0].text);
});

test('only a presentation is accepted, with its own pictures', () => {
    const own = (src) => src.startsWith('/pictures/');
    const deck = drawDeck(CHUNKS);
    assert.equal(isSharedDeck(sharedFromDeck(deck), own), true);
    const picture = { id: 'p', type: 'image', x: 0, y: 0, w: 10, h: 10 };
    const withPicture = (src) => ({ ...deck, slides: [{ ...deck.slides[0], elements: [{ ...picture, src }] }] });
    assert.equal(isSharedDeck(sharedFromDeck(withPicture('/pictures/abc')), own), true);
    const bad = sharedFromDeck(deck);
    const node = bad.getXmlFragment('default').get(0).get(0).get(0);
    node.setAttribute('data', JSON.stringify({ ...picture, src: 'https://espion.test/a.png' }));
    assert.equal(isSharedDeck(bad, own), false);
    const other = new Y.Doc();
    other.getXmlFragment('default').insert(0, [new Y.XmlElement('paragraph')]);
    assert.equal(isSharedDeck(other, own), false);
});

test('a slide is drawn without a browser, and nothing of it can escape', () => {
    const deck = change(drawDeck(CHUNKS), 2, 0, { html: '<p>&lt;script&gt;"x"</p>' });
    const ops = [...slideOps(deck.slides[2], deck.theme, measure), ...frameOps({ band: '#112233', mention: 'Contenu généré par IA' })];
    const svg = opsToSvg(ops);
    assert.ok(!svg.includes('<script') && svg.includes('&lt;script&gt;'));
    assert.match(svg, /Contenu généré par IA/);
    assert.ok(!/NaN|undefined/.test(opsToSvg(deck.slides.flatMap((s) => slideOps(s, 'editorial', measure)))));
});

test('a slide added by hand takes the look of the others', () => {
    const deck = drawDeck(['# Un\n\nTexte', '# Deux\n\nTexte'], { brand: { primary: '#0b6e4f', accent: '#c8553d', headingFont: 'Newsreader, serif', bodyFont: 'Inter, sans-serif' }, titleWeight: '500' });
    const [title, body] = inheritLook(createSlideFromLayout('title-body'), deck.slides).elements;
    assert.match(title.customFontFamily, /Newsreader/);
    assert.equal(title.fontWeight, '500');
    assert.match(body.customFontFamily, /Inter/);
    assert.equal(inheritLook(createSlideFromLayout('title-body'), []).elements[0].customFontFamily, createSlideFromLayout('title-body').elements[0].customFontFamily);
});
