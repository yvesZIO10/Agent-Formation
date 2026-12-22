import assert from 'node:assert/strict';
import { connectedToolFields, connectedToolVerb, describeDeletion, failureReason } from './approval.js';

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

const ws = '/api/workspaces/01a2668b-5cdc-7077-8cc5-c97d8316b655';
const T = '01a2668b-0000-7077-8cc5-c97d8316b655';
const team = await describeDeletion(`${ws}/teams/${T}`, async (p) => { assert.equal(p, `${ws}/teams`); return { data: [{ id: T, name: 'Support Abidjan', members: [1, 2, 3] }] }; });
assert.equal(team.title, 'Supprimer l’équipe Support Abidjan');
assert.match(team.lost[0], /3 membres/);
assert.equal((await describeDeletion(`${ws}/teams/${T}`, async () => ({ data: [] }))).missing, true);
assert.equal((await describeDeletion(`${ws}/users/${T}`, async () => ({ data: [] }))).missing, false);
assert.equal((await describeDeletion(`${ws}/courses/${T}`, async () => { throw Object.assign(new Error(), { status: 404 }); })).missing, true);
assert.equal(await describeDeletion(`${ws}/logo`, async () => ({})), null);

assert.equal(failureReason({ shown: 'Cette personne a déjà ce parcours.', error: 'x' }), 'Cette personne a déjà ce parcours.');
assert.equal(failureReason({ error: 'Erreur API (422) : {"param":"due_on"}' }), 'L’action n’a pas pu être faite.');
console.log('approval OK');
