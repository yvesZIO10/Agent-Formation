// node --test resources/assets/js/product/canvas/scenario-doc.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { fromMarkdown, parsePartial, sameGestures, sameScenario, ScenarioError, toMarkdown } from './scenario-doc.js';

const version = {
    introduction: '# Saisir une facture\n\nEn **deux** gestes.',
    conclusion: '- vérifier le total\n- enregistrer',
    etapes: [
        { action: 'left_click', cible: 'Nouvelle facture', valeur: '', avant: '', attendu: 'Le formulaire', facultative: false, irreversible: false, commentaire: 'On ouvre une *nouvelle* facture.\n\n## Un titre dans le texte' },
        { action: 'type', cible: 'Client', valeur: 'Diallo « SARL »', avant: 'Le formulaire vide', attendu: '', facultative: true, irreversible: false },
        { action: 'double_click', cible: 'Ligne 1', valeur: '', avant: '', attendu: '', facultative: false, irreversible: false },
        { action: 'triple_click', cible: 'Paragraphe', valeur: '', avant: '', attendu: '', facultative: false, irreversible: false },
        { action: 'right_click', cible: 'Cellule A1', valeur: '', avant: '', attendu: '', facultative: false, irreversible: false },
        { action: 'left_click_drag', cible: 'Coin haut gauche de la toile', valeur: 'Coin bas droit de la toile', avant: '', attendu: 'Un rectangle', facultative: false, irreversible: false },
        { action: 'key', cible: 'Clavier', valeur: 'ctrl+s', avant: '', attendu: 'Enregistré', facultative: false, irreversible: true, commentaire: 'On enregistre.' },
    ],
};

