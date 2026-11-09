import { useRef, useState } from 'react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, Field, Forbidden, FormError, LoadError, Loading, PageHeader } from '../common';
import { api, canManage, upload, useResource, useSubmit } from '../lib';
import { logout, useSession } from '../shell';
import { Button } from '../ui/button';
import { Label } from '../ui/input';
import { Card } from '../ui/misc';
import { Select } from '../ui/select';

function Transfer({ company, reload }) {
    const [target, setTarget] = useState('');
    const others = company.users.filter((user) => user.id !== company.owner.id);

    return (
        <Card className="p-5 sm:p-6">
            <h2 className="text-lg font-semibold">{__('Transfer ownership')}</h2>
            <p className="mt-1 text-sm text-muted-foreground">{__('The new owner manages the subscription. You stay in the company as an administrator.')}</p>
            {others.length === 0
                ? <p className="mt-4 text-sm text-muted-foreground">{__('Invite someone first: ownership goes to a member of the company.')}</p>
                : (
                    <div className="mt-4 grid gap-3 sm:max-w-md">
                        <div className="grid gap-1.5">
                            <Label htmlFor="new-owner">{__('New owner')}</Label>
                            <Select
                                id="new-owner"
                                value={target}
                                onValueChange={setTarget}
                                placeholder={__('Choose a member')}
                                options={others.map((user) => ({ value: user.id, label: user.name }))}
                            />
                        </div>
                        <ConfirmDialog
                            trigger={<Button variant="outline" className="justify-self-start" disabled={!target}>{__('Transfer')}</Button>}
                            title={__('Transfer the company?')}
                            description={__('You will no longer be able to manage the subscription.')}
                            confirm={__('Transfer')}
                            onConfirm={async () => {
                                await api('PATCH', `/api/workspaces/${company.id}`, { owner_id: target });
                                await reload();
                                toast.success(__('Ownership transferred.'));
                            }}
                        />
                    </div>
                )}
        </Card>
    );
}

/** The logo of the company (lot 5, D): on its written guides and the title screen of its tutorials. */
function Logo({ company, reload }) {
    const [busy, setBusy] = useState(false);
    const input = useRef(null);
    const run = async (work, done) => {
        setBusy(true);
        try {
            await work();
            await reload();
            toast.success(done);
        } catch (e) {
            toast.error(e?.data?.message || __('The logo could not be saved.'));
        } finally {
            setBusy(false);
        }
    };
    const send = (file) => run(async () => {
        const form = new FormData();
        form.append('logo', file);
        await upload(`/api/workspaces/${company.id}/logo`, form);
    }, __('Logo saved.'));

    return (
        <Card className="p-5 sm:p-6" data-testid="company-logo">
            <h2 className="text-lg font-semibold">{__('Logo')}</h2>
            <p className="mt-1 text-sm text-muted-foreground">{__('On the written guides and the title screen of your tutorials. PNG or JPEG, 1 MB at most.')}</p>
            <div className="mt-4 flex flex-wrap items-center gap-3">
                {company.logo_url && (
                    <img src={company.logo_url} alt={__('Logo of :company', { company: company.name })} className="h-12 w-auto max-w-48 rounded border border-hairline bg-white object-contain p-1" />
                )}
                <input
                    ref={input}
                    type="file"
                    accept="image/png,image/jpeg"
                    className="hidden"
                    onChange={(e) => {
                        const file = e.target.files?.[0];
                        e.target.value = '';
                        if (file) {
                            send(file);
                        }
                    }}
                />
                <Button variant="outline" busy={busy} onClick={() => input.current?.click()}>
                    {company.logo_url ? __('Change the logo') : __('Add a logo')}
                </Button>
                {company.logo_url && (
                    <Button variant="ghost" disabled={busy} onClick={() => run(() => api('DELETE', `/api/workspaces/${company.id}/logo`), __('Logo removed.'))}>
                        {__('Remove')}
                    </Button>
                )}
            </div>
        </Card>
    );
}

export function Company() {
    const { role, workspace, reload: reloadSession } = useSession();
    const { data: company, error, loading, reload } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}`),
        workspace.id,
    );
    const submission = useSubmit(async ({ name }) => {
        await api('PATCH', `/api/workspaces/${workspace.id}`, { name });
        await Promise.all([reload(), reloadSession()]);
        toast.success(__('Company saved.'));
    });

    if (!canManage(role)) {
        return <><PageHeader title={__('Company')} /><Forbidden /></>;
    }

    return (
        <>
            <PageHeader title={__('Company')} description={__('The name your members see in their invitations.')} />
            {loading && !company && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            {company && (
                <div className="grid gap-4">
                    <Card className="p-5 sm:p-6">
                        <form className="grid gap-4 sm:max-w-md" onSubmit={submission.submit}>
                            <FormError submission={submission} fields={['name']} />
                            <Field label={__('Company name')} name="name" key={company.name} defaultValue={company.name} required maxLength={50} error={submission.error} />
                            <p className="text-sm text-muted-foreground">{__('Owner: :name', { name: company.owner.name })}</p>
                            <Button type="submit" busy={submission.busy} className="justify-self-start">{__('Save')}</Button>
                        </form>
                    </Card>
                    <Logo company={company} reload={reload} />
                    {role === 'owner' && <Transfer company={company} reload={async () => { await reloadSession(); await reload(); }} />}
                    <Card className="p-5 sm:p-6">
                        <h2 className="text-lg font-semibold text-destructive">{role === 'owner' ? __('Delete the company') : __('Leave the company')}</h2>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {role === 'owner'
                                ? __('Every member loses access. This cannot be undone.')
                                : __('You will lose access to this company until you are invited again.')}
                        </p>
                        <div className="mt-4">
                            {role === 'owner'
                                ? (
                                    <ConfirmDialog
                                        trigger={<Button variant="outline" className="text-destructive">{__('Delete the company')}</Button>}
                                        title={__('Delete :company?', { company: company.name })}
                                        description={__('Every member loses access. This cannot be undone.')}
                                        confirm={__('Delete')}
                                        requireText={company.name}
                                        onConfirm={async () => {
                                            await api('DELETE', `/api/workspaces/${company.id}`);
                                            window.location.href = '/app';
                                        }}
                                    />
                                ) : (
                                    <ConfirmDialog
                                        trigger={<Button variant="outline" className="text-destructive">{__('Leave the company')}</Button>}
                                        title={__('Leave :company?', { company: company.name })}
                                        confirm={__('Leave')}
                                        onConfirm={async () => {
                                            const me = await api('GET', '/api/account');
                                            await api('DELETE', `/api/workspaces/${company.id}/users/${me.id}`);
                                            await logout();
                                        }}
                                    />
                                )}
                        </div>
                    </Card>
                </div>
            )}
        </>
    );
}
