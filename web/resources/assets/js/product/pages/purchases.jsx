import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import { IconAward as Award, IconCircleCheck as CheckCircle2, IconClock as Clock, IconDownload as Download, IconSchool as GraduationCap, IconRotate as RotateCcw, IconShoppingBag as ShoppingBag, IconCircleX as XCircle } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { EmptyState, ErrorAlert, Field, FormError, LoadError, Loading, useListTools } from '../common';
import { api, boot, dateOf, humanError, useResource, useSubmit } from '../lib';
import { Dialog, DialogContent } from '../ui/dialog';
import { Label, Textarea } from '../ui/input';
import { Button } from '../ui/button';
import { Card, badgeLink } from '../ui/misc';
import { price } from '../admin/lib';
import { useCaptcha } from './auth';
import { LearnCourse } from './catalogue';
import { Frame } from './market';

/** Only a path of the shop window: the query string comes from anywhere. */
const back = (path) => (path && /^\/formations(\/|$)/.test(path) ? path : '/formations/mes-achats');

/** Sends a visitor who is not signed in to the sign-in page, back here after. */
function useSignedIn() {
    useEffect(() => {
        if (!boot.signed_in) {
            window.location.href = `/login?redirect=${encodeURIComponent(window.location.pathname)}`;
        }
    }, []);
    return boot.signed_in;
}

/** A buyer's account, with no company: their name, their e-mail, a password (lot 6, palier 6, PR 3). */
export function BuyerSignup() {
    const [params] = useSearchParams();
    const then = back(params.get('redirect'));
    const captcha = useCaptcha();
    const submission = useSubmit(async (values) => {
        await api('POST', '/api/auth/signup', { ...values, ...captcha.field, buyer: true, locale: boot.locale });
        window.location.href = then;
    });
    useEffect(() => {
        if (boot.signed_in) {
            window.location.href = then;
        }
    }, [then]);
    const taken = submission.error?.status === 409;

    return (
        <Frame>
            <div className="mx-auto grid w-full max-w-sm gap-6 py-4">
                <div className="grid gap-1">
                    <h1 className="text-2xl font-semibold tracking-tight">{__('Create your account')}</h1>
                    <p className="text-sm text-[var(--ds-text-secondary)]">{__('To buy courses and follow them. No company needed.')}</p>
                </div>
                <form className="grid gap-4" onSubmit={submission.submit}>
                    {taken
                        ? <ErrorAlert>{__('This address cannot be used. If it is yours, sign in instead.')}</ErrorAlert>
                        : <FormError submission={submission} fields={['email', 'password', 'first_name', 'last_name']} />}
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label={__('First name')} name="first_name" required maxLength={50} autoComplete="given-name" autoFocus error={submission.error} />
                        <Field label={__('Last name')} name="last_name" required maxLength={50} autoComplete="family-name" error={submission.error} />
                    </div>
                    <Field label={__('E-mail')} name="email" type="email" required autoComplete="username" error={submission.error} />
                    <Field
                        label={__('Password')}
                        name="password"
                        type="password"
                        required
                        minLength={8}
                        maxLength={128}
                        autoComplete="new-password"
                        hint={__('At least 8 characters, not a common password.')}
                        error={submission.error}
                    />
                    {captcha.element}
                    <Button type="submit" busy={submission.busy}>{__('Create my account')}</Button>
                    {boot.policies.tos && (
                        <p className="text-xs text-[var(--ds-text-muted)]">
                            {__('By creating an account you accept the')} <a className={badgeLink} href="/policies/terms">{__('terms of service')}</a>
                        </p>
                    )}
                </form>
                <p className="text-center text-sm text-[var(--ds-text-secondary)]">
                    {__('Already registered?')} <a className={badgeLink} href={`/login?redirect=${encodeURIComponent(then)}`}>{__('Sign in')}</a>
                </p>
            </div>
        </Frame>
    );
}

