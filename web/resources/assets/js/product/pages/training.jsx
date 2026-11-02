import { useEffect, useRef } from 'react';
import { FileVideo } from 'lucide-react';
import { __ } from '../../base/translate';
import { EmptyState, Forbidden, FormError, LoadError, Loading, PageHeader } from '../common';
import { api, canSeeTeams, dateOf, useResource, useSubmit } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Label, Textarea } from '../ui/input';
import { Badge, Card } from '../ui/misc';

const statusLabels = () => ({
    submitted: __('Waiting for the agent'),
    exploring: __('The agent is exploring'),
    proposed: __('Scenario to validate'),
    validated: __('Validated, waiting for the agent'),
    recording: __('The agent is recording'),
    completed: __('Finished'),
    rejected: __('Rejected'),
    failed: __('Failed'),
});

const REFRESH_MILLISECONDS = 5000;

function NewRequest({ path, reload }) {
    const form = useRef(null);
    const submission = useSubmit(async ({ prompt }) => {
        await api('POST', path, { prompt });
        form.current?.reset();
        await reload();
    });

    return (
        <Card className="mb-6 p-4">
            <form ref={form} className="grid gap-3" onSubmit={submission.submit}>
                <FormError submission={submission} />
                <Label htmlFor="prompt">{__('What should the tutorial show?')}</Label>
                <Textarea id="prompt" name="prompt" required maxLength={4000} placeholder={__('Enter a supplier invoice in the accounting software')} />
                <Button type="submit" busy={submission.busy} className="justify-self-end">{__('Send the request')}</Button>
            </form>
        </Card>
    );
}

function Decision({ path, reload }) {
    const submission = useSubmit(async (decision) => {
        await api('PATCH', path, { decision });
        await reload();
    });

    return (
        <div className="grid gap-2">
            <FormError submission={submission} />
            <div className="flex gap-2">
                <Button size="sm" busy={submission.busy} onClick={() => submission.submit('validated')}>{__('Validate the scenario')}</Button>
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
                                {item.scenario && (
                                    <pre className="max-h-96 overflow-auto rounded-md bg-muted p-3 text-xs">{JSON.stringify(item.scenario, null, 2)}</pre>
                                )}
                                {item.status === 'proposed' && <Decision path={`${path}/${item.id}`} reload={reload} />}
                            </Card>
                        </li>
                    ))}
                </ul>
            )}
        </>
    );
}
