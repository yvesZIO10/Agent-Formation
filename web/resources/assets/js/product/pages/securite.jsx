import { useEffect, useRef, useState } from 'react';
import { IconActivity as Activity, IconArrowUpRight as ArrowUpRight, IconBuilding as Building2, IconCheck as Check, IconCompass as Compass, IconDatabaseImport as DatabaseBackup, IconEyeOff as EyeOff, IconFileText as FileText, IconKey as KeyRound, IconLock as LockKeyhole, IconServer as Server, IconShieldCheck as ShieldCheck, IconUserCheck as UserCheck } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { boot, cn } from '../lib';
import { Badge } from '../ui/misc';
import { PublicFrame, policyLinks } from '../ui/public-frame';
import { landingCta, landingFrame } from './welcome';
import { BracketAction, BracketBadge, BracketIcon, CtaButton, DottedFrameCard, HatchDivider } from './welcome/ConversePrimitives';
import { ConverseSecurity } from './welcome/ConverseSecurity';
import { LandingFooter } from './welcome/LandingFooter';
import { Reveal, card, h2, mono, still, useSeen, wrap } from './modules/FilmPage';

/**
 * What protects the data, each said as the code does it (checked file by file for PR 4): the workspace filter and its
 * isolation test, R2 links of 5 minutes and AES-128 HLS, AES-256-GCM and XChaCha20 secrets, Paystack's page, bcrypt and
 * the rate limiters, HSTS and CSRF, the nightly AES-256 backup kept 30 days, the server setup, /health and the alerts.
 */
const protections = () => [
    {
        icon: Building2,
        title: __('Each company apart'),
        text: __('Every reading of the database is filtered on the company of the person. An automated test tries every address of the platform as the owner of another company: a single leak and it fails.'),
        proof: __('Isolation tested'),
    },
    {
        icon: LockKeyhole,
        title: __('Videos in a private storage'),
        text: __('The videos are kept in a storage closed to the public, read through links that expire after a few minutes. They are streamed encrypted, and the key is given only after your rights are checked.'),
        proof: 'HLS AES-128',
    },
    {
        icon: KeyRound,
        title: __('Secrets encrypted, no card kept'),
        text: __('The access keys and the payment authorisations are encrypted in the database. Cards are typed on the Paystack page: no card number ever reaches our servers.'),
        proof: 'AES-256-GCM',
    },
    {
        icon: Server,
        title: __('Accounts and connections'),
        text: __('Passwords stored hashed, attempts limited on sign-in and on password recovery, session cookies out of reach of scripts, every form protected against forged requests, and HTTPS imposed.'),
        proof: 'HTTPS · HSTS',
    },
    {
        icon: DatabaseBackup,
        title: __('Encrypted backups, every night'),
        text: __('The database and the files are backed up every night, encrypted, in a storage apart. Each backup is erased after 30 days: the data of a deleted company leaves the platform at once, and the backups within 30 days. A restore checks the backup before replacing anything.'),
        proof: __('AES-256 · 30 d'),
    },
    {
        icon: Activity,
        title: __('Two isolated servers in Germany'),
        text: __('Two dedicated nodes in Germany: one for the web platform and encrypted database, and a second isolated worker node on a private network for video rendering and film synthesis. Monitored continuously.'),
        proof: __('2 nodes · Germany'),
    },
    {
        icon: EyeOff,
        title: __('Automatic PII blurring'),
        text: __('Sensitive personal data (names, e-mails, phone numbers, IBANs and amounts) are automatically detected and blurred on captures before publication, with zero manual editing.'),
        proof: __('Auto PII blur'),
    },
    {
        icon: UserCheck,
        title: __('SSO SAML 2.0 / OIDC & SCIM 2.0'),
        text: __('Connect your corporate identity provider for single sign-on, automatic user and team provisioning, and instant access revocation when an employee leaves.'),
        proof: 'SSO · SCIM 2.0',
    },
    {
        icon: Compass,
        title: __('MCP OAuth 2.1 & zero-capture Copilot'),
        text: __('External AI assistants connect via OAuth 2.1 + PKCE S256 with strict draft-only safeguards. The In-The-Flow Copilot matches URLs and context without taking screenshots by default, restricted to your domain allowlist.'),
        proof: 'OAuth 2.1 · PKCE',
    },
];

