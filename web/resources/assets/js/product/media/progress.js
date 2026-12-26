import { useSyncExternalStore } from 'react';

/**
 * Where the work on a video is. One source for the thread and the canvas: whatever one of them reads from the server
 * (`progress`, MediaPlayback::progress), both show, at the same moment and in the same words.
 */

/** Media were gathered for a film nobody asked yet: there is no video to follow. */
export const onlyGathered = (video) => Boolean(video?.is_2d && !video.is_film && video.status === 'uploading');

/** What the film studio goes through (FilmJobs::STEPS), in the creator's words. */
export const FILM_STEPS = {
    plan: 'Scénario',
    voix: 'Voix',
    dessin: 'Dessin',
    controle: 'Contrôle des images',
    rendu: 'Rendu',
    son: 'Musique et mixage',
    verification: 'Vérification',
    livraison: 'Livraison',
};
const STEPS = Object.keys(FILM_STEPS);

const known = new Map();
const again = new Set();
const listeners = new Set();
let version = 0;
const tell = () => {
    version += 1;
    listeners.forEach((listener) => listener());
};
let clock = null;
const subscribe = (listener) => {
    listeners.add(listener);
    // One clock for every view: the time that passes changes everywhere at once.
    clock ??= setInterval(tell, 5000);
    return () => {
        listeners.delete(listener);
        if (listeners.size === 0) {
            clearInterval(clock);
            clock = null;
        }
    };
};

/** An answer of the server on this video, asked at `askedAt`: an older one arriving late changes nothing. */
export function reportVideo(id, progress, askedAt) {
    const before = known.get(id);
    if (!id || (before && before.askedAt > askedAt)) {
        return;
    }
    // The start on the clock of this computer, kept as first read: the time shown never goes back.
    const same = before && before.progress?.since === progress?.since && before?.progress?.phase === progress?.phase;
    const startedAt = same ? before.startedAt : progress?.since ? Date.now() - (progress.now - progress.since) * 1000 : null;
    known.set(id, { progress: progress || null, askedAt, startedAt });
    if (progressKey(before?.progress) !== progressKey(progress) || before?.progress?.film?.detail !== progress?.film?.detail) {
        tell();
    }
}

/** Each reading signs the same picture anew: its first link is kept, or the picture blinks. A link lives five minutes. */
const links = new Map();
export function stableLink(url, now = Date.now()) {
    if (!url) {
        return null;
    }
    const path = url.split('?')[0];
    const kept = links.get(path);
    if (kept && now - kept.at < 240000) {
        return kept.url;
    }
    links.set(path, { url, at: now });
    return url;
}

/** Changes when what the panels hold must be read again: another phase, another stage. */
export const progressKey = (progress) => (progress ? [progress.phase, progress.waiting, progress.film?.stage, progress.film?.reached, progress.film?.step, progress.film?.ahead, progress.film?.draft_at].join(':') : '');

/** The creator asked for this video again: neither view offers it twice. */
export function askedAgain(id) {
    again.add(id);
    tell();
}

export function useVideoProgress(id) {
    useSyncExternalStore(subscribe, () => version);
    const entry = known.get(id);
    return describeVideo(entry?.progress, { startedAt: entry?.startedAt, again: again.has(id) });
}

export function elapsed(startedAt, now = Date.now()) {
    const minutes = Math.max(0, Math.floor((now - startedAt) / 60000));
    if (minutes < 1) {
        return 'depuis moins d’une minute';
    }
    // No-break spaces: a duration never splits at the end of a line.
    return minutes < 60 ? `depuis ${minutes}\u00a0min` : `depuis ${Math.floor(minutes / 60)}\u00a0h\u00a0${String(minutes % 60).padStart(2, '0')}`;
}

const TITLES = {
    sending: ['Envoi de la vidéo en cours', 'Envoi de la vidéo en cours'],
    preparing: ['La vidéo attend sa préparation', 'Préparation de la vidéo en cours'],
    render: ['La vidéo attend son rendu', 'Rendu de la vidéo en cours'],
    montage: ['La vidéo attend son montage', 'Montage en cours'],
    documents: ['Vidéo disponible. Le guide et la présentation attendent leur tour', 'Vidéo disponible. Guide et présentation en préparation'],
};
const SHORT = { sending: 'Envoi…', preparing: 'Préparation…', render: 'Rendu…', montage: 'Montage…', documents: 'Prête' };
const CLOSE = 'Vous pouvez fermer cette page\u00a0: un message vous préviendra dans le fil.';

/**
 * The words of both views, or null when nothing is under way.
 *
 * `state` is working, waiting, review, failed or cancelled. `steps` is the frieze of a film; `active` its lit step,
 * or a half (0.5: the first is done, no other said yet) while the studio has not said where it is.
 */
