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
    sanitizeSlideHtml,
    serializeDeck,
    slideToMarkdown,
    splitDeckBlock,
    stripHtmlTags,
    stripSlideDeckBlock,
    withDeckOf,
} from './slide-deck.js';
import { markdown } from './extensions.js';
import { renderVisualSvgString } from '../visuals/visual-svg.js';

/** The same presentation as saved before the text was noted with the design. */
function unsigned(raw) {
    const { markdown, json } = splitDeckBlock(raw);
    const deck = JSON.parse(json);
    delete deck.md;
    deck.slides.forEach((s) => { delete s.md; });
    return `${markdown}\n\n<!-- slides-deck:v1\n${JSON.stringify(deck)}\n-->\n`;
}

/** Three designed slides: a dark theme, a moved title, notes, a background, an empty slide. */
function designed() {
    const deck = parseDeck('# Accueil\n\n---\n\n# Mode "expert"\n\n- Cliquer sur "Valider"\n- Si a < b, arrêter\n\n---\n\n# Fin\n\nMerci');
    deck.theme = 'dark';
    deck.slides[1].notes = 'Note orale';
    deck.slides[1].bg = '#0f172a';
    deck.slides[1].elements[0].x = 333;
    deck.slides[2].elements[0].x = 444;
    deck.slides.splice(1, 0, createSlideFromLayout('blank'));
    return parseDeck(serializeDeck(deck));
}
const boxes = (slide) => slide.elements.map((e) => [e.id, e.x, e.y, e.w, e.h]);
const said = (slide) => slide.elements.map((e) => stripHtmlTags(e.html)).join(' | ');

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

test('a change of layout drops neither a column nor a picture', () => {
    const [slide] = parseDeck('# Titre\n\nTexte\n\n![Vue](/vue.png)').slides;
    const columns = createSlideFromLayout('two-columns', { headingHtml: '<p>Titre</p>', leftHtml: '<p>Gauche</p>', rightHtml: '<p>Droite</p>' });
    for (const layout of ['title', 'title-body', 'bullets', 'two-columns', 'image-caption']) {
        assert.match(said(applyLayoutToSlide(columns, layout)), /Titre[\s\S]*Gauche[\s\S]*Droite/, layout);
        const next = applyLayoutToSlide(slide, layout);
        assert.equal(next.elements.filter((e) => e.src === '/vue.png').length, 1, layout);
        const image = next.elements.find((e) => e.type === 'image');
        assert.ok(next.elements.every((e) => e === image || e.x + e.w <= image.x || e.y + e.h <= image.y || e.y >= image.y + image.h), `${layout}: no text under the picture`);
    }
});

