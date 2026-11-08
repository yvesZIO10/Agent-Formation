// node --test resources/assets/js/product/canvas/scenario-doc.test.mjs (Vite resolves the same imports in the page).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { fromDoc, parsePartial, sameDocument, sameGestures, toDoc } from './scenario-doc.js';
import { markdown } from './extensions.js';

const md = markdown();

test('a version goes into the document and comes back the same', () => {
    const version = {
        introduction: '# Saisir une facture\n\nEn **deux** gestes.',
        conclusion: '- vérifier le total\n- enregistrer',
        etapes: [
            { action: 'left_click', cible: 'Nouvelle facture', valeur: '', avant: '', attendu: 'Le formulaire', facultative: false, irreversible: false, commentaire: 'On ouvre une *nouvelle* facture.' },
            { action: 'type', cible: 'Client', valeur: 'Diallo SARL', avant: '', attendu: '', facultative: true, irreversible: false },
        ],
    };
    const back = fromDoc(toDoc(version, md), md);

    assert.equal(back.introduction, version.introduction);
    assert.equal(back.conclusion, version.conclusion);
    assert.equal(back.etapes[0].commentaire, 'On ouvre une *nouvelle* facture.');
    assert.equal(back.etapes[1].commentaire, undefined, 'no empty commentaire');
    assert.ok(sameGestures(back.etapes, version.etapes));
});

test('a block between two steps belongs to the step above it', () => {
    const doc = {
        type: 'doc',
        content: [
            { type: 'etape', attrs: { action: 'key', cible: 'Clavier', valeur: 'ctrl+s' }, content: [] },
            { type: 'paragraph', content: [{ type: 'text', text: 'Puis on enregistre.' }] },
            { type: 'etape', attrs: { action: 'left_click', cible: 'OK' }, content: [] },
        ],
    };
    const back = fromDoc(doc, md);
    assert.equal(back.etapes[0].commentaire, 'Puis on enregistre.');
    assert.equal(back.introduction, '');
    assert.equal(back.etapes.length, 2);
});

test('a gesture changed is seen, a word changed is not', () => {
    const steps = [{ action: 'type', cible: 'Client', valeur: 'A', commentaire: 'x' }];
    assert.ok(sameGestures(steps, [{ ...steps[0], commentaire: 'y' }]));
    assert.ok(!sameGestures(steps, [{ ...steps[0], valeur: 'B' }]));
    assert.ok(!sameGestures(steps, [...steps, steps[0]]));
});

test('a document read back unchanged is not a change to save', () => {
    const version = { introduction: 'Intro', conclusion: '', etapes: [{ action: 'key', cible: 'Clavier', valeur: 'ctrl+s', avant: '', attendu: '', facultative: false, irreversible: false }] };
    assert.ok(sameDocument(fromDoc(toDoc(version, md), md), version));
    assert.ok(!sameDocument({ ...version, introduction: 'Autre' }, version));
    assert.ok(!sameDocument({ ...version, etapes: [{ ...version.etapes[0], commentaire: 'Mot' }] }, version));
});

test('Claude input cut anywhere still shows what is written', () => {
    const full = JSON.stringify({ steps: [{ action: 'left_click', cible: 'Nouvelle « facture »', commentaire: 'Un \\"clic\\"' }, { action: 'type', cible: 'Client', facultative: true }] });
    for (let cut = 0; cut <= full.length; cut++) {
        const partial = parsePartial(full.slice(0, cut));
        assert.ok(partial === null || typeof partial === 'object', `cut at ${cut}`);
    }
    assert.deepEqual(parsePartial(full), JSON.parse(full));
    assert.deepEqual(parsePartial('{"steps":[{"action":"left_click","cible":"Nouv'), { steps: [{ action: 'left_click', cible: 'Nouv' }] });
    assert.deepEqual(parsePartial('{"steps":[{"action":"left_click"},{"act'), { steps: [{ action: 'left_click' }, {}] });
    assert.deepEqual(parsePartial('{"steps":[{"facultative":tr'), { steps: [{}] });
    assert.equal(parsePartial(''), null);
});
