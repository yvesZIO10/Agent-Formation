// node --test resources/assets/js/product/canvas/slide-deck.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    ALL_LAYOUT_KEYS,
    applyLayoutToSlide,
    createConnectorElement,
    createIconElement,
    createShapeElement,
    createSlideFromLayout,
    createTableElement,
    createTextElement,
    duplicateSlide,
    parseDeck,
    refreshDeckMarkdown,
    serializeDeck,
    stripSlideDeckBlock,
} from './slide-deck.js';

test('empty content parses into an empty deck for the Claude Slides starter picker', () => {
    const deck = parseDeck('');
    assert.equal(deck.version, 1);
    assert.equal(deck.theme, 'minimal');
    assert.deepEqual(deck.slides, []);
    assert.equal(serializeDeck(deck), '');
});

test('all 6 Claude Slides layouts build valid positioned 16:9 slides', () => {
    for (const layout of ALL_LAYOUT_KEYS) {
        const slide = createSlideFromLayout(layout);
        assert.equal(slide.layout, layout);
        assert.ok(slide.id);
        assert.ok(Array.isArray(slide.elements));
        if (layout === 'blank') {
            assert.equal(slide.elements.length, 0);
        } else {
            assert.ok(slide.elements.length >= 2, `${layout} should have positioned slots`);
        }
    }
});

test('plain Markdown written by the AI hydrates into positioned 16:9 slides with detected layouts', () => {
    const md = [
        '# Stratégie Q3',
        '',
        'Notre feuille de route produit.',
        '',
        '---',
        '',
        '## Points clés',
        '',
        '- Lancer le nouveau studio',
        '- Doubler la rétention',
        '',
        '---',
        '',
        '![Aperçu produit](/media/demo.png)',
        '',
        'Nouvelle interface de suivi',
        '',
        '---',
        '',
        '## Chiffres',
        '',
        '| Indicateur | Cible |',
        '| --- | --- |',
        '| NPS | 65 |',
    ].join('\n');

    const deck = parseDeck(md);
    assert.equal(deck.slides.length, 4);
    assert.equal(deck.slides[0].layout, 'title');
    assert.equal(deck.slides[1].layout, 'bullets');
    assert.equal(deck.slides[2].layout, 'image-caption');
    assert.equal(deck.slides[2].elements.find((e) => e.type === 'image')?.src, '/media/demo.png');
    assert.equal(deck.slides[3].elements.some((e) => e.type === 'table'), true);
});

test('serializeDeck round-trips exact positions, shapes, tables, theme and keeps clean Markdown', () => {
    const slide1 = createSlideFromLayout('title', {
        titleHtml: '<p>Mon deck</p>',
        subtitleHtml: '<p>Présentation interactive</p>',
    });
    const shape = createShapeElement('arrow', { x: 300, y: 500, w: 340, h: 40 });
    const table = createTableElement(2, 2, { x: 100, y: 200, w: 800, h: 240 });
    table.rows = [['Nom', 'Score'], ['Alpha', '98']];
    const slide2 = { ...createSlideFromLayout('blank'), elements: [shape, table], notes: 'Parler du score Alpha.' };

    const raw = serializeDeck({ version: 1, theme: 'editorial', slides: [slide1, slide2] });
    assert.ok(raw.includes('# Mon deck'));
    assert.ok(raw.includes('| Alpha | 98 |'));
    assert.ok(raw.includes('<!-- slides-deck:v1'));

    const readableOnly = stripSlideDeckBlock(raw);
    assert.ok(!readableOnly.includes('slides-deck:v1'));
    assert.ok(readableOnly.includes('# Mon deck'));

    const restored = parseDeck(raw);
    assert.equal(restored.theme, 'editorial');
    assert.equal(restored.slides.length, 2);
    assert.equal(restored.slides[1].notes, 'Parler du score Alpha.');
    assert.equal(restored.slides[1].elements[0].type, 'shape');
    assert.equal(restored.slides[1].elements[0].shape, 'arrow');
    assert.equal(restored.slides[1].elements[0].x, 300);
    assert.equal(restored.slides[1].elements[1].type, 'table');
    assert.deepEqual(restored.slides[1].elements[1].rows, [['Nom', 'Score'], ['Alpha', '98']]);
});

test('switching layouts preserves existing text content and extra shapes', () => {
    const slide = createSlideFromLayout('title', {
        titleHtml: '<p>Plan de lancement</p>',
        subtitleHtml: '<p>Étape 1\nÉtape 2</p>',
    });
    const extraShape = createShapeElement('ellipse', { x: 900, y: 120, w: 140, h: 140 });
    slide.elements.push(extraShape);

    const asBullets = applyLayoutToSlide(slide, 'bullets');
    assert.equal(asBullets.layout, 'bullets');
    assert.ok(asBullets.elements.find((e) => e.slot === 'heading')?.html.includes('Plan de lancement'));
    assert.ok(asBullets.elements.find((e) => e.slot === 'body')?.html.includes('<ul>'));
    assert.equal(asBullets.elements.some((e) => e.type === 'shape'), true);

    const asTwoCols = applyLayoutToSlide(asBullets, 'two-columns');
    assert.equal(asTwoCols.layout, 'two-columns');
    assert.ok(asTwoCols.elements.find((e) => e.slot === 'col-left')?.html.includes('Étape 1'));
    assert.ok(asTwoCols.elements.find((e) => e.slot === 'col-right')?.html.includes('Étape 2'));
});

