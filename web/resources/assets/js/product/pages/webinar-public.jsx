import { useEffect, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { Calendar, CheckCircle2, Clock, Download, ExternalLink, Mail, MessageSquare, Radio, Users } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { EmptyState, Loading } from '../common';
import { api, dateTimeOf, humanError, useResource } from '../lib';
import { accentStyle } from '../shell';
import { Button } from '../ui/button';
import { Input, Label } from '../ui/input';
import { Badge, Card } from '../ui/misc';

/** Public branded webinar registration page (`/w/:slug`) (Lot 10, PR 2). */
export function PublicWebinarPage() {
    const { slug } = useParams();
    const { data, error, loading } = useResource(
        () => api('GET', `/api/public/webinars/${encodeURIComponent(slug || '')}`),
        `public-webinar-${slug}`,
    );

    const [firstName, setFirstName] = useState('');
    const [lastName, setLastName] = useState('');
    const [email, setEmail] = useState('');
    const [companyName, setCompanyName] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [confirmation, setConfirmation] = useState(null);

    const webinar = data?.data ?? null;

    useEffect(() => {
        if (!webinar?.title) return undefined;
        const previous = document.title;
        document.title = webinar.company?.name
            ? `${webinar.title} — ${webinar.company.name}`
            : webinar.title;
        return () => { document.title = previous; };
    }, [webinar?.title, webinar?.company?.name]);

    if (loading && !data) {
        return <div className="mx-auto max-w-4xl p-8"><Loading /></div>;
    }

    if (error || !webinar) {
        return (
            <div className="mx-auto max-w-lg p-8">
                <EmptyState icon={Radio} title={__('Webinar unavailable')}>
                    {__('This webinar is not open for registration or no longer exists.')}
                </EmptyState>
            </div>
        );
    }

    const full = webinar.seats_left !== null && webinar.seats_left <= 0;
    const endedFixed = webinar.status === 'ended' && webinar.schedule_mode === 'fixed';
    const replay = webinar.has_replay && webinar.replay ? webinar.replay : null;

    const register = async (e) => {
        e.preventDefault();
        setSubmitting(true);
        try {
            const res = await api('POST', `/api/public/webinars/${encodeURIComponent(slug || '')}/register`, {
                first_name: firstName,
                last_name: lastName,
                email,
                company_name: companyName,
            });
            setConfirmation(res.data);
            toast.success(__('Registration confirmed!'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSubmitting(false);
        }
    };

    return (
        <div className="min-h-screen bg-bg text-label-1">
            {webinar.company?.accent && <style>{accentStyle(webinar.company.accent)}</style>}

            <header className="border-b border-hairline bg-surface">
                <div className="mx-auto flex max-w-5xl items-center justify-between gap-4 px-5 py-4">
                    <div className="flex items-center gap-3">
                        {webinar.company?.logo_url && (
                            <img src={webinar.company.logo_url} alt={webinar.company.name} className="h-9 w-auto max-w-40 rounded bg-white object-contain p-1" />
                        )}
                        <span className="font-serif text-base font-semibold">{webinar.company?.name}</span>
                    </div>
                    <Badge variant={webinar.status === 'live' ? 'success' : 'warning'}>
                        <Radio className="size-3" />
                        {webinar.status === 'live' ? __('Live now') : webinar.status === 'ended' ? __('Replay available') : __('Interactive AI webinar')}
                    </Badge>
                </div>
            </header>

            <main className="mx-auto grid max-w-5xl gap-8 px-5 py-10 lg:grid-cols-[minmax(0,1.25fr)_minmax(0,0.9fr)]">
                <div className="grid content-start gap-6">
                    <div className="grid gap-3">
                        <h1 className="font-serif text-3xl font-semibold tracking-tight sm:text-4xl">{webinar.title}</h1>
                        {webinar.subtitle && <p className="text-lg text-muted-foreground">{webinar.subtitle}</p>}
                    </div>

                    <div className="flex flex-wrap items-center gap-3 text-sm text-label-2">
                        <span className="inline-flex items-center gap-1.5 rounded-full border border-hairline bg-surface px-3 py-1">
                            <Calendar className="size-4 text-primary" />
                            {webinar.starts_at ? dateTimeOf(webinar.starts_at) : __('On demand — start anytime')}
                        </span>
                        <span className="inline-flex items-center gap-1.5 rounded-full border border-hairline bg-surface px-3 py-1">
                            <Clock className="size-4 text-primary" />
                            {__(':min min', { min: webinar.duration_min })}
                        </span>
                        {webinar.seats_left !== null && (
                            <span className="inline-flex items-center gap-1.5 rounded-full border border-hairline bg-surface px-3 py-1">
                                <Users className="size-4 text-primary" />
                                {__(':n seat(s) left', { n: webinar.seats_left })}
                            </span>
                        )}
                    </div>

                    {webinar.description && (
                        <div className="whitespace-pre-line text-sm leading-relaxed text-label-2">
                            {webinar.description}
                        </div>
                    )}

                    {replay ? (
                        <div className="grid gap-4" data-testid="public-webinar-replay">
                            {replay.chapters?.length > 0 && (
                                <Card className="grid gap-3 p-5">
                                    <h2 className="text-base font-semibold">{__('Chaptered replay')}</h2>
                                    <ol className="grid gap-3">
                                        {replay.chapters.map((ch, i) => (
                                            <li key={`${ch.position ?? i}-${ch.title}`} className="rounded-lg border border-hairline bg-fill-1/40 p-3.5">
                                                <div className="flex items-baseline justify-between gap-2">
                                                    <p className="text-sm font-semibold text-label-1">{i + 1}. {ch.title}</p>
                                                    {ch.duration_sec > 0 && (
                                                        <span className="text-xs text-label-3">{Math.max(1, Math.round(ch.duration_sec / 60))} min</span>
                                                    )}
                                                </div>
                                                {ch.heading && <p className="mt-1 text-sm text-label-2">{ch.heading}</p>}
                                                {Array.isArray(ch.bullets) && ch.bullets.length > 0 && (
                                                    <ul className="mt-2 list-disc space-y-1 pl-5 text-sm text-label-2">
                                                        {ch.bullets.map((b, bIdx) => <li key={bIdx}>{b}</li>)}
                                                    </ul>
                                                )}
                                                {ch.highlight && <p className="mt-2 text-xs font-medium text-primary">{ch.highlight}</p>}
                                            </li>
                                        ))}
                                    </ol>
                                </Card>
                            )}
                            {replay.qa?.length > 0 && (
                                <Card className="grid gap-3 p-5">
                                    <h2 className="flex items-center gap-2 text-base font-semibold">
                                        <MessageSquare className="size-4 text-primary" aria-hidden />
                                        {__('Live Q&A summary')}
                                    </h2>
                                    <div className="grid gap-3">
                                        {replay.qa.map((item, idx) => (
                                            <div key={idx} className="grid gap-1.5 rounded-lg border border-hairline p-3.5 text-sm">
                                                <p className="font-medium text-label-1">
                                                    <span className="text-primary">{__('Q:')}</span> {item.question}
                                                </p>
                                                {item.answer && (
                                                    <p className="whitespace-pre-line text-label-2">
                                                        <span className="font-medium text-label-1">{__('A:')}</span> {item.answer}
                                                    </p>
                                                )}
                                            </div>
                                        ))}
                                    </div>
                                </Card>
                            )}
                        </div>
                    ) : webinar.agenda?.length > 0 && (() => {
                        const visibleAgenda = webinar.agenda.filter((step) => step.kind !== 'cta');
                        const items = visibleAgenda.length > 0 ? visibleAgenda : webinar.agenda;
                        return (
                            <Card className="p-5">
                                <h2 className="text-base font-semibold">{__('On the agenda')}</h2>
                                <ol className="mt-3 grid gap-2.5">
                                    {items.map((step, i) => (
                                        <li key={`${step.position}-${i}`} className="flex items-start gap-3 text-sm">
                                            <span className="mt-0.5 grid size-5 shrink-0 place-items-center rounded-full bg-fill-2 text-xs font-semibold tabular-nums text-label-2">
                                                {i + 1}
                                            </span>
                                            <span className="min-w-0 flex-1 text-label-1">{step.title}</span>
                                        </li>
                                    ))}
                                </ol>
                            </Card>
                        );
                    })()}
                </div>

                <div>
                    <Card className="sticky top-6 p-6" data-testid="webinar-registration-card">
                        {endedFixed ? (
                            <div className="grid gap-4">
                                <div className="flex items-center gap-2 text-primary">
                                    <Radio className="size-5" />
                                    <h2 className="text-lg font-semibold text-label-1">{__('Webinar ended')}</h2>
                                </div>
                                <p className="text-sm text-muted-foreground">
                                    {replay
                                        ? __('This live session has ended. Browse the full chaptered replay and Q&A summary alongside this card.')
                                        : __('This live session has ended. The replay will be published here shortly.')}
                                </p>
                                {webinar.cta?.label && webinar.cta?.url && (
                                    <Button asChild className="w-full">
                                        <a href={webinar.cta.url} target="_blank" rel="noopener noreferrer">
                                            <ExternalLink className="size-4" />{webinar.cta.label}
                                        </a>
                                    </Button>
                                )}
                            </div>
                        ) : confirmation ? (
                            <div className="grid gap-4" data-testid="webinar-registration-confirmed">
                                <div className="flex items-center gap-2 text-success">
                                    {confirmation.email_resent && !confirmation.live_path
                                        ? <Mail className="size-5" />
                                        : <CheckCircle2 className="size-5" />}
                                    <h2 className="text-lg font-semibold text-label-1">
                                        {confirmation.email_resent && !confirmation.live_path
                                            ? __('Access link sent by e-mail')
                                            : __('Your seat is reserved')}
                                    </h2>
                                </div>
                                <p className="text-sm text-muted-foreground">
                                    {confirmation.email_resent && !confirmation.live_path
                                        ? __('You are already registered with this e-mail address. For your security, a fresh personal link to the live room has been sent to your inbox.')
                                        : __('A confirmation e-mail with your calendar invitation has been sent. Use the button below to join the interactive AI room.')}
                                </p>
                                <div className="grid gap-2">
                                    {confirmation.live_path && (
                                        <Button asChild className="w-full">
                                            <Link to={confirmation.live_path}>{__('Enter the live webinar room')}</Link>
                                        </Button>
                                    )}
                                    <Button variant="outline" asChild className="w-full">
                                        <a href={confirmation.ics_path} download>
                                            <Download className="size-4" />{__('Add to calendar (.ics)')}
                                        </a>
                                    </Button>
                                </div>
                            </div>
                        ) : (
                            <form className="grid gap-4" onSubmit={register}>
                                <div>
                                    <h2 className="text-lg font-semibold">{__('Reserve your free seat')}</h2>
                                    <p className="mt-1 text-sm text-muted-foreground">
                                        {__('Ask questions live by voice or chat during the interactive presentation.')}
                                    </p>
                                </div>
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="wreg-first">{__('First name')}</Label>
                                        <Input id="wreg-first" value={firstName} onChange={(e) => setFirstName(e.target.value)} required maxLength={120} />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="wreg-last">{__('Last name')}</Label>
                                        <Input id="wreg-last" value={lastName} onChange={(e) => setLastName(e.target.value)} maxLength={120} />
                                    </div>
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="wreg-email">{__('Work e-mail')}</Label>
                                    <Input id="wreg-email" type="email" value={email} onChange={(e) => setEmail(e.target.value)} required maxLength={255} />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="wreg-company">{__('Company')} <span className="font-normal text-label-3">({__('optional')})</span></Label>
                                    <Input id="wreg-company" value={companyName} onChange={(e) => setCompanyName(e.target.value)} maxLength={160} />
                                </div>
                                <Button type="submit" busy={submitting} disabled={full} className="w-full">
                                    {full ? __('Webinar full') : __('Register now')}
                                </Button>
                            </form>
                        )}
                    </Card>
                </div>
            </main>
        </div>
    );
}
