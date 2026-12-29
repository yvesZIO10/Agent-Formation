// node --test resources/assets/js/editor/visual-engine.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { getSchema } from '@tiptap/core';
import { wordExtensions } from '../extensions.js';
import {
    sketchCurvePath,
    sketchEllipsePaths,
    sketchPolygonPaths,
    sketchRoundedRectPaths,
} from './visual-sketch.js';
import { resolveVisualIcon, searchVisualIcons, VISUAL_ICON_KEYS } from './visual-icons.js';
import { DEFAULT_VISUAL_STYLE, VISUAL_PALETTES, VISUAL_STYLES } from './visual-styles.js';
import {
    VISUAL_ARCHETYPE_KEYS,
    buildVisualFromText,
    normalizeVisualSpec,
    parseVisualJson,
    serializeVisualJson,
    serializeVisualMarkdown,
    textForVisual,
} from './visual-spec.js';
import { compileVisualScene, compileVisualToDesignElements, explodeVisualToSlideElements } from './visual-layouts.js';
import {
    boardToNotebookMarkdown,
    compileSpecIntoBoard,
    createBlankBoard,
    mergeBoardsByFreshness,
    resolveInitialBoard,
} from './visual-boards-store.js';
import {
    adaptElementForDarkUi,
    adaptFillForDarkUi,
    adaptInkForDarkUi,
} from './visual-dark-adapt.js';
import { renderVisualSvgString } from './visual-svg.js';
import {
    BRAND_KIT_PALETTE_ID,
    applyBrandKitToElements,
    buildBrandKitSnapshot,
    isDarkBrandKitSnapshot,
    resolveVisualStyleWithBrandKit,
} from './visual-brand-kit.js';

test('default visual style is hand-drawn (croquis main levée) with deterministic dual-pass paths', () => {
    assert.equal(DEFAULT_VISUAL_STYLE, 'hand-drawn');
    const p1 = sketchRoundedRectPaths(10, 20, 200, 100, 16, 'node_a', 1.3);
    const p2 = sketchRoundedRectPaths(10, 20, 200, 100, 16, 'node_a', 1.3);
    assert.equal(p1.length, 2, 'hand-drawn uses dual-pass strokes');
    assert.deepEqual(p1, p2, 'seeded PRNG produces identical paths on re-render');

    const clean = sketchRoundedRectPaths(10, 20, 200, 100, 16, 'node_a', 0);
    assert.equal(clean.length, 1);

    assert.equal(sketchEllipsePaths(100, 100, 50, 40, 'ell', 1.2).length, 2);
    assert.equal(sketchPolygonPaths([[0, 0], [100, 0], [120, 50], [-20, 50]], 'poly', 1.2).length, 2);
    assert.ok(sketchCurvePath(0, 0, 50, 0, 50, 100, 100, 100, 'c', 1.1).startsWith('M 0 0 C'));
});

test('icon catalog resolves French and English semantic queries cleanly', () => {
    assert.ok(VISUAL_ICON_KEYS.length >= 35);
    assert.equal(resolveVisualIcon('Équipe membres'), 'users');
    assert.equal(resolveVisualIcon('paiement contribution tontine'), 'coins');
    assert.equal(resolveVisualIcon('workflow automatisation n8n'), 'workflow');
    assert.equal(resolveVisualIcon('sécurité conformité'), 'shield');
    assert.ok(searchVisualIcons('sécurité').some((i) => i.key === 'shield'));
});

test('buildVisualFromText extracts title, items, icons, and top 6 archetypes', () => {
    const sample = [
        '# Organisation d’une Tontine',
        '- Membres : 12 participantes qui cotisent chaque mois',
        '- Contributions : 25 000 F collectés à date fixe',
        '- Actions : valider les paiements et relancer le groupe',
        '- Tour de réception : attribution transparente à tour de rôle',
    ].join('\n');

    const spec = buildVisualFromText(sample);
    assert.equal(spec.style, 'hand-drawn');
    assert.equal(spec.title, 'Organisation d’une Tontine');
    assert.equal(spec.items.length, 4);
    assert.equal(spec.items[0].icon, 'users');
    assert.equal(spec.items[1].icon, 'coins');
    assert.equal(spec.suggestions.length, 6);
});

