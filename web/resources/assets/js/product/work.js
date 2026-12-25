import { describeVideo } from './media/progress.js';
import { ACTIVE } from './request-status.js';

/** The groups of « En cours », in the order they are read: what waits for the creator comes first, what is for later last. */
export const GROUPS = [
    ['you', 'À vous de jouer'],
    ['working', 'En fabrication'],
    ['stopped', 'Arrêtés'],
    ['ready', 'Terminés cette semaine'],
];

/**
 * One line of the server (WorkRequestHandler) said in words: its group, what happens, the button it carries and what
 * that button opens. Null when nothing is to be said of it. `question` is the card in words,
 * `said` the sentence of a tutorial being filmed (requestLine).
 */
export function describeWork(line, { question = '', said = (request) => request.status, now = Date.now() } = {}) {
    const { request, running } = line;
    const video = request?.video || null;
    const p = video?.progress;
    const seen = describeVideo(p, { startedAt: p?.since ? now - (p.now - p.since) * 1000 : null, now });
    const title = (request?.title || video?.title || line.title || 'Conversation sans titre').trim();
    const canvas = video ? { kind: 'video', mediaId: video.id } : request?.version ? { kind: 'scenario' } : null;
    const base = { id: line.id, running, title, canvas: null, picture: video?.poster_url || p?.film?.pictures?.at(-1) || video?.preview_url || null, film: null, steps: [], active: 0 };
    if (line.question) {
        return { ...base, group: 'you', text: `Votre accord est attendu${question ? ` : ${question}` : ''}`, action: 'Répondre' };
    }
    if (['needs_code', 'needs_decision'].includes(request?.status)) {
        return { ...base, group: 'you', text: said(request), action: 'Répondre' };
    }
    if (seen?.state === 'review') {
        return { ...base, group: 'you', text: `${seen.title}. ${seen.hint}`, action: 'Relire', canvas, film: video.id };
    }
    if (!video && ['proposed', 'validated'].includes(request?.status) && !running) {
        return { ...base, group: 'you', text: said(request), action: request.status === 'proposed' ? 'Relire' : 'Lancer', canvas: request.status === 'proposed' ? canvas : null };
    }
    if (line.held) {
        return {
            ...base,
            title: (line.title || title).trim(),
            group: 'you',
            text: line.held === 'budget' ? 'L’agent a atteint la limite de crédits de ce travail. Ce qui est fait est gardé.' : 'En pause. Ce qui est fait est gardé.',
            action: line.held === 'budget' ? 'Continuer' : 'Reprendre',
        };
    }
    if (seen && ['working', 'waiting'].includes(seen.state) && p.phase !== 'documents') {
        return { ...base, group: 'working', text: [seen.title, seen.line].filter(Boolean).join('. '), action: 'Suivre', canvas, film: p.phase === 'film' ? video.id : null, steps: seen.steps, active: seen.active };
    }
    if (request && ACTIVE.includes(request.status) && !['animation_2d', 'ingested_video'].includes(request.software)) {
        return { ...base, group: 'working', text: said(request), action: 'Suivre' };
    }
    if (running) {
        return { ...base, title: (line.title || title).trim(), group: 'working', text: 'L’agent répond dans la conversation.', action: 'Suivre' };
    }
    if (seen?.state === 'failed' || request?.status === 'failed') {
        return { ...base, group: 'stopped', text: seen?.reason || seen?.title || said(request), action: 'Reprendre' };
    }
    if (video?.status === 'ready') {
        return { ...base, group: 'ready', text: 'Prête à regarder.', action: 'Regarder', canvas };
    }
    return null;
}
