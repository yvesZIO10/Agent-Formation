'use strict';

import { fold } from './meeting-speakers.js';

/** What a recording is (29/10): it decides what its page shows first. */
export const KINDS = ['meeting', 'dictation', 'other'];

/**
 * The recording's kind: the one chosen, else guessed from the voices, several
 * being a meeting and one a dictated note.
 */
export function recordingKind(transcription) {
    const chosen = transcription?.meta?.kind;
    if (KINDS.includes(chosen)) return chosen;

    const voices = new Set((transcription?.content?.segments || []).map((segment) => segment.speaker).filter(Boolean));

    return voices.size > 1 ? 'meeting' : 'dictation';
}

/** « 12:34 » or « 1:02:03 » in seconds. */
export function secondsOf(time) {
    return String(time).split(':').reduce((total, part) => total * 60 + Number(part), 0);
}

/** The passages that hold the search, accents aside; all of them without one. */
export function matchingSegments(segments, query) {
    const wanted = fold(query);
    const all = segments || [];

    return wanted ? all.filter((segment) => fold(segment.text).includes(wanted)) : all;
}

/** The passage a moment falls in: the last one to start before it. */
export function segmentAt(starts, seconds) {
    return starts.reduce((found, start) => (start <= seconds && start > (found ?? -1) ? start : found), null);
}

/** The report's times, [12:34], as links that play the moment: [12:34](#t=754). */
export function linkTimes(markdown) {
    return String(markdown || '').replace(
        /\[(\d{1,2}:\d{2}(?::\d{2})?)\](?!\()/g,
        (match, time) => `[${time}](#t=${secondsOf(time)})`,
    );
}

/**
 * A task from a meeting opens its text on the link to it (lot 3): the window
 * shows that link on its own, and gives it back when it saves.
 */
export function taskOrigin(description) {
    const text = String(description || '');
    const found = text.match(/^\[([^\]]+)\]\((\/app\/transcriber\/[^)\s]+)\)\s*/);

    return found
        ? { link: { label: found[1], href: found[2] }, text: text.slice(found[0].length) }
        : { link: null, text };
}

export function withTaskOrigin(link, text) {
    const rest = String(text || '').trim();

    return link ? `[${link.label}](${link.href})${rest ? `\n\n${rest}` : ''}` : String(text || '');
}

/** The report's text without its closing list of actions, which the page draws with its buttons. */
export function reportNotes(markdown, heading) {
    const text = String(markdown || '');
    const end = heading ? text.lastIndexOf(`## ${heading}`) : -1;

    return end > 0 ? text.slice(0, end).trimEnd() : text;
}

/** The actions by person, in order of appearance, those left to no one last. */
export function actionGroups(actions, nameOf, unassigned) {
    const groups = new Map();
    for (const action of actions || []) {
        const label = action.voice ? nameOf(action.voice) : action.who || '';
        if (!groups.has(label)) groups.set(label, []);
        groups.get(label).push(action);
    }
    const open = groups.get('');
    groups.delete('');
    const list = [...groups].map(([label, items]) => ({ label, items }));

    return open ? [...list, { label: unassigned, items: open }] : list;
}

/** A task made from an action comes back to it by its key. */
export function taskForAction(tasks, action) {
    return (tasks || []).find((task) => task.action === action.key) || null;
}

/** The meeting's tasks that no longer match an action, after the report was written again. */
export function otherTasks(tasks, actions) {
    const keys = new Set((actions || []).map((action) => action.key));

    return (tasks || []).filter((task) => task.readable && !keys.has(task.action));
}

/** The tab to show: the one picked while it applies, else the report, else the transcript. */
export function openTab(picked, open) {
    if (open[picked]) return picked;

    return open.report ? 'report' : 'transcript';
}
