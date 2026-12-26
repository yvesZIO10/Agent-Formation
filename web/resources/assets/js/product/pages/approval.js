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

const KEYS = { Enter: 'Entrée', Delete: 'Suppr', Backspace: 'Retour arrière', Space: 'Espace' };
const saidBy = ({ value, says, cut }) => (cut ? `${value}… (${cut} caractères en tout)` : says || value || '—');
const others = (more) => `${more} autre${more > 1 ? 's' : ''} champ${more > 1 ? 's' : ''}`;

/** An address as a person reads it: its page, then each thing it carries, in clear. */
function inAddress(url) {
    try {
        const { host, pathname, searchParams, hash } = new URL(url);
        return [['Page', host + decodeURIComponent(pathname)], ...searchParams, ['Et aussi', decodeURIComponent(hash.slice(1))]].filter(([, value]) => value);
    } catch {
        return [['Adresse', url]];
    }
}

/**
 * What the agent is about to do on a site, as that site says it: an address it opens, a gesture in the Chrome of the
 * creator, or what its own browser holds back until the click.
 */
export function webAct({ name, input }) {
    const { action, url, key, submit, sends = [] } = input || {};
    if (url) {
        const site = String(url).replace(/^[a-z]+:\/\//i, '').split(/[/?#]/)[0];
        return {
            title: `Ouvrir une adresse de ${site}`, verb: 'Ouvrir', danger: false, parts: [{ id: url, rows: inAddress(url), address: url }],
            note: 'Le site reçoit tout ce que cette adresse contient, et l’ouvrir peut suffire à valider, payer ou supprimer quelque chose : relisez-la.',
        };
    }
    if (name === 'chrome_browser') {
        const { id, site, path = '', by = '', title, about, fields = [], more } = sends[0] || {};
        const named = by && `« ${by.length > 60 ? `${by.slice(0, 60).trim()}…` : by} »`;
        return {
            title: {
                type: `Écrire${named && ` dans ${named}`}${submit ? ' et appuyer sur Entrée' : ''}`,
                press_key: `Appuyer sur ${KEYS[key] || key}${named && ` : ${named}`}`,
            }[action] || `Cliquer ${named ? `sur ${named}` : `dans la page ${site}`}`,
            verb: 'Confirmer',
            danger: key === 'Delete' || /supprim|delet|effac|eras|remov|vider|empty/i.test(by),
            parts: [{
                id,
                rows: [['Site', site], ['Dans', title], ['À côté', about], ...fields.map((field) => [field.name, saidBy(field)]), ['Et aussi', more && others(more)]].filter(([, value]) => value),
                address: `${site}${path}`,
            }],
            note: `Rien n’a encore été fait : l’agent ne fera ce geste dans votre Chrome qu’après votre clic.${by ? '' : ' Il n’a pas pu lire le nom de ce qu’il touche : regardez l’onglet « DemoBox » avant de confirmer.'}`,
        };
    }
    const sites = [...new Set(sends.map(({ site }) => site))];
    return {
        title: `Envoyer à ${sites.length === 1 ? sites[0] : `${sites.length} sites`}`,
        verb: 'Envoyer',
        danger: false,
        parts: sends.map((one) => ({
            id: one.id,
            about: [sites.length > 1 && one.site, one.by && `Bouton « ${one.by} »`].filter(Boolean).join(' · '),
            rows: one.fields.filter(({ hidden }) => !hidden).map((field) => [field.name, saidBy(field)]),
            added: [...one.fields.filter(({ hidden }) => hidden).map((field) => `${field.name} : ${saidBy(field)}`), ...(one.more ? [`et ${others(one.more)}`] : [])].join('\n'),
            address: `${one.method} ${one.site}${one.path}`,
        })),
        note: 'Rien n’est encore parti : le site ne reçoit ces informations qu’après votre clic.',
    };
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
    { at: `/users/${ID}`, title: (n) => `Retirer ${n || 'cette personne'} de l’entreprise`, verb: 'Retirer', from: '/assignments/choices', lost: () => ['Son accès à l’entreprise, tout de suite.'] },
    { at: `/categories/${ID}`, title: (n) => `Supprimer la catégorie ${n}`, from: '/categories', lost: () => [] },
    { at: `/software/${ID}`, title: (n) => `Supprimer le logiciel ${n}`, from: '/software', lost: () => [] },
    { at: `/knowledge/items/${ID}`, title: (n) => `Supprimer la ressource ${n}`, lost: () => ['La ressource, son fichier et ce que l’agent y avait lu.'] },
    { at: `/conversations/${ID}`, title: (n) => `Supprimer la conversation ${n}`, lost: () => ['Ses messages, ses documents, et ce qui y est programmé.'] },
    { at: `/schedules/${ID}`, title: () => null, from: '/work', whole: true, lost: (s) => [s && `${s.kind === 'task' ? 'La tâche' : 'Le rappel'} ${s.when} : ${s.text}`] },
    { at: `/conversation-folders/${ID}`, title: (n) => `Supprimer le dossier ${n}`, from: '/conversation-folders', lost: () => [] },
].map((kind) => ({ ...kind, at: new RegExp(`^/api/workspaces/[^/]+${kind.at}$`, 'i') }));

const nameOf = (item) => item?.title || item?.item?.title || item?.name || [item?.first_name, item?.last_name].filter(Boolean).join(' ') || item?.email || '';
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

/** What a person calls the usual settings of the application; the others are shown under their own name. */
const SETTINGS = {
    title: 'Titre', name: 'Nom', label: 'Nom', email: 'E-mail', role: 'Rôle', status: 'État', reason: 'Motif', decision: 'Décision', target: 'Pour',
    text: 'Texte', body: 'Texte', message: 'Message', content: 'Contenu', description: 'Description', reply: 'Réponse', answer: 'Réponse', question: 'Question',
    price: 'Prix', amount: 'Montant', code: 'Code', url: 'Adresse', target_url: 'Adresse', visibility: 'Visibilité',
    due_on: 'À finir avant le', due_days: 'Délai en jours', mandatory: 'Obligatoire', notify_learners: 'Prévenir les apprenants',
    user: 'Personne', user_id: 'Personne', people: 'Personnes', team: 'Équipe', team_id: 'Équipe', teams: 'Équipes', roles: 'Rôles',
    course: 'Formation', course_id: 'Formation', courses: 'Formations', path: 'Parcours', path_id: 'Parcours', section: 'Section', sections: 'Section', lesson: 'Leçon', lessons: 'Leçon',
    software_id: 'Logiciel', folder_id: 'Dossier', parent_id: 'Dossier parent', creator_seats: 'Places de créateur', learner_seats: 'Places d’apprenant',
    workspace_role: 'Rôle', default_role: 'Rôle par défaut', role_id: 'Rôle', members: 'Membres', member_ids: 'Membres', user_ids: 'Personnes', owner_id: 'Propriétaire',
    first_name: 'Prénom', last_name: 'Nom de famille', full_name: 'Nom', phone_number: 'Téléphone', address: 'Adresse', company_name: 'Entreprise', language: 'Langue', timezone: 'Fuseau horaire',
    subtitle: 'Sous-titre', summary: 'Résumé', note: 'Note', instructions: 'Consignes', prompt: 'Demande', rules: 'Règles', tags: 'Mots-clés', category: 'Catégorie', category_id: 'Catégorie',
    kind: 'Type', type: 'Type', mode: 'Mode', version: 'Version', changelog: 'Ce qui change', software: 'Logiciel', product_url: 'Adresse du produit', allowed_domains: 'Sites autorisés',
    enabled: 'Activé', active: 'Actif', archived: 'Archivé', pinned: 'Épinglé', publish: 'Publier', learner_visible: 'Visible des apprenants', show_in_catalogue: 'Visible au catalogue', downloadable: 'Téléchargeable',
    questions: 'Questions', choices: 'Choix', answers: 'Réponses', steps: 'Étapes', quiz: 'Quiz', pass_percent: 'Note de réussite (%)', score_percent: 'Note (%)', passed: 'Réussi', rating: 'Note', max_attempts: 'Essais au plus',
    percent: 'Remise (%)', coupon: 'Code promo', max_uses: 'Utilisations au plus', pack: 'Pack', plan: 'Forfait', plan_id: 'Forfait', limit: 'Limite', default_learner_cap: 'Limite par apprenant', pitch: 'Présentation', preview_lessons: 'Leçons en aperçu',
    starts_at: 'Début', starts_on: 'Début', ends_at: 'Fin', ends_on: 'Fin', duration_min: 'Durée en minutes', review_due_at: 'À revoir le', review_interval_days: 'À revoir tous les (jours)',
    holder: 'Titulaire du compte', account_number: 'Numéro de compte', bank_code: 'Banque', agent_name: 'Nom de l’agent', voice: 'Voix', max_seats: 'Places au plus', ids: 'Éléments', items: 'Éléments', item_ids: 'Ressources', kb_item_ids: 'Ressources', blocks: 'Bloc',
};
const CHOICES = {
    published: 'publié', archived: 'archivé', draft: 'brouillon', owner: 'propriétaire', admin: 'administrateur', creator: 'créateur', learner: 'apprenant',
    person: 'une personne', team: 'une équipe', company: 'toute l’entreprise', validated: 'validé', rejected: 'refusé', public: 'public', private: 'privé',
    text: 'texte', file: 'fichier', video: 'vidéo', link: 'lien',
};
const CHOSEN = ['role', 'workspace_role', 'default_role', 'status', 'visibility', 'target', 'decision', 'kind', 'type'];
const NUMBERS = /[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}/gi;
const MOST_FIELDS = 40;

/** Everything an action of the application carries, field by field and with names for numbers: what is left out is said. */
export function appFields(call, names = {}) {
    const rows = [];
    const walk = (value, at) => {
        const list = Array.isArray(value);
        if (value !== null && typeof value === 'object' && Object.keys(value).length > 0 && !(list && value.every((one) => one === null || typeof one !== 'object'))) {
            Object.entries(value).forEach(([key, one]) => walk(one, [...at, list ? Number(key) + 1 : key]));
            return;
        }
        const chosen = CHOSEN.includes(at.at(-1));
        const said = (one) => (one === true ? 'oui' : one === false ? 'non' : one === null || one === '' || typeof one === 'object' ? '(vide)' : (chosen && CHOICES[one]) || String(one));
        rows.push([
            at.map((part) => SETTINGS[part] || String(part).replace(/_/g, ' ')).join(' '),
            (list && value.length > 0 ? value.map(said).join(', ') : said(value)).replace(NUMBERS, (id) => names[id.toLowerCase()] || id),
        ]);
    };
    [call.api_action?.query, call.input?.body].forEach((part) => part && Object.keys(part).length > 0 && walk(part, []));
    return rows.length > MOST_FIELDS
        ? [...rows.slice(0, MOST_FIELDS), ['Et aussi', `${others(rows.length - MOST_FIELDS)}, à lire dans « Détails techniques »`]]
        : rows;
}

/** Where the name behind a number is read, by the word that announces it: the part of the path before it, or its field. */
const NAMED_IN = [
    [/^(course|lesson|section|changed_lesson)/, (path) => path.match(/\/courses\/[0-9a-f-]{36}/i)?.[0] || '/courses'],
    [/^path/, '/paths'], [/^team/, '/teams'], [/^role/, '/roles'], [/^categor/, '/categories'], [/^software/, '/software'],
    [/^(librar|media)/, '/library'], [/^webinar/, '/webinars'], [/^(folder|parent|kb|sop|items$)/, '/knowledge'], [/^(request|training)/, '/training-requests'],
    [/^replay/, '/replays'], [/^certificate/, '/certificates'], [/^assignment/, '/assignments'], [/^cloud/, '/cloud-sessions'], [/^workstation/, '/workstations'],
    [/^conversation-folder/, '/conversation-folders'], [/^conversation/, '/conversations'], [/^onboarding/, '/onboarding-rules'],
];

/**
 * The names behind the numbers of an action, read in the application with the rights of the creator: `target` for what
 * its path points at, `inside` for what holds it. A number whose name cannot be read stays a number.
 */
export async function namesIn(call, base, read) {
    const path = String(call.api_action?.path || '').replace(/^\/api\/workspaces\/[^/]+/, '');
    const wanted = new Map();
    const want = (value, word) => (typeof value === 'object' && value !== null
        ? Object.entries(value).forEach(([key, one]) => want(one, Array.isArray(value) ? word : key))
        : String(value).match(NUMBERS)?.forEach((id) => wanted.has(id.toLowerCase()) || wanted.set(id.toLowerCase(), word)));
    path.split('/').forEach((part, i, parts) => want(part, parts[i - 1]));
    const pointed = [...wanted.keys()];
    want([call.api_action?.query, call.input?.body], '');
    const placeOf = (word) => {
        const place = NAMED_IN.find(([words]) => words.test(word))?.[1] || '/assignments/choices';
        return typeof place === 'function' ? place(path) : place;
    };
    const lists = await Promise.all([...new Set([...wanted.values()].map(placeOf))].map((place) => read(base + place).catch(() => null)));
    const names = {};
    wanted.forEach((word, id) => {
        const name = nameOf(within(lists, id));
        if (name) {
            names[id] = name;
        }
    });
    return { names, unnamed: pointed.length > 0 && !names[pointed.at(-1)], target: names[pointed.at(-1)] || '', inside: pointed.slice(0, -1).map((id) => names[id]).filter(Boolean).reverse().join(' · ') };
}

/** The reason of a failed action, as the server wrote it for a person; never what it wrote for the agent. */
export function failureReason(result) {
    const said = result?.shown || result?.error;
    return typeof said === 'string' && said.trim() !== '' && (result.shown || !/[_{}<>`]|HTTP|SQL|API|\b(id|uuid|null)\b/i.test(said))
        ? said.trim()
        : 'L’action n’a pas pu être faite.';
}
