import { Activity, Building2, DatabaseBackup, KeyRound, LockKeyhole, Server } from 'lucide-react';
import { __ } from '../../base/translate';
import { boot } from '../lib';
import { PublicFrame, policyLinks } from '../ui/public-frame';
import { landingCta, landingFrame } from './welcome';
import { BracketAction, BracketBadge, BracketIcon, CtaButton } from './welcome/ConversePrimitives';
import { ConverseSecurity } from './welcome/ConverseSecurity';
import { LandingFooter } from './welcome/LandingFooter';
import { Reveal, card, h2, mono, wrap } from './modules/FilmPage';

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
        proof: 'AES-256 · 30 j',
    },
    {
        icon: Activity,
        title: __('A server watched over'),
        text: __('A server in Germany, closed by a firewall, reached by key only and updated every night. The platform checks its database, its storage, its videos and the last backup, and every serious error alerts the team.'),
        proof: __('Hosted in Germany'),
    },
];

/** « Security »: the guarantees around the agent, then what protects the data, the documents, and who to ask. */
export function SecuritePage() {
    const cta = landingCta();
    const documents = policyLinks();
    return (
        <PublicFrame fullBleed showBasket={false} signOutRedirect="/" footer={<LandingFooter />} {...landingFrame(cta)}>
            <section className={`${wrap} pb-0 sm:pb-0`}>
                <Reveal className="flex max-w-3xl flex-col gap-6">
                    <BracketBadge>{__('Trust')}</BracketBadge>
                    <h1 className="text-balance font-editorial text-4xl font-medium leading-[1.05] tracking-[-0.02em] text-label-1 sm:text-6xl">
                        {__('Security, proven')}{' '}
                        <span className="italic text-[#FA5D19]">{__('in the code.')}</span>
                    </h1>
                    <p className="max-w-xl text-base leading-7 text-label-2">
                        {__('An agent that drives your software has to be held. Here is what holds it, and what protects the courses, the videos and the people of your company: only what the platform really does.')}
                    </p>
                </Reveal>
            </section>

            <ConverseSecurity />

            <section className={wrap}>
                <Reveal className="mb-10 flex flex-col gap-5">
                    <BracketBadge>{__('Your data')}</BracketBadge>
                    <h2 className={h2}>
                        {__('What protects')}{' '}
                        <span className="text-[#FA5D19]">{__('your company.')}</span>
                    </h2>
                </Reveal>
                <div className="grid grid-cols-1 gap-5 md:grid-cols-2 lg:grid-cols-3">
                    {protections().map(({ icon: Icon, title, text, proof }, i) => (
                        <Reveal key={title} delay={(i % 3) * 100} className={`${card} flex flex-col justify-between gap-6 p-6`}>
                            <div className="flex flex-col items-start gap-5">
                                <BracketIcon><Icon className="size-5" aria-hidden /></BracketIcon>
                                <div className="grid gap-2">
                                    <h3 className="text-lg font-semibold tracking-tight text-label-1">{title}</h3>
                                    <p className="text-sm leading-6 text-label-2">{text}</p>
                                </div>
                            </div>
                            <span className={`${mono} text-[#FA5D19]`}>{proof}</span>
                        </Reveal>
                    ))}
                </div>
            </section>

            <section className={`${wrap} pt-0 sm:pt-0`}>
                <Reveal className={`${card} flex flex-col items-start gap-6 p-8 sm:flex-row sm:items-center sm:justify-between sm:p-10`}>
                    <div className="grid gap-3">
                        <h2 className="text-balance font-editorial text-2xl font-medium leading-tight text-label-1 sm:text-3xl">
                            {__('A question from your IT department?')}{' '}
                            <span className="text-[#FA5D19]">{__('We answer it.')}</span>
                        </h2>
                        {(documents.length > 0 || boot.contact?.status) && (
                            <div className="flex flex-wrap gap-x-5 gap-y-2">
                                {documents.map(([key, href, label]) => <BracketAction key={key} href={href}>{label}</BracketAction>)}
                                {boot.contact?.status && <BracketAction href={boot.contact.status}>{__('Service status')}</BracketAction>}
                            </div>
                        )}
                    </div>
                    <div className="flex flex-wrap items-center gap-3">
                        <BracketAction href="/contact">{__('Write to us')}</BracketAction>
                        <CtaButton cta={cta} />
                    </div>
                </Reveal>
            </section>
        </PublicFrame>
    );
}