export function describeVideo(progress, { startedAt = null, again: asked = false, now = Date.now() } = {}) {
    if (!progress) {
        return null;
    }
    const { phase, waiting, film } = progress;
    const time = startedAt ? elapsed(startedAt, now) : null;
    const base = { phase, key: progressKey(progress), short: waiting ? 'En attente' : SHORT[phase], steps: [], active: 0, line: time ? `En cours ${time}.` : null, pictures: film?.pictures || [], hint: CLOSE, reason: null, asked };
    if (phase === 'cancelled') {
        return { ...base, state: 'cancelled', short: 'Annulé', title: 'Film annulé', line: null, hint: 'Vous l’avez annulé. Rien n’est en cours.' };
    }
    if (phase === 'failed' || phase === 'montage_failed') {
        const reason = (progress.reason || '').trim().replace(/^./, (c) => c.toUpperCase()).replace(/([^.!?…])$/, '$1.');
        return {
            ...base,
            state: 'failed',
            short: 'Échec',
            title: phase === 'montage_failed' ? 'Le montage n’a pas abouti' : progress.is_film ? 'Le film n’a pas pu être fabriqué' : 'La vidéo n’a pas pu être préparée',
            line: null,
            hint: null,
            reason: `${reason || 'La fabrication s’est arrêtée avant la fin.'}${phase === 'montage_failed' ? ' La vidéo reste lisible telle quelle.' : ''}`,
            retry: phase === 'montage_failed' ? 'Relance le montage de la vidéo.' : progress.is_film ? 'Relance la fabrication du film, avec la même demande.' : 'La vidéo n’a pas pu être préparée. Relance-la.',
        };
    }
    if (phase !== 'film') {
        const steps = progress.is_film && phase === 'preparing' ? STEPS.map((s) => FILM_STEPS[s]) : [];
        return {
            ...base,
            state: waiting ? 'waiting' : 'working',
            title: steps.length > 0 ? 'Le film est fait : préparation de la lecture' : TITLES[phase]?.[waiting ? 0 : 1] || 'Vidéo en préparation',
            line: time ? `${waiting ? 'En attente' : 'En cours'} ${time}.` : null,
            steps,
            active: steps.length - 1,
        };
    }

    const style = film.new_style ? ` du style « ${film.new_style} »` : '';
    const steps = STEPS.map((s) => FILM_STEPS[s]);
    if (film.stage === 'review') {
        return {
            ...base,
            state: 'review',
            short: 'À valider',
            title: film.new_style ? `Style « ${film.new_style} » prêt à être vu` : 'Scénario prêt à relire',
            line: null,
            hint: 'La fabrication attend votre accord.',
            steps,
        };
    }
    const planning = film.stage === 'plan';
    const at = STEPS.indexOf(film.reached);
    const active = planning ? 0 : at > 0 ? at : 0.5;
    if (waiting) {
        return {
            ...base,
            state: 'waiting',
            title: film.ahead > 0
                ? `En file d’attente\u00a0: ${film.ahead} ${film.ahead > 1 ? 'demandes passent' : 'demande passe'} avant la vôtre`
                : startedAt ? 'L’atelier va reprendre votre demande' : 'L’atelier prend votre demande dans un instant',
            line: null,
            steps,
            active,
        };
    }
    // A picture drawn again during the render: the film does not go back, the line says what is done.
    const doing = film.step && film.step !== film.reached && !planning ? `Reprise, ${FILM_STEPS[film.step].toLowerCase()} : ` : '';
    const where = planning ? 'Scénario' : at > 0 ? `${steps[at]}, étape ${at + 1} sur ${steps.length}` : null;
    const detail = (film.detail || '').trim().replace(/\.$/, '');
    return {
        ...base,
        state: 'working',
        short: planning ? 'Scénario…' : 'Fabrication…',
        title: planning ? (style ? `L’atelier dessine le style « ${film.new_style} »` : film.draft_at ? 'Le texte du scénario est écrit' : 'L’atelier écrit le scénario du film') : `L’atelier fabrique le film${style ? ` de démonstration${style}` : ''}`,
        line: [[where, detail && `${doing}${detail}`].filter(Boolean).join(' · ') || 'L’atelier n’a pas encore dit où il en est', time && `En cours ${time}`].filter(Boolean).join('. ') + '.',
        hint: planning ? (film.draft_at ? 'Vous pouvez déjà le lire. Vous pourrez le modifier et le valider quand ses images seront prêtes.' : 'Quelques minutes. Vous le relirez avant toute fabrication.') : `De quelques minutes à plusieurs heures selon le style. ${CLOSE}`,
        steps,
        active,
    };
}
