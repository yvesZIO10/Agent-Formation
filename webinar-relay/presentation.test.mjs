import assert from 'node:assert/strict';
import test from 'node:test';
import { followDeck, hostAudible, pageMention, SpokenAnswers } from './presentation.mjs';

test('numéros en plusieurs trames et transitions sans commande', () => {
    const follow = followDeck([
        {page: 1, text: 'Déposer la caisse au dépôt.'},
        {page: 2, text: 'Déposer la caisse au comptoir turquoise.'},
        {page: 12, text: 'Relevé final.'},
    ]);
    assert.equal(follow('Déposer la caisse ', 1), null);
    assert.equal(follow('au comptoir turquoise.', 1), 2);
    assert.equal(follow('Selon la page 1', 2), null);
    assert.equal(follow('2, ', 2), 12);
    assert.equal(follow('Page deux. ', 12), 2);
    assert.equal(follow('Page 8. ', 2), null);
    assert.equal(follow('Retour à la première page.', 2), 1);
    assert.equal(pageMention('Allez à la page vingt et un.'), 21);
    assert.equal(pageMention('Page dix-huit'), 18);
});

test('des mots courants ne font pas sauter de page', () => {
    const follow = followDeck([
        {page: 1, text: 'Bienvenue au magasin'},
        {page: 2, text: 'Saluer, sourire'},
        {page: 4, text: 'Poser des questions et guider le client. Le noyer d\'informations, allonger les explications.'},
    ]);
    assert.equal(follow('Vous pouvez poser vos questions, je vais vous guider avec des explications. ', 1), null);
    assert.equal(follow('Ne pas le noyer d\'informations, ni allonger les explications. ', 1), 4);
});

test('la réponse à un participant qui garde le micro est entendue', () => {
    assert.equal(hostAudible(null, 0), true);
    assert.equal(hostAudible({ hasSpoken: false, lastVoiceAt: 0 }, 9000), false, 'pas encore de question');
    assert.equal(hostAudible({ hasSpoken: true, lastVoiceAt: 1000 }, 1200), false, 'il parle');
    assert.equal(hostAudible({ hasSpoken: true, lastVoiceAt: 1000 }, 1600), true, 'il a fini');
});

test('une citation exige le numéro attendu et le contenu, sans lecture concurrente', () => {
    const q = new SpokenAnswers();
    const sent = [], confirmed = [];
    const tick = (now,ready=true) => q.tick(now,ready,s=>sent.push(s),(entry,ok)=>confirmed.push([entry.id,ok]));
    q.add('a', 'Ana', 'Page 4. Rangez la caisse rouge.');
    q.add('b', 'Lou', 'Page 3. Le lot est vert.');
    tick(1,false);
    assert.equal(sent.length,0);
    tick(2);
    q.hear('Page 2. Rangez la caisse rouge.');
    tick(5000);
    assert.equal(confirmed.length,0);
    tick(15000);
    assert.equal(sent.length,2);
    q.hear('Page quatre. Rangez la caisse ');
    q.hear('rouge.');
    tick(16000);
    assert.deepEqual(confirmed,[['a',true]]);
    tick(17000);
    tick(32000);
    tick(47000);
    assert.deepEqual(confirmed,[['a',true],['b',false]]);
    assert.equal(sent.length,4);
});

test('un hôte hors ligne ne confirme aucune lecture', () => {
    const q = new SpokenAnswers();
    const done = [];
    q.add('a', 'Ana', 'Bonjour');
    for (const t of [10, 90020]) q.tick(t, true,()=>false, (entry,ok)=>done.push(ok));
    assert.deepEqual(done,[false]);
});
