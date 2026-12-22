import { IconMovie as Clapperboard, IconLock as Lock, IconMessageCircle as MessageCircle, IconUsers as Users } from '@tabler/icons-react';
import { __ } from '../../../base/translate';
import { BracketAction, BracketBadge, BracketIcon, CtaButton } from './ConversePrimitives';

// What the pilot companies get: only what the founding team can keep (decided on 04/12/2026).
// The number of places comes from the founder; until then the page says « limited ». Applying goes by /contact.
const promises = () => [
    { icon: Clapperboard, title: __('Your first tutorial, filmed with you'), text: __('We sit with your team and film the first tutorial on your own software.') },
    { icon: Lock, title: __('The pilot price, locked for 12 months'), text: __('The prices you see today stay yours for a year, whatever comes next.') },
    { icon: Users, title: __('Limited places'), text: __('A few companies at a time, so that each one is properly looked after.') },
    { icon: MessageCircle, title: __('A direct line to the founder'), text: __('Your questions and your feedback go straight to the person who builds the product.') },
];

/**
 * The pilot programme: DemoBox has no customers to show yet, so the page says so and turns it into the offer.
 * When the first companies agree, their logos and one quote with figures come here.
 */
export function ConversePilot({ cta }) {
    return (
        <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]" id="pilote" data-testid="landing-pilot">
            <div className="mx-auto max-w-6xl px-4 py-16 sm:px-8 sm:py-24">
                <div className="mb-12 grid gap-8 lg:grid-cols-12 lg:items-end">
                    <div className="flex flex-col gap-5 lg:col-span-7">
                        <BracketBadge>{__('Pilot programme')}</BracketBadge>
                        <h2 className="font-editorial text-3xl font-medium leading-[1.08] tracking-[-0.02em] text-[var(--ds-text-primary)] sm:text-5xl">
                            {__('Pilot programme:')}{' '}
                            <span className="text-[var(--ds-brand)]">{__('we film your first tutorial with you.')}</span>
                        </h2>
                    </div>
                    <div className="flex flex-col gap-5 lg:col-span-5 lg:items-end lg:text-right">
                        <p className="text-sm leading-7 text-[var(--ds-text-secondary)] sm:text-base">
                            {__('DemoBox is starting out: your feedback decides what comes next.')}
                        </p>
                        <div className="flex flex-wrap items-center gap-3 lg:justify-end">
                            <BracketAction href="/contact?sujet=pilote">{__('Apply for the pilot')}</BracketAction>
                            {cta && <CtaButton cta={cta} />}
                        </div>
                    </div>
                </div>

                <div className="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-4">
                    {promises().map(({ icon: Icon, title, text }) => (
                        <article key={title} className="flex flex-col gap-5 rounded-2xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-6 dark:border-white/[0.1]">
                            <BracketIcon><Icon className="size-5" aria-hidden /></BracketIcon>
                            <div className="space-y-2.5">
                                <h3 className="text-lg font-semibold tracking-tight text-[var(--ds-text-primary)]">{title}</h3>
                                <p className="text-sm leading-6 text-[var(--ds-text-secondary)]">{text}</p>
                            </div>
                        </article>
                    ))}
                </div>
            </div>
        </section>
    );
}