test('duplicateSlide creates fresh IDs without mutating the original', () => {
    const s1 = createSlideFromLayout('title', { titleHtml: '<p>Original</p>' });
    const s2 = duplicateSlide(s1);
    assert.notEqual(s1.id, s2.id);
    assert.notEqual(s1.elements[0].id, s2.elements[0].id);
    assert.equal(s2.elements[0].html, '<p>Original</p>');
});

test('lossless bidirectional Presentation <-> Document round-trip preserves atomic visual diagrams (even when surrounded by prose or dissociated)', () => {
    // 1. Presentation slide with an atomic diagram (card frames + icons + pills + text + connector) -> Document Markdown
    const frame1 = createShapeElement('rounded', { id: 'f1', groupId: 'card_1', x: 120, y: 260, w: 260, h: 200, sketch: true });
    const ico1 = createIconElement('rocket', { id: 'ic1', groupId: 'card_1', x: 230, y: 285, w: 36, h: 36, color: '#1f2328' });
    const pill1 = createShapeElement('pill', { id: 'p1', groupId: 'card_1', x: 335, y: 274, w: 34, h: 22, text: '01' });
    const txt1 = createTextElement({ id: 't1', groupId: 'card_1', x: 140, y: 340, w: 220, h: 100, html: '<p><strong>Six mois offerts</strong></p><p>Accès offert.</p>' });

    const frame2 = createShapeElement('rounded', { id: 'f2', groupId: 'card_2', x: 460, y: 260, w: 260, h: 200, sketch: true });
    const ico2 = createIconElement('heart', { id: 'ic2', groupId: 'card_2', x: 570, y: 285, w: 36, h: 36, color: '#1f2328' });
    const txt2 = createTextElement({ id: 't2', groupId: 'card_2', x: 480, y: 340, w: 220, h: 100, html: '<p><strong>Reconnaissance</strong></p>' });

    const title = createTextElement({ id: 't0', x: 120, y: 80, w: 1040, h: 80, html: '<p><strong>Remerciement et soutien</strong></p>', fontSize: 38 });
    const conn = createConnectorElement({ id: 'c1', fromId: 'f1', toId: 'f2', sketch: true });

    const deck = {
        version: 1,
        theme: 'minimal',
        slides: [{ id: 's_vis', layout: 'blank', bg: null, notes: '', elements: [title, frame1, ico1, pill1, txt1, frame2, ico2, txt2, conn] }],
    };

    const serialized = serializeDeck(deck);
    const docMd = stripSlideDeckBlock(serialized);
    assert.ok(docMd.includes('```visual\n'), 'Presentation -> Document emits a live ```visual block instead of loose text');
    assert.ok(!/^01$/m.test(docMd), 'Pill badges never leak as stray plain paragraphs in Document mode');

    // 2. Document (prose + live ```visual block, NO slides-deck comment) -> Presentation
    const docWithProseAndVisual = `# Introduction\n\nTexte de contexte.\n\n${docMd}\n\n## Conclusion\n\n- Merci à tous`;
    const hydratedDeck = parseDeck(docWithProseAndVisual);
    assert.equal(hydratedDeck.slides.length, 3, 'Prose before + visual diagram + prose after become 3 crisp slides');
    const visSlide = hydratedDeck.slides[1];
    assert.ok(visSlide.elements.some((e) => e.type === 'icon' && e.icon === 'rocket'), 'Atomic rocket icon survives Document -> Presentation');
    assert.ok(visSlide.elements.some((e) => e.type === 'icon' && e.icon === 'heart'), 'Atomic heart icon survives Document -> Presentation');
    const reConn = visSlide.elements.find((e) => e.type === 'connector');
    assert.ok(reConn && reConn.fromId && reConn.toId, 'Dynamic bound connector survives Document -> Presentation with valid remapped IDs');
    assert.ok(visSlide.elements.some((e) => e.id === reConn.fromId) && visSlide.elements.some((e) => e.id === reConn.toId));

    // 3. Legacy deck markdown refresh upgrades old flattened text using embedded slides-deck JSON
    const legacyBroken = `Remerciement et soutien\n\n01\n\n${serialized.slice(serialized.indexOf('<!-- slides-deck:v1'))}`;
    const refreshed = refreshDeckMarkdown(legacyBroken);
    assert.ok(stripSlideDeckBlock(refreshed).includes('```visual\n'), 'Legacy deck markdown refreshes into live ```visual block on switch');

    // 4. Switching slide layout (e.g. blank -> title) preserves ALL atomic diagram cards, icons, card texts, and connectors
    const switched = applyLayoutToSlide(deck.slides[0], 'title');
    assert.equal(switched.elements.filter((e) => e.type === 'icon').length, 2, 'Icons preserved on layout change');
    assert.equal(switched.elements.filter((e) => e.type === 'connector').length, 1, 'Connectors preserved on layout change');
    assert.ok(switched.elements.some((e) => e.id === 't1' && e.groupId === 'card_1'), 'Card 1 atomic text preserved intact');
    assert.ok(switched.elements.some((e) => e.id === 't2' && e.groupId === 'card_2'), 'Card 2 atomic text preserved intact');
});
