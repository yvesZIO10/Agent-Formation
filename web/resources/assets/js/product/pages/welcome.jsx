import { useState } from 'react';
import { Link } from 'react-router-dom';
import {
    ArrowRight, Award, BookOpen, Building2, Check, CheckCircle2, Clapperboard, FileText, GraduationCap, Hand, Layers, MessageSquareText, MonitorSmartphone, Play, Radio, ShieldCheck, Sparkles, Store, Users,
} from 'lucide-react';
import { __ } from '../../base/translate';
import { api, boot, cn, useResource } from '../lib';
import { Button } from '../ui/button';
import { Badge, badgeLink } from '../ui/misc';
import { PublicFrame } from '../ui/public-frame';
import { useBasket } from './basket';
import { MarketCourseCard } from './market';

const showcaseTabs = () => [
    { key: 'studio', icon: Clapperboard, label: __('AI Studio') },
    { key: 'elearning', icon: GraduationCap, label: __('E-learning & Assistant') },
    { key: 'live', icon: Radio, label: __('Live Agents 24/7') },
];

/** Realistic, token-faithful interactive UI preview of the three unified product modes. */
function ProductShowcase() {
    const [tab, setTab] = useState('studio');
    const tabs = showcaseTabs();

    return (
        <div className="overflow-hidden rounded-2xl border border-stroke bg-surface shadow-float" data-testid="landing-showcase">
            {/* Window header with mode switcher */}
            <div className="flex flex-wrap items-center justify-between gap-3 border-b border-hairline bg-ground/70 px-4 py-3">
                <div className="flex items-center gap-1.5" aria-hidden>
                    <span className="size-2.5 rounded-full bg-fill-3" />
                    <span className="size-2.5 rounded-full bg-fill-3" />
                    <span className="size-2.5 rounded-full bg-fill-3" />
                </div>
                <div role="tablist" aria-label={__('Product preview')} className="no-scrollbar flex items-center gap-1 overflow-x-auto rounded-lg bg-fill-1 p-1">
                    {tabs.map(({ key, icon: Icon, label }) => {
                        const active = tab === key;
                        return (
                            <button
                                key={key}
                                type="button"
                                role="tab"
                                aria-selected={active}
                                onClick={() => setTab(key)}
                                data-testid={`showcase-tab-${key}`}
                                className={cn(
                                    'inline-flex h-8 shrink-0 items-center gap-1.5 rounded-md px-3 text-xs font-medium transition-colors duration-150',
                                    active
                                        ? 'bg-surface text-label-1 shadow-[0_1px_2px_rgba(0,0,0,0.06)]'
                                        : 'text-label-2 hover:text-label-1',
                                )}
                            >
                                <Icon className={cn('size-3.5', active ? 'text-primary' : 'text-label-3')} aria-hidden />
                                {label}
                            </button>
                        );
                    })}
                </div>
                <span className="hidden text-xs text-label-3 sm:inline">{boot.site_name}</span>
            </div>

            {/* Interactive preview stage */}
            <div className="p-4 sm:p-6" role="tabpanel">
                {tab === 'studio' && (
                    <div className="motion-fade grid gap-5 lg:grid-cols-[minmax(0,1.15fr)_minmax(0,0.85fr)]" data-testid="showcase-panel-studio">
                        <div className="grid content-start gap-3 rounded-xl border border-hairline bg-ground/60 p-4">
                            <div className="ml-auto max-w-[88%] rounded-2xl bg-surface-2 px-3.5 py-2.5 text-sm text-label-1">
                                {__('Build a complete course on supplier invoicing in our ERP, with a filmed tutorial and a final quiz.')}
                            </div>
                            <div className="grid gap-2.5 rounded-xl border border-stroke bg-surface p-3.5">
                                <div className="flex items-center gap-2 text-xs font-semibold text-label-1">
                                    <Sparkles className="size-3.5 text-primary" aria-hidden />
                                    {__('Autonomous capture & course assembly')}
                                </div>
                                <ul className="grid gap-2 text-xs text-label-2">
                                    <li className="flex items-center gap-2">
                                        <CheckCircle2 className="size-3.5 shrink-0 text-primary" aria-hidden />
                                        <span>{__('Desktop agent recorded 6 steps on your ERP (02:14)')}</span>
                                    </li>
                                    <li className="flex items-center gap-2">
                                        <CheckCircle2 className="size-3.5 shrink-0 text-primary" aria-hidden />
                                        <span>{__('Voice-over, chapter markers, subtitles & written guide synced')}</span>
                                    </li>
                                    <li className="flex items-center gap-2">
                                        <CheckCircle2 className="size-3.5 shrink-0 text-primary" aria-hidden />
                                        <span>{__('5-question validation quiz added to Module 2')}</span>
                                    </li>
                                </ul>
                            </div>
                        </div>

                        <div className="grid content-start gap-3 rounded-xl border border-stroke bg-surface p-4">
                            <div className="flex items-center justify-between gap-2 border-b border-hairline pb-3">
                                <div className="min-w-0">
                                    <p className="text-xs font-medium text-primary">{__('Course ready')}</p>
                                    <p className="truncate text-sm font-semibold text-label-1">{__('Mastering supplier invoicing')}</p>
                                </div>
                                <Badge variant="success">{__('Published')}</Badge>
                            </div>
                            <ol className="grid gap-2 text-xs">
                                <li className="flex items-center justify-between gap-2 rounded-lg bg-fill-1 px-3 py-2">
                                    <span className="flex min-w-0 items-center gap-2 font-medium text-label-1">
                                        <Play className="size-3.5 shrink-0 text-primary" aria-hidden />
                                        <span className="truncate">{__('1. Enter & validate an invoice')}</span>
                                    </span>
                                    <span className="shrink-0 tabular-nums text-label-3">02:14</span>
                                </li>
                                <li className="flex items-center justify-between gap-2 rounded-lg bg-fill-1 px-3 py-2">
                                    <span className="flex min-w-0 items-center gap-2 font-medium text-label-1">
                                        <FileText className="size-3.5 shrink-0 text-label-2" aria-hidden />
                                        <span className="truncate">{__('2. VAT verification checklist')}</span>
                                    </span>
                                    <span className="shrink-0 text-label-3">{__('Reading')}</span>
                                </li>
                                <li className="flex items-center justify-between gap-2 rounded-lg bg-fill-1 px-3 py-2">
                                    <span className="flex min-w-0 items-center gap-2 font-medium text-label-1">
                                        <CheckCircle2 className="size-3.5 shrink-0 text-label-2" aria-hidden />
                                        <span className="truncate">{__('3. Final validation quiz')}</span>
                                    </span>
                                    <span className="shrink-0 text-label-3">{__('Quiz')}</span>
                                </li>
                            </ol>
                        </div>
                    </div>
                )}

                {tab === 'elearning' && (
                    <div className="motion-fade grid gap-5 lg:grid-cols-[minmax(0,1.15fr)_minmax(0,0.85fr)]" data-testid="showcase-panel-elearning">
                        <div className="grid content-start gap-3">
                            <div className="relative flex aspect-video flex-col justify-between overflow-hidden rounded-xl border border-hairline bg-ground p-4">
                                <span className="inline-flex w-fit items-center gap-1.5 rounded-full bg-surface/95 px-2.5 py-1 text-[11px] font-medium text-label-1 ring-1 ring-stroke">
                                    <span className="tabular-nums text-primary">0:42</span>
                                    <span>{__('Click “Validate invoice”')}</span>
                                </span>
                                <div className="mx-auto grid size-12 place-items-center rounded-full bg-primary text-primary-foreground shadow-float">
                                    <Play className="ml-0.5 size-5 fill-current" aria-hidden />
                                </div>
                                <div className="grid gap-1.5">
                                    <div className="flex gap-1">
                                        <span className="h-1 flex-1 rounded-full bg-primary" />
                                        <span className="h-1 flex-1 rounded-full bg-primary/40" />
                                        <span className="h-1 flex-1 rounded-full bg-fill-3" />
                                    </div>
                                    <div className="flex items-center justify-between text-[11px] text-label-3">
                                        <span>{__('Chapters · Subtitles · Written guide')}</span>
                                        <span className="tabular-nums">0:42 / 2:14</span>
                                    </div>
                                </div>
                            </div>
                            <div className="flex flex-wrap items-center gap-2 text-xs text-label-2">
                                <Badge variant="outline">{__('Steps')}</Badge>
                                <Badge variant="outline">{__('Written guide')}</Badge>
                                <Badge variant="outline">{__('Questions')}</Badge>
                                <Badge variant="outline">{__('My notes')}</Badge>
                                <Badge variant="success" className="ml-auto">
                                    <Award className="size-3" aria-hidden />{__('Verifiable certificate')}
                                </Badge>
                            </div>
                        </div>

                        <div className="grid content-between gap-3 rounded-xl border border-stroke bg-surface p-4">
                            <div className="grid gap-2.5">
                                <div className="flex items-center gap-1.5 text-xs font-semibold text-label-1">
                                    <Sparkles className="size-3.5 text-primary" aria-hidden />
                                    {__('Course AI Assistant')}
                                </div>
                                <div className="ml-auto max-w-[90%] rounded-2xl bg-surface-2 px-3 py-2 text-xs text-label-1">
                                    {__('How do I cancel an invoice already validated?')}
                                </div>
                                <p className="text-xs leading-5 text-label-2">
                                    {__('Open the validated invoice and click “Issue credit note” — validated documents are never deleted directly.')}
                                </p>
                                <div className="flex items-center gap-2 rounded-xl border border-stroke bg-ground/60 px-3 py-2 text-xs">
                                    <span className="grid size-5 shrink-0 place-items-center rounded-full bg-primary/10 text-[11px] font-semibold text-primary">1</span>
                                    <span className="min-w-0 flex-1 truncate font-medium text-label-1">{__('Credit note & cancellation')}</span>
                                    <span className="shrink-0 rounded-full bg-fill-1 px-2 py-0.5 text-[11px] tabular-nums text-label-2">1:28</span>
                                </div>
                            </div>
                            <p className="border-t border-hairline pt-2.5 text-[11px] text-label-3">
                                {__('Answers come from your company courses only.')}
                            </p>
                        </div>
                    </div>
                )}

                {tab === 'live' && (
                    <div className="motion-fade grid gap-5 lg:grid-cols-[minmax(0,1.15fr)_minmax(0,0.85fr)]" data-testid="showcase-panel-live">
                        <div className="grid content-between gap-4 rounded-xl border border-hairline bg-ground p-4">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <Badge variant="success">
                                    <Radio className="size-3" aria-hidden />{__('Live session')}
                                </Badge>
                                <div className="flex flex-wrap gap-1.5">
                                    <Badge variant="outline">{__('Sales demo')}</Badge>
                                    <Badge variant="outline">{__('Onboarding')}</Badge>
                                    <Badge variant="outline">{__('Webinar')}</Badge>
                                </div>
                            </div>
                            <div className="grid gap-2 rounded-xl border border-stroke bg-surface p-4">
                                <p className="text-xs font-medium text-primary">{__('Shared live stage — SaaS app or PDF deck')}</p>
                                <p className="text-sm font-semibold text-label-1">
                                    {__('The AI agent drives the live screen or slides while speaking to every connected participant.')}
                                </p>
                                <p className="text-xs text-label-2">
                                    {__('1 shared GPT-Live session fanned out to N attendees with real-time synchronized slide control.')}
                                </p>
                            </div>
                            <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-label-2">
                                <span className="inline-flex items-center gap-1.5">
                                    <Users className="size-3.5 text-primary" aria-hidden />
                                    {__('24 participants listening')}
                                </span>
                                <span className="inline-flex items-center gap-1.5 rounded-full bg-primary/10 px-2.5 py-0.5 font-medium text-primary">
                                    <Hand className="size-3" aria-hidden />{__('Priority raise hand active')}
                                </span>
                            </div>
                        </div>

                        <div className="grid content-start gap-3 rounded-xl border border-stroke bg-surface p-4">
                            <p className="text-xs font-semibold text-label-1">{__('One engine, three live modes')}</p>
                            <ul className="grid gap-2.5 text-xs">
                                <li className="grid gap-0.5 rounded-lg bg-fill-1 p-3">
                                    <span className="font-semibold text-label-1">{__('Sales Demo Agent')}</span>
                                    <span className="text-label-2">{__('Embedded on your site 24/7: pilots your SaaS live, answers from your KB and scores every lead.')}</span>
                                </li>
                                <li className="grid gap-0.5 rounded-lg bg-fill-1 p-3">
                                    <span className="font-semibold text-label-1">{__('AI Onboarding Agent')}</span>
                                    <span className="text-label-2">{__('Guided hands-on walkthroughs inside your e-learning or embedded in your customer app.')}</span>
                                </li>
                                <li className="grid gap-0.5 rounded-lg bg-fill-1 p-3">
                                    <span className="font-semibold text-label-1">{__('Live Webinar Agent')}</span>
                                    <span className="text-label-2">{__('Scheduled multi-attendee sessions on PDF decks or web links with moderated Q&A and guardrails.')}</span>
                                </li>
                            </ul>
                        </div>
                    </div>
                )}
            </div>
        </div>
    );
}

