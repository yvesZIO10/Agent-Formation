import { useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { IconArrowRight as ArrowRight, IconCalendar as Calendar, IconCheck as Check, IconCircleCheck as CheckCircle2, IconClock as Clock, IconDownload as Download, IconExternalLink as ExternalLink, IconFileText as FileText, IconWorld as Globe, IconLock as Lock, IconMail as Mail, IconMessage as MessageSquare, IconMicrophone as Mic, IconPresentation as Presentation, IconRadio as Radio, IconUsers as Users, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { EmptyState, Loading } from '../common';
import { api, boot, cn, humanError, useResource } from '../lib';
import { accentStyle } from '../shell';
import { Button } from '../ui/button';
import { IconButton } from '../ui/icon-button';
import { Input, Label } from '../ui/input';
import { Badge, Card } from '../ui/misc';

function hostFromUrl(url, fallback) {
    if (!url) return fallback;
    try {
        return new URL(url).host;
    } catch {
        return fallback;
    }
}

/**
 * Public Instant Live Demo Lobby (`/w/:slug` and `/w/:slug?embed=1`).
 * Built with Agent-Formation's visual system: two-column split with live demo preview on the left
 * and a frictionless 3-field entry form on the right that opens the interactive call immediately.
 */
export function PublicWebinarPage() {
    const { slug } = useParams();
    const [search] = useSearchParams();
    const navigate = useNavigate();
    const isEmbed = search.get('embed') === '1';

    const { data, error, loading } = useResource(
        () => api('GET', `/api/public/webinars/${encodeURIComponent(slug || '')}`),
        `public-webinar-${slug}`,
    );

    const [firstName, setFirstName] = useState('');
    const [email, setEmail] = useState('');
    const [companyName, setCompanyName] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [confirmation, setConfirmation] = useState(null);

    const trackedVisit = useRef(false);
    const trackedStart = useRef(false);

    const webinar = data?.data ?? null;

    useEffect(() => {
        if (!webinar?.title) return undefined;
        const previous = document.title;
        document.title = webinar.company?.name
            ? `${webinar.title} — ${webinar.company.name}`
            : webinar.title;
        return () => { document.title = previous; };
    }, [webinar?.title, webinar?.company?.name]);

    useEffect(() => {
        if (!webinar || trackedVisit.current) return;
        trackedVisit.current = true;
        api('POST', `/api/public/webinars/${encodeURIComponent(slug || '')}/event`, {
            event: 'page_visit',
            meta: { embed: isEmbed },
        }).catch(() => {});
    }, [webinar, slug, isEmbed]);

    const markFormStarted = () => {
        if (trackedStart.current || !webinar) return;
        trackedStart.current = true;
        api('POST', `/api/public/webinars/${encodeURIComponent(slug || '')}/event`, {
            event: 'form_started',
            meta: { embed: isEmbed },
        }).catch(() => {});
    };

    const closeEmbed = () => {
        try {
            window.parent?.postMessage({ type: 'af-demo:close' }, '*');
        } catch { /* ignore */ }
    };

    if (loading && !data) {
        return <div className="grid min-h-dvh place-items-center bg-[var(--ds-surface-0)] p-8"><Loading /></div>;
    }

    if (error || !webinar) {
        return (
            <div className="grid min-h-dvh place-items-center bg-[var(--ds-surface-0)] p-8">
                <div className="w-full max-w-lg">
                    <EmptyState icon={Radio} title={__('Demo unavailable')}>
                        {__('This live demo is currently paused or no longer exists.')}
                    </EmptyState>
                </div>
            </div>
        );
    }

    const isOnboarding = (webinar.agent_mode || 'sales') === 'onboarding';
    const isWebinar = (webinar.agent_mode || 'sales') === 'webinar';
    const agentName = webinar.agent_name || (isOnboarding ? 'Alex' : isWebinar ? 'Clara' : 'Aria');
    const full = webinar.seats_left !== null && webinar.seats_left <= 0;
    const endedFixed = webinar.status === 'ended' && webinar.schedule_mode === 'fixed';
    const replay = webinar.has_replay && webinar.replay ? webinar.replay : null;
    const productHost = hostFromUrl(webinar.product_url, webinar.company?.name || webinar.slug);
    const upcomingOccurrences = Array.isArray(webinar.upcoming_occurrences) ? webinar.upcoming_occurrences : [];
    const nextOccurrence = upcomingOccurrences[0] || null;
    const isScheduledWebinar = isWebinar && webinar.schedule_mode === 'fixed' && Boolean(nextOccurrence || webinar.next_starts_at);
    const planSteps = (webinar.demo_plan || '')
        .split('\n')
        .map((l) => l.trim())
        .filter(Boolean)
        .slice(0, 5);
    const deckAgenda = (webinar.agenda || []).filter((s) => s.kind !== 'cta').slice(0, 6).map((s) => s.title);
    const agendaItems = isWebinar && deckAgenda.length > 0
        ? deckAgenda
        : planSteps.length > 0
            ? planSteps
            : deckAgenda;

    const register = async (e) => {
        e.preventDefault();
        setSubmitting(true);
        try {
            const res = await api('POST', `/api/public/webinars/${encodeURIComponent(slug || '')}/register`, {
                first_name: firstName.trim(),
                last_name: '',
                email: email.trim(),
                company_name: companyName.trim(),
            });
            const payload = res.data;
            if (payload?.live_path && !payload?.is_waiting) {
                const target = isEmbed
                    ? `${payload.live_path}${payload.live_path.includes('?') ? '&' : '?'}embed=1`
                    : payload.live_path;
                navigate(target);
                return;
            }
            setConfirmation(payload);
            toast.success(
                payload?.is_waiting
                    ? __('Your seat is reserved! Calendar invite sent by e-mail.')
                    : __('Personal access link sent by e-mail.'),
            );
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSubmitting(false);
        }
    };

    if (endedFixed) {
        return (
            <div className="min-h-dvh bg-[var(--ds-surface-0)] text-[var(--ds-text-primary)]">
                {webinar.company?.accent && <style>{accentStyle(webinar.company.accent)}</style>}
                <div className="mx-auto grid max-w-4xl gap-6 px-5 py-10">
                    <div className="flex items-center justify-between gap-3">
                        <div className="flex items-center gap-3">
                            {webinar.company?.logo_url && (
                                <img src={webinar.company.logo_url} alt={webinar.company.name} className="h-8 w-auto max-w-36 rounded bg-white object-contain p-1" />
                            )}
                            <span className="font-semibold">{webinar.company?.name}</span>
                        </div>
                        {webinar.cta?.label && webinar.cta?.url && (
                            <Button asChild size="sm">
                                <a href={webinar.cta.url} target="_blank" rel="noopener noreferrer">
                                    <ExternalLink className="size-3.5" />{webinar.cta.label}
                                </a>
                            </Button>
                        )}
                    </div>
                    <h1 className="text-3xl font-semibold tracking-tight">{webinar.title}</h1>
                    {replay?.chapters?.length > 0 && (
                        <Card className="grid gap-3 p-5" data-testid="public-webinar-replay">
                            <h2 className="text-base font-semibold">{__('Chaptered replay')}</h2>
                            <ol className="grid gap-3">
                                {replay.chapters.map((ch, i) => (
                                    <li key={`${ch.position ?? i}-${ch.title}`} className="rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 p-3.5">
                                        <p className="text-sm font-semibold text-[var(--ds-text-primary)]">{i + 1}. {ch.title}</p>
                                        {ch.heading && <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">{ch.heading}</p>}
                                        {Array.isArray(ch.bullets) && ch.bullets.length > 0 && (
                                            <ul className="mt-2 list-disc space-y-1 pl-5 text-sm text-[var(--ds-text-secondary)]">
                                                {ch.bullets.map((b, bIdx) => <li key={bIdx}>{b}</li>)}
                                            </ul>
                                        )}
                                    </li>
                                ))}
                            </ol>
                        </Card>
                    )}
                </div>
            </div>
        );
    }

    return (
        <div
            className={cn(
                'relative flex min-h-dvh items-center justify-center bg-[var(--ds-surface-0)] text-[var(--ds-text-primary)]',
                isEmbed ? 'p-0' : 'p-4 sm:p-8',
            )}
            data-testid="demo-public-lobby"
        >
            {webinar.company?.accent && <style>{accentStyle(webinar.company.accent)}</style>}

            <div
                className={cn(
                    'relative grid w-full overflow-hidden bg-[var(--ds-surface-1)] lg:grid-cols-[minmax(0,1.1fr)_minmax(0,0.9fr)]',
                    isEmbed
                        ? 'min-h-dvh rounded-none'
                        : 'max-w-5xl rounded-2xl border border-[var(--ds-border)]',
                )}
            >
                {isEmbed && (
                    <IconButton
                        label={__('Close')}
                        onClick={closeEmbed}
                        className="absolute top-4 right-4 z-20 rounded-full bg-[var(--ds-fill-ghost-hover)]"
                    >
                        <X />
                    </IconButton>
                )}

                {/* Left Column: Native Agent-Formation Product Preview Stage */}
                <div className="flex flex-col justify-between gap-6 border-b border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]/60 p-6 sm:p-10 lg:border-r lg:border-b-0">
                    <div className="flex items-center justify-between gap-3">
                        <div className="flex items-center gap-2.5">
                            {webinar.company?.logo_url ? (
                                <img src={webinar.company.logo_url} alt={webinar.company.name} className="h-7 w-auto max-w-36 rounded bg-white object-contain p-0.5" />
                            ) : (
                                <span className="grid size-8 place-items-center rounded-lg bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]">
                                    <Radio className="size-4" />
                                </span>
                            )}
                            <span className="text-sm font-semibold text-[var(--ds-text-primary)]">{webinar.company?.name}</span>
                        </div>
                        <Badge variant="success">
                            <span className="mr-1.5 size-1.5 rounded-full bg-[var(--ds-green)] animate-pulse" />
                            {isOnboarding
                                ? __('Guided onboarding with :agent', { agent: agentName })
                                : isWebinar
                                    ? __('Webinar with :agent', { agent: agentName })
                                    : __('Demo with :agent', { agent: agentName })}
                        </Badge>
                    </div>

                    {/* Clean Product / Deck Preview Card */}
                    <div className="overflow-hidden rounded-2xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)]">
                        <div className="flex items-center justify-between border-b border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/60 px-4 py-2.5">
                            <div className="flex items-center gap-1.5">
                                <span className="size-2.5 rounded-full bg-[var(--ds-border-strong)]" />
                                <span className="size-2.5 rounded-full bg-[var(--ds-border-strong)]" />
                                <span className="size-2.5 rounded-full bg-[var(--ds-border-strong)]" />
                            </div>
                            <span className="inline-flex items-center gap-1.5 rounded-md bg-[var(--ds-surface-1)] px-2.5 py-0.5 font-mono text-[12px] text-[var(--ds-text-secondary)] ring-1 ring-[var(--ds-border-divider)]">
                                {isWebinar && webinar.has_deck ? (
                                    <>
                                        <FileText className="size-3 text-[var(--ds-brand)]" />
                                        <span className="font-sans">{__('PDF deck · :n slides', { n: webinar.deck_page_count || 1 })}</span>
                                    </>
                                ) : (
                                    <>
                                        <Globe className="size-3 text-[var(--ds-text-muted)]" />
                                        {productHost}
                                    </>
                                )}
                            </span>
                            <span className="w-8" aria-hidden />
                        </div>

                        <div className="grid gap-4 p-5 sm:p-6">
                            <div className="flex items-center gap-3">
                                <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]">
                                    {isWebinar ? <Presentation className="size-5" /> : <Mic className="size-5" />}
                                </span>
                                <div className="min-w-0">
                                    <p className="text-xs font-medium text-[var(--ds-text-muted)]">
                                        {isOnboarding
                                            ? __('Interactive guided walkthrough of')
                                            : isWebinar
                                                ? __('Interactive live webinar hosted by :agent', { agent: agentName })
                                                : __('Live interactive demo of')}
                                    </p>
                                    <p className="truncate text-sm font-semibold text-[var(--ds-text-primary)]">
                                        {isWebinar ? webinar.title : productHost}
                                    </p>
                                </div>
                            </div>

                            {isScheduledWebinar && upcomingOccurrences.length > 0 && (
                                <div className="grid gap-2 rounded-xl border border-[var(--ds-brand)]/20 bg-[var(--ds-brand)]/[0.04] p-3.5" data-testid="webinar-public-schedule">
                                    <div className="flex items-center justify-between gap-2 text-xs">
                                        <span className="inline-flex items-center gap-1.5 font-semibold text-[var(--ds-brand)]">
                                            <Calendar className="size-3.5" />
                                            {upcomingOccurrences.length > 1 ? __('Next live sessions') : __('Scheduled session')}
                                        </span>
                                        {webinar.seats_left !== null && (
                                            <span className="inline-flex items-center gap-1 text-[var(--ds-text-secondary)]">
                                                <Users className="size-3" />
                                                {__(':n seat(s) left', { n: webinar.seats_left })}
                                            </span>
                                        )}
                                    </div>
                                    <div className="flex flex-wrap gap-1.5">
                                        {upcomingOccurrences.slice(0, 3).map((occ, idx) => (
                                            <Badge key={occ.starts_at} variant={idx === 0 ? 'success' : 'outline'}>
                                                {occ.local_label}
                                            </Badge>
                                        ))}
                                    </div>
                                </div>
                            )}

                            {agendaItems.length > 0 && (
                                <div className="grid gap-2 border-t border-[var(--ds-border-divider)] pt-4">
                                    <p className="text-xs font-medium text-[var(--ds-text-muted)]">
                                        {isOnboarding ? __('Onboarding steps') : isWebinar ? __('Webinar agenda') : __('Demo walkthrough')}
                                    </p>
                                    <ul className="grid gap-2">
                                        {agendaItems.map((line, i) => (
                                            <li key={i} className="flex items-start gap-2.5 text-sm text-[var(--ds-text-secondary)]">
                                                <span className="mt-0.5 grid size-4 shrink-0 place-items-center rounded-full bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]">
                                                    <Check className="size-2.5" />
                                                </span>
                                                <span className="min-w-0 flex-1 leading-snug">{line}</span>
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            )}
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center gap-2 text-xs text-[var(--ds-text-secondary)]">
                        <span className="inline-flex items-center gap-1.5 rounded-full border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-3 py-1">
                            <MessageSquare className="size-3.5 text-[var(--ds-brand)]" />
                            {__('Ask questions in real time')}
                        </span>
                        <span className="inline-flex items-center gap-1.5 rounded-full border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-3 py-1">
                            <Clock className="size-3.5 text-[var(--ds-brand)]" />
                            {__(':min min · no commitment', { min: webinar.duration_min })}
                        </span>
                        <span className="inline-flex items-center gap-1.5 rounded-full border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-3 py-1">
                            <Lock className="size-3.5 text-[var(--ds-brand)]" />
                            {__('Camera off · audio only')}
                        </span>
                    </div>
                </div>

                {/* Right Column: Instant Join Call Form */}
                <div className="flex flex-col justify-center p-6 sm:p-10" data-testid="webinar-registration-card">
                    <div className="mx-auto grid w-full max-w-sm gap-6">
                        {confirmation ? (
                            <div className="grid gap-4" data-testid="webinar-registration-confirmed">
                                <div className="flex items-center gap-2 text-[var(--ds-brand)]">
                                    {confirmation.is_waiting ? <CheckCircle2 className="size-5" /> : <Mail className="size-5" />}
                                    <h1 className="text-xl font-semibold text-[var(--ds-text-primary)]">
                                        {confirmation.is_waiting ? __('Your seat is reserved!') : __('Access link sent by e-mail')}
                                    </h1>
                                </div>
                                <p className="text-sm leading-relaxed text-[var(--ds-text-secondary)]">
                                    {confirmation.is_waiting
                                        ? __('We sent your confirmation and calendar invite by e-mail. You will also receive automatic reminders before the webinar starts.')
                                        : __('You are already registered with this e-mail address. For your security, a fresh personal link to the live demo has been sent to your inbox.')}
                                </p>
                                <div className="grid gap-2">
                                    {confirmation.live_path && (
                                        <Button asChild className="w-full" data-testid="open-waiting-room-btn">
                                            <Link to={isEmbed ? `${confirmation.live_path}&embed=1` : confirmation.live_path}>
                                                {confirmation.is_waiting ? __('Open waiting room') : __('Join Call')} <ArrowRight className="size-4" />
                                            </Link>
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
                                <div className="grid gap-1.5">
                                    <h1 className="text-2xl font-semibold tracking-tight text-[var(--ds-text-primary)]">{webinar.title}</h1>
                                    <p className="text-sm leading-relaxed text-[var(--ds-text-secondary)]">
                                        {webinar.subtitle || __(':agent will walk you through the product, live.', { agent: agentName })}
                                    </p>
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="wreg-first">
                                        {__('First name')} <span className="text-[var(--ds-danger)]">*</span>
                                    </Label>
                                    <Input
                                        id="wreg-first"
                                        value={firstName}
                                        onChange={(e) => { markFormStarted(); setFirstName(e.target.value); }}
                                        placeholder={__('Your first name')}
                                        required
                                        maxLength={120}
                                        autoFocus
                                    />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="wreg-email">
                                        {__('Work e-mail')} <span className="text-[var(--ds-danger)]">*</span>
                                    </Label>
                                    <Input
                                        id="wreg-email"
                                        type="email"
                                        value={email}
                                        onChange={(e) => { markFormStarted(); setEmail(e.target.value); }}
                                        placeholder="prenom@entreprise.com"
                                        required
                                        maxLength={255}
                                    />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="wreg-company">{__('Company')}</Label>
                                    <Input
                                        id="wreg-company"
                                        value={companyName}
                                        onChange={(e) => { markFormStarted(); setCompanyName(e.target.value); }}
                                        placeholder={__('Company name')}
                                        maxLength={160}
                                    />
                                </div>

                                <Button type="submit" size="lg" busy={submitting} disabled={full} className="mt-1 w-full font-semibold">
                                    {full
                                        ? __('Session full')
                                        : <>
                                            {isOnboarding
                                                ? __('Start onboarding')
                                                : isScheduledWebinar
                                                    ? __('Reserve my seat')
                                                    : __('Join Call')}
                                            <ArrowRight className="size-4" />
                                        </>}
                                </Button>

                                <p className="border-t border-[var(--ds-border-divider)] pt-4 text-xs text-[var(--ds-text-muted)]">
                                    {__('Powered by :name', { name: boot.site_name })}
                                </p>
                            </form>
                        )}
                    </div>
                </div>
            </div>
        </div>
    );
}