test('all 10 archetypes × all 6 styles compile cleanly into valid SVG scene graphs', () => {
    const base = buildVisualFromText([
        '# Workflow d’automatisation',
        '1. Point d’entrée : Formulaire web ou Slack reçoit le brief',
        '2. Agent IA : Synthétise le besoin et propose les tâches',
        '3. Validation : Le responsable valide les priorités',
        '4. Diffusion : Synchronisation avec Notion et Gmail',
    ].join('\n'));

    for (const archetype of VISUAL_ARCHETYPE_KEYS) {
        for (const styleId of Object.keys(VISUAL_STYLES)) {
            const scene = compileVisualScene({ ...base, archetype, style: styleId });
            assert.ok(scene.width > 0 && scene.height > 0);
            assert.ok(scene.nodes.length >= 3, `${archetype}/${styleId} should emit nodes`);
            for (const nd of scene.nodes) {
                assert.ok(nd.fillPath.length > 0, `${archetype}/${styleId} fillPath non-empty`);
                assert.ok(nd.strokePaths.length >= 1, `${archetype}/${styleId} strokePaths non-empty`);
                assert.ok(Number.isFinite(nd.x) && Number.isFinite(nd.y) && nd.w > 0 && nd.h > 0);
            }
        }
    }
});

test('VisualSpec serializes cleanly to Markdown fenced block and round-trips', () => {
    const spec = normalizeVisualSpec({
        title: 'Cycle produit',
        archetype: 'cycle',
        palette: 'brand',
        items: [
            { id: 'a', label: 'Découvrir', description: 'Interviews clients' },
            { id: 'b', label: 'Concevoir', description: 'Prototypes rapides' },
            { id: 'c', label: 'Livrer', description: 'Déploiement continu' },
        ],
    });
    const json = serializeVisualJson(spec);
    const restored = parseVisualJson(json);
    assert.equal(restored.archetype, 'cycle');
    assert.equal(restored.palette, 'brand');
    assert.equal(restored.items.length, 3);
    assert.ok(serializeVisualMarkdown(spec).startsWith('```visual\n'));
});

test('explodeVisualToSlideElements converts a smart visual into atomic, 2-level dissociable DesignCanvas elements', () => {
    const spec = buildVisualFromText('# Étapes\n- Analyser\n- Construire\n- Tester');
    const elements = explodeVisualToSlideElements(spec, { x: 80, y: 45, w: 1120, h: 630 }, 1, { groupId: 'grp_test' });
    const frames = elements.filter((e) => e.type === 'shape' && e.shape !== 'pill');
    const icons = elements.filter((e) => e.type === 'icon');
    const texts = elements.filter((e) => e.type === 'text');
    const connectors = elements.filter((e) => e.type === 'connector');
    assert.ok(texts.length >= 4, 'contains native title + atomic text inside every card');
    assert.ok(frames.length >= 3, 'contains native sketch card frames');
    assert.ok(icons.length >= 3, 'contains independently draggable atomic icons inside every card');
    assert.ok(connectors.length >= 2, 'contains dynamically bound connectors');
    assert.ok(frames.every((s) => s.sketch === true && s.groupId === 'grp_test' && Boolean(s.subGroupId)));
    assert.ok(icons.every((ic) => ic.groupId === 'grp_test' && Boolean(ic.subGroupId)));
    const frameIds = new Set(frames.map((s) => s.id));
    assert.ok(connectors.every((c) => frameIds.has(c.fromId) && frameIds.has(c.toId)), 'connectors bind directly to real frame IDs');
    for (const el of elements) {
        assert.ok(el.id);
        if (el.type !== 'connector') {
            assert.ok(el.w > 0 && el.h > 0);
        }
    }
});

test('buildVisualFromText smartly pairs title + description lines without colons', () => {
    const raw = [
        'Processus en 3 étapes',
        'Capturer',
        'collecter le besoin',
        'Structurer',
        'organiser les idées clés',
        'Partager',
        'diffuser un visuel clair',
    ].join('\n');
    const spec = buildVisualFromText(raw);
    assert.equal(spec.title, 'Processus en 3 étapes');
    assert.equal(spec.items.length, 3);
    assert.equal(spec.items[0].label, 'Capturer');
    assert.equal(spec.items[0].description, 'collecter le besoin');
    assert.equal(spec.items[1].label, 'Structurer');
    assert.equal(spec.items[1].description, 'organiser les idées clés');
    assert.equal(spec.items[2].label, 'Partager');
    assert.equal(spec.items[2].description, 'diffuser un visuel clair');

    const compiled = compileVisualToDesignElements(spec);
    const cardFrames = compiled.elements.filter((e) => e.type === 'shape' && e.shape !== 'pill');
    const atomicIcons = compiled.elements.filter((e) => e.type === 'icon');
    const cardTexts = compiled.elements.filter((e) => e.type === 'text' && e.groupId);
    assert.equal(cardFrames.length, 3);
    assert.equal(atomicIcons.length, 3);
    assert.equal(cardTexts.length, 3);
    assert.equal(compiled.elements.filter((e) => e.type === 'connector').length, 2);
    // Each card's frame, icon, and text share a distinct card groupId
    assert.equal(cardFrames[0].groupId, atomicIcons[0].groupId);
    assert.equal(cardFrames[0].groupId, cardTexts[0].groupId);
    assert.notEqual(cardFrames[0].groupId, cardFrames[1].groupId);
});

