import assert from 'node:assert/strict';
import { appFields, connectedToolFields, connectedToolVerb, describeDeletion, failureReason, namesIn, webAct } from './approval.js';

const mail = connectedToolFields({ tool: 'GMAIL_SEND_EMAIL', arguments: {
    recipient_email: 'a@x.test', subject: 'Compte rendu', body: '<p>Bonjour</p><p>Voici</p>', is_html: true, thread_id: null, user_id: 'me',
    extra_recipients: [], bcc: ['cachee@x.test'], from_email: 'moi@x.test', reply_target: 'autre@x.test',
} }, 'Gmail');
assert.deepEqual(mail.rows, [['De', 'moi@x.test'], ['À', 'a@x.test'], ['Cci', 'cachee@x.test'], ['Autre adresse', 'autre@x.test'], ['Objet', 'Compte rendu'], ['Message', 'Bonjour\nVoici']]);
assert.deepEqual(mail.rest.map(([k]) => k), ['body', 'is_html', 'user_id', 'reply_target']);
// Nested, camelCase and lists of objects: nobody is left out.
const graph = connectedToolFields({ tool: 'OUTLOOK_SEND_EMAIL', arguments: { message: { toRecipients: [{ emailAddress: { address: 'b@x.test' } }], bccRecipients: [{ emailAddress: { address: 'c@x.test' } }] } } }, 'Outlook');
assert.ok(JSON.stringify(graph.rows).includes('b@x.test') && JSON.stringify(graph.rows).includes('c@x.test'), JSON.stringify(graph.rows));
assert.equal(connectedToolFields({ tool: 'GMAIL_SEND_EMAIL', arguments: {} }, 'Gmail').rows[1][1], 'Aucun destinataire indiqué');

assert.equal(connectedToolVerb('GMAIL_SEND_EMAIL').label, 'Envoyer');
assert.equal(connectedToolVerb('NOTION_DELETE_BLOCK').danger, true);
assert.equal(connectedToolVerb('GMAIL_CREATE_EMAIL_DRAFT'), null);

// A form held by the browser of the agent: read as on the page, and nothing it carries left out.
const form = webAct({ name: 'cloud_browser', input: { action: 'send', sends: [{ id: 'envoi-1', by: 'Commander', method: 'POST', site: 'pizza.test', path: '/commande', more: 2, fields: [
    { name: 'Taille', value: 'm', says: 'Moyenne', hidden: false }, { name: 'Heure', value: '', hidden: false },
    { name: 'Note', value: 'abc', cut: 5300, hidden: false }, { name: 'csrf', value: 'x1', hidden: true },
] }] } });
assert.equal(form.title, 'Envoyer à pizza.test');
assert.deepEqual(form.parts[0].rows, [['Taille', 'Moyenne'], ['Heure', '—'], ['Note', 'abc… (5300 caractères en tout)']]);
assert.equal(form.parts[0].about, 'Bouton « Commander »');
assert.equal(form.parts[0].added, 'csrf : x1\net 2 autres champs');
assert.equal(form.parts[0].address, 'POST pizza.test/commande');

// A gesture in the Chrome of the creator, with the words of the page.
const sends = [{ id: 'g1', site: 'mail.test', path: '/redaction', by: 'Envoyer', title: 'Nouveau message', about: 'Awa Koné', fields: [{ name: 'Message', value: 'Bonjour' }], more: 1 }];
const click = webAct({ name: 'chrome_browser', input: { action: 'click', sends } });
assert.deepEqual([click.title, click.verb, click.danger], ['Cliquer sur « Envoyer »', 'Confirmer', false]);
assert.deepEqual(click.parts[0].rows, [['Site', 'mail.test'], ['Dans', 'Nouveau message'], ['À côté', 'Awa Koné'], ['Message', 'Bonjour'], ['Et aussi', '1 autre champ']]);
const chrome = (input, by) => webAct({ name: 'chrome_browser', input: { ...input, sends: [{ ...sends[0], by }] } });
assert.equal(chrome({ action: 'type', submit: true }, 'Message').title, 'Écrire dans « Message » et appuyer sur Entrée');
assert.equal(chrome({ action: 'press_key', key: 'Enter' }, 'Message').title, 'Appuyer sur Entrée : « Message »');
assert.equal(chrome({ action: 'press_key', key: 'Delete' }, 'Facture 12').danger, true);
assert.equal(chrome({ action: 'click' }, 'Tout supprimer').danger, true);
// Nothing could be read of it: the card says so, and where to look.
assert.equal(chrome({ action: 'click' }, '').title, 'Cliquer dans la page mail.test');
assert.match(chrome({ action: 'click' }, '').note, /regardez l’onglet/);
// An address is read in clear, with all it carries, and as it is under « Détails ».
for (const name of ['chrome_browser', 'cloud_browser']) {
    const url = 'https://pizza.test/d%C3%A9jeuner?note=Bien%20cuite%2C%20merci&a=1&a=2#fin';
    const opened = webAct({ name, input: { action: 'open_tab', url } });
    assert.deepEqual([opened.title, opened.verb, opened.parts[0].address], ['Ouvrir une adresse de pizza.test', 'Ouvrir', url]);
    assert.deepEqual(opened.parts[0].rows, [['Page', 'pizza.test/déjeuner'], ['note', 'Bien cuite, merci'], ['a', '1'], ['a', '2'], ['Et aussi', 'fin']]);
}
assert.deepEqual(webAct({ name: 'chrome_browser', input: { url: 'https://pizza.test/%E0%A4' } }).parts[0].rows, [['Adresse', 'https://pizza.test/%E0%A4']], 'what cannot be read in clear is shown as it is');

