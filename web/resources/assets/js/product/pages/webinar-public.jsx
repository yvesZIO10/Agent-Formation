import { useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import {
    ArrowRight, Clock, Download, ExternalLink, Globe, Lock, Mail, MessageSquare, Mic, Radio, Volume2, X,
} from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { EmptyState, Loading } from '../common';
import { api, boot, cn, humanError, useResource } from '../lib';
import { accentStyle } from '../shell';
import { Button } from '../ui/button';
import { Input, Label } from '../ui/input';
import { Card } from '../ui/misc';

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
 * Two-column split layout: macOS product preview on the left, frictionless 3-field
 * entry form on the right that connects the prospect straight into the live AI call.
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
        return <div className="grid min-h-screen place-items-center bg-bg p-8"><Loading /></div>;
    }

    if (error || !webinar) {
        return (
            <div className="grid min-h-screen place-items-center bg-bg p-8">
                <div className="w-full max-w-lg">
                    <EmptyState icon={Radio} title={__('Demo unavailable')}>
                        {__('This live demo is currently paused or no longer exists.')}
                    </EmptyState>
                </div>
            </div>
        );
    }

    const agentName = webinar.agent_name || 'Aria';
    const full = webinar.seats_left !== null && webinar.seats_left <= 0;
    const endedFixed = webinar.status === 'ended' && webinar.schedule_mode === 'fixed';
    const replay = webinar.has_replay && webinar.replay ? webinar.replay : null;
    const productHost = hostFromUrl(webinar.product_url, webinar.company?.name || webinar.slug);
    const previewBullets = (webinar.demo_plan || '')
        .split('\n')
        .map((l) => l.trim())
        .filter(Boolean)
        .slice(0, 4);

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
            if (payload?.live_path) {
                const target = isEmbed
                    ? `${payload.live_path}${payload.live_path.includes('?') ? '&' : '?'}embed=1`
                    : payload.live_path;
                navigate(target);
                return;
            }
            setConfirmation(payload);
            toast.success(__('Personal access link sent by e-mail.'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSubmitting(false);
        }
    };

    // Ended fixed-date webinar archive with chaptered replay.
    if (endedFixed) {
        return (
            <div className="min-h-screen bg-bg text-label-1">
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
                                    <li key={`${ch.position ?? i}-${ch.title}`} className="rounded-lg border border-hairline bg-fill-1/40 p-3.5">
                                        <p className="text-sm font-semibold text-label-1">{i + 1}. {ch.title}</p>
                                        {ch.heading && <p className="mt-1 text-sm text-label-2">{ch.heading}</p>}
                                        {Array.isArray(ch.bullets) && ch.bullets.length > 0 && (
                                            <ul className="mt-2 list-disc space-y-1 pl-5 text-sm text-label-2">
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
                'relative flex min-h-screen items-center justify-center bg-bg text-label-1',
                isEmbed ? 'p-0' : 'p-4 sm:p-8',
            )}
            data-testid="demo-public-lobby"
        >
            {webinar.company?.accent && <style>{accentStyle(webinar.company.accent)}</style>}

            <div
                className={cn(
                    'relative grid w-full overflow-hidden bg-surface lg:grid-cols-[minmax(0,1.15fr)_minmax(0,0.85fr)]',
                    isEmbed
                        ? 'min-h-screen rounded-none'
                        : 'max-w-5xl rounded-2xl border border-hairline shadow-float',
                )}
            >
                {isEmbed && (
                    <button
                        type="button"
                        onClick={closeEmbed}
                        aria-label={__('Close')}
                        className="absolute top-4 right-4 z-20 grid size-9 place-items-center rounded-full bg-fill-2 text-label-1 transition-colors hover:bg-fill-3"
                    >
                        <X className="size-4" />
                    </button>
                )}

                {/* Left Column: macOS Frosted Live Product Window Preview */}
                <div className="flex flex-col items-center justify-center bg-surface-2/70 p-6 sm:p-10">
                    <div className="w-full max-w-xl overflow-hidden rounded-2xl border border-black/15 bg-[#1e232a] shadow-2xl">
                        {/* macOS Title Bar */}
                        <div className="flex items-center justify-between border-b border-white/10 bg-[#232830] px-4 py-2.5">
                            <div className="flex items-center gap-1.5">
                                <span className="size-2.5 rounded-full bg-[#ff5f57]" />
                                <span className="size-2.5 rounded-full bg-[#febc2e]" />
                                <span className="size-2.5 rounded-full bg-[#28c840]" />
                            </div>
                            <span className="rounded-md bg-white/10 px-3 py-0.5 font-mono text-[11px] text-white/75">
                                {productHost}
                            </span>
                            <span className="w-10" aria-hidden />
                        </div>

                        {/* Frosted Product Stage Preview */}
                        <div className="relative overflow-hidden bg-gradient-to-br from-slate-50 via-white to-slate-100 px-6 py-8 text-slate-900">
                            {/* Subtle blurred dashboard skeleton behind */}
                            <div className="pointer-events-none select-none opacity-35 blur-[2px]" aria-hidden>
                                <div className="grid grid-cols-3 gap-2.5">
                                    <div className="h-14 rounded-lg border border-slate-200 bg-white p-2.5">
                                        <div className="h-2 w-12 rounded bg-slate-200" />
                                        <div className="mt-2 h-4 w-8 rounded bg-slate-300" />
                                    </div>
                                    <div className="h-14 rounded-lg border border-slate-200 bg-white p-2.5">
                                        <div className="h-2 w-14 rounded bg-slate-200" />
                                        <div className="mt-2 h-4 w-10 rounded bg-emerald-200" />
                                    </div>
                                    <div className="h-14 rounded-lg border border-slate-200 bg-white p-2.5">
                                        <div className="h-2 w-10 rounded bg-slate-200" />
                                        <div className="mt-2 h-4 w-12 rounded bg-sky-200" />
                                    </div>
                                </div>
                                <div className="mt-3 h-28 rounded-lg border border-slate-200 bg-white p-3">
                                    <div className="h-2.5 w-32 rounded bg-slate-200" />
                                    <div className="mt-3 space-y-2">
                                        <div className="h-2 w-full rounded bg-slate-100" />
                                        <div className="h-2 w-4/5 rounded bg-slate-100" />
                                        <div className="h-2 w-3/5 rounded bg-slate-100" />
                                    </div>
                                </div>
                            </div>

                            {/* Center Live Overlay Badge */}
                            <div className="absolute inset-0 flex flex-col items-center justify-center bg-gradient-to-b from-white/35 via-white/50 to-slate-900/70 px-6 text-center">
                                <div className="grid size-12 place-items-center rounded-full border border-slate-300/80 bg-white/90 text-slate-700 shadow-sm">
                                    <Globe className="size-6" />
                                </div>
                                <p className="mt-3 text-xs font-medium text-slate-600">{__('Live interactive demo of')}</p>
                                <p className="mt-0.5 text-sm font-semibold text-slate-900">{productHost}</p>
                                {previewBullets.length > 0 && (
                                    <div className="mt-3 flex flex-wrap justify-center gap-1.5">
                                        {previewBullets.slice(0, 2).map((line, i) => (
                                            <span key={i} className="max-w-[240px] truncate rounded-full bg-white/85 px-2.5 py-0.5 text-[11px] text-slate-700 shadow-xs">
                                                {line}
                                            </span>
                                        ))}
                                    </div>
                                )}
                            </div>
                        </div>

                        {/* Bottom Agent Bar inside macOS preview */}
                        <div className="flex flex-col items-center gap-3 bg-[#1e232a] px-4 py-4 text-white">
                            <span className="inline-flex items-center gap-2 text-xs font-medium text-white/85">
                                <span className="size-2 rounded-full bg-emerald-400 animate-pulse" />
                                {__('Demo with :agent', { agent: agentName })}
                            </span>
                            <div className="flex items-center gap-2.5">
                                <span className="grid size-9 place-items-center rounded-full bg-white/10 text-white/80">
                                    <Mic className="size-4" />
                                </span>
                                <span className="grid size-9 place-items-center rounded-full bg-white/10 text-white/80">
                                    <Volume2 className="size-4" />
                                </span>
                            </div>
                        </div>
                    </div>
                </div>

                {/* Right Column: Instant Join Call Form */}
                <div className="flex flex-col justify-center p-6 sm:p-10" data-testid="webinar-registration-card">
                    <div className="mx-auto grid w-full max-w-sm gap-6">
                        {/* Brand */}
                        <div className="flex items-center gap-2.5">
                            {webinar.company?.logo_url ? (
                                <img src={webinar.company.logo_url} alt={webinar.company.name} className="h-7 w-auto max-w-36 rounded bg-white object-contain p-0.5" />
                            ) : (
                                <span className="demo-agent-orb size-6 shrink-0 rounded-full" aria-hidden />
                            )}
                            <span className="text-sm font-semibold text-label-1">{webinar.company?.name}</span>
                        </div>

                        {confirmation ? (
                            <div className="grid gap-4" data-testid="webinar-registration-confirmed">
                                <div className="flex items-center gap-2 text-primary">
                                    <Mail className="size-5" />
                                    <h1 className="text-xl font-semibold text-label-1">{__('Access link sent by e-mail')}</h1>
                                </div>
                                <p className="text-sm leading-relaxed text-muted-foreground">
                                    {__('You are already registered with this e-mail address. For your security, a fresh personal link to the live demo has been sent to your inbox.')}
                                </p>
                                <div className="grid gap-2">
                                    {confirmation.live_path && (
                                        <Button asChild className="w-full">
                                            <Link to={isEmbed ? `${confirmation.live_path}&embed=1` : confirmation.live_path}>
                                                {__('Join Call')} <ArrowRight className="size-4" />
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
                                    <h1 className="text-2xl font-semibold tracking-tight text-label-1">{webinar.title}</h1>
                                    <p className="text-sm leading-relaxed text-muted-foreground">
                                        {webinar.subtitle || __(':agent will walk you through the product, live.', { agent: agentName })}
                                    </p>
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="wreg-first">
                                        {__('First name')} <span className="text-destructive">*</span>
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
                                        {__('Work e-mail')} <span className="text-destructive">*</span>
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

                                <Button type="submit" busy={submitting} disabled={full} className="mt-1 h-11 w-full text-sm font-semibold">
                                    {full ? __('Demo full') : <>{__('Join Call')} <ArrowRight className="size-4" /></>}
                                </Button>

                                <div className="grid gap-3 border-t border-hairline pt-4">
                                    <p className="text-xs text-label-3">
                                        {__('Powered by :name', { name: boot.site_name })}
                                    </p>
                                    <div className="flex flex-wrap items-center gap-2 text-[11px] text-label-2">
                                        <span className="inline-flex items-center gap-1.5 rounded-full border border-hairline bg-fill-1/60 px-2.5 py-1">
                                            <MessageSquare className="size-3 text-primary" />
                                            {__('Ask questions in real time')}
                                        </span>
                                        <span className="inline-flex items-center gap-1.5 rounded-full border border-hairline bg-fill-1/60 px-2.5 py-1">
                                            <Clock className="size-3 text-primary" />
                                            {__(':min min · no commitment', { min: webinar.duration_min })}
                                        </span>
                                        <span className="inline-flex items-center gap-1.5 rounded-full border border-hairline bg-fill-1/60 px-2.5 py-1">
                                            <Lock className="size-3 text-primary" />
                                            {__('Camera off · audio only')}
                                        </span>
                                    </div>
                                </div>
                            </form>
                        )}
                    </div>
                </div>
            </div>
        </div>
    );
}