test('blank visual specs stay empty and infinite Napkin notebook markdown round-trips legacy & multi-visual pages', () => {
    const blank = normalizeVisualSpec({ title: 'Canevas libre', blank: true, elements: [] });
    assert.equal(blank.blank, true);
    assert.equal(blank.items.length, 0);
    assert.deepEqual(blank.elements, []);

    const b1 = compileSpecIntoBoard(
        createBlankBoard({ name: 'Page 1', scope: 'document' }),
        buildVisualFromText('Processus en 3 étapes\nCapturer\ncollecter\nStructurer\norganiser\nPartager\ndiffuser'),
    );
    const md = boardToNotebookMarkdown(b1);
    assert.ok(md.includes('```visual\n'), 'notebook markdown embeds live visual fence');
    assert.ok(md.includes('Processus en 3 étapes'), 'notebook markdown preserves prose');

    // Explicit multi-visual contentMarkdown is returned verbatim
    const multi = createBlankBoard({
        name: 'Page infinie',
        contentMarkdown: '## Idée 1\n\n```visual\n{"blank":true,"elements":[]}\n```\n\n## Idée 2\n\n```visual\n{"blank":true,"elements":[]}\n```',
    });
    assert.equal(boardToNotebookMarkdown(multi), multi.contentMarkdown);
});

test('visual-boards-store preserves persistent state across opens, supports workspace library, and never overwrites prior boards', () => {
    const b1 = compileSpecIntoBoard(
        createBlankBoard({ name: 'Canevas 1', scope: 'document' }),
        buildVisualFromText('Processus en 3 étapes\nCapturer\ncollecter\nStructurer\norganiser\nPartager\ndiffuser'),
    );
    const ws1 = createBlankBoard({ name: 'Template Équipe', scope: 'workspace', sourceText: 'Modèle partagé' });

    // Reopening directly without selection restores the exact last active canvas
    const reopen = resolveInitialBoard({ docBoards: [b1], wsBoards: [ws1], lastActiveId: b1.id });
    assert.equal(reopen.activeBoardId, b1.id);
    assert.equal(reopen.needsGenerate, false);

    // Opening from a NEW text selection creates a fresh board without destroying b1!
    const fromSel = resolveInitialBoard({ docBoards: [b1], wsBoards: [ws1], lastActiveId: b1.id, seedText: 'Nouveau sujet\nIdée A\nIdée B' });
    assert.equal(fromSel.docBoards.length, 2);
    assert.notEqual(fromSel.activeBoardId, b1.id);
    assert.equal(fromSel.needsGenerate, true);
    assert.ok(fromSel.docBoards.some((b) => b.id === b1.id && b.elements.length === b1.elements.length));

    // Freshness merge keeps whichever copy is newer
    const older = { ...b1, name: 'Old', updatedAt: 1000 };
    const newer = { ...b1, name: 'New', updatedAt: 2000 };
    const merged = mergeBoardsByFreshness([older], [newer], 'document');
    assert.equal(merged.length, 1);
    assert.equal(merged[0].name, 'New');
});

