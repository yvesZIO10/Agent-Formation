import { useState } from 'react';
import { MonitorSmartphone } from 'lucide-react';
import { __ } from '../../base/translate';
import { ConfirmDialog, EmptyState, Field, Forbidden, FormError, LoadError, Loading, PageHeader } from '../common';
import { api, canManage, dateTimeOf, useResource, useSubmit } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { Textarea } from '../ui/input';
import { Badge, Card } from '../ui/misc';

function PairWorkstation({ workspace, reload }) {
    const [open, setOpen] = useState(false);
    const [pairing, setPairing] = useState(null);
    const submission = useSubmit(async ({ name }) => {
        setPairing(await api('POST', `/api/workspaces/${workspace.id}/workstations/pairing-codes`, { name }));
    });

    const change = (next) => {
        setOpen(next);
        if (!next) {
            setPairing(null);
            reload();
        }
    };

    return (
        <Dialog open={open} onOpenChange={change}>
            <Button onClick={() => setOpen(true)}>{__('Pair a workstation')}</Button>
            <DialogContent title={__('Pair a workstation')} description={__('The code works once, for 10 minutes. Type it in the agent installed on the workstation.')}>
                {pairing
                    ? (
                        <div className="grid gap-2 text-center">
                            <p className="font-mono text-3xl font-semibold tracking-widest select-all" data-testid="pairing-code">{pairing.code}</p>
                            <p className="text-sm text-muted-foreground">{__('This code is shown only once.')}</p>
                        </div>
                    )
                    : (
                        <form className="grid gap-4" onSubmit={submission.submit}>
                            <FormError submission={submission} fields={['name']} />
                            <Field label={__('Workstation name')} name="name" required maxLength={50} autoFocus error={submission.error} />
                            <Button type="submit" busy={submission.busy} className="justify-self-end">{__('Get a code')}</Button>
                        </form>
                    )}
            </DialogContent>
        </Dialog>
    );
}

const softwareLabels = () => ({ word: 'Word', excel: 'Excel', powerpoint: 'PowerPoint', access: 'Access', web: __('A website') });

/** One software: one forbidden action per line. The guard of the agent blocks them before any gesture. */
function ForbiddenList({ path, item, reload }) {
    const submission = useSubmit(async ({ actions }) => {
        await api('PUT', `${path}/${item.software}`, { actions: actions.split('\n') });
        await reload();
    });

    return (
        <form className="grid gap-2 p-4" onSubmit={submission.submit}>
            <div className="flex items-center gap-2">
                <p className="text-sm font-medium">{softwareLabels()[item.software]}</p>
                {!item.customized && <Badge variant="outline">{__('Default list')}</Badge>}
            </div>
            <FormError submission={submission} fields={['actions']} />
            <Textarea name="actions" aria-label={softwareLabels()[item.software]} rows={4} required defaultValue={item.actions.join('\n')} />
            <Button type="submit" size="sm" variant="outline" busy={submission.busy} className="justify-self-end">{__('Save')}</Button>
        </form>
    );
}

function ForbiddenActions({ workspace }) {
    const path = `/api/workspaces/${workspace.id}/forbidden-actions`;
    const { data, error, loading, reload } = useResource(() => api('GET', path), workspace.id);

    return (
        <section className="mt-8 grid gap-3">
            <div>
                <h2 className="text-lg font-semibold">{__('Forbidden actions')}</h2>
                <p className="text-sm text-muted-foreground">
                    {__('The agent never does them: each gesture is checked before it is made. One action per line.')}
                </p>
            </div>
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && (
                <Card className="divide-y divide-border" data-testid="forbidden-actions">
                    {data.data.map((item) => <ForbiddenList key={item.software} path={path} item={item} reload={reload} />)}
                </Card>
            )}
        </section>
    );
}

export function Workstations() {
    const { role, workspace } = useSession();
    const allowed = canManage(role);
    const path = `/api/workspaces/${workspace.id}/workstations`;
    const { data, error, loading, reload } = useResource(() => (allowed ? api('GET', path) : null), workspace.id);

    if (!allowed) {
        return <><PageHeader title={__('Workstations')} /><Forbidden /></>;
    }

    return (
        <>
            <PageHeader title={__('Workstations')} description={__('The machines where the agent records your software.')}>
                <PairWorkstation workspace={workspace} reload={reload} />
            </PageHeader>
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && data.data.length === 0 && (
                <EmptyState icon={MonitorSmartphone} title={__('No workstation yet')}>
                    {__('Install the agent on a machine, then pair it with a code.')}
                </EmptyState>
            )}
            {data && data.data.length > 0 && (
                <Card>
                    <ul className="divide-y divide-border" data-testid="workstations">
                        {data.data.map((item) => (
                            <li key={item.id} className="flex flex-wrap items-center gap-3 p-4">
                                <div className="min-w-0 flex-1">
                                    <p className="truncate text-sm font-medium">{item.name}</p>
                                    <p className="text-xs text-muted-foreground">
                                        {__('Last activity: :date', { date: dateTimeOf(item.last_seen_at) })}
                                    </p>
                                </div>
                                {item.status === 'active'
                                    ? (
                                        <>
                                            <Badge variant="success">{__('Active')}</Badge>
                                            <ConfirmDialog
                                                trigger={<Button variant="outline" size="sm" className="text-destructive">{__('Revoke')}</Button>}
                                                title={__('Revoke :name?', { name: item.name })}
                                                description={__('The agent on this machine stops at once. Pairing it again takes a new code.')}
                                                confirm={__('Revoke')}
                                                onConfirm={async () => {
                                                    await api('DELETE', `${path}/${item.id}`);
                                                    await reload();
                                                }}
                                            />
                                        </>
                                    )
                                    : <Badge variant="outline">{__('Revoked')}</Badge>}
                            </li>
                        ))}
                    </ul>
                </Card>
            )}
            <ForbiddenActions workspace={workspace} />
        </>
    );
}
