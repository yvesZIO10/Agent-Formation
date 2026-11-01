'use strict';

import Alpine from 'alpinejs';

/**
 * Mirrors Ai\Domain\ValueObjects\State.
 *
 * Kept in sync by hand — if you add a case there, add it here. The helpers
 * exist so nothing compares these numerically again: the old `state < 3` /
 * `state >= 3` guards silently depended on the enum's ordering, which is not a
 * property worth relying on the next time a case is added.
 */
export const ItemState = {
    DRAFT: 0,
    QUEUED: 1,
    PROCESSING: 2,
    COMPLETED: 3,
    FAILED: 4,
    AWAITING_INPUT: 5,
    UNREAD: 6,
};

/** Generation has not finished yet. */
export function isInFlight(state) {
    return state === ItemState.DRAFT
        || state === ItemState.QUEUED
        || state === ItemState.PROCESSING;
}

/** Finished successfully, whether or not the user has seen it. */
export function isSuccess(state) {
    return state === ItemState.COMPLETED || state === ItemState.UNREAD;
}

/** Nothing more will happen without new input. */
export function isTerminal(state) {
    return isSuccess(state) || state === ItemState.FAILED;
}

export function isFailed(state) {
    return state === ItemState.FAILED;
}

export function isUnread(state) {
    return state === ItemState.UNREAD;
}

export function isAwaitingInput(state) {
    return state === ItemState.AWAITING_INPUT;
}

/**
 * Exposes the helpers to Twig `x-if` / `:class` expressions as `$itemState`,
 * e.g. `x-if="$itemState.inFlight(image.state)"`.
 */
export function initItemState() {
    Alpine.magic('itemState', () => ({
        ...ItemState,
        inFlight: isInFlight,
        success: isSuccess,
        terminal: isTerminal,
        failed: isFailed,
        unread: isUnread,
        awaitingInput: isAwaitingInput,
    }));
}
