import test from 'node:test';
import assert from 'node:assert/strict';

import {
    alignElements,
    buildConnectorPaths,
    buildElementMap,
    buildSmoothFreehandPath,
    cloneElementsForPaste,
    computeSmartSnap,
    computeTightVisualFrame,
    distributeElements,
    expandSelectionWithGroups,
    findIntersectingElementIds,
    fitElementsIntoBox,
    getSelectionBounds,
    normalizeFreehandPoints,
    scaleElementsInBounds,
    ungroupElements,
} from './scene-geometry.js';
import {
    createConnectorElement,
    createFreehandElement,
    createIconElement,
    createShapeElement,
    duplicateSlide,
    parseDeck,
    serializeDeck,
} from './slide-deck.js';

test('marquee selection finds intersecting shapes and expands grouped siblings', () => {
    const a = createShapeElement('rounded', { id: 'a', x: 100, y: 100, w: 120, h: 80, groupId: 'g1' });
    const b = createShapeElement('rounded', { id: 'b', x: 400, y: 100, w: 120, h: 80, groupId: 'g1' });
    const c = createShapeElement('rounded', { id: 'c', x: 700, y: 500, w: 120, h: 80 });

    const hits = findIntersectingElementIds([a, b, c], { x: 80, y: 80, w: 100, h: 100 });
    assert.deepEqual(hits.sort(), ['a', 'b']);

    const expanded = expandSelectionWithGroups([a, b, c], ['a']);
    assert.deepEqual(expanded.sort(), ['a', 'b']);
});

test('proportional group resize scales member coordinates and dimensions cleanly', () => {
    const a = createShapeElement('rounded', { id: 'a', x: 100, y: 100, w: 100, h: 100 });
    const b = createShapeElement('rounded', { id: 'b', x: 200, y: 100, w: 100, h: 100 });
    const orig = getSelectionBounds([a, b], ['a', 'b']);
    assert.equal(orig.x, 100);
    assert.equal(orig.w, 200);

    const scaled = scaleElementsInBounds([a, b], ['a', 'b'], orig, { x: 100, y: 100, w: 400, h: 200 });
    const sa = scaled.find((e) => e.id === 'a');
    const sb = scaled.find((e) => e.id === 'b');
    assert.equal(sa.x, 100);
    assert.equal(sa.w, 200);
    assert.equal(sa.h, 200);
    assert.equal(sb.x, 300);
    assert.equal(sb.w, 200);
});

test('alignElements and distributeElements work for multi-selection', () => {
    const a = createShapeElement('rounded', { id: 'a', x: 100, y: 120, w: 100, h: 80 });
    const b = createShapeElement('rounded', { id: 'b', x: 260, y: 200, w: 100, h: 80 });
    const c = createShapeElement('rounded', { id: 'c', x: 600, y: 310, w: 100, h: 80 });

    const alignedTop = alignElements([a, b, c], ['a', 'b', 'c'], 'top');
    assert.deepEqual(alignedTop.map((e) => e.y), [120, 120, 120]);

    const distributed = distributeElements([a, b, c], ['a', 'b', 'c'], 'horizontal');
    // Span from 100 to 700 = 600; total widths = 300; equal gaps = 150 -> x = 100, 350, 600
    assert.deepEqual(distributed.map((e) => e.x), [100, 350, 600]);
});

test('computeSmartSnap detects Canva equal horizontal spacing between two siblings', () => {
    const left = { id: 'l', type: 'shape', x: 100, y: 200, w: 100, h: 100 };
    const right = { id: 'r', type: 'shape', x: 400, y: 200, w: 100, h: 100 };
    // Exact center between 200 and 400 for a 100px box is x=250 (50px gap on both sides)
    const snapped = computeSmartSnap({ x: 253, y: 202, w: 100, h: 100 }, [left, right], 1280, 720, 9);
    assert.equal(snapped.x, 250);
    assert.equal(snapped.spacingGuides.length, 2);
    assert.equal(snapped.spacingGuides[0].gap, 50);
});

test('a branch crossing a third card uses the gutter and preserves manual ports', () => {
    const cards = [100, 320, 540].map((x, i) => createShapeElement('rounded', { id: 'n' + i, x, y: 200, w: 160, h: 80 }));
    const link = createConnectorElement({ fromId: 'n0', toId: 'n2', curve: 'curved' });
    const map = buildElementMap(cards);
    const result = buildConnectorPaths(link, map);
    assert.equal(result.side1, 'bottom');
    assert.equal(result.side2, 'bottom');
    assert.equal(result.labelPoint.y, 296);
    assert.equal(buildConnectorPaths({ ...link, fromPort: 'right' }, map).side1, 'right');
});

test('vertical links clear three intervening cards in both directions', () => {
    const map = buildElementMap([40, 155, 270, 385, 500].map((y, i) =>
        createShapeElement('rounded', { id: 'd' + i, x: 300, y, w: 180, h: 80 })));
    for (const [fromId, toId] of [['d0', 'd4'], ['d4', 'd0']]) {
        const result = buildConnectorPaths(createConnectorElement({ fromId, toId, curve: 'curved' }), map);
        assert.ok(result.labelPoint.x < 300 || result.labelPoint.x > 480);
        assert.equal(result.side1, result.side2);
    }
});