test('non-destructive dark mode adaptation converts light diagrams cleanly for dark UI without losing vibrant accents', () => {
    // Neutral dark ink lifts to warm off-white; vibrant brand accents stay vibrant; low-luminance cobalt lifts for WCAG AA
    assert.equal(adaptInkForDarkUi('#1f2328'), '#f4f4f2');
    assert.equal(adaptInkForDarkUi('#57606a'), '#a8a8a3');
    assert.equal(adaptInkForDarkUi('#fa5d19'), '#fa5d19');
    assert.notEqual(adaptInkForDarkUi('#2563eb'), '#2563eb', 'deep cobalt lifts gently for WCAG readability on dark charcoal');

    // White cards become warm charcoal; dark translucent pill tints become soft light tints
    assert.equal(adaptFillForDarkUi('#ffffff'), '#2e2e2b');
    assert.ok(adaptFillForDarkUi('#24292f22').startsWith('#f4f4f2'));

    // Scene compilation in darkUi adapts light styles while leaving explicit dark/blueprint styles untouched
    const spec = buildVisualFromText('# Étapes\n- Analyser\n- Construire\n- Tester');
    const lightScene = compileVisualScene(spec, { darkUi: false });
    const darkScene = compileVisualScene(spec, { darkUi: true });
    assert.equal(lightScene.style.bg, '#ffffff');
    assert.equal(darkScene.style.bg, '#262624');
    assert.equal(darkScene.style.text, '#f4f4f2');

    const blueprintScene = compileVisualScene({ ...spec, style: 'blueprint' }, { darkUi: true });
    assert.equal(blueprintScene.style.bg, '#0f294a');

    // Element-level adaptation preserves original object immutably
    const orig = { id: 's1', type: 'shape', shape: 'rounded', fill: '#ffffff', stroke: '#24292f', textColor: '#1f2328' };
    const adapted = adaptElementForDarkUi(orig);
    assert.equal(orig.fill, '#ffffff', 'original element is never mutated');
    assert.equal(adapted.fill, '#2e2e2b');
    assert.equal(adapted.stroke, '#f4f4f2');
    assert.equal(adapted.textColor, '#f4f4f2');
});

test('renderVisualSvgString produces crisp vector SVG for both compiled VisualSpecs and edited atomic elements', () => {
    const spec = buildVisualFromText('# Confiance et engagement\n- Fiabilité : promesses tenues\n- Transparence : règles claires\n- Recommandation : bouche à oreille');
    const autoSvg = renderVisualSvgString(spec, { transparentBg: true });
    assert.ok(autoSvg.startsWith('<svg ') && autoSvg.endsWith('</svg>'));
    assert.ok(autoSvg.includes('Confiance et engagement'));
    assert.ok(autoSvg.includes('Fiabilité'));

    const compiled = compileVisualToDesignElements(spec, { x: 0, y: 0, w: 1120, h: 630 });
    const atomicSvg = renderVisualSvgString({ ...spec, elements: compiled.elements }, { transparentBg: true });
    assert.ok(atomicSvg.startsWith('<svg ') && atomicSvg.endsWith('</svg>'));
    assert.ok(atomicSvg.includes('viewBox="0 0 1120 630"'));
    assert.ok(atomicSvg.includes('Fiabilité'));
    assert.ok(atomicSvg.includes('<path '), 'hand-drawn sketch shapes, icons and connectors are vector SVG paths');

    // fitContent trims empty vertical margins tightly for both atomic elements and compiled scenes
    const tightAtomicSvg = renderVisualSvgString({ ...spec, elements: compiled.elements }, { transparentBg: true, fitContent: true });
    const tightHMatch = tightAtomicSvg.match(/\bheight="(\d+)"/);
    assert.ok(tightHMatch && Number(tightHMatch[1]) < 480, `expected tight atomic SVG height < 480, got ${tightHMatch?.[1]}`);

    const tightCompiledSvg = renderVisualSvgString(spec, { transparentBg: true, preferElements: false, fitContent: true });
    const tightCompiledH = tightCompiledSvg.match(/\bheight="(\d+)"/);
    assert.ok(tightCompiledH && Number(tightCompiledH[1]) < 480, `expected tight compiled SVG height < 480, got ${tightCompiledH?.[1]}`);
});

