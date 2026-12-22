/**
 * What an approval card says of an action, worked out from its input alone: no name of ours or of a
 * supplier on screen, and never a recipient left out (approval.test.mjs).
 */
const FIELDS = [
    ['De', /^(from|sender)(_?(email|address))?$/],
    ['À', /^(extra_)?(to|recipients?|to_recipients?)(_?(emails?|address(es)?|number|phone))?$|^phone(_number)?$/],
    ['Cc', /^cc(_?(recipients?|emails?))?$/],
    ['Cci', /^bcc(_?(recipients?|emails?))?$/],
    ['Canal', /^channel(_?(id|name))?$/],
    ['Invités', /^(attendees|invitees|guests)(_?emails?)?$/],
    ['Objet', /^(email_)?subject$/],
    ['Titre', /^(title|name|summary)$/],
    ['Début', /^start(_?(date|time|datetime|date_time))?$/],
    ['Fin', /^end(_?(date|time|datetime|date_time))?$/],
    ['Message', /^((message_|email_|html_|text_)?(body|text|content)|message|markdown_text|comment|description)$/],
];
const ADDRESS = /[\w.+-]+@[\w-]+(?:\.[\w-]+)+/g;
const isEmpty = (v) => v === null || v === undefined || v === '' || (typeof v === 'object' && Object.values(v).every(isEmpty));
const texts = (v) => {
    if (isEmpty(v)) {
        return [];
    }
    if (Array.isArray(v)) {
        return v.flatMap(texts);
    }
    return typeof v === 'object' ? [Object.values(v).flatMap(texts).join(' ')] : [String(v)];
};
const plain = (html) => (/<\/?[a-z][^>]*>/i.test(html)
    ? html.replace(/<(br|\/p|\/div|\/li|\/h\d)[^>]*>/gi, '\n').replace(/<[^>]+>/g, '').replace(/&nbsp;/g, ' ').replace(/&amp;/g, '&').replace(/\n{3,}/g, '\n\n').trim()
    : html);

/** The fields to read before saying yes, in their order, and the others for « Détails ». */
export function connectedToolFields(input, app = '') {
    const found = {};
    const rest = [];
    const walk = (object) => {
        for (const [key, value] of Object.entries(object)) {
            if (isEmpty(value)) {
                continue;
            }
            const name = key.replace(/([a-z])([A-Z])/g, '$1_$2').replace(/-/g, '_').toLowerCase();
            const label = FIELDS.find(([, names]) => names.test(name))?.[0];
            if (label) {
                const said = texts(value);
                found[label] = [...(found[label] || []), ...(label === 'Message' ? said.map(plain) : said)];
                if (label === 'Message' && said.some((s) => plain(s) !== s)) {
                    rest.push([key, value]);
                }
            } else if (typeof value === 'object' && !Array.isArray(value)) {
                walk(value);
            } else {
                rest.push([key, value]);
            }
        }
    };
    walk(input?.arguments && typeof input.arguments === 'object' ? input.arguments : {});

    // An address under a name we do not know is still someone who receives something.
    const shown = JSON.stringify(found);
    const others = [...new Set(JSON.stringify(rest).match(ADDRESS) || [])].filter((a) => !shown.includes(a));
    const mail = /(SEND|REPLY|FORWARD|DRAFT)/i.test(input?.tool || '') && /MAIL|OUTLOOK/i.test(input?.tool || '');
    if (mail) {
        found.De ??= [`Le compte ${app || 'de messagerie'} branché à DemoBox`];
        if (!found['À'] && others.length === 0) {
            found['À'] = ['Aucun destinataire indiqué'];
        }
    }
    const rows = FIELDS.filter(([label]) => found[label]).map(([label]) => [label, found[label].join(label === 'Message' ? '\n\n' : ', ')]);
    if (others.length > 0) {
        const after = rows.findLastIndex(([label]) => ['De', 'À', 'Cc', 'Cci'].includes(label));
        rows.splice(after + 1, 0, [others.length > 1 ? 'Autres adresses' : 'Autre adresse', others.join(', ')]);
    }
    return { rows, rest };
}

/** What the button of a connected action says: the act itself when it is a known one. */
export function connectedToolVerb(tool) {
    if (/(^|_)(DELETE|REMOVE|TRASH|PURGE|DESTROY|ARCHIVE)(_|$)/i.test(tool || '')) {
        return { label: /ARCHIVE/i.test(tool) ? 'Archiver' : 'Supprimer', danger: true };
    }
    return /(^|_)(SEND|REPLY|FORWARD)(_|$)/i.test(tool || '') && !/DRAFT/i.test(tool) ? { label: 'Envoyer', danger: false } : null;
}

const count = (n, one, many) => `${n} ${n > 1 ? many : one}`;
const ID = '([0-9a-f-]{36})';
/**
 * Each kind of thing the agent can delete: its path, how to name it, where to read it (`from`, itself by
 * default), whether that list is whole (`whole`: absent from it, it no longer exists) and what goes with it.
 */