test('a version goes into the document and comes back the same', () => {
    const md = toMarkdown(version, (n) => (n === 1 ? '/previews/1/1' : null));
    assert.match(md, /^## Étape 1 · Clic sur « Nouvelle facture »$/m);
    assert.match(md, /^## Étape 2 · Saisir « Diallo « SARL » » dans « Client » \(facultative\)$/m);
    assert.match(md, /^## Étape 6 · Glisser de « Coin haut gauche de la toile » vers « Coin bas droit de la toile »$/m);
    assert.match(md, /^## Étape 7 · Touche « ctrl\+s » \(irréversible\)$/m);
    assert.match(md, /^!\[Aperçu de l'étape 1\]\(\/previews\/1\/1\)$/m);

    const back = fromMarkdown(md);
    assert.equal(back.introduction, version.introduction);
    assert.equal(back.conclusion, version.conclusion);
    assert.ok(sameGestures(back.etapes, version.etapes), JSON.stringify(back.etapes, null, 1));
    assert.equal(back.etapes[0].commentaire, version.etapes[0].commentaire, 'a heading that is not a step stays words');
    assert.equal(back.etapes[1].commentaire, undefined, 'no empty commentaire');
    assert.ok(sameScenario(back, version));
});

test('the creator writes a step by hand, numbers and all', () => {
    const back = fromMarkdown('Intro\n\n## Étape · clic droit sur «Fichier»\n\n## étape 9 - Touche « Entrée » sur « Champ total »\nAttendu : la somme');
    assert.deepEqual(back.etapes.map((s) => [s.action, s.cible, s.valeur, s.attendu]), [
        ['right_click', 'Fichier', '', ''],
        ['key', 'Champ total', 'Entrée', 'la somme'],
    ]);
});

test('a step the platform cannot read names its line', () => {
    assert.throws(() => fromMarkdown('Intro\n\n## Étape 1 · Cliquer partout'), (e) => e instanceof ScenarioError && e.line === 3);
    // Words stuck in front of a step heading would lose the step: refused, not read as words.
    assert.throws(() => fromMarkdown('## Étape 1 · Clic sur « A »\n\n## On clique ici.Étape 2 · Clic sur « B »'), (e) => e instanceof ScenarioError && e.line === 3);
    // A step turned into another heading level is still a step.
    assert.equal(fromMarkdown('### Étape 1 · Clic sur « A »').etapes[0].cible, 'A');
    // In a code block, it is only text.
    assert.equal(fromMarkdown('```\n## Étape 1 · n’importe quoi\n```').etapes.length, 0);
});

test('a word changed keeps the gestures, a gesture changed does not', () => {
    const md = toMarkdown(version);
    assert.ok(sameGestures(fromMarkdown(md.replace('On enregistre.', 'On sauvegarde.')).etapes, version.etapes));
    assert.ok(!sameGestures(fromMarkdown(md.replace('« ctrl+s »', '« ctrl+shift+s »')).etapes, version.etapes));
    assert.ok(!sameScenario(fromMarkdown(md.replace('On enregistre.', 'On sauvegarde.')), version));
});

test('Claude input cut anywhere still shows what is written', () => {
    const full = JSON.stringify({ steps: [{ action: 'left_click', cible: 'Nouvelle « facture »', commentaire: 'Un \\"clic\\"' }, { action: 'type', cible: 'Client', facultative: true }] });
    for (let cut = 0; cut <= full.length; cut++) {
        const partial = parsePartial(full.slice(0, cut));
        assert.ok(partial === null || typeof partial === 'object', `cut at ${cut}`);
    }
    assert.deepEqual(parsePartial(full), JSON.parse(full));
    assert.deepEqual(parsePartial('{"steps":[{"action":"left_click","cible":"Nouv'), { steps: [{ action: 'left_click', cible: 'Nouv' }] });
    assert.deepEqual(parsePartial('{"title":"Plan","content":"# Pl'), { title: 'Plan', content: '# Pl' });
    assert.equal(parsePartial(''), null);
});

test('the gestures survive the editor, which escapes some characters', async () => {
    const { markdown } = await import('../../editor/extensions.js');
    const md = markdown();
    const steps = [{ action: 'type', cible: 'Client_1', valeur: 'A*B [x] ctrl+s', avant: 'Vide', attendu: 'Rempli', facultative: true, irreversible: false }];
    const edited = md.serialize(md.parse(toMarkdown({ etapes: steps })));
    assert.match(edited, /\_/, 'the editor did escape');
    assert.ok(sameGestures(fromMarkdown(edited).etapes, steps));
});

test('a table Claude writes stays a table in the editor', async () => {
    const { markdown } = await import('../../editor/extensions.js');
    const md = markdown();
    const edited = md.serialize(md.parse(['| Champ | Valeur |', '| --- | --- |', '| HT | 60,00 € |'].join('\n')));
    assert.match(edited, /^\| Champ +\| Valeur +\|$/m);
    assert.match(edited, /^\| HT +\| 60,00 € \|$/m);
});

test('the screenshots stay in the editor and are left out when read back', async () => {
    const { markdown } = await import('../../editor/extensions.js');
    const md = markdown();
    const steps = [{ action: 'left_click', cible: 'Ligne 1', valeur: '', avant: 'A', attendu: 'B', facultative: false, irreversible: false, commentaire: 'Texte.' }];
    const edited = md.serialize(md.parse(toMarkdown({ etapes: steps }, () => '/api/previews/1/1')));
    assert.ok(edited.includes("![Aperçu de l'étape 1](/api/previews/1/1)"));
    assert.ok(sameScenario(fromMarkdown(edited), { etapes: steps }));
});

test('a target with quotes in it, as the agent writes them, comes back whole', () => {
    const steps = [
        { action: 'left_click', cible: 'Lien « Inscrivez votre entreprise », à droite du texte « Nouveau ici ? »' },
        { action: 'type', cible: 'Champ « Nom »', valeur: 'Société « A » dans « B »' },
    ];
    assert.ok(sameGestures(fromMarkdown(toMarkdown({ etapes: steps })).etapes, steps));
});

test('text typed straight into the page names no field, and comes back the same', () => {
    const steps = [{ action: 'type', cible: '', valeur: 'Compte rendu de réunion' }];
    const md = toMarkdown({ etapes: steps });
    assert.equal(md, '## Étape 1 · Saisir « Compte rendu de réunion »');
    assert.ok(sameGestures(fromMarkdown(md).etapes, steps));
    // A document written before this fix still reads.
    assert.ok(sameGestures(fromMarkdown('## Étape 1 · Saisir « Compte rendu de réunion » dans «  »').etapes, steps));
});
