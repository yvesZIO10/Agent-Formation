'use strict';

/** How much of the spoken time each voice holds, A => 0.64 (29/10). */
export function talkShares(segments) {
    const seconds = {};
    let total = 0;
    for (const segment of Array.isArray(segments) ? segments : []) {
        const length = Math.max(0, Number(segment?.end) - Number(segment?.start)) || 0;
        if (!segment?.speaker || !length) continue;
        seconds[segment.speaker] = (seconds[segment.speaker] || 0) + length;
        total += length;
    }

    return Object.fromEntries(Object.entries(seconds).map(([speaker, value]) => [speaker, total ? value / total : 0]));
}

export const fold = (text) => String(text || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();

/** The members whose name holds what is typed, at most `limit`. */
export function matchingPeople(people, query, limit = 6) {
    const wanted = fold(query);

    return (Array.isArray(people) ? people : [])
        .filter((person) => !wanted || fold(person.name).includes(wanted))
        .slice(0, limit);
}

/** The member a typed name is, when it is exactly one member's name. */
export function memberNamed(people, name) {
    const wanted = fold(name);
    const found = wanted ? (people || []).filter((person) => fold(person.name) === wanted) : [];

    return found.length === 1 ? found[0] : null;
}
