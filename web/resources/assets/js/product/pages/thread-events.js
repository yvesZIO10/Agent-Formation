/**
 * A thread as the page holds it: read whole from the server, then moved forward by the events of the agent. Nothing of
 * the page is needed here, so node can check it (thread-events.test.mjs).
 */

export const EVENT_TYPES = ['user-message', 'message', 'message-gone', 'text-delta', 'thinking-delta', 'progress', 'message-meta', 'tool-call', 'confirmation', 'tool-result', 'error', 'finish', 'regenerate', 'title', 'note', 'tool-input-delta', 'video-job', 'agent-progress'];

const isAnswer = (message) => message.role === 'assistant' && !message.note;

/** Written while the agent worked: the answer above it had used a tool and was to go on. It does not begin a turn. */
function interjected(messages, at) {
    const above = messages.slice(0, at).findLast(isAnswer);
    return Boolean(above && !above.stopped && above.status !== 'failed' && (above.own_calls || above.tool_calls).some((c) => !c.confirm && !c.server));
}

const beginsTurn = (messages, at) => messages[at].role === 'user' && !interjected(messages, at);

/** Where the turn of this message begins: at the words of the creator it answers. */
export function turnStart(messages, at) {
    let i = at;
    while (i >= 0 && !beginsTurn(messages, i)) {
        i--;
    }
    return i;
}

/** Whether the turn this message belongs to was stopped by its reader, at this message or later. */
export function stoppedTurn(messages, at) {
    for (let i = at; i < messages.length && (i === at || !beginsTurn(messages, i)); i++) {
        if (messages[i].stopped) {
            return true;
        }
    }
    return false;
}

/** What an answer cost, in credits. The one that closes a turn says it for the whole turn. Null: nothing, or not known yet. */
export function costOf(messages, at) {
    let next = at + 1;
    while (next < messages.length && !beginsTurn(messages, next)) {
        next++;
    }
    const turn = messages.slice(turnStart(messages, at) + 1, next).filter(isAnswer);
    const whole = turn.length > 1 && turn.at(-1) === messages[at];
    const credits = (whole ? turn : [messages[at]]).reduce((sum, m) => sum + (m.credits || 0), 0);
    return credits < 0.05 ? null : { credits, whole };
}

/**
 * The thread as it is shown: the answers that only hold steps go into the one that follows them, so that a run of steps
 * is one line, which opens on all of them.
 */
export function foldSteps(messages, onlySteps) {
    const shown = [];
    for (const message of messages) {
        const above = shown.at(-1);
        if (above && isAnswer(message) && isAnswer(above) && !above.stopped && onlySteps(above)) {
            shown[shown.length - 1] = {
                ...message,
                // The line keeps its place on the page, and its clock.
                key: above.key || above.id,
                _startedAt: above._startedAt ?? message._startedAt,
                duration_s: message.duration_s == null || above.duration_s == null ? null : above.duration_s + message.duration_s,
                thinking: [above.thinking, message.thinking].filter((words) => words?.trim()).join('\n\n'),
                tool_calls: [...above.tool_calls, ...message.tool_calls],
                // The steps folded in are over: only its own calls say whether it was to go on (interjected).
                own_calls: message.tool_calls,
                progress: { ...message.progress, steps: message.progress?.steps?.length ? message.progress.steps : above.progress?.steps || [] },
                credits: (above.credits || 0) + (message.credits || 0),
            };
        } else {
            shown.push(message);
        }
    }
    return shown;
}

/** Whether the agent is still at its last answer: what was written since is read at its next step. */
export function isBusy(messages) {
    const answer = messages.findLast(isAnswer);
    return Boolean(answer && (answer.status === 'streaming' || answer.tool_calls.some((c) => c.status === 'running' && !c.confirm)));
}

/**
 * The messages of a thread as the server gives them, keeping one consolidated checklist per turn. Those already shown
 * (`now`) keep their key, so their place on the page, and the hour they began at.
 */
export function fromServer(thread, now = []) {
    const list = thread.messages.map((m) => ({
        ...m,
        ...(({ key, _startedAt } = {}) => ({ key, _startedAt }))(now.find((shown) => shown.id === m.id)),
        status: m.status === 'stopped' ? 'complete' : m.status,
        stopped: m.status === 'stopped',
        // The server says it: a tool may wait for a click on a published course only (write_quiz).
        tool_calls: m.tool_calls.map((call) => ({ ...call, confirm: call.confirm === true })),
    }));
    // Consolidate duplicate checklists across multi-round tool calls within the same user turn.
    let latestStepsIdx = -1;
    for (let i = 0; i < list.length; i++) {
        if (beginsTurn(list, i)) {
            latestStepsIdx = -1;
            continue;
        }
        if (list[i].progress?.steps?.length) {
            if (latestStepsIdx >= 0) {
                list[latestStepsIdx] = {
                    ...list[latestStepsIdx],
                    progress: { ...list[latestStepsIdx].progress, steps: [] },
                };
            }
            latestStepsIdx = i;
        }
    }
    return list;
}

