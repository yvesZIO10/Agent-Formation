import { __ } from '../base/translate';
import { plainAction } from './agent-operations.js';

/** Translate durable agent output into the ordinary chat message contract. */
export function agentArtifactLinks(text, artifacts = []) {
    const paths = new Map(artifacts.filter(a => !a.review_required && a.url && a.path).map(a => [a.path, a.url]));
    return text.replace(/\]\((?:file:\/\/|sandbox:)?(\/workspace\/[^)]+)\)/g, (match, path) => {
        const url = paths.get(path);
        return url ? `](${url})` : match;
    });
}

/** Une commande telle qu'on la lit : sans l'enveloppe du shell qui la lance. */
export function readableCommand(text = '') {
    const inner = String(text).trim().replace(/^\/(?:usr\/)?bin\/(?:ba|z)?sh\s+-l?c\s+/, '');
    return /^(["']).*\1$/s.test(inner) ? inner.slice(1, -1) : inner;
}

export function agentMessageParts(history, liveText = '', liveDetail = '', subagents = []) {
    const parts = [];
    const delegates = new Map();
    for (const entry of history) {
        // L'heure de chaque morceau du fil : les créations s'y placent à leur moment réel (27/09).
        const at = Number(entry.created_at) || null;
        if (entry.subagent_id) {
            const agent = subagents.find(row => row.id === entry.subagent_id);
            let part = delegates.get(entry.subagent_id);
            if (!part) {
                part = { id: 'delegate-' + entry.subagent_id, type: 'tool', name: 'delegate', label: agent?.name || __('Delegated assistant'), params: {}, detail: '', step: true, result: ['queued', 'running', 'in_progress'].includes(agent?.status) ? null : true };
                delegates.set(entry.subagent_id, part);
                parts.push(part);
            }
            part.detail = part.output = [part.detail, entry.text, entry.detail].filter(Boolean).join('\n\n');
            continue;
        }
        if (entry.role === 'instruction' && entry.from_person && entry.text) {
            // Ce que la personne a précisé pendant le travail, à sa place dans le déroulé.
            parts.push({ id: entry.id, type: 'instruction', text: entry.text, step: true, at });
        } else if (entry.role === 'commentary' && entry.text) {
            // Une étape (« je vais d'abord lire… ») se lit comme une étape, pas
            // comme la réponse : le fil la montre en petit, comme Claude Code.
            parts.push({ id: entry.id, type: 'text', text: entry.text, step: true, at });
        } else if (entry.role === 'assistant' && entry.text) {
            parts.push({ id: entry.id, type: 'text', text: entry.text, at });
        } else if (entry.role === 'reasoning' && entry.text) {
            parts.push({ id: entry.id, type: 'thinking', text: entry.text, step: true, at });
        } else if (entry.role === 'action' && (entry.text || entry.detail)) {
            // Un outil natif se dit en une phrase (« Créer le fichier test.docx ») ; son code reste dans le détail (25/09).
            // Une action d'Avatawork ou d'une connexion se dit par son libellé (« Déposer un livrable »),
            // pas « Utilisation d'un outil » au-dessus du libellé (recette 27/09).
            const plain = (entry.tool ? (plainAction(entry.tool.name, entry.tool.arguments || {}) || entry.tool.label || null) : null)
                || (entry.type === 'mcp_call' && entry.text ? entry.text : null);
            const label = plain || ({ command_execution: __('Running a command'), shell_call: __('Running a command'), web_search_call: __('Searching the web'), file_search_call: __('Searching documents'), mcp_call: __('Using a tool') })[entry.type] || __('Using a tool');
            parts.push({
                id: entry.id, type: 'tool', name: entry.type || 'agent_tool', at,
                label, plain: Boolean(plain), params: {}, detail: [entry.text, entry.detail].filter(Boolean).join('\n\n'),
                command: readableCommand(entry.tool?.arguments?.command || entry.text || ''), output: entry.detail || '', agentOutput: true, step: true,
                result: ['running', 'in_progress', 'queued'].includes(entry.status) ? null : (entry.detail || true),
            });
        }
    }
    if (liveDetail) parts.push({ id: 'agent-live-activity', type: 'thinking', text: liveDetail, step: true });
    if (liveText) parts.push({ id: 'agent-live-text', type: 'text', text: liveText });
    return parts;
}

/**
 * Le déroulé d'un Agent à la manière d'Atoms (25/09) : chaque phrase d'étape,
 * puis les outils qu'elle a lancés dans un même encadré, où les outils
 * consécutifs de même nature se replient en une ligne « N de plus ».
 */
export function agentStepSegments(steps = [], creations = []) {
    const segments = [];
    // Ses créations prennent leur place réelle dans le fil, juste après l'étape qui les a lancées,
    // au lieu d'un bloc à part en bas du message (recette 27/09). Celles qui se suivent forment une galerie.
    const queue = [...creations].sort((a, b) => (Number(a.created_at) || 0) - (Number(b.created_at) || 0));
    const place = (until) => {
        while (queue.length && (until === null || (Number(queue[0].created_at) || 0) < until)) {
            const creation = queue.shift();
            const last = segments.at(-1);
            if (last?.type === 'creations') last.items.push(creation);
            else segments.push({ id: 'creations-' + creation.id, type: 'creations', items: [creation] });
        }
    };
    for (const step of steps) {
        // Un morceau sans heure est le direct, toujours en dernier : les créations passent avant.
        place(step.at ? step.at : null);
        if (step.type === 'instruction') {
            segments.push({ id: step.id, type: 'you', text: String(step.text || '') });
            continue;
        }
        if (step.type !== 'tool') {
            segments.push({ id: step.id, type: 'step', text: String(step.text || '').replace(/\*\*|`/g, '') });
            continue;
        }
        let box = segments.at(-1);
        if (box?.type !== 'tools') {
            box = { id: 'tools-' + step.id, type: 'tools', rows: [] };
            segments.push(box);
        }
        const row = box.rows.at(-1);
        if (row?.name === step.name) row.tools.push(step);
        else box.rows.push({ id: step.id, name: step.name, tools: [step] });
    }
    place(null);
    return segments;
}

export function agentMessageFiles(artifacts = []) {
    return artifacts.filter(artifact => !artifact.review_required && artifact.url).map(artifact => ({
        // Une image remise par l'Agent (un storyboard) s'affiche en vignette, comme dans le chat.
        id: artifact.id, object: artifact.kind === 'image' ? 'image_file' : 'file', url: artifact.url,
        missionId: artifact.origin?.id || null,
        name: artifact.path?.split('/').pop() || '',
        extension: artifact.path?.split('.').pop() || '',
        documentId: artifact.document_id || null,
        canvasArtifactId: artifact.canvas_artifact_id || null,
        canvasVersion: artifact.canvas_version || null,
        libraryItemId: artifact.library_item_id || null,
        kind: artifact.kind || null,
        editable: artifact.editable === true,
        operations: artifact.operations || (artifact.kind === 'image' ? ['download', 'chat_canvas', 'image_studio']
            : artifact.kind === 'video' ? ['download', 'chat_canvas', 'video_studio']
                : artifact.editable ? ['download', 'edit'] : ['download']),
        format: artifact.format || artifact.path?.split('.').pop()?.toLowerCase() || null,
        version: Number(artifact.version) || null,
        lineageId: artifact.lineage_id || null,
        previousArtifactId: artifact.previous_artifact_id || null,
        size: artifact.size_bytes ?? artifact.size ?? null, generated: true,
        // Rendu dans le bloc de travail de l'Agent, pas en tête du message.
        agent: true,
        ...(artifact.width ? { width: artifact.width, height: artifact.height } : {}),
        // Un plan ou un son livré se lit dans le message (cards/message.twig).
        ...(['video', 'audio'].includes(artifact.kind) ? { media: artifact.kind } : {}),
        // A rendered film plays from its light copy (t24); url stays the original, for download.
        ...(artifact.preview_url ? { previewUrl: artifact.preview_url } : {}),
    }));
}
