'use strict';

import { __ } from '../base/translate';

const tool = (icon, label, processing_label, display_param = null) => ({
    icon,
    label,
    processing_label,
    display_param,
});

/**
 * What the thread shows for a tool: its icon, what it did, what it is doing,
 * and which of its parameters to print under the label. V5's `config.tools`
 * shape, kept in one place because the chat component runs on four hosts (the
 * Chat, the editor side chat, the floating panel, the hosted composer) and the
 * copies each kept had drifted apart.
 *
 * Keyed by the tool name the model calls. Renaming a key blanks the activity
 * row of every conversation already stored.
 */
export const TOOLS = {
    call_agent: tool('ti-robot', __('Calls an agent'), __('Preparing the agent’s work…')),
    schedule_agent: tool('ti-clock', __('Suggests an automation'), __('Preparing the routine…')),
    deposit_deliverable: tool('ti-file-check', __('Deliverable saved'), __('Saving the deliverable…'), 'filename'),
    generate_image: tool('ti-photo', __('Generated image'), __('Generating image...'), 'prompt'),
    generate_video: tool('ti-video', __('Generated video'), __('Generating video...'), 'prompt'),
    generate_speech: tool('ti-volume', __('Recorded voice-over'), __('Recording voice-over...'), 'text'),
    generate_music: tool('ti-music', __('Made a music'), __('Making a music...'), 'prompt'),
    pick_voice: tool('ti-microphone', __('Offered voices'), __('Finding voices...'), 'language'),
    transcribe_media: tool('ti-file-text', __('Transcribed a recording'), __('Transcribing...'), 'file'),
    web_scrap: tool('ti-world-www', __('Scraped website'), __('Scraping website...'), 'url'),
    google_search: tool('ti-brand-google', __('Searched Google'), __('Searching Google...'), 'query'),
    youtube: tool('ti-brand-youtube', __('Retrieved YouTube video'), __('Retrieving YouTube video...'), 'url'),
    web_search: tool('ti-world-search', __('Searched web'), __('Searching web...'), 'query'),
    embedding_search: tool('ti-file-search', __('Searched uploaded files'), __('Searching uploaded files...'), 'query'),
    key_facts: tool('ti-list-check', __('Retrieved key facts'), __('Retrieving key facts...'), 'query'),
    get_memory: tool('ti-brain', __('Retrieved memories'), __('Retrieving memories...'), 'query'),
    save_memory: tool('ti-brain', __('Updated memory'), __('Saving memory...'), 'query'),
    chat_history: tool('ti-history', __('Retrieved chat history'), __('Retrieving chat history...'), 'query'),
    knowledge_base: tool('ti-database-search', __('Searched knowledge base'), __('Searching knowledge base...'), 'query'),
    canvas_create: tool('ti-file-plus', __('Created a file'), __('Creating a file...'), 'title'),
    canvas_update: tool('ti-file-pencil', __('Updated a file'), __('Updating a file...'), 'identifier'),
    canvas_read: tool('ti-file-search', __('Read a file'), __('Reading a file...'), 'identifier'),
    ask_questions: tool('ti-help-circle', __('Asked for details'), __('Working out what to ask...'), 'preamble'),

    // Avatawork's own tools, same shape.
    generate_document: tool('ti-file-download', __('Generated document'), __('Generating document...'), 'title'),
    generate_pdf: tool('ti-file-type-pdf', __('Generated PDF'), __('Generating PDF...'), 'title'),
    web_read: tool('ti-world-www', __('Read web page'), __('Reading web page...'), 'url'),
    web_extract: tool('ti-schema', __('Extracted web data'), __('Extracting web data...'), 'prompt'),
    site_map: tool('ti-sitemap', __('Mapped website'), __('Mapping website...'), 'url'),
    site_crawl: tool('ti-route', __('Crawled website'), __('Crawling website...'), 'url'),
    web_monitor: tool('ti-radar', __('Checked web monitor'), __('Checking web monitor...'), 'url'),
    forget_memory: tool('ti-eraser', __('Forgot memory'), __('Forgetting memory...'), 'query'),
    search_workspace_knowledge: tool('ti-database-search', __('Consulted workspace knowledge'), __('Searching authorized workspace sources...'), 'query'),
    client_context: tool('ti-building', __('Retrieved client context'), __('Retrieving client context...')),
    work_folder_context: tool('ti-folder', __('Retrieved work folder context'), __('Retrieving work folder context...')),
    editor_document_context: tool('ti-file-text-spark', __('Document context'), __('Reading document...')),
    meeting_transcript: tool('ti-text-recognition', __('Read the transcript'), __('Reading the transcript...')),
    editor_document_edit: tool('ti-file-pencil', __('Edited the document'), __('Editing the document...'), 'summary'),
    side_discussion_context: tool('ti-messages', __('Retrieved source conversation'), __('Reading the source conversation...')),
};

/**
 * Ce qu'on affiche pour un outil dont personne n'a ecrit le libelle.
 *
 * Les outils Composio sont nommes par le fournisseur et ne peuvent pas etre
 * listes a l'avance, d'ou ce repli — utile pour tout outil futur.
 */
export function prettifyToolName(name, processing = false, mcpNames = {}) {
    const raw = String(name || '').trim();
    if (!raw) return '';

    const suffix = processing ? '...' : '';
    // mcp__<connection>_<id4>__<tool>: the connection's real name when the
    // chat knows it (04/10: « Mcp l agence x productio ae63 lire »).
    const mcp = raw.match(/^mcp__(.*?)__(.+)$/);
    if (mcp) {
        const connection = mcpNames[mcp[1].slice(-4).toLowerCase()] || capitalize(mcp[1].slice(0, -5).replace(/_/g, ' '));
        return `${connection} : ${capitalize(mcp[2].replace(/[_-]+/g, ' '))}${suffix}`;
    }

    const composio = raw.match(/^composio__(.+)$/);

    if (composio) {
        const parts = composio[1].split('_').filter(Boolean);
        const toolkit = capitalize(parts.shift() || '');
        const action = parts.join(' ');

        return action
            ? `${toolkit} : ${capitalize(action)}${suffix}`
            : `${toolkit}${suffix}`;
    }

    return capitalize(raw.replace(/[_-]+/g, ' ')) + suffix;
}

function capitalize(text) {
    return text ? text.charAt(0).toUpperCase() + text.slice(1) : text;
}