/** What the isolation test reaches, as another company would try it (WorkspaceIsolationTest). */
const attempts = () => [__('Courses'), __('Videos'), __('Interactive simulations'), __('Copilot'), __('Oral roleplays'), __('MCP Server'), __('Certificates')];

/** The isolation test, played as a console: each attempt of another company is refused, one line after the other. */
function IsolationConsole() {
    const ref = useRef(null);
    const seen = useSeen(ref);
    const lines = attempts();
    const [shown, setShown] = useState(0);
    useEffect(() => {
        if (!seen) return undefined;
        if (still()) { setShown(lines.length + 1); return undefined; }
        const timer = setInterval(() => setShown((n) => (n > lines.length ? n : n + 1)), 420);
        return () => clearInterval(timer);
    }, [seen, lines.length]);
    const done = shown > lines.length;

    return (
        <div ref={ref} className="relative mx-auto w-full min-w-0 max-w-lg">
            <DottedFrameCard padding="md" innerClassName="overflow-hidden">
                <div className="flex items-center justify-between gap-3 border-b border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]/60 px-4 py-3 sm:px-5 dark:border-white/[0.08]">
                    <span className="flex shrink-0 gap-1.5" aria-hidden>
                        <span className="size-2.5 rounded-full bg-[var(--ds-text-muted)]/30" />
                        <span className="size-2.5 rounded-full bg-[var(--ds-text-muted)]/30" />
                        <span className="size-2.5 rounded-full bg-[var(--ds-brand)]/70" />
                    </span>
                    <span className={cn(mono, 'truncate text-[var(--ds-text-muted)]')}>{__('Isolation test')}</span>
                </div>
                <div className="grid min-w-0 gap-2.5 px-3.5 py-4 font-mono text-[12px] sm:px-5 sm:py-5 sm:text-[12.5px]">
                    <p className="text-[var(--ds-text-muted)]">{__('As the owner of another company…')}</p>
                    {lines.map((l, i) => (
                        <div
                            key={l}
                            className="flex min-w-0 items-center justify-between gap-2 transition-all duration-300"
                            style={{ opacity: shown > i ? 1 : 0, transform: shown > i ? 'none' : 'translateY(4px)' }}
                        >
                            <span className="min-w-0 truncate text-[var(--ds-text-secondary)]"><span className="text-[var(--ds-text-muted)]">→ </span>{l}</span>
                            <span className="inline-flex shrink-0 items-center gap-1 text-[var(--ds-brand)]">{__('refused')}<Check className="size-3.5" aria-hidden /></span>
                        </div>
                    ))}
                </div>
                <div
                    className={cn('flex items-center gap-3 border-t border-[var(--ds-border-divider)] px-4 py-3.5 transition-colors duration-500 sm:px-5 sm:py-4 dark:border-white/[0.08]', done ? 'bg-[var(--ds-brand)]/[0.08]' : 'bg-[var(--ds-surface-2)]/40')}
                    aria-live="polite"
                >
                    <ShieldCheck className={cn('size-5 shrink-0 transition-colors duration-500', done ? 'text-[var(--ds-brand)]' : 'text-[var(--ds-text-muted)]')} aria-hidden />
                    <p className="text-sm text-[var(--ds-text-primary)]">
                        {done ? __('Every address tried: no leak.') : __('Trying every address…')}
                    </p>
                </div>
            </DottedFrameCard>
            <p className="relative mt-4 text-center text-xs leading-5 text-[var(--ds-text-muted)]">
                {__('Run at every change of the code. A new address cannot go in without being added to this test.')}
            </p>
        </div>
    );
}