test('dynamic connectors re-route automatically when bound shapes move', () => {
    const n1 = createShapeElement('rounded', { id: 'n1', x: 100, y: 200, w: 160, h: 80 });
    const n2 = createShapeElement('rounded', { id: 'n2', x: 420, y: 200, w: 160, h: 80 });
    const conn = createConnectorElement({ id: 'c1', fromId: 'n1', toId: 'n2', sketch: true });

    const before = buildConnectorPaths(conn, buildElementMap([n1, n2, conn]));
    assert.equal(before.side1, 'right');
    assert.equal(before.side2, 'left');
    assert.ok(before.path.startsWith('M '));
    assert.ok(before.arrowEndPath.startsWith('M '));

    // Move n2 below n1 -> auto ports switch to bottom -> top!
    const n2Moved = { ...n2, x: 100, y: 480 };
    const after = buildConnectorPaths(conn, buildElementMap([n1, n2Moved, conn]));
    assert.equal(after.side1, 'bottom');
    assert.equal(after.side2, 'top');
});

test('freehand points normalize into resizable smooth quadratic Bezier path', () => {
    const raw = [
        { x: 100, y: 100 },
        { x: 101, y: 100 }, // redundant micro-point simplified away
        { x: 140, y: 130 },
        { x: 190, y: 110 },
        { x: 230, y: 160 },
    ];
    const norm = normalizeFreehandPoints(raw, 4);
    assert.ok(norm);
    assert.ok(norm.w >= 130);
    assert.ok(norm.h >= 60);
    assert.equal(norm.points.length, 4);
    const d = buildSmoothFreehandPath(norm.points, norm.w, norm.h);
    assert.ok(d.includes('Q '));
});

test('cloneElementsForPaste and fitElementsIntoBox preserve group and connector bindings with fresh IDs', () => {
    const n1 = createShapeElement('rounded', { id: 'n1', x: 100, y: 100, w: 160, h: 80, groupId: 'g1' });
    const n2 = createShapeElement('rounded', { id: 'n2', x: 340, y: 100, w: 160, h: 80, groupId: 'g1' });
    const c1 = createConnectorElement({ id: 'c1', fromId: 'n1', toId: 'n2', groupId: 'g1' });

    const pasted = cloneElementsForPaste([n1, n2, c1], { offsetX: 30, offsetY: 40 });
    assert.equal(pasted.length, 3);
    const [pn1, pn2, pc1] = pasted;
    assert.notEqual(pn1.id, 'n1');
    assert.notEqual(pn2.id, 'n2');
    assert.notEqual(pn1.groupId, 'g1');
    assert.equal(pn1.groupId, pn2.groupId);
    assert.equal(pc1.fromId, pn1.id);
    assert.equal(pc1.toId, pn2.id);

    const fitted = fitElementsIntoBox([n1, n2, c1], { x: 80, y: 80, w: 800, h: 400 }, { groupId: 'grp_ins' });
    assert.equal(fitted.length, 3);
    assert.ok(fitted.every((e) => e.groupId === 'grp_ins'));
    assert.equal(fitted[2].fromId, fitted[0].id);
    assert.equal(fitted[2].toId, fitted[1].id);
});

test('slide-deck round-trips enriched sketch shapes, connectors, freehand strokes, and groupIds', () => {
    const n1 = createShapeElement('diamond', {
        id: 's1',
        groupId: 'grp_1',
        sketch: true,
        icon: 'rocket',
        badge: '01',
        text: 'Démarrer',
        subtitle: 'Phase initiale',
        fontFamily: 'hand',
    });
    const n2 = createShapeElement('rounded', {
        id: 's2',
        groupId: 'grp_1',
        sketch: true,
        icon: 'check-circle',
        text: 'Valider',
    });
    const conn = createConnectorElement({ id: 'c1', groupId: 'grp_1', fromId: 's1', toId: 's2', dashed: true });
    const ink = createFreehandElement({ id: 'i1', stroke: '#fa5d19', strokeWidth: 5, highlighter: false });

    const serialized = serializeDeck({
        version: 1,
        theme: 'minimal',
        slides: [{ id: 'sld_1', layout: 'blank', bg: null, notes: '', elements: [n1, n2, conn, ink] }],
    });

    const parsed = parseDeck(serialized);
    assert.equal(parsed.slides.length, 1);
    const els = parsed.slides[0].elements;
    assert.equal(els.length, 4);
    assert.equal(els[0].shape, 'diamond');
    assert.equal(els[0].sketch, true);
    assert.equal(els[0].icon, 'rocket');
    assert.equal(els[0].badge, '01');
    assert.equal(els[0].subtitle, 'Phase initiale');
    assert.equal(els[0].groupId, 'grp_1');
    assert.equal(els[2].type, 'connector');
    assert.equal(els[2].fromId, 's1');
    assert.equal(els[2].toId, 's2');
    assert.equal(els[2].dashed, true);
    assert.equal(els[3].type, 'freehand');
    assert.equal(els[3].stroke, '#fa5d19');

    const dup = duplicateSlide(parsed.slides[0]);
    const dupConn = dup.elements.find((e) => e.type === 'connector');
    const dupShapes = dup.elements.filter((e) => e.type === 'shape');
    assert.equal(dupConn.fromId, dupShapes[0].id);
    assert.equal(dupConn.toId, dupShapes[1].id);
    assert.notEqual(dupShapes[0].groupId, 'grp_1');
    assert.equal(dupShapes[0].groupId, dupShapes[1].groupId);
});