const ws = '/api/workspaces/01a2668b-5cdc-7077-8cc5-c97d8316b655';
const T = '01a2668b-0000-7077-8cc5-c97d8316b655';

// An action of the application: all it carries is on the card, what it erases too, and names stand for numbers.
const C = '01a2668b-0000-7077-8cc5-00000000000c';
const L = '01a2668b-0000-7077-8cc5-00000000000d';
const act = {
    api_action: { method: 'PATCH', path: `/api/workspaces/{workspace}/courses/${C}/lessons/${L}`, query: { notify_learners: true } },
    input: { summary: 'Corrige une faute', body: { title: 'Ouvrir la caisse', description: null, team_id: T.toUpperCase(), role: 'admin', tags: [], blocks: [{ kind: 'text', body: 'admin' }, { kind: 'file' }], owner_id: ws.slice(-36) } },
};
const lists = {
    [`${ws}/courses/${C}`]: { data: { id: C, title: 'Tenue de caisse', sections: [{ id: 's', title: 'Début', lessons: [{ id: L, title: 'Ouvrir' }] }] } },
    [`${ws}/teams`]: { data: [{ id: T, name: 'Support Abidjan' }] },
};
const asked = [];
const known = await namesIn(act, ws, async (p) => { asked.push(p); if (!lists[p]) { throw new Error('403'); } return lists[p]; });
assert.deepEqual([known.target, known.inside, known.unnamed], ['Ouvrir', 'Tenue de caisse', false]);
assert.deepEqual(asked.sort(), [`${ws}/assignments/choices`, `${ws}/courses/${C}`, `${ws}/teams`], 'each list once');
assert.deepEqual(appFields(act, known.names), [
    ['Prévenir les apprenants', 'oui'], ['Titre', 'Ouvrir la caisse'], ['Description', '(vide)'], ['Équipe', 'Support Abidjan'], ['Rôle', 'administrateur'],
    ['Mots-clés', '(vide)'], ['Bloc 1 Type', 'texte'], ['Bloc 1 Texte', 'admin'], ['Bloc 2 Type', 'fichier'], ['Propriétaire', ws.slice(-36)],
]);
assert.equal((await namesIn({ api_action: { path: `/api/workspaces/{workspace}/teams/${C}` } }, ws, async () => ({ data: [] }))).unnamed, true);
const many = appFields({ input: { body: Object.fromEntries(Array.from({ length: 45 }, (_, i) => [`k${i}`, i])) } });
assert.deepEqual([many.length, many.at(-1)], [41, ['Et aussi', '5 autres champs, à lire dans « Détails techniques »']]);
assert.deepEqual(appFields({ api_action: {}, input: {} }), []);
assert.deepEqual(appFields({ input: { body: { workspace_role: 'admin' } } }), [['Rôle', 'administrateur']]);

const team = await describeDeletion(`${ws}/teams/${T}`, async (p) => { assert.equal(p, `${ws}/teams`); return { data: [{ id: T, name: 'Support Abidjan', members: [1, 2, 3] }] }; });
assert.equal(team.title, 'Supprimer l’équipe Support Abidjan');
assert.match(team.lost[0], /3 membres/);
assert.equal((await describeDeletion(`${ws}/teams/${T}`, async () => ({ data: [] }))).missing, true);
assert.equal((await describeDeletion(`${ws}/users/${T}`, async () => ({ data: [] }))).missing, false);
assert.equal((await describeDeletion(`${ws}/courses/${T}`, async () => { throw Object.assign(new Error(), { status: 404 }); })).missing, true);
assert.equal(await describeDeletion(`${ws}/logo`, async () => ({})), null);
const planned = await describeDeletion(`${ws}/schedules/${T}`, async (p) => { assert.equal(p, `${ws}/work`); return { data: [], schedules: [{ id: T, kind: 'task', when: 'chaque lundi à 09:00', text: 'Dis qui est en retard.' }] }; });
assert.deepEqual(planned.lost, ['La tâche chaque lundi à 09:00 : Dis qui est en retard.']);

assert.equal(failureReason({ shown: 'Cette personne a déjà ce parcours.', error: 'x' }), 'Cette personne a déjà ce parcours.');
assert.equal(failureReason({ error: 'Erreur API (422) : {"param":"due_on"}' }), 'L’action n’a pas pu être faite.');
console.log('approval OK');