/** « Security »: the isolation test, the guarantees around the agent, what protects the data, the documents. */
export function SecuritePage() {
    const cta = landingCta();
    const documents = policyLinks();
    const status = boot.contact?.status;
    return (
        <PublicFrame fullBleed showBasket={false} signOutRedirect="/" footer={<LandingFooter />} {...landingFrame(cta)}>
            <section className="overflow-clip bg-[var(--ds-surface-0)] text-[var(--ds-text-primary)]">
                <div className="mx-auto grid max-w-6xl items-center gap-10 px-4 py-12 sm:gap-12 sm:px-8 sm:py-20 lg:grid-cols-12">
                    <Reveal className="flex min-w-0 flex-col gap-5 sm:gap-6 lg:col-span-6">
                        <BracketBadge>{__('Trust')}</BracketBadge>
                        <h1 className="font-editorial text-3xl font-normal leading-[1.08] tracking-[-0.015em] sm:text-5xl sm:leading-[1.06] lg:text-[56px]">
                            {__('Security, proven')}{' '}
                            <span className="italic text-[var(--ds-brand)]">{__('in the code.')}</span>
                        </h1>
                        <p className="text-sm leading-7 text-[var(--ds-text-secondary)] sm:text-base">
                            {__('An agent that drives your software has to be held. Here is what holds it, and what protects the courses, the videos and the people of your company: only what the platform really does.')}
                        </p>
                        <div className="flex flex-wrap items-center gap-3">
                            <CtaButton cta={cta} />
                            <BracketAction href="/contact">{__('Write to us')}</BracketAction>
                        </div>
                    </Reveal>
                    <div className="min-w-0 lg:col-span-6">
                        <IsolationConsole />
                    </div>
                </div>
            </section>

            <HatchDivider />
            <ConverseSecurity />

            <HatchDivider />
            <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
                <div className={cn(wrap, 'flex flex-col gap-10')}>
                    <Reveal className="flex max-w-2xl flex-col gap-5">
                        <BracketBadge>{__('Your data')}</BracketBadge>
                        <h2 className={h2}>
                            {__('What protects')}{' '}
                            <span className="text-[var(--ds-brand)]">{__('your company.')}</span>
                        </h2>
                    </Reveal>
                    <div className="grid grid-cols-1 gap-5 md:grid-cols-2 lg:grid-cols-3">
                        {protections().map(({ icon: Icon, title, text, proof }, i) => (
                            <Reveal key={title} delay={(i % 3) * 100} className={cn(card, 'group flex flex-col gap-5 p-6 transition-all duration-200 hover:-translate-y-0.5 hover:border-[var(--ds-brand)]/40')}>
                                <div className="flex items-start justify-between gap-3">
                                    <BracketIcon><Icon className="size-5" aria-hidden /></BracketIcon>
                                    <Badge variant="outline">{proof}</Badge>
                                </div>
                                <div className="grid gap-2">
                                    <h3 className="text-lg font-semibold tracking-tight text-[var(--ds-text-primary)]">{title}</h3>
                                    <p className="text-sm leading-6 text-[var(--ds-text-secondary)]">{text}</p>
                                </div>
                            </Reveal>
                        ))}
                    </div>
                </div>
            </section>

            <HatchDivider />
            <section className="bg-[var(--ds-surface-2)]/45 text-[var(--ds-text-primary)]">
                <div className={cn(wrap, 'grid gap-10 lg:grid-cols-12 lg:items-center')}>
                    <Reveal className={cn('flex flex-col gap-5', documents.length > 0 || status ? 'lg:col-span-6' : 'lg:col-span-12')}>
                        <BracketBadge>{__('Your IT department')}</BracketBadge>
                        <h2 className={h2}>
                            {__('A question from your IT department?')}{' '}
                            <span className="text-[var(--ds-brand)]">{__('We answer it.')}</span>
                        </h2>
                        <div className="flex flex-wrap items-center gap-3">
                            <BracketAction href="/contact">{__('Write to us')}</BracketAction>
                            <CtaButton cta={cta} />
                        </div>
                    </Reveal>
                    {(documents.length > 0 || status) && (
                        <Reveal delay={120} className={cn(card, 'divide-y divide-[var(--ds-border-divider)] overflow-hidden lg:col-span-6 dark:divide-white/[0.08]')}>
                            {[...documents.map(([key, href, label]) => ({ key, href, label, icon: FileText })), ...(status ? [{ key: 'status', href: status, label: __('Service status'), icon: Activity }] : [])].map((d) => (
                                <a key={d.key} href={d.href} className="group flex items-center gap-4 px-6 py-4 transition-colors hover:bg-[var(--ds-surface-2)]/60">
                                    <d.icon className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                                    <span className="flex-1 text-sm font-medium text-[var(--ds-text-primary)]">{d.label}</span>
                                    <ArrowUpRight className="size-4 text-[var(--ds-text-muted)] transition-transform group-hover:-translate-y-0.5 group-hover:translate-x-0.5" aria-hidden />
                                </a>
                            ))}
                        </Reveal>
                    )}
                </div>
            </section>
        </PublicFrame>
    );
}
