// node --test resources/assets/js/product/canvas/slide-pptx.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import JSZip from 'jszip';
import { createConnectorElement, createIconElement, createShapeElement, createTableElement, createTextElement, serializeDeck } from './slide-deck.js';
import { deckToPptx, htmlToRuns, pathToShape, pptColor, pptFont } from './slide-pptx.js';

const PIXEL = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

test('the text of a slide keeps its marks, its lists and its links', () => {
    const runs = htmlToRuns('<p>Un <strong>mot</strong> &amp; un <a href="https://demo.test">lien</a></p><ul><li><p>Premier</p></li><li><p>Second</p><ol><li><p>Dedans</p></li></ol></li></ul><script>non</script>');
    assert.equal(runs.map((r) => r.text + (r.options.breakLine ? '|' : '')).join(''), 'Un mot & un lien|Premier|Second|Dedans');
    assert.equal(runs[1].options.bold, true);
    assert.deepEqual(runs[3].options.hyperlink, { url: 'https://demo.test' });
    assert.deepEqual(runs.slice(4).map((r) => [r.options.bullet, r.options.indentLevel]), [[true, undefined], [true, undefined], [{ type: 'number' }, 1]]);
});

test('colors, fonts and paths are the ones of PowerPoint', () => {
    assert.deepEqual(pptColor('#fa5d1980'), { color: 'FA5D19', transparency: 50 });
    assert.deepEqual(pptColor('rgba(0, 0, 0, 0.25)'), { color: '000000', transparency: 75 });
    assert.equal(pptColor('transparent'), null);
    assert.equal(pptFont('var(--font-editorial, "Instrument Serif", Georgia, serif)'), 'Georgia');
    assert.equal(pptFont('"Playfair Display", serif'), 'Playfair Display');
    const { points, ...box } = pathToShape('M 96 96 H 192 V 288');
    assert.deepEqual(box, { x: 1, y: 1, w: 1, h: 2 });
    assert.deepEqual(points.map((p) => [p.x, p.y]), [[0, 0], [1, 0], [1, 2]]);
});

test('a presentation becomes a file whose texts, tables and arrows stay editable', async () => {
    const a = createShapeElement('rounded', { id: 'a', x: 100, y: 300, w: 200, h: 100, text: 'Demande' });
    const b = createShapeElement('diamond', { id: 'b', x: 600, y: 300, w: 200, h: 100, text: 'Accord ?' });
    const { pptx, missing } = await deckToPptx(serializeDeck({ version: 1, theme: 'dark', slides: [
        { id: 's1', notes: 'Saluer', elements: [createTextElement({ html: '<p>Bonjour &amp; bienvenue</p>' }), a, b, createConnectorElement({ fromId: 'a', toId: 'b', label: 'Oui' })] },
        { id: 's2', elements: [
            { ...createTableElement(), rows: [['Seuil', 'Qui'], ['5 000', 'DAF']] },
            createIconElement('sparkles', {}),
            { id: 'i', type: 'image', x: 10, y: 10, w: 100, h: 100, src: '/perdue.png' },
        ] },
    ] }), 'Essai', async (src) => (src.startsWith('data:') ? PIXEL : null));
    assert.equal(missing, 1, 'the picture that cannot be read is counted');

    const zip = await JSZip.loadAsync(await pptx.write({ outputType: 'nodebuffer' }));
    const xml = (name) => zip.file(`ppt/${name}`).async('string');
    const [one, two, notes] = await Promise.all([xml('slides/slide1.xml'), xml('slides/slide2.xml'), xml('notesSlides/notesSlide1.xml')]);
    for (const text of ['Bonjour &amp; bienvenue', 'Demande', 'Accord ?', 'Oui']) assert.ok(one.includes(`<a:t>${text}</a:t>`), text);
    assert.match(one, /prst="diamond"/);
    assert.match(one, /<a:custGeom>/);
    assert.match(two, /<a:tbl>[\s\S]*DAF/);
    assert.match(notes, /Saluer/);
    assert.doesNotMatch(one + two, /NaN|undefined|Infinity/);
});
