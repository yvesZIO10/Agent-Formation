/** What is being written in a thread, kept on this device until it is sent. */
const DRAFT_KEY = (id) => `chat-draft:${id}`;
export const readDraft = (id) => {
    try {
        return localStorage.getItem(DRAFT_KEY(id)) || '';
    } catch {
        return '';
    }
};
/** The choices of the composer that go with this draft (its mode, the format of its film…): null without a draft. */
const DRAFT_CHOICES_KEY = (id) => `chat-draft-choices:${id}`;
export const readDraftChoices = (id) => {
    try {
        return (localStorage.getItem(DRAFT_KEY(id)) && JSON.parse(localStorage.getItem(DRAFT_CHOICES_KEY(id)))) || null;
    } catch {
        return null;
    }
};
export const saveDraft = (id, value, choices) => {
    try {
        if (value) {
            localStorage.setItem(DRAFT_KEY(id), value);
            if (choices) {
                localStorage.setItem(DRAFT_CHOICES_KEY(id), JSON.stringify(choices));
            }
        } else {
            localStorage.removeItem(DRAFT_KEY(id));
            localStorage.removeItem(DRAFT_CHOICES_KEY(id));
        }
    } catch {
        // Storage unavailable.
    }
};