test('2-level groupId/subGroupId dissociation and atomic icon round-trip', () => {
    const frame = createShapeElement('rounded', { id: 'f1', groupId: 'card_1', x: 100, y: 100, w: 220, h: 120, sketch: true });
    const ico = createIconElement('sparkles', { id: 'ic1', groupId: 'card_1', x: 190, y: 118, w: 32, h: 32, color: '#1f2328' });

    // Wrapping into a slide diagram group preserves card_1 inside subGroupId
    const wrapped = cloneElementsForPaste([frame, ico], { forceGroupId: 'grp_slide' });
    assert.equal(wrapped[0].groupId, 'grp_slide');
    assert.equal(wrapped[1].groupId, 'grp_slide');
    assert.ok(wrapped[0].subGroupId && wrapped[0].subGroupId === wrapped[1].subGroupId);

    // 1-level ungroup promotes subGroupId -> groupId (cards remain cohesive!)
    const level1 = ungroupElements(wrapped, wrapped.map((e) => e.id), { deep: false });
    assert.ok(level1[0].groupId && level1[0].groupId === level1[1].groupId);
    assert.equal(level1[0].subGroupId, null);

    // 2nd ungroup strips groupId completely (every atom is independent)
    const level2 = ungroupElements(level1, level1.map((e) => e.id), { deep: false });
    assert.equal(level2[0].groupId, null);
    assert.equal(level2[1].groupId, null);

    // Deep ungroup strips both levels in one call
    const deepOut = ungroupElements(wrapped, wrapped.map((e) => e.id), { deep: true });
    assert.equal(deepOut[0].groupId, null);
    assert.equal(deepOut[0].subGroupId, null);
    assert.equal(deepOut[1].groupId, null);
    assert.equal(deepOut[1].subGroupId, null);

    // Deck serialization preserves atomic icons and subGroupId
    const deckMd = serializeDeck({
        version: 1,
        theme: 'minimal',
        slides: [{ id: 'sld_ic', layout: 'blank', bg: null, notes: '', elements: wrapped }],
    });
    const reparsed = parseDeck(deckMd);
    const reIcon = reparsed.slides[0].elements.find((e) => e.type === 'icon');
    assert.ok(reIcon);
    assert.equal(reIcon.icon, 'sparkles');
    assert.equal(reIcon.groupId, 'grp_slide');
    assert.ok(reIcon.subGroupId);
});

test('computeTightVisualFrame hugs actual element bounds, expands past edges, and caps empty frames', () => {
    const empty = computeTightVisualFrame([], 1120, 630);
    assert.equal(empty.isEmpty, true);
    assert.equal(empty.viewW, 1120);
    assert.equal(empty.viewH, 360);

    // Two cards placed near the top -> massive bottom whitespace trimmed away cleanly
    const c1 = createShapeElement('rounded', { id: 'c1', x: 56, y: 110, w: 480, h: 260 });
    const c2 = createShapeElement('rounded', { id: 'c2', x: 580, y: 110, w: 480, h: 260 });
    const conn = createConnectorElement({ id: 'e1', fromId: 'c1', toId: 'c2' });
    const tight = computeTightVisualFrame([c1, c2, conn], 1120, 630);
    assert.equal(tight.isEmpty, false);
    assert.equal(tight.viewX, 20);
    assert.equal(tight.viewY, 76);
    assert.equal(tight.viewW, 1076);
    assert.equal(tight.viewH, 328);
    assert.ok(tight.viewH < 400, 'trims unwanted bottom margin vs 630px 16:9 nominal height');

    // Dragging a card below 630px automatically expands the frame downward
    const movedDown = { ...c2, y: 520 };
    const expanded = computeTightVisualFrame([c1, movedDown, conn], 1120, 630);
    assert.ok(expanded.viewY + expanded.viewH >= 520 + 260 + 34);

    // Compact single card respects minW / minH cleanly without blowing up
    const solo = createShapeElement('rounded', { id: 'solo', x: 400, y: 200, w: 120, h: 60 });
    const compact = computeTightVisualFrame([solo], 1120, 630);
    assert.equal(compact.viewW, 300);
    assert.equal(compact.viewH, 140);
});