/** What the way back from Paystack says, read by the platform. */
function PaymentNote({ status }) {
    const notes = {
        paid: [CheckCircle2, 'text-[var(--ds-brand)]', __('Payment received: your courses are open.')],
        pending: [Clock, 'text-[var(--ds-text-secondary)]', __('Your payment is being confirmed. Your courses open as soon as it is.')],
        failed: [XCircle, 'text-[var(--ds-danger)]', __('The payment did not go through. Nothing was charged; you may try again from the course page.')],
    };
    const note = notes[status];
    if (!note) {
        return null;
    }
    const [Icon, tone, text] = note;
    return (
        <Card className="mb-6 flex items-center gap-3 px-4 py-3" role="status" data-testid="payment-note">
            <Icon className={`size-5 shrink-0 ${tone}`} aria-hidden />
            <p className="text-sm">{text}</p>
        </Card>
    );
}

/** Where a refund asked stands, as the buyer reads it (decided on 16/11). */
function RefundState({ refund }) {
    const states = {
        requested: [Clock, 'text-[var(--ds-text-secondary)]', __('Refund asked: the platform answers you by e-mail.')],
        sent: [RotateCcw, 'text-[var(--ds-text-secondary)]', __('Refunded: the money comes back on your means of payment within a few days.')],
        processed: [RotateCcw, 'text-[var(--ds-text-secondary)]', __('Refunded.')],
        failed: [XCircle, 'text-[var(--ds-danger)]', __('The refund did not go through at Paystack: the platform takes it up again.')],
        refused: [XCircle, 'text-[var(--ds-danger)]', __('Refund refused: « :reason »', { reason: refund.refusal ?? '' })],
    };
    const [Icon, tone, text] = states[refund.status] ?? states.requested;
    return <p className={`flex items-start gap-1.5 pt-1 text-xs ${tone}`} data-testid="refund-state"><Icon className="mt-px size-3.5 shrink-0" aria-hidden />{text}</p>;
}

/** « Ask for a refund », with a reason: within the delay, while less than half of the course is followed. */
function RefundButton({ item, onDone }) {
    const [open, setOpen] = useState(false);
    const [reason, setReason] = useState('');
    const [busy, setBusy] = useState(false);
    const send = async () => {
        setBusy(true);
        try {
            onDone((await api('POST', '/api/market/purchases/refunds', { course_id: item.course_id, reason })).data);
            setOpen(false);
            toast.success(__('Refund asked: the platform answers you by e-mail.'));
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setBusy(false);
        }
    };
    return (
        <>
            <Button variant="ghost" size="sm" onClick={() => setOpen(true)}><RotateCcw />{__('Ask for a refund')}</Button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent
                    title={__('Ask for a refund of « :course »?', { course: item.title })}
                    description={__('Possible until :date, while you have followed less than half of the course. Refunded, the course leaves your purchases and its certificate is revoked.', { date: dateOf(item.refund_until) })}
                >
                    <div className="grid gap-2">
                        <Label htmlFor="refund-reason">{__('Why? The platform reads it.')}</Label>
                        <Textarea id="refund-reason" value={reason} maxLength={1000} autoFocus onChange={(e) => setReason(e.target.value)} className="min-h-24" />
                    </div>
                    <div className="flex justify-end gap-2 pb-3">
                        <Button variant="ghost" onClick={() => setOpen(false)}>{__('Cancel')}</Button>
                        <Button busy={busy} disabled={!reason.trim()} onClick={send}>{__('Send the request')}</Button>
                    </div>
                </DialogContent>
            </Dialog>
        </>
    );
}

