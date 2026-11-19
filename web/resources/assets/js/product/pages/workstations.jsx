import { useEffect, useState } from 'react';
import { MonitorSmartphone } from 'lucide-react';
import { __ } from '../../base/translate';
import { ConfirmDialog, EmptyState, Field, Forbidden, FormError, LoadError, Loading, PageHeader } from '../common';
import { api, boot, canManage, canSeeTeams, dateTimeOf, useResource, useSubmit } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Dialog, DialogContent } from '../ui/dialog';
import { Input, Label, Textarea } from '../ui/input';
import { Badge, Card, badgeLink } from '../ui/misc';

/**
 * Where to get the agent (mise en service pilote, PR 5): the Microsoft Store, signed by Microsoft and kept up to date,
 * and the installer as a fallback. Nothing when the super-admin has set neither.
 */
function InstallAgent() {
    const { store, installer } = boot.agent ?? {};
    if (!store && !installer) {
        return null;
    }
    return (
        <Card className="mb-4 flex flex-wrap items-center gap-3 p-4" data-testid="install-agent">
            <p className="min-w-0 flex-1 text-sm text-muted-foreground">{__('Install the agent on your PC, then pair it.')}</p>
            {store && <Button asChild size="sm"><a href={store} target="_blank" rel="noopener noreferrer">{__('Get it from the Microsoft Store')}</a></Button>}
            {installer && <a href={installer} target="_blank" rel="noopener noreferrer" className={badgeLink}>{__('Fallback installer')}</a>}
        </Card>
    );
}

/** The agent installed on this computer answers `agent-formation://` links, and always asks before acting. */
const openAgent = (action, values) => {
    window.location.href = `agent-formation://${action}?${new URLSearchParams(values)}`;
};

function PairWorkstation({ workspace, reload }) {
    const [open, setOpen] = useState(false);
    const [pairing, setPairing] = useState(null);
    const path = `/api/workspaces/${workspace.id}/workstations`;
    const link = (code) => openAgent('appairer', { adresse: window.location.origin, code });
    const submission = useSubmit(async ({ name }) => {
        const known = (await api('GET', path)).data.map((item) => item.id);
        const created = await api('POST', `${path}/pairing-codes`, { name });
        setPairing({ ...created, known });
        link(created.code);
    });

    // Once the agent has confirmed, the new workstation shows up: the dialog closes by itself.
    useEffect(() => {
        if (!pairing) {
            return undefined;
        }
        const timer = setInterval(async () => {
            const { data } = await api('GET', path).catch(() => ({ data: [] }));
            if (data.some((item) => !pairing.known.includes(item.id))) {
                change(false);
            }
        }, 3000);
        return () => clearInterval(timer);
    }, [pairing]);

    const change = (next) => {
        setOpen(next);
        if (!next) {
            setPairing(null);
            reload();
        }
    };

    return (
        <Dialog open={open} onOpenChange={change}>
            <Button onClick={() => setOpen(true)}>{__('Pair my PC')}</Button>
            <DialogContent title={__('Pair my PC')} description={__('Your PC will make your tutorials, and only yours. The code works once, for 10 minutes.')}>
                {pairing
                    ? (
                        <div className="grid gap-3 text-center">
                            <p className="text-sm">{__('The agent opens on this computer and asks you to confirm. Answer Yes.')}</p>
                            <Button onClick={() => link(pairing.code)}>{__('Open the agent again')}</Button>
                            <p className="text-xs text-muted-foreground">{__('Backup code, for the command line of the agent:')}</p>
                            <p className="font-mono text-xl font-semibold tracking-widest select-all" data-testid="pairing-code">{pairing.code}</p>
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

const softwareLabels = () => ({ word: 'Word', excel: 'Excel', powerpoint: 'PowerPoint', access: 'Access', web: __('A website'), application: __('Other software') });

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

/** The sign-in of a site goes into the Windows vault of this computer, typed by the person: never through the platform. */
function SiteCredentials() {
    const [error, setError] = useState(null);
    const store = (event) => {
        event.preventDefault();
        const site = new FormData(event.currentTarget).get('site').trim();
        let host = '';
        try {
            host = new URL(site.includes('://') ? site : `https://${site}`).host;
        } catch {
            host = '';
        }
        setError(host ? null : __('Enter the address of the site.'));
        if (host) {
            openAgent('identifiant', { site: host });
        }
    };

    return (
        <section className="mt-8 grid gap-3">
            <div>
                <h2 className="text-lg font-semibold">{__('Sign-in to your sites')}</h2>
                <p className="text-sm text-muted-foreground">
                    {__('When a site asks the agent to sign in, it uses the sign-in stored on the workstation. You type it in a Windows window on this computer: the platform never sees it.')}
                </p>
            </div>
            <Card className="p-4">
                <form className="flex flex-wrap items-end gap-3" onSubmit={store}>
                    <div className="grid min-w-0 flex-1 gap-1">
                        <Label htmlFor="site">{__('Address of the site')}</Label>
                        <Input id="site" name="site" required placeholder="erp.example.com" />
                    </div>
                    <Button type="submit" variant="outline">{__('Store the sign-in on this computer')}</Button>
                </form>
                {error && <p className="mt-2 text-sm text-destructive">{error}</p>}
            </Card>
        </section>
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
    // Whoever makes tutorials pairs their own PC; who manages the company sees every PC.
    const allowed = canSeeTeams(role);
    const manager = canManage(role);
    const path = `/api/workspaces/${workspace.id}/workstations`;
    const { data, error, loading, reload } = useResource(() => (allowed ? api('GET', path) : null), workspace.id);

    if (!allowed) {
        return <><PageHeader title={__('Workstations')} /><Forbidden /></>;
    }

    return (
        <>
            <PageHeader title={__('Workstations')} description={manager ? __('The PCs of the company. Each one makes the tutorials of the person who paired it.') : __('Your PC makes your tutorials, and only yours.')}>
                <PairWorkstation workspace={workspace} reload={reload} />
            </PageHeader>
            <InstallAgent />
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {data && data.data.length === 0 && (
                <EmptyState icon={MonitorSmartphone} title={__('No workstation yet')}>
                    {boot.agent?.store || boot.agent?.installer ? __('Once the agent is installed, pair your PC.') : __('Install the app on your PC, then pair it.')}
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
                                        {manager && item.owner && <>{__('Belongs to :name', { name: item.owner.name })} · </>}
                                        {__('Last activity: :date', { date: dateTimeOf(item.last_seen_at) })}
                                    </p>
                                    {item.status === 'active' && !item.owner && (
                                        <p className="text-xs text-destructive">{__('Pair this PC again: it belongs to nobody, so it takes no request.')}</p>
                                    )}
                                </div>
                                {item.status === 'active'
                                    ? (
                                        <>
                                            <Badge variant="success">{__('Active')}</Badge>
                                            {manager && <ConfirmDialog
                                                trigger={<Button variant="outline" size="sm" className="text-destructive">{__('Revoke')}</Button>}
                                                title={__('Revoke :name?', { name: item.name })}
                                                description={__('The agent on this machine stops at once. Pairing it again takes a new code.')}
                                                confirm={__('Revoke')}
                                                onConfirm={async () => {
                                                    await api('DELETE', `${path}/${item.id}`);
                                                    await reload();
                                                }}
                                            />}
                                        </>
                                    )
                                    : <Badge variant="outline">{__('Revoked')}</Badge>}
                            </li>
                        ))}
                    </ul>
                </Card>
            )}
            <SiteCredentials />
            {manager && <ForbiddenActions workspace={workspace} />}
        </>
    );
}