const KINDS = [
    { at: `/teams/${ID}/members/${ID}`, title: (n) => `Retirer ${n || 'cette personne'} de l’équipe`, verb: 'Retirer', from: '/teams', lost: () => ['Sa place dans l’équipe et ce qui était attribué à l’équipe. Son compte reste dans l’entreprise.'] },
    { at: `/teams/${ID}`, title: (n) => `Supprimer l’équipe ${n}`, from: '/teams', whole: true, lost: (t) => [
        t?.members?.length > 0 && `Le regroupement de ${count(t.members.length, 'membre', 'membres')}. ${t.members.length > 1 ? 'Ils gardent leur compte' : 'Cette personne garde son compte'} dans l’entreprise.`,
        'Les formations et parcours attribués à cette équipe.',
    ] },
    { at: `/courses/${ID}/sections/${ID}`, title: (n) => `Supprimer la section ${n}`, from: '/courses/$1', whole: true, lost: (s) => [s?.lessons?.length > 0 && `${count(s.lessons.length, 'leçon', 'leçons')} avec ${s.lessons.length > 1 ? 'leur' : 'son'} contenu.`] },
    { at: `/courses/${ID}/lessons/${ID}`, title: (n) => `Supprimer la leçon ${n}`, from: '/courses/$1', whole: true, lost: () => ['Le contenu de la leçon et ses fichiers.'] },
    { at: `/courses/${ID}`, title: (n) => `Supprimer la formation ${n}`, lost: (c) => [c?.lessons_count > 0 ? `Ses sections et ${count(c.lessons_count, 'leçon', 'leçons')}. Les tutoriels restent dans la bibliothèque.` : 'Ses sections et ses leçons. Les tutoriels restent dans la bibliothèque.'] },
    { at: `/paths/${ID}`, title: (n) => `Supprimer le parcours ${n}`, lost: () => ['Le parcours et ses attributions. Ses formations restent, avec ce que vos salariés y ont appris.'] },
    { at: `/library/${ID}`, title: (n) => `Supprimer le tutoriel ${n}`, from: '/library', lost: () => ['Le tutoriel et ses fichiers vidéo.'] },
    { at: `/webinars/${ID}`, title: (n) => `Supprimer l’agent live ${n}`, lost: () => ['Sa configuration, ses sessions, leurs transcriptions et leurs mesures.'] },
    { at: `/roles/${ID}`, title: (n) => `Supprimer le rôle ${n}`, from: '/roles', whole: true, lost: () => ['L’accès aux documents que ce rôle donnait à ses membres.'] },
    { at: `/users/${ID}`, title: (n) => `Retirer ${n || 'cette personne'} de l’entreprise`, verb: 'Retirer', from: '/users', lost: () => ['Son accès à l’entreprise, tout de suite.'] },
    { at: `/categories/${ID}`, title: (n) => `Supprimer la catégorie ${n}`, from: '/categories', lost: () => [] },
    { at: `/software/${ID}`, title: (n) => `Supprimer le logiciel ${n}`, from: '/software', lost: () => [] },
    { at: `/knowledge/items/${ID}`, title: (n) => `Supprimer la ressource ${n}`, lost: () => ['La ressource, son fichier et ce que l’agent y avait lu.'] },
    { at: `/conversations/${ID}`, title: (n) => `Supprimer la conversation ${n}`, lost: () => ['Ses messages et ses documents.'] },
    { at: `/conversation-folders/${ID}`, title: (n) => `Supprimer le dossier ${n}`, from: '/conversation-folders', lost: () => [] },
].map((kind) => ({ ...kind, at: new RegExp(`^/api/workspaces/[^/]+${kind.at}$`, 'i') }));

const nameOf = (item) => item?.title || item?.name || [item?.first_name, item?.last_name].filter(Boolean).join(' ') || item?.email || '';
const within = (value, id) => {
    if (!value || typeof value !== 'object') {
        return null;
    }
    if (!Array.isArray(value) && [value.id, value.request_id].includes(id)) {
        return value;
    }
    for (const child of Object.values(value)) {
        const found = within(child, id);
        if (found) {
            return found;
        }
    }
    return null;
};

/** What a deletion takes away. `read(path)` reads the application; without an answer the card still says what it can. */
export async function describeDeletion(path, read) {
    const kind = KINDS.find((k) => k.at.test(path));
    if (!kind) {
        return null;
    }
    const [, ...ids] = path.match(kind.at);
    const root = path.slice(0, path.indexOf('/', '/api/workspaces/'.length));
    let item = null;
    let missing = false;
    try {
        const answer = await read(kind.from ? root + kind.from.replace('$1', ids[0]) : path);
        item = within(answer, ids.at(-1)) || (kind.from ? null : answer?.data ?? answer);
        missing = !item && Boolean(kind.whole);
    } catch (error) {
        missing = error?.status === 404 && (!kind.from || kind.from.includes('$1'));
    }
    const name = nameOf(item);
    return { title: name ? kind.title(name) : null, verb: kind.verb || 'Supprimer', lost: kind.lost(item).filter(Boolean), missing };
}

/** The reason of a failed action, as the server wrote it for a person; never what it wrote for the agent. */
export function failureReason(result) {
    const said = result?.shown || result?.error;
    return typeof said === 'string' && said.trim() !== '' && (result.shown || !/[_{}<>`]|HTTP|SQL|API|\b(id|uuid|null)\b/i.test(said))
        ? said.trim()
        : 'L’action n’a pas pu être faite.';
}