/** « My purchases »: the courses bought, open to their buyer, with their certificate once finished. */
export function MyPurchases() {
    const signedIn = useSignedIn();
    const [params] = useSearchParams();
    const { data, error, loading, reload } = useResource(() => (signedIn ? api('GET', '/api/market/purchases') : null), 'purchases');
    const [fresh, setFresh] = useState(null);
    const all = fresh ?? data?.data ?? [];
    const list = useListTools({ text: (item) => `${item.title} ${item.company ?? ''}`, placeholder: 'Rechercher un achat', testId: 'purchases-tools' });
    const items = list.apply(all);
    const refunded = (item) => ['sent', 'processed'].includes(item.refund?.status);

    return (
        <Frame>
            <div className="grid gap-1 pb-6">
                <h1 className="text-2xl font-semibold tracking-tight sm:text-3xl">{__('My purchases')}</h1>
                <p className="text-sm text-[var(--ds-text-secondary)]">{__('The courses you bought, yours to follow at your pace.')}</p>
            </div>
            <PaymentNote status={params.get('payment')} />
            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}
            <div className="pb-4 empty:hidden">{list.tools(all.length)}</div>
            {all.length > 0 && items.length === 0 && <div className="rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-6 py-14 text-center text-sm text-[var(--ds-text-muted)]">Aucun résultat pour cette recherche.</div>}
            {data && all.length === 0 && (
                <EmptyState icon={ShoppingBag} title={__('No purchase yet')} action={<Button asChild><Link to="/formations">{__('See the courses on sale')}</Link></Button>}>
                    {__('The courses you buy come here.')}
                </EmptyState>
            )}
            {items.length > 0 && (
                <ul className="grid gap-3" data-testid="purchases">
                    {items.map((item) => (
                        <li key={item.course_id}>
                            <Card className="flex flex-wrap items-center gap-x-6 gap-y-3 p-4">
                                <GraduationCap className="size-6 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                                <div className="grid min-w-0 flex-1 gap-0.5">
                                    <h2 className="truncate font-sans text-base font-semibold">{item.title}</h2>
                                    <p className="text-xs text-[var(--ds-text-secondary)]">{item.company} · {__('Bought on :date for :price', { date: dateOf(item.paid_at), price: price(item.price) })}</p>
                                    {item.refund && <RefundState refund={item.refund} />}
                                    {item.certificate && !refunded(item) && (
                                        <span className="flex flex-wrap items-center gap-2 pt-1">
                                            {/* Printed a moment after the last lesson: its PDF comes then. */}
                                            {item.certificate.pdf === 'ready' && (
                                                <a className={badgeLink} href={`/api/workspaces/${item.workspace_id}/certificates/${item.certificate.id}/pdf`}>
                                                    <Download className="size-3" />{__('My certificate')}
                                                </a>
                                            )}
                                            <a className={badgeLink} href={`/verifier/${item.certificate.code}`} target="_blank" rel="noreferrer">
                                                <Award className="size-3" />{__('Its public page')}
                                            </a>
                                        </span>
                                    )}
                                </div>
                                {!refunded(item) && (
                                    <span className="flex flex-wrap items-center gap-2">
                                        {item.refundable && <RefundButton item={item} onDone={setFresh} />}
                                        <Button asChild variant={item.completed ? 'outline' : 'default'}>
                                            <Link to={`/formations/mes-achats/${item.workspace_id}/${item.course_id}`}>{item.completed ? __('Read again') : __('Open the course')}</Link>
                                        </Button>
                                    </span>
                                )}
                            </Card>
                        </li>
                    ))}
                </ul>
            )}
        </Frame>
    );
}

/** A course bought, read as the employees read it, with the community if its sheet opens it to the buyers. */
export function BoughtCourse() {
    const signedIn = useSignedIn();
    const { workspace, id } = useParams();
    const { data } = useResource(() => (signedIn ? api('GET', '/api/market/purchases') : null), 'purchases');
    const item = data?.data.find((i) => i.course_id === id);
    return (
        <Frame>
            {signedIn && data && (
                <LearnCourse
                    workspaceId={workspace}
                    crumb={{ to: '/formations/mes-achats', label: __('My purchases') }}
                    community={item?.community_open ?? false}
                />
            )}
        </Frame>
    );
}
