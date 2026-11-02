const DEFAULT_REASONING_EFFORTS = ['low', 'medium', 'high'];
const REASONING_EFFORT_ORDER = ['minimal', 'low', 'medium', 'high', 'xhigh', 'max'];

export function normalizeReasoningForEditing(profile) {
    if (profile === true) {
        return { mode: 'intrinsic' };
    }

    if (!profile || typeof profile !== 'object' || Array.isArray(profile)) {
        return null;
    }

    return profile;
}

export function setReasoningProfileEnabled(capabilities, enabled, specs = null) {
    if (!enabled) {
        // Keep an explicit tombstone in the PATCH payload. Deleting the key
        // would make the API unable to distinguish "unchanged" from "disable".
        capabilities.reasoning = null;

        // reasoning_level only describes an enabled reasoning capability.
        // Remove the stale value immediately so the form and PATCH payload
        // cannot retain it after the capability has been disabled.
        if (specs && typeof specs === 'object') {
            delete specs.reasoning_level;
        }

        return;
    }

    capabilities.reasoning = { mode: null };
}

export function applyReasoningModeDefaults(reasoning) {
    if (reasoning.mode === 'intrinsic' || reasoning.mode === 'optional') {
        delete reasoning.effort;
        return;
    }

    reasoning.effort ??= { options: [...DEFAULT_REASONING_EFFORTS] };
}

export function toggleReasoningEffortOption(reasoning, value) {
    reasoning.effort ??= { options: [] };

    const options = reasoning.effort.options;
    const index = options.indexOf(value);

    if (index === -1) {
        options.push(value);
        options.sort((a, b) => REASONING_EFFORT_ORDER.indexOf(a) - REASONING_EFFORT_ORDER.indexOf(b));
        return;
    }

    options.splice(index, 1);
}