test('what the assistant wrote and laid out is drawn, the slides around it do not move', () => {
    const before = designed();
    const { json } = splitDeckBlock(serializeDeck(before));
    // As SlideEdits.php leaves it: a slide moved first, two written, one laid out.
    const deck = JSON.parse(json);
    const [home, empty, expert, end] = deck.slides;
    const diagram = '# Schéma\n\nAvant\n\n```visual\n{"title":"Flux","items":[{"label":"A"},{"label":"B"}]}\n```';
    deck.slides = [
        end,
        { id: 'neuf', layout: 'blank', bg: '#0f172a', notes: 'À dire', text: '# Neuf\n\n- Un\n- Deux', looks: [{ on: 'title', fontSize: 60, color: '#ff0000' }, { on: '__proto__', x: 1 }] },
        { ...home, relayout: 'bullets' },
        empty,
        { id: 'flux', layout: 'blank', bg: null, notes: '', text: diagram },
        expert,
    ];
    deck.md = '';
    const chunks = Object.fromEntries(stripSlideDeckBlock(serializeDeck(before)).split('\n\n---\n\n').map((c) => [c.split('\n')[0], c]));
    const [accueil, mode, fin] = Object.values(chunks);
    const raw = `${[fin, deck.slides[1].text, accueil, diagram, mode].join('\n\n---\n\n')}\n\n<!-- slides-deck:v1\n${JSON.stringify(deck)}\n-->\n`;

    const after = parseDeck(raw);
    assert.deepEqual(after.slides.map((s) => s.id === empty.id ? 'vide' : said(s).split(' | ')[0]).slice(0, 5), ['Fin', 'Neuf', 'Accueil', 'vide', 'Schéma']);
    assert.deepEqual(after.slides[0], before.slides[3]);
    assert.deepEqual(after.slides.at(-1), before.slides[2]);
    const neuf = after.slides[1];
    assert.deepEqual([neuf.id, neuf.bg, neuf.notes, neuf.layout, neuf.elements[0].fontSize, neuf.elements[0].color], ['neuf', '#0f172a', 'À dire', 'bullets', 60, '#ff0000']);
    assert.equal(after.slides[2].layout, 'bullets');
    assert.equal(after.slides.length, 6, 'a short text and its diagram are one slide');
    assert.deepEqual(after.slides[4].elements.map((e) => e.type), ['text', 'text', 'visual']);
    // Saved by the editor, nothing is left to draw and it reads back the same.
    const saved = refreshDeckMarkdown(raw);
    assert.doesNotMatch(saved, /"relayout"|"looks"|"text":"# /);
    assert.deepEqual(parseDeck(saved).slides.map(said), after.slides.map(said));
    // Its text edited before it was drawn is what is drawn.
    assert.match(said(parseDeck(raw.replace('- Un\n- Deux', '- Trois')).slides[1]), /Neuf[\s\S]*Trois/);
});

test('a slide of the assistant is one slide on the screen: its title is not left alone before its diagram', () => {
    const fence = (title) => `\`\`\`visual\n{"title":"${title}","items":[{"label":"A"},{"label":"B"}]}\n\`\`\``;
    const deck = parseDeck(`# Accueil\n\nBonjour\n\n---\n\n# La journée\n\n${fence('La journée')}\n\n---\n\n# Fin`);
    assert.deepEqual(deck.slides.map((s) => s.elements.map((e) => e.type).join()), ['text,text', 'text,visual', 'text,text']);
    const [title, visual] = deck.slides[1].elements;
    assert.ok(title.y + title.h <= visual.y && visual.y + visual.h <= 720 && visual.x >= 0, 'one under the other, inside the slide');
    assert.equal(visual.spec.title, '', 'the title is not said twice');
    assert.equal(parseDeck(serializeDeck(deck)).slides.length, 3);
    // A long text keeps its slide, and the diagram has its own.
    assert.equal(parseDeck(`# Long\n\n${'mot '.repeat(80)}\n\n${fence('Flux')}`).slides.length, 2);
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
    const legacyBroken = `Remerciement et soutien\n\n01\n\n${unsigned(serialized).slice(unsigned(serialized).indexOf('<!-- slides-deck:v1'))}`;
    const refreshed = refreshDeckMarkdown(legacyBroken);
    assert.ok(stripSlideDeckBlock(refreshed).includes('```visual\n'), 'Legacy deck markdown refreshes into live ```visual block on switch');

    // 4. Switching slide layout (e.g. blank -> title) preserves ALL atomic diagram cards, icons, card texts, and connectors
    const switched = applyLayoutToSlide(deck.slides[0], 'title');
    assert.equal(switched.elements.filter((e) => e.type === 'icon').length, 2, 'Icons preserved on layout change');
    assert.equal(switched.elements.filter((e) => e.type === 'connector').length, 1, 'Connectors preserved on layout change');
    assert.ok(switched.elements.some((e) => e.id === 't1' && e.groupId === 'card_1'), 'Card 1 atomic text preserved intact');
    assert.ok(switched.elements.some((e) => e.id === 't2' && e.groupId === 'card_2'), 'Card 2 atomic text preserved intact');
});

test('the design is read wherever its block stands, and a text written after it is one more slide', () => {
    const before = designed();
    const after = parseDeck(`${serializeDeck(before).trim()}\n\n---\n\n# Ajout\n\nTexte ajouté`);
    assert.equal(after.theme, 'dark');
    assert.deepEqual(after.slides.slice(0, 4), before.slides);
    assert.equal(after.slides.length, 5);
    assert.match(said(after.slides[4]), /Ajout.*Texte ajouté/);
    assert.equal(splitDeckBlock('# A\n\n<!-- slides-deck:v1\n{"slides":[').markdown, '# A', 'a block cut short never shows');
});

test('an edit in the page keeps the look of every slide, through the real document editor', () => {
    const before = designed();
    const raw = serializeDeck(before);
    const page = markdown();
    const opened = page.serialize(page.parse(raw));
    assert.deepEqual(parseDeck(withDeckOf(opened, raw)), before, 'opening and leaving the page changes nothing');

    const edited = parseDeck(withDeckOf(opened.replace('arrêter', 'arrêter **tout de suite**'), raw));
    assert.equal(edited.slides.length, 4);
    assert.deepEqual([edited.slides[0], edited.slides[1], edited.slides[3]], [before.slides[0], before.slides[1], before.slides[3]]);
    assert.deepEqual(boxes(edited.slides[2]), boxes(before.slides[2]));
    assert.deepEqual([edited.slides[2].bg, edited.slides[2].notes], ['#0f172a', 'Note orale']);
    assert.match(edited.slides[2].elements[1].html, /arrêter <strong>tout de suite<\/strong>/);
    assert.equal(edited.slides[2].elements[0].html, before.slides[2].elements[0].html);

    const titled = parseDeck(withDeckOf(opened.replace('# Fin', '# Conclusion'), raw));
    assert.equal(titled.slides[3].elements[0].x, 444);
    assert.match(said(titled.slides[3]), /Conclusion \| Merci/);

    const removed = parseDeck(withDeckOf(opened.replace(/# Mode[\s\S]*?arrêter\n+---\n+/, ''), raw));
    assert.deepEqual(removed.slides.map((s) => s.id), [before.slides[0].id, before.slides[1].id, before.slides[3].id]);
    assert.equal(withDeckOf('  ', raw), '', 'an emptied page keeps no slide');
});

test('a slide of several boxes keeps each text in its box, and takes a picture or a table changed in the page', () => {
    const slide = {
        ...createSlideFromLayout('two-columns'),
        elements: [
            createTextElement({ id: 'h', slot: 'heading', x: 10, y: 10, html: '<p>Titre</p>' }),
            createTextElement({ id: 'l', x: 20, y: 200, html: '<p>Gauche un</p><p>Gauche deux</p>' }),
            createTextElement({ id: 'r', x: 700, y: 210, html: '<ul><li><p>Droite</p></li></ul>' }),
            createTableElement(2, 2, { id: 't', x: 30, y: 500, rows: [['A | B', 'C'], ['1', '2']] }),
        ],
    };
    const raw = serializeDeck({ version: 1, theme: 'sage', slides: [slide] });
    const text = stripSlideDeckBlock(raw).replace('Gauche deux', 'Gauche deux bis').replace('| 1 | 2 |', '| 1 | 3 |');
    const next = parseDeck(withDeckOf(`${text}\n\n![Écran](/img/a.png)`, raw)).slides[0];
    const by = (id) => next.elements.find((e) => e.id === id);
    assert.equal(stripHtmlTags(by('l').html), 'Gauche un\nGauche deux bis');
    assert.equal(by('r').html, slide.elements[2].html);
    assert.deepEqual(by('t').rows, [['A | B', 'C'], ['1', '3']]);
    assert.equal(by('t').x, 30);
    assert.equal(next.elements.filter((e) => e.type === 'image' && e.src === '/img/a.png').length, 1);
});

test('a presentation saved before keeps its design, edited or not', () => {
    const before = designed();
    const old = unsigned(serializeDeck(before));
    assert.deepEqual(parseDeck(old), before);
    const shorter = old.replace('- Si a < b, arrêter\n', '');
    assert.deepEqual(parseDeck(shorter), before, 'a text that said less than its slides is not an edit');
    const added = parseDeck(old.replace('Merci', 'Merci à tous'));
    assert.deepEqual(added.slides.slice(0, 3), before.slides.slice(0, 3));
    assert.match(said(added.slides[3]), /Merci à tous/);
    assert.equal(added.slides[3].elements[0].x, 444);
});

test('the text of a slide says everything the slide says', () => {
    const slide = createSlideFromLayout('title-body', {
        headingHtml: '<p>Titre</p><p>Seconde ligne</p>',
        bodyHtml: '<p>Intro importante</p><ul><li><p><strong>Gras</strong> et <a href="https://ex.com">lien</a></p></li><li><p>Deux</p></li></ul><p>Conclusion</p><p># pas un titre</p><p>---</p>',
    });
    const md = slideToMarkdown(slide);
    assert.equal(md, '# Titre\n\nSeconde ligne\n\nIntro importante\n\n- **Gras** et [lien](https://ex.com)\n- Deux\n\nConclusion\n\n\\# pas un titre\n\n\\---');
    assert.equal(parseDeck(md).slides.length, 1);
    const image = { ...createSlideFromLayout('blank'), elements: [
        createTextElement({ html: '<p>Sur-titre</p>', x: 80, y: 20 }), createTextElement({ slot: 'title', html: '<p>Titre</p>', x: 80, y: 300 }),
    ] };
    assert.equal(slideToMarkdown(image), '# Titre\n\nSur-titre', 'the title opens the slide, it does not start another one');
});

test('nothing written in a slide runs in the browser of the reader', () => {
    for (const evil of [
        '<img src="x"onerror=alert(1)>', '<img/src=x/onerror=alert(1)>', '<svg/onload=alert(1)>', '<svg><script>alert(1)</script></svg>',
        '<p onclick=alert(1)>x</p>', '<p/onclick=alert(1)>x</p>', '<scr<script></script>ipt>alert(1)</script>', '<img src=x onerror=alert(1)//',
        '<a href=javascript:alert(1)>x</a>', '<a href="java&#115;cript:alert(1)">x</a>', '<a href="java\tscript:alert(1)">x</a>',
        '<a href="//evil.example">x</a>', '<a title="href=/ok" href="data:text/html,x">x</a>', '<p style="background:url(//e)">x</p>',
        '<a href="https://ok.example/&quot; onmouseover=&quot;alert(1)">x</a>', '<iframe src=//e>', '<math><a xlink:href="javascript:alert(1)">x',
    ]) {
        const tags = sanitizeSlideHtml(evil).match(/<[^>]*>?/g) || [];
        for (const tag of tags) {
            assert.match(tag, /^<\/?(p|a|strong|em|ul|ol|li|span)>$|^<a href="(https?:\/\/|\/(?!\/)|#)[^"<>]*" target="_blank" rel="noopener noreferrer">$/, `${evil} => ${tag}`);
        }
    }
    const kept = '<p><strong>Gras</strong> <em>ital</em> <u>u</u> <mark>m</mark> &lt;b&gt;</p><ul><li><p>a<br>b</p></li></ul>';
    assert.equal(sanitizeSlideHtml(kept), kept);
    assert.equal(sanitizeSlideHtml('a < b'), 'a &lt; b');

    const deck = parseDeck(`x\n\n<!-- slides-deck:v1\n${JSON.stringify({ slides: [{ bg: '#fff"><img src=x onerror=alert(1)>', elements: [
        { type: 'text', html: 'x', color: 'red;"><img>', bgColor: 'url(//e)', customFontFamily: 'Inter"><img src=x>', fontWeight: '400"><img>' },
        { type: 'shape', fill: '"/><script>', stroke: '#fa5d19' },
    ] }] })}\n-->`);
    assert.equal(deck.slides[0].bg, null);
    assert.deepEqual([deck.slides[0].elements[0].color, deck.slides[0].elements[0].bgColor, deck.slides[0].elements[0].fontWeight], [null, null, '400']);
    assert.ok(!/[<>;]/.test(deck.slides[0].elements[0].customFontFamily));
    assert.notEqual(deck.slides[0].elements[1].fill, '"/><script>');
    assert.equal(deck.slides[0].elements[1].stroke, '#fa5d19');
});

test('a drawing cannot carry markup either, in a slide, a document or the chat', () => {
    const evil = '9"><img src=x onerror=alert(1)>';
    const element = { shape: 'pill', text: 'x', icon: null, html: '<p>x</p>', points: [[0, 0], [1, 1]], rows: [['x']], src: '/a.png' };
    for (const key of ['x', 'w', 'x1', 'fontSize', 'fontWeight', 'strokeWidth', 'opacity', 'borderRadius', 'padding', 'subtitleSize', 'fill', 'stroke', 'color', 'textColor', 'bgColor', 'badge', 'customFontFamily', 'src', 'align', 'id']) {
        for (const type of ['shape', 'text', 'icon', 'image', 'connector', 'freehand', 'table']) {
            const svg = renderVisualSvgString({ title: 'x', elements: [{ ...element, w: 100, h: 50, type, [key]: evil }, { ...element, type: 'shape', shape: 'rounded', subtitle: 'y', w: 90, h: 90, sketch: true, [key]: evil }] });
            assert.ok(!svg.includes('<img'), `${type}.${key}`);
        }
    }
});

test('a list inside a list stays one when its slide is edited in the page', () => {
    const html = '<ol><li><p>un</p><ul><li><p>sous</p></li></ul></li><li><p>deux</p></li></ol>';
    const raw = serializeDeck({ theme: 'dark', slides: [createSlideFromLayout('bullets', { headingHtml: '<p>Fin</p>', bulletsHtml: html })] });
    const page = markdown();
    const text = page.serialize(page.parse(raw)).replace('un', 'un bis');
    assert.equal(parseDeck(withDeckOf(text, raw)).slides[0].elements[1].html, html.replace('un', 'un bis'));
});