const pillars = () => [
    {
        icon: Clapperboard,
        eyebrow: __('Create'),
        title: __('AI Studio on your real software'),
        text: __('Describe a procedure or a full training plan in the chat. The desktop agent performs and records the steps on your own PC or web tools, then syncs voice-over, subtitles, written guides and quizzes.'),
        bullets: [
            __('Works on any desktop or web business software'),
            __('Mix agent tutorials, uploaded videos, PDFs, audio & AI quizzes'),
            __('Build full multi-module courses directly from chat'),
        ],
    },
    {
        icon: GraduationCap,
        eyebrow: __('Train & certify'),
        title: __('Complete e-learning & AI assistant'),
        text: __('Give every employee or external learner a calm, focused learning space: catalogue, ordered paths, mandatory assignments, timestamped notes, Q&A forum, RAG AI assistant and verifiable PDF certificates.'),
        bullets: [
            __('Docked AI assistant citing the exact video timestamp'),
            __('Mandatory courses, due dates, reminders & tracking'),
            __('Verifiable PDF certificates & SCORM export'),
        ],
    },
    {
        icon: Radio,
        eyebrow: __('Engage live'),
        title: __('Live AI Agents 24/7'),
        text: __('Reuse your knowledge base and product workflows in real-time voice & screen sessions. One unified live agent covers product demos, guided onboarding and scheduled multi-participant webinars.'),
        bullets: [
            __('Sales demos with automatic lead summary & scoring'),
            __('Guided onboarding directly inside the e-learning catalogue'),
            __('Shared 1-to-N live webinars with priority raise hand'),
        ],
    },
];

