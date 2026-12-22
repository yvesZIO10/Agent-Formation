import { IconBan as Ban, IconServer as HardDrive, IconLock as Lock, IconClick as MousePointerClick } from '@tabler/icons-react';
import { __ } from '../../../base/translate';
import { BracketBadge, BracketIcon } from './ConversePrimitives';

const guarantees = () => [
    {
        icon: HardDrive,
        title: __('The recordings stay on the PC — PII blurred'),
        text: __('Local raw recordings never leave the workstation, and Enterprise Cloud captures automatically blur personal data (PII) before publication.'),
        proof: [__('Local raw'), __('Local & PII-safe')],
    },
    {
        icon: MousePointerClick,
        title: __('Nothing irreversible without your click'),
        text: __('Publishing, assigning or sending to your teams asks for your click on a confirmation card. Even external MCP assistants can only prepare drafts.'),
        proof: [__('Publishing'), __('Click required')],
    },
    {
        icon: Ban,
        title: __('Forbidden actions & chained HMAC log'),
        text: __('You list what the agent must never do, software by software. Every sensitive action is written in a chained HMAC audit log where any tampering shows.'),
        proof: [__('Audit ledger'), __('HMAC signed')],
    },
    {
        icon: Lock,
        title: __('Each company apart, SSO & SCIM ready'),
        text: __('Videos are streamed encrypted by signed links. SSO SAML/OIDC and SCIM 2.0 keep every workspace strictly isolated and revocable in one click.'),
        proof: [__('Isolation'), __('SSO · SCIM 2.0')],
    },
];

/** Section 8 — Security: what keeps an agent that drives your software under control, in four guarantees. */
export function ConverseSecurity() {
    return (
        <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]" id="securite" data-testid="landing-security">
            <div className="mx-auto max-w-6xl px-4 py-16 sm:px-8 sm:py-24">
                <div className="mb-14 grid gap-8 lg:grid-cols-12 lg:items-end">
                    <div className="flex flex-col gap-5 lg:col-span-7">
                        <BracketBadge>{__('Security')}</BracketBadge>
                        <h2 className="font-editorial text-3xl font-medium leading-[1.08] tracking-[-0.02em] text-[var(--ds-text-primary)] sm:text-5xl">
                            {__('An agent that drives your software,')}{' '}
                            <span className="text-[var(--ds-brand)]">{__('under control.')}</span>
                        </h2>
                    </div>
                    <div className="lg:col-span-5 lg:text-right">
                        <p className="text-sm leading-7 text-[var(--ds-text-secondary)] sm:text-base dark:text-[var(--ds-text-secondary)]">
                            {__('It works where you tell it to, stops when a screen is not the expected one, and leaves the decisions to you.')}
                        </p>
                    </div>
                </div>

                <div className="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-4">
                    {guarantees().map(({ icon: Icon, title, text, proof }) => (
                        <article key={title} className="flex flex-col justify-between gap-6 rounded-2xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-6 dark:border-white/[0.1] dark:bg-[var(--ds-surface-1)]">
                            <div className="flex flex-col items-start gap-5">
                                <BracketIcon><Icon className="size-5" aria-hidden /></BracketIcon>
                                <div className="space-y-2.5">
                                    <h3 className="text-lg font-semibold tracking-tight text-[var(--ds-text-primary)] dark:text-[var(--ds-text-primary)]">{title}</h3>
                                    <p className="text-sm leading-6 text-[var(--ds-text-secondary)] dark:text-[var(--ds-text-secondary)]">{text}</p>
                                </div>
                            </div>
                            <div className="flex flex-wrap items-center justify-between gap-x-2 gap-y-1 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-surface-0)] px-3 py-2 font-mono text-[11px] dark:border-white/[0.08] dark:bg-black/20">
                                <span className="text-[var(--ds-text-primary)] dark:text-white">{proof[0]}</span>
                                <span className="shrink-0 text-[var(--ds-brand)]">{proof[1]}</span>
                            </div>
                        </article>
                    ))}
                </div>
            </div>
        </section>
    );
}