/** Folds an event of the thread into the messages shown, as the server ordered them. */
export function applyEvent(messages, type, data) {
    const update = (id, change) => messages.map((m) => (m.id === id ? { ...m, ...change(m) } : m));
    const withCall = (call, confirm) => {
        // A background note may arrive between a proposal and its confirmation.
        // Older event logs have no message id. Reuse the known owner when possible.
        const owner = call.message_id
            ?? messages.find((m) => m.tool_calls.some((c) => c.tool_use_id === call.tool_use_id))?.id
            ?? messages.findLast(isAnswer)?.id;
        return update(owner, (m) => {
            const sameCall = (c) => c.tool_use_id === call.tool_use_id;
            const calls = m.tool_calls.some(sameCall)
                ? m.tool_calls.map((c) => (sameCall(c) ? { ...c, ...call } : c))
                : [...m.tool_calls, { ...call, confirm }];
            return { note: false, tool_calls: calls, writing: null };
        });
    };

    switch (type) {
        case 'user-message':
            return messages.some((m) => m.id === data.message_id)
                ? messages
                // Its key: the bubble the page showed while it was sent goes on under it.
                : [...messages, { id: data.message_id, key: data.idempotency_key, role: 'user', text: data.text, files: data.files || [], status: 'complete', tool_calls: [], created_at: new Date().toISOString() }];
        case 'message':
            // A new answer after a tool: the one before it is over, even if no event said so.
            return messages.some((m) => m.id === data.message_id)
                ? messages
                : [
                    ...messages.map((m) => (m.role === 'assistant' && m.status === 'streaming' ? { ...m, status: 'complete' } : m)),
                    // Said at the voice, the answer comes whole.
                    {
                        id: data.message_id,
                        role: 'assistant',
                        model: data.model,
                        text: data.text ?? '',
                        thinking: '',
                        citations: [],
                        progress: null,
                        _startedAt: Date.now(),
                        created_at: new Date().toISOString(),
                        status: data.text === undefined ? 'streaming' : 'complete',
                        tool_calls: [],
                    },
                ];
        // Cut, or empty: the agent answers again under another id. Or, in an answer that stays, an action that never ran.
        case 'message-gone':
            return data.tool_use_id
                ? update(data.message_id, (m) => ({ tool_calls: m.tool_calls.filter((c) => c.tool_use_id !== data.tool_use_id) }))
                : messages.filter((m) => m.id !== data.message_id);
        case 'text-delta':
            return update(data.message_id, (m) => ({ text: (m.text || '') + data.text }));
        case 'thinking-delta':
            return update(data.message_id, (m) => ({ thinking: (m.thinking || '') + (data.text || '') }));
        case 'progress': {
            const targetId = data.message_id || messages.findLast((m) => m.role === 'assistant')?.id;
            if (!targetId) {
                return messages;
            }
            // Keep one living checklist per user turn: if new steps arrive, supersede any earlier steps in the same turn.
            const start = turnStart(messages, messages.length - 1);
            return messages.map((m, idx) => {
                if (m.id === targetId) {
                    const prev = m.progress || {};
                    return {
                        ...m,
                        progress: {
                            ...prev,
                            ...(typeof data.focus === 'string' ? { focus: data.focus } : {}),
                            ...(Array.isArray(data.steps) ? { steps: data.steps } : {}),
                        },
                    };
                }
                if (Array.isArray(data.steps) && idx > start && m.progress?.steps) {
                    return { ...m, progress: { ...m.progress, steps: [] } };
                }
                return m;
            });
        }
        case 'message-meta':
            return update(data.message_id, (m) => ({
                model: data.model || m.model,
                citations: Array.isArray(data.citations) ? data.citations : (m.citations || []),
                compacted: Boolean(data.compacted || m.compacted),
                // Given only when they changed: none left is news too, they moved under the last answer.
                generated_files: data.generated_files || m.generated_files || [],
            }));
        // What it writes in a tool goes to the canvas; here, only that it writes it.
        case 'tool-input-delta':
            return messages.some((m) => m.id === data.message_id && m.writing !== data.name)
                ? update(data.message_id, () => ({ writing: data.name }))
                : messages;
        case 'tool-call':
            return withCall({ ...data, status: 'running' }, false);
        case 'confirmation':
            return withCall(data, true);
        case 'tool-result':
            return withCall(data, data.status !== 'done' && data.status !== 'failed' ? true : undefined);
        // What one of the helpers of the agent is at.
        case 'agent-progress':
            return update(data.message_id, (m) => ({
                tool_calls: m.tool_calls.map((c) => (c.tool_use_id === data.tool_use_id
                    ? { ...c, agents: (c.agents || []).map((a) => (a.id === data.agent ? { ...a, status: data.status, focus: data.focus || a.focus } : a)) }
                    : c)),
            }));
        // Why the work ended is said once, at the end of the thread: here, only the answer it cut.
        case 'error':
            return messages.map((m) => (m.role === 'assistant' && m.status === 'streaming' ? { ...m, status: 'failed', error: data.message } : m));
        case 'finish': {
            const at = messages.findLastIndex((m) => m.role === 'assistant');
            const last = messages[at];
            // Stopped before a word was written, the last answer is the one of the turn before.
            const stopped = data.status === 'stopped' && Boolean(last) && (last.status === 'streaming' || at > turnStart(messages, messages.length - 1));
            if (!last || (last.status !== 'streaming' && !stopped)) return messages;
            return update(last.id, () => ({ status: data.status === 'failed' ? 'failed' : 'complete', stopped }));
        }
        // What the platform writes when the agent finishes: no call to Claude.
        case 'note':
            return messages.some((m) => m.id === data.message_id)
                ? messages
                : [...messages, { id: data.message_id, role: 'assistant', text: data.text, status: 'complete', tool_calls: [], note: true, created_at: new Date().toISOString() }];
        case 'regenerate': {
            const at = messages.findIndex((m) => m.id === data.after_message_id);
            if (at < 0) {
                return messages;
            }
            const kept = messages.slice(0, at + 1);
            if (typeof data.edited_text === 'string') {
                kept[at] = { ...kept[at], text: data.edited_text };
            }
            return kept;
        }
        default:
            return messages;
    }
}