const steps = () => [
    {
        number: '01',
        icon: MessageSquareText,
        title: __('Ask in the chat'),
        text: __('Request a targeted tutorial, a complete course programme or a live agent scenario grounded in your company knowledge base.'),
    },
    {
        number: '02',
        icon: Clapperboard,
        title: __('The agent films & structures'),
        text: __('The agent captures your software cleanly, adds voice-over, chapters, written guide and quizzes — or prepares your interactive live room.'),
    },
    {
        number: '03',
        icon: Users,
        title: __('Publish internally, live or open'),
        text: __('Assign courses to teams, launch live demos and webinars, or publish courses on the open e-learning storefront with verifiable certificates.'),
    },
];

const useCases = () => [
    {
        icon: Building2,
        title: __('Internal team training'),
        text: __('Turn ERP, CRM and office procedures into living courses with mandatory paths, progress tracking and an instant AI assistant for daily questions.'),
    },
    {
        icon: MonitorSmartphone,
        title: __('SaaS & employee onboarding'),
        text: __('Combine self-paced video modules with live interactive AI onboarding agents that walk newcomers through real workflows step by step.'),
    },
    {
        icon: Store,
        title: __('Open academy & course sales'),
        text: __('Publish your best courses on the open storefront with free preview lessons, built-in card & mobile money checkout, and verifiable certificates.'),
    },
];