test('Brand Kit snapshot builds harmonious visual palette, applies to hand-drawn/edited diagrams, and exports in SVG', () => {
    // Empty kit with no workspace accent returns null
    assert.equal(buildBrandKitSnapshot({ colors: [], fonts: [] }, { name: 'Empty' }), null);

    // Rich workspace Brand Kit extracts primary/secondary/accent/text/fonts
    const snap = buildBrandKitSnapshot({
        colors: [
            { hex: '#6d28d9', role: 'primary', name: 'Violet Marque' },
            { hex: '#0d9488', role: 'secondary', name: 'Turquoise' },
            { hex: '#f59e0b', role: 'accent', name: 'Or' },
            { hex: '#1e1b4b', role: 'text', name: 'Encre' },
        ],
        fonts: [
            { family: 'Montserrat', role: 'heading' },
            { family: 'Plus Jakarta Sans', role: 'body' },
        ],
    }, { name: 'Acme Corp', is_personal: false });

    assert.ok(snap);
    const branded = resolveVisualStyleWithBrandKit({ id: 'paper' }, {
        palette: BRAND_KIT_PALETTE_ID,
        brandKit: { ...snap, background: '#faf9f6' },
    });
    assert.equal(branded.bg, '#faf9f6');
    assert.equal(snap.primary, '#6d28d9');
    assert.equal(snap.secondary, '#0d9488');
    assert.deepEqual(snap.colors.slice(0, 3), ['#6d28d9', '#0d9488', '#f59e0b']);
    assert.equal(snap.headingFont, 'Montserrat');
    assert.equal(snap.bodyFont, 'Plus Jakarta Sans');
    assert.equal(isDarkBrandKitSnapshot(snap), false);

    // 1-color Brand Kit derives harmonious companion shades so multi-card diagrams stay rich
    const monoSnap = buildBrandKitSnapshot({ colors: [{ hex: '#e11d48', role: 'primary' }], fonts: [] });
    assert.ok(monoSnap && monoSnap.colors.length >= 3);
    assert.equal(monoSnap.colors[0], '#e11d48');

    // VisualSpec round-trips palette='brand-kit' + brandKit snapshot cleanly
    const baseSpec = buildVisualFromText('# Parcours client\n- Découverte : premier contact\n- Validation : accord KYC\n- Activation : mise en service');
    const brandedSpec = normalizeVisualSpec({ ...baseSpec, archetype: 'process-steps', palette: BRAND_KIT_PALETTE_ID, brandKit: snap });
    const reparsed = parseVisualJson(serializeVisualJson(brandedSpec));
    assert.equal(reparsed.palette, BRAND_KIT_PALETTE_ID);
    assert.equal(reparsed.brandKit.primary, '#6d28d9');
    assert.equal(reparsed.brandKit.headingFont, 'Montserrat');

    // Compiling hand-drawn visual with Brand Kit colors strokes, fills, icons & applies custom fonts
    const compiled = compileVisualToDesignElements(reparsed);
    const frames = compiled.elements.filter((e) => e.type === 'shape' && e.shape !== 'pill');
    const icons = compiled.elements.filter((e) => e.type === 'icon');
    const titleEl = compiled.elements.find((e) => e.type === 'text' && !e.groupId);
    assert.equal(frames[0].stroke, '#6d28d9');
    assert.equal(frames[1].stroke, '#0d9488');
    assert.equal(frames[2].stroke, '#f59e0b');
    assert.equal(icons[0].color, '#6d28d9');
    assert.ok(titleEl.customFontFamily.includes('Montserrat'));

    // In-place restyling preserves custom user positions while recoloring cards, badges, icons & connectors
    const moved = compiled.elements.map((el) => (el.id === frames[0].id ? { ...el, x: 123, y: 234 } : el));
    const restyled = applyBrandKitToElements(moved, monoSnap);
    const restyledFrame0 = restyled.find((e) => e.id === frames[0].id);
    assert.equal(restyledFrame0.x, 123);
    assert.equal(restyledFrame0.y, 234);
    assert.equal(restyledFrame0.stroke, '#e11d48');

    // Vector SVG export preserves Brand Kit colors & font family for PDF/Chat
    const svg = renderVisualSvgString({ ...reparsed, elements: compiled.elements }, { transparentBg: true, fitContent: true });
    assert.ok(svg.includes('#6d28d9'));
    assert.ok(svg.includes('#0d9488'));
    assert.ok(svg.includes('Montserrat'));
});

test('the diagram of a heading reads what is written under it, up to the next heading', () => {
    const p = (text) => ({ type: 'paragraph', content: [{ type: 'text', text }] });
    const h = (level, text) => ({ type: 'heading', attrs: { level }, content: [{ type: 'text', text }] });
    const list = { type: 'bulletList', content: ['3 colis ou plus : le quai', '1 ou 2 colis : rangement'].map((t) => ({ type: 'listItem', content: [p(t)] })) };
    const doc = getSchema(wordExtensions({})).nodeFromJSON({ type: 'doc', content: [h(2, 'La règle'), list, h(3, 'Détail'), p('Noter'), { type: 'horizontalRule' }, h(2, 'Suite'), p('Autre'), h(2, 'Seul')] });
    const of = (index) => { let pos = 0; for (let i = 0; i < index; i += 1) pos += doc.child(i).nodeSize; return textForVisual(doc, doc.child(index), pos); };
    const lines = of(0).split('\n').filter(Boolean);
    assert.deepEqual(lines, ['# La règle', '3 colis ou plus : le quai', '1 ou 2 colis : rangement', 'Détail', 'Noter']);
    const spec = buildVisualFromText(of(0));
    assert.equal(spec.title, 'La règle');
    assert.equal(spec.items.length, 4);
    assert.equal(of(3), 'Noter');
    assert.equal(of(7), 'Seul');
});
