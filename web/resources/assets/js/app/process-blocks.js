'use strict';

// The blocks of a process (trou n°13), shared by the editor and a folder's « Processes » tab.

import { __, p__ } from '../base/translate';

export const BLOCKS = {
    start: { icon: 'player-play', help: () => __('Where the process begins, once launched on a folder.') },
    task: { icon: 'checkbox', help: () => __('A task given to a person. The process goes on when it is done.') },
    agent: { icon: 'sparkles', help: () => __('An Agent works on the folder with this instruction. The process goes on when it has finished.') },
    approval: { icon: 'circle-check', help: () => __('A person approves or refuses, with a reason. Each answer has its own arrow.') },
    client: { icon: 'message-circle', help: () => __('Waits for the client’s answer to a presentation of the folder: approved, or changes asked for.') },
    notify: { icon: 'bell', help: () => __('Tells a person, in the bell and by e-mail, then goes on at once.') },
    wait: { icon: 'clock', help: () => __('Waits the time set, or an event in the folder, then goes on.') },
    end: { icon: 'flag', help: () => __('The process ends here.') },
};

export function blockTitle(kind) {
    return {
        start: p__('process-block', 'Start'),
        task: p__('process-block', 'Task'),
        agent: p__('process-block', 'Agent'),
        approval: p__('process-block', 'Approval'),
        client: p__('process-block', 'Client’s answer'),
        notify: p__('process-block', 'Notify'),
        wait: p__('process-block', 'Wait'),
        end: p__('process-block', 'End'),
    }[kind] || kind;
}

/** What a « Wait » block may wait for besides time: the events the routines hear (trou n°12). */
export function waitEvents() {
    return [
        ['folder.document_added', __('A document added to the folder')],
        ['meeting.transcribed', __('A meeting transcribed')],
        ['task.completed', __('A task completed')],
        ['folder.created', __('A folder created inside')],
    ];
}

const launcher = { type: 'launcher' };

/**
 * « From a new lead to the project's kick-off » (trou n°13, lot 4): a starting drawing,
 * written in the person's language. The Agent is the first that may work alone, if any.
 */
export function leadStarter(agents = []) {
    // Two rows, each read left to right, so the whole drawing stays legible on one screen.
    const at = (x, y) => ({ x: x * 290, y: y * 200 });
    const node = (id, type, label, config, x, y) => ({ id, type, label, config, ...at(x, y) });
    return {
        name: p__('process-starter', 'From a new lead to the project’s kick-off'),
        description: __('Qualify the lead, prepare and approve the proposal, wait for the client’s answer, then launch the project.'),
        nodes: [
            node('start', 'start', '', {}, 0, 0),
            node('qualify', 'task', __('Qualify the lead'), { who: launcher, due_days: 2 }, 1, 0),
            node('brief', 'agent', __('Prepare the discovery note'), {
                agent_id: agents[0]?.id || '',
                prompt: __('Read what the folder holds about this lead and write a one-page discovery note: what they do, their stakes, what they need from us, and the questions to ask at the next meeting.'),
                credit_cap: null,
            }, 2, 0),
            node('proposal', 'task', __('Write the proposal'), { who: launcher, due_days: 5 }, 3, 0),
            node('check', 'approval', __('Approve the proposal internally'), { who: launcher, due_days: 2 }, 4, 0),
            node('client', 'client', __('The client’s answer'), {}, 1, 1),
            node('won', 'notify', __('Announce the project is won'), { who: launcher, message: __('The client approved the proposal: the project starts.') }, 2, 1),
            node('kickoff', 'task', __('Organise the kick-off meeting'), { who: launcher, due_days: 7 }, 3, 1),
            node('end', 'end', '', {}, 4, 1),
        ],
        edges: [
            { from: 'start', to: 'qualify', port: 'next' },
            { from: 'qualify', to: 'brief', port: 'next' },
            { from: 'brief', to: 'proposal', port: 'next' },
            { from: 'proposal', to: 'check', port: 'next' },
            { from: 'check', to: 'client', port: 'yes' },
            { from: 'check', to: 'proposal', port: 'no' },
            { from: 'client', to: 'won', port: 'yes' },
            { from: 'client', to: 'proposal', port: 'no' },
            { from: 'won', to: 'kickoff', port: 'next' },
            { from: 'kickoff', to: 'end', port: 'next' },
        ],
    };
}

/** « Who » in words: the position's or the person's name, or whoever launches. */
export function whoText(who, choices) {
    if (!who?.type) return null;
    if (who.type === 'launcher') return __('Whoever launches the process');
    const list = who.type === 'position' ? choices.positions : choices.people;
    return list.find((item) => item.id === who.id)?.name || null;
}
