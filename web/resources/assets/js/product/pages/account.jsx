import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { CircleCheck, Mail } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, ErrorAlert, Field, FormError, PageHeader } from '../common';
import { api, boot, useSubmit } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Input, Label } from '../ui/input';
import { Alert, Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';

const Section = ({ title, description, children }) => (
    <Card className="p-5 sm:p-6">
        <h2 className="text-lg font-semibold">{title}</h2>
        {description && <p className="mt-1 text-sm text-muted-foreground">{description}</p>}
        <div className="mt-4">{children}</div>
    </Card>
);

function Profile() {
    const { user, reload } = useSession();
    const [language, setLanguage] = useState(user.language || boot.locale);
    const submission = useSubmit(async (values) => {
        await api('PUT', '/api/account', { ...values, language });
        if (language !== document.documentElement.lang) {
            document.cookie = `locale=${language}; path=/; max-age=31536000`;
            window.location.reload();
            return;
        }
        await reload();
        toast.success(__('Profile saved.'));
    });

    return (
        <Section title={__('Profile')}>
            <form className="grid gap-4 sm:max-w-md" onSubmit={submission.submit}>
                <FormError submission={submission} fields={['first_name', 'last_name', 'phone_number']} />
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label={__('First name')} name="first_name" defaultValue={user.first_name} required maxLength={50} autoComplete="given-name" error={submission.error} />
                    <Field label={__('Last name')} name="last_name" defaultValue={user.last_name} required maxLength={50} autoComplete="family-name" error={submission.error} />
                </div>
                <Field label={__('Phone (optional)')} name="phone_number" type="tel" defaultValue={user.phone_number || ''} maxLength={30} autoComplete="tel" error={submission.error} />
                {boot.locales.length > 1 && (
                    <div className="grid gap-1.5">
                        <Label htmlFor="language">{__('Language')}</Label>
                        <Select
                            id="language"
                            value={language}
                            onValueChange={setLanguage}
                            options={boot.locales.map((locale) => ({ value: locale.code, label: locale.label }))}
                        />
                    </div>
                )}
                <Button type="submit" busy={submission.busy} className="justify-self-start">{__('Save')}</Button>
            </form>
        </Section>
    );
}

function EmailAddress() {
    const { user, reload } = useSession();
    const [sent, setSent] = useState(false);
    const submission = useSubmit(async (values) => {
        await api('PUT', '/api/account/email', values);
        await reload();
        toast.success(__('Address changed. Confirm it with the link we sent you.'));
    });
    const verification = useSubmit(async () => {
        await api('POST', '/api/account/verification');
        setSent(true);
    });

    return (
        <Section title={__('E-mail address')}>
            <div className="mb-4 flex flex-wrap items-center gap-2 text-sm">
                <span className="font-medium">{user.email}</span>
                {user.is_email_verified
                    ? <Badge variant="success"><CircleCheck className="size-3" />{__('Confirmed')}</Badge>
                    : <Badge variant="warning">{__('Not confirmed')}</Badge>}
            </div>
            {!user.is_email_verified && (
                <div className="mb-4 grid gap-2 sm:max-w-md">
                    {sent && <Alert variant="success"><Mail /><span>{__('A new link is on its way. Check your inbox.')}</span></Alert>}
                    <FormError submission={verification} />
                    <Button variant="outline" className="justify-self-start" busy={verification.busy} onClick={() => verification.submit()}>{__('Send the confirmation link again')}</Button>
                </div>
            )}
            <form className="grid gap-4 sm:max-w-md" onSubmit={submission.submit}>
                <FormError submission={submission} fields={['email', 'password']} />
                <Field label={__('New address')} name="email" type="email" required autoComplete="off" error={submission.error} />
                <Field label={__('Current password')} name="password" type="password" required autoComplete="current-password" error={submission.error} />
                <Button type="submit" variant="outline" busy={submission.busy} className="justify-self-start">{__('Change the address')}</Button>
            </form>
        </Section>
    );
}

function Password() {
    const submission = useSubmit(async (values) => {
        await api('PUT', '/api/account/password', values);
        toast.success(__('Password changed.'));
    });

    return (
        <Section title={__('Password')}>
            <form className="grid gap-4 sm:max-w-md" onSubmit={async (event) => {
                const form = event.currentTarget;
                await submission.submit(event);
                form.reset();
            }}>
                <FormError submission={submission} fields={['password']} />
                <Field label={__('Current password')} name="current_password" type="password" required autoComplete="current-password" error={submission.error} />
                <Field
                    label={__('New password')}
                    name="password"
                    type="password"
                    required
                    minLength={8}
                    maxLength={128}
                    autoComplete="new-password"
                    hint={__('At least 8 characters, not a common password.')}
                    error={submission.error}
                />
                <Button type="submit" variant="outline" busy={submission.busy} className="justify-self-start">{__('Change the password')}</Button>
            </form>
        </Section>
    );
}

function DataAndDeletion() {
    const { user } = useSession();
    const [password, setPassword] = useState('');

    return (
        <Section title={__('Your data')} description={__('Download a copy of your data, or close your account.')}>
            <div className="flex flex-col gap-2 sm:flex-row">
                <Button variant="outline" asChild><a href="/api/account/export" download>{__('Download my data')}</a></Button>
                <ConfirmDialog
                    trigger={<Button variant="outline" className="text-destructive">{__('Delete my account')}</Button>}
                    title={__('Delete your account?')}
                    description={__('You will lose access to every company. An owner must first transfer or delete the companies they own.')}
                    confirm={__('Delete my account')}
                    requireText="DELETE"
                    onConfirm={async () => {
                        await api('DELETE', '/api/account', user.has_password
                            ? { confirmation: 'DELETE', password }
                            : { confirmation: 'DELETE', email_confirmation: user.email });
                        window.location.href = '/login';
                    }}
                />
            </div>
            {user.has_password && (
                <div className="mt-4 grid gap-1.5 sm:max-w-md">
                    <Label htmlFor="delete-password">{__('Password, needed to delete the account')}</Label>
                    <Input id="delete-password" type="password" autoComplete="off" value={password} onChange={(event) => setPassword(event.target.value)} />
                </div>
            )}
        </Section>
    );
}

export function Account() {
    const [params] = useSearchParams();

    return (
        <>
            <PageHeader title={__('My account')} />
            <div className="grid gap-4">
                {params.get('verified') && <Alert variant="success"><CircleCheck /><span>{__('Your address is confirmed.')}</span></Alert>}
                {params.get('error') === 'sso' && <ErrorAlert>{__('The connection with this provider failed.')}</ErrorAlert>}
                <Profile />
                <EmailAddress />
                <Password />
                <DataAndDeletion />
            </div>
        </>
    );
}