const trustItems = () => [
    { icon: ShieldCheck, title: __('Strict company isolation'), text: __('Your videos, documents and knowledge base stay private to your workspace.') },
    { icon: Layers, title: __('Your brand colours'), text: __('Apply your company logo, colour accent and custom certificate template.') },
    { icon: Award, title: __('Verifiable certificates'), text: __('Every issued certificate can be checked publicly with its unique code.') },
    { icon: Users, title: __('Seat-based pricing'), text: __('Creator seats for who builds, affordable learner seats for everyone else.') },
];

/** The unified product Landing Page (`/`), accessible to visitors and signed-in users alike. */
export function Welcome() {
    const basket = useBasket();
    const { data: marketRes } = useResource(() => api('GET', '/api/market').catch(() => null), 'landing-market');
    const featuredCourses = (marketRes?.data?.courses ?? []).slice(0, 3);

    const primaryCta = boot.signed_in
        ? (boot.buyer_only
            ? { href: '/formations/mes-achats', label: __('My purchases'), spa: true }
            : { href: '/app', label: __('Go to my space'), spa: false })
        : (boot.signup
            ? { href: '/signup', label: __('Register your company'), spa: false }
            : { href: '/login', label: __('Sign in'), spa: false });

    return (
        <PublicFrame basketCount={basket?.courses.length ?? 0} showBasket={false} fullBleed signOutRedirect="/">
            {/* 1. Hero + Interactive Product Preview */}
            <section className="mx-auto max-w-6xl px-4 pb-16 pt-12 sm:px-6 sm:pb-24 sm:pt-16" data-testid="welcome">
                <div className="grid gap-10">
                    <div className="grid max-w-3xl gap-5">
                        <span className="inline-flex w-fit items-center gap-1.5 rounded-full border border-primary/20 bg-primary/8 px-3 py-1 text-xs font-medium text-primary">
                            <Sparkles className="size-3.5" aria-hidden />
                            {__('AI Studio · E-learning · Live Agents')}
                        </span>
                        <h1 className="text-balance text-4xl font-semibold leading-[1.08] tracking-tight sm:text-5xl lg:text-[3.25rem]">
                            {__('Your software filmed, your teams trained, your demos hosted live.')}
                        </h1>
                        <p className="max-w-2xl text-base leading-7 text-label-2 sm:text-lg">
                            {__('One unified platform to film tutorials and build complete courses on your real software, train and certify your teams with an AI assistant, and run live voice demos, onboarding and webinars 24/7.')}
                        </p>
                        <div className="flex flex-wrap items-center gap-3 pt-1">
                            {primaryCta.spa ? (
                                <Button asChild className="h-11 px-6">
                                    <Link to={primaryCta.href}>
                                        {primaryCta.label}<ArrowRight className="size-4" aria-hidden />
                                    </Link>
                                </Button>
                            ) : (
                                <Button asChild className="h-11 px-6">
                                    <a href={primaryCta.href}>
                                        {primaryCta.label}<ArrowRight className="size-4" aria-hidden />
                                    </a>
                                </Button>
                            )}
                            <Button asChild variant="outline" className="h-11 px-6">
                                <Link to="/formations">
                                    <BookOpen className="size-4" aria-hidden />{__('Explore open courses')}
                                </Link>
                            </Button>
                        </div>
                        <ul className="flex flex-wrap items-center gap-x-6 gap-y-2 pt-2 text-xs text-label-3">
                            <li className="inline-flex items-center gap-1.5">
                                <Check className="size-3.5 text-primary" aria-hidden />{__('Desktop & web software')}
                            </li>
                            <li className="inline-flex items-center gap-1.5">
                                <Check className="size-3.5 text-primary" aria-hidden />{__('Strict company isolation')}
                            </li>
                            <li className="inline-flex items-center gap-1.5">
                                <Check className="size-3.5 text-primary" aria-hidden />{__('Verifiable certificates & SCORM')}
                            </li>
                        </ul>
                    </div>

                    <ProductShowcase />
                </div>
            </section>

            {/* 2. Three unified pillars */}
            <section className="border-y border-hairline bg-surface/70">
                <div className="mx-auto grid max-w-6xl gap-8 px-4 py-16 sm:px-6 sm:py-20">
                    <div className="grid max-w-2xl gap-2">
                        <p className="text-xs font-semibold uppercase tracking-wider text-primary">{__('One unified platform')}</p>
                        <h2 className="text-2xl font-semibold tracking-tight sm:text-3xl">
                            {__('Everything to create, train and demonstrate — without stitching tools together.')}
                        </h2>
                    </div>

                    <div className="grid gap-5 lg:grid-cols-3">
                        {pillars().map(({ icon: Icon, eyebrow, title, text, bullets }) => (
                            <article key={title} className="flex flex-col gap-4 rounded-2xl border border-stroke bg-surface p-6">
                                <div className="flex items-center justify-between gap-2">
                                    <span className="grid size-10 place-items-center rounded-xl bg-primary/10 text-primary">
                                        <Icon className="size-5" aria-hidden />
                                    </span>
                                    <span className="text-xs font-medium text-label-3">{eyebrow}</span>
                                </div>
                                <div className="grid gap-2">
                                    <h3 className="font-sans text-lg font-semibold tracking-tight">{title}</h3>
                                    <p className="text-sm leading-6 text-label-2">{text}</p>
                                </div>
                                <ul className="mt-auto grid gap-2 border-t border-hairline pt-4 text-xs text-label-2">
                                    {bullets.map((line) => (
                                        <li key={line} className="flex items-start gap-2">
                                            <Check className="mt-0.5 size-3.5 shrink-0 text-primary" aria-hidden />
                                            <span>{line}</span>
                                        </li>
                                    ))}
                                </ul>
                            </article>
                        ))}
                    </div>
                </div>
            </section>

            {/* 3. How it works */}
            <section className="mx-auto grid max-w-6xl gap-8 px-4 py-16 sm:px-6 sm:py-20">
                <div className="grid max-w-2xl gap-2">
                    <p className="text-xs font-semibold uppercase tracking-wider text-primary">{__('How it works')}</p>
                    <h2 className="text-2xl font-semibold tracking-tight sm:text-3xl">
                        {__('From a sentence in the chat to trained teams in minutes.')}
                    </h2>
                </div>
                <ol className="grid gap-5 md:grid-cols-3">
                    {steps().map(({ number, icon: Icon, title, text }) => (
                        <li key={number} className="grid content-start gap-3 rounded-2xl border border-stroke bg-surface p-6">
                            <div className="flex items-center justify-between gap-2">
                                <span className="font-mono text-xs font-semibold text-primary">{number}</span>
                                <Icon className="size-4 text-label-3" aria-hidden />
                            </div>
                            <h3 className="font-sans text-base font-semibold">{title}</h3>
                            <p className="text-sm leading-6 text-label-2">{text}</p>
                        </li>
                    ))}
                </ol>
            </section>

            {/* 4. Dynamic preview of Open E-learning storefront */}
            {featuredCourses.length > 0 && (
                <section className="border-t border-hairline bg-surface/70" data-testid="landing-featured-courses">
                    <div className="mx-auto grid max-w-6xl gap-6 px-4 py-16 sm:px-6 sm:py-20">
                        <div className="flex flex-wrap items-end justify-between gap-4">
                            <div className="grid max-w-2xl gap-1.5">
                                <p className="text-xs font-semibold uppercase tracking-wider text-primary">{__('Open e-learning')}</p>
                                <h2 className="text-2xl font-semibold tracking-tight sm:text-3xl">
                                    {__('Discover courses published on the open storefront')}
                                </h2>
                                <p className="text-sm text-label-2">
                                    {__('Try free preview lessons right now and earn a verifiable certificate on completion.')}
                                </p>
                            </div>
                            <Link to="/formations" className={badgeLink}>
                                {__('See all courses')}<ArrowRight className="size-3.5" aria-hidden />
                            </Link>
                        </div>

                        <div className="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">
                            {featuredCourses.map((course) => (
                                <MarketCourseCard key={course.id} course={course} />
                            ))}
                        </div>
                    </div>
                </section>
            )}

            {/* 5. Use cases & enterprise trust */}
            <section className="border-t border-hairline">
                <div className="mx-auto grid max-w-6xl gap-10 px-4 py-16 sm:px-6 sm:py-20">
                    <div className="grid max-w-2xl gap-2">
                        <p className="text-xs font-semibold uppercase tracking-wider text-primary">{__('Built for teams')}</p>
                        <h2 className="text-2xl font-semibold tracking-tight sm:text-3xl">
                            {__('Adapt the platform to your training and growth workflows.')}
                        </h2>
                    </div>

                    <div className="grid gap-5 md:grid-cols-3">
                        {useCases().map(({ icon: Icon, title, text }) => (
                            <div key={title} className="grid content-start gap-2.5 rounded-2xl border border-stroke bg-surface p-6">
                                <Icon className="size-5 text-primary" aria-hidden />
                                <h3 className="font-sans text-base font-semibold">{title}</h3>
                                <p className="text-sm leading-6 text-label-2">{text}</p>
                            </div>
                        ))}
                    </div>

                    <ul className="grid gap-5 border-t border-hairline pt-8 sm:grid-cols-2 lg:grid-cols-4">
                        {trustItems().map(({ icon: Icon, title, text }) => (
                            <li key={title} className="flex gap-3">
                                <Icon className="mt-0.5 size-4 shrink-0 text-primary" aria-hidden />
                                <div className="grid gap-1">
                                    <h3 className="font-sans text-sm font-semibold">{title}</h3>
                                    <p className="text-xs leading-5 text-label-2">{text}</p>
                                </div>
                            </li>
                        ))}
                    </ul>
                </div>
            </section>

            {/* 6. Final CTA */}
            <section className="mx-auto max-w-6xl px-4 pb-16 sm:px-6 sm:pb-20">
                <div className="flex flex-col gap-6 rounded-2xl bg-primary p-8 text-primary-foreground sm:flex-row sm:items-center sm:justify-between sm:p-10">
                    <div className="grid max-w-xl gap-1.5">
                        <h2 className="text-2xl font-semibold tracking-tight">
                            {__('Ready to launch your first course or live agent?')}
                        </h2>
                        <p className="text-sm leading-6 opacity-85">
                            {__('Create your company workspace, invite your team and produce your first filmed tutorial directly from the chat.')}
                        </p>
                    </div>
                    <div className="flex shrink-0 flex-wrap gap-3">
                        {primaryCta.spa ? (
                            <Button asChild variant="outline" className="h-11 border-transparent bg-surface px-6 text-label-1 hover:bg-surface/90">
                                <Link to={primaryCta.href}>{primaryCta.label}</Link>
                            </Button>
                        ) : (
                            <Button asChild variant="outline" className="h-11 border-transparent bg-surface px-6 text-label-1 hover:bg-surface/90">
                                <a href={primaryCta.href}>{primaryCta.label}</a>
                            </Button>
                        )}
                        <Button asChild variant="ghost" className="h-11 border border-primary-foreground/25 px-5 text-primary-foreground hover:bg-primary-foreground/10 hover:text-primary-foreground">
                            <Link to="/formations">{__('Explore open courses')}</Link>
                        </Button>
                    </div>
                </div>
            </section>
        </PublicFrame>
    );
}
