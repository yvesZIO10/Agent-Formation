import { Suspense, lazy, useEffect, useRef, useState } from 'react';
import { FileVideo } from 'lucide-react';
import { __ } from '../../base/translate';
import { ConfirmDialog, EmptyState, Forbidden, FormError, LoadError, Loading, PageHeader } from '../common';
import { api, canSeeTeams, dateOf, useResource, useSubmit } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Input, Label, Textarea } from '../ui/input';
import { Alert, Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';

// The player and hls.js come with the first video, not with the page.
const Player = lazy(() => import('../media/Player.jsx').then((m) => ({ default: m.Player })));

const statusLabels = () => ({
    submitted: __('Waiting for the agent'),
    exploring: __('The agent is exploring'),
    proposed: __('Scenario to validate'),
    rehearsal_queued: __('Corrected, waiting for the rehearsal'),
    rehearsing: __('The agent is rehearsing'),
    validated: __('Validated, ready to record'),
    recording_queued: __('Waiting for the agent to record'),
    retouch_queued: __('Waiting for the agent to retouch'),
    retouching: __('Being retouched'),
    check_queued: __('Waiting for chapter check'),
    checking: __('Checking software changes'),
    replay_queued: __('Waiting for chapter re-recording'),
    replaying: __('Re-recording modified chapters'),
    recording: __('The agent is recording'),
    completed: __('Finished'),
    rejected: __('Rejected'),
    failed: __('Failed'),
});

const REFRESH_MILLISECONDS = 5000;

const softwareOptions = () => [
    { value: 'word', label: 'Word' },
    { value: 'excel', label: 'Excel' },
    { value: 'powerpoint', label: 'PowerPoint' },
    { value: 'access', label: 'Access' },
    { value: 'web', label: __('A website') },
    { value: 'application', label: __('Another software') },
];

function NewRequest({ path, reload }) {
    const form = useRef(null);
    const [software, setSoftware] = useState('word');
    const submission = useSubmit(async ({ prompt, url, application }) => {
        const extra = software === 'web' ? { url } : software === 'application' ? { application } : {};
        await api('POST', path, { prompt, software, ...extra });
        form.current?.reset();
        await reload();
    });

    return (
        <Card className="mb-6 p-4">
            <form ref={form} className="grid gap-3" onSubmit={submission.submit}>
                <FormError submission={submission} />
                <Label htmlFor="prompt">{__('What should the tutorial show?')}</Label>
                <Textarea id="prompt" name="prompt" required maxLength={4000} placeholder={__('Enter a supplier invoice in the accounting software')} />
                <Label htmlFor="software">{__('Software')}</Label>
                <Select id="software" value={software} onValueChange={setSoftware} disabled={submission.busy} options={softwareOptions()} />
                {software === 'web' && (
                    <>
                        <Label htmlFor="url">{__('Address of the page to open')}</Label>
                        <Input id="url" name="url" type="url" required maxLength={2048} placeholder="https://" />
                    </>
                )}
                {software === 'application' && (
                    <>
                        <Label htmlFor="application">{__('Name of the software, or its location on the workstation')}</Label>
                        <Input id="application" name="application" required maxLength={255} placeholder={__('Sage 100 Accounting')} />
                    </>
                )}
                <Button type="submit" busy={submission.busy} className="justify-self-end">{__('Send the request')}</Button>
            </form>
        </Card>
    );
}

/** What each gesture of the guide means for the expert who reads it. */
const actionLabels = () => ({
    left_click: __('Click on'),
    double_click: __('Double-click on'),
    triple_click: __('Select'),
    right_click: __('Right-click on'),
    left_click_drag: __('Drag'),
    type: __('Type the text'),
    key: __('Press'),
    scroll: __('Scroll'),
    wait: __('Wait'),
});

/** `ctrl+s` as printed on the keyboard: Ctrl+S. */
const keys = (value = '') => value.split('+').map((key) => key.charAt(0).toUpperCase() + key.slice(1)).join('+');

/** The agent's guide, step by step. A step the agent added, unseen in the demonstration, is flagged for the expert. */
function Scenario({ scenario }) {
    if (!Array.isArray(scenario.etapes)) {
        return <pre className="scroll-rounded max-h-96 overflow-auto rounded-md bg-muted px-3 text-xs [--scroll-corner:0.5rem]">{JSON.stringify(scenario, null, 2)}</pre>;
    }
    const added = scenario.etapes.filter((step) => step.ajoutee).length;
    const irreversible = scenario.etapes.some((step) => step.irreversible);

    return (
        <div className="grid gap-2">
            {irreversible && (
                <Alert variant="destructive">
                    {__('A step cannot be undone. The agent stopped just before it: it will do it for the first time during the recording, once you start it.')}
                </Alert>
            )}
            {added > 0 && (
                <Alert variant="warning">{__('The agent added steps that nobody showed it. Check them before validating.')}</Alert>
            )}
            <ol className="grid list-decimal gap-1 pl-5 text-sm">
                {scenario.etapes.map((step, index) => (
                    <li key={index} className="space-y-1">
                        <p>
                            <span className="font-medium">{actionLabels()[step.action] ?? step.action}</span>
                            {step.action === 'key' ? ` ${keys(step.valeur)}` : step.cible && ` ${step.cible}`}
                            {step.ajoutee && <Badge variant="warning" className="ml-2">{__('Added by the agent')}</Badge>}
                            {step.irreversible && <Badge variant="destructive" className="ml-2">{__('Irreversible')}</Badge>}
                        </p>
                        {step.action === 'type' && step.valeur && (
                            <p className="rounded-md bg-muted p-2 whitespace-pre-wrap">{step.valeur.trimEnd()}</p>
                        )}
                        {step.attendu && <p className="text-xs text-muted-foreground">{__('Expected result')} : {step.attendu}</p>}
                    </li>
                ))}
            </ol>
        </div>
    );
}

const phaseLabels = () => ({ exploration: __('Exploration'), repetition: __('Rehearsal'), recording: __('Recording') });
const kindLabels = () => ({ exploration: __('Exploration'), rehearsal: __('Rehearsal'), recording: __('Recording') });

/** What the agent did, gesture by gesture, read back from the signed ledger. Loaded when opened. */
function Journal({ path }) {
    const [data, setData] = useState(null);
    const [error, setError] = useState(null);
    const open = (event) => {
        if (event.currentTarget.open && !data) {
            api('GET', `${path}/journal`).then(setData, setError);
        }
    };
    const action = (name) => ({ ...actionLabels(), regard: __('Look at the screen'), se_connecter: __('Sign in to the site') })[name] ?? name;

    return (
        <details className="text-sm" onToggle={open}>
            <summary className="cursor-pointer text-muted-foreground">{__('Journal of the agent')}</summary>
            {error && <LoadError error={error} />}
            {data && data.data.length === 0 && <p className="mt-2 text-muted-foreground">{__('The agent has done nothing yet.')}</p>}
            {data && data.data.map((run) => (
                <div key={run.id} className="mt-3 grid gap-1">
                    <p className="font-medium">
                        {kindLabels()[run.kind] ?? run.kind}
                        {run.duration_seconds !== null && <span className="text-muted-foreground"> · {run.duration_seconds} s</span>}
                    </p>
                    <ol className="grid gap-1 border-l border-border pl-3" data-testid="journal">
                        {run.events.map((event, index) => (
                            <li key={index} className="text-xs">
                                <span className="text-muted-foreground">{event.at.slice(11, 19)} · {phaseLabels()[event.phase] ?? event.phase} · </span>
                                <span className="font-medium">{action(event.action)}</span>
                                {' '}— {event.decision} <span className="text-muted-foreground">({event.duration_ms} ms)</span>
                                {event.reason && <span className="block text-muted-foreground">{event.reason}</span>}
                            </li>
                        ))}
                    </ol>
                </div>
            ))}
        </details>
    );
}

function Decision({ path, item, reload }) {
    const submission = useSubmit(async (decision) => {
        await api('PATCH', path, { decision });
        await reload();
    });

    if (item.status === 'validated') {
        // The second click: validating films nothing.
        return (
            <ConfirmDialog
                trigger={<Button size="sm" className="justify-self-start">{__('Start the recording')}</Button>}
                title={__('Start the recording?')}
                description={__('A workstation of the company films the validated scenario, the irreversible step included.')}
                confirm={__('Start the recording')}
                destructive={false}
                onConfirm={() => api('PATCH', path, { decision: 'recording' }).then(reload)}
            />
        );
    }

    return (
        <div className="grid gap-2">
            <FormError submission={submission} />
            {!item.is_rehearsed && <p className="text-xs text-muted-foreground">{__('This version was not rehearsed successfully: correct it in the conversation.')}</p>}
            <div className="flex gap-2">
                <Button size="sm" busy={submission.busy} disabled={!item.is_rehearsed} onClick={() => submission.submit('validated')}>{__('Validate the scenario')}</Button>
                <Button size="sm" variant="outline" disabled={submission.busy} onClick={() => submission.submit('rejected')}>{__('Reject')}</Button>
            </div>
        </div>
    );
}

/** A simple page until the conversation of lot 3 replaces it. */
export function Training() {
    const { role, workspace } = useSession();
    const allowed = canSeeTeams(role);
    const path = `/api/workspaces/${workspace.id}/training-requests`;
    const { data, error, loading, reload } = useResource(() => (allowed ? api('GET', path) : null), workspace.id);

    useEffect(() => {
        const timer = setInterval(() => allowed && reload(), REFRESH_MILLISECONDS);
        return () => clearInterval(timer);
    }, [allowed, reload]);

    if (!allowed) {
        return <><PageHeader title={__('Training requests')} /><Forbidden /></>;
    }

    const labels = statusLabels();

    return (
        <>
            <PageHeader title={__('Training requests')} description={__('Ask for a tutorial, then validate the scenario before anything is recorded.')} />
            <NewRequest path={path} reload={reload} />
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && data.data.length === 0 && (
                <EmptyState icon={FileVideo} title={__('No request yet')}>
                    {__('Your requests and their scenarios will appear here.')}
                </EmptyState>
            )}
            {data && data.data.length > 0 && (
                <ul className="grid gap-3" data-testid="training-requests">
                    {data.data.map((item) => (
                        <li key={item.id}>
                            <Card className="grid gap-3 p-4">
                                <div className="flex items-start justify-between gap-3">
                                    <p className="min-w-0 text-sm whitespace-pre-wrap">{item.prompt}</p>
                                    <Badge variant={item.status === 'proposed' ? 'warning' : 'default'}>{labels[item.status]}</Badge>
                                </div>
                                <p className="text-xs text-muted-foreground">{dateOf(item.created_at)}</p>
                                <p className="text-xs text-muted-foreground">
                                    {softwareOptions().find((option) => option.value === item.software)?.label}
                                    {item.url && <> · {item.url}</>}
                                </p>
                                {item.failure_reason && <Alert variant="destructive">{item.failure_reason}</Alert>}
                                {item.scenario && <Scenario scenario={item.scenario} />}
                                {['proposed', 'validated'].includes(item.status) && <Decision path={`${path}/${item.id}`} item={item} reload={reload} />}
                                {item.video && (
                                    <Suspense fallback={null}><Player workspace={workspace} mediaId={item.video.id} /></Suspense>
                                )}
                                {item.status !== 'submitted' && <Journal path={`${path}/${item.id}`} />}
                            </Card>
                        </li>
                    ))}
                </ul>
            )}
        </>
    );
}
