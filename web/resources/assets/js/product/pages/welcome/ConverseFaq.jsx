import { useState } from 'react';
import { IconPlus as Plus } from '@tabler/icons-react';
import { __ } from '../../../base/translate';
import { cn } from '../../lib';
import { BracketBadge } from './ConversePrimitives';

const questions = () => [
    {
        q: __('How long until our first tutorial?'),
        a: __('You describe the task in one sentence, you read and validate the scenario the agent proposes, then it rehearses and films in one take. In the pilot programme, we do the first one with you.'),
    },
    {
        q: __('What if the agent cannot work in our software?'),
        a: __('That is what the live demo and the pilot are for: you see the agent at work before paying anything, and we check together on your own software.'),
    },
    {
        q: __('Which software does the agent work in?'),
        a: __('Any software installed on a Windows PC, and any web application: an ERP, a payroll, a point of sale, an in-house tool. It opens the software, looks at the screen and acts as a colleague would.'),
    },
    {
        q: __('Does our data leave the company?'),
        a: __('The raw recordings stay on the PC. Only the images the agent needs to drive the software go to the AI model, and only the video you validated is hosted, streamed encrypted to your company alone.'),
    },
    {
        q: __('Can the agent make a mistake in our software?'),
        a: __('It replays a scenario you validated, and stops as soon as a screen is not the expected one. You list the actions it must never do, and anything irreversible waits for your click. Film on data that is not sensitive.'),
    },
    {
        q: __('What happens when our software is updated?'),
        a: __('The agent replays your scenarios on the new version, finds the chapters whose screen changed and films only those again. Your teams keep the previous video until you validate the new one.'),
    },
    {
        q: __('Is there anything to install?'),
        a: __('For web apps, Cloud Capture lets you film directly from the browser with zero installation. For Windows desktop software, a small agent pairs in one click. Learners install nothing (and can optionally add the Chrome/Edge Copilot extension or the read-only Windows Alt+Space Copilot).'),
    },
    {
        q: __('Can we connect DemoBox to our company AI assistants?'),
        a: __('Yes: on Pro and Enterprise plans, the built-in MCP Server (OAuth 2.1 + PKCE) lets external assistants search your verified courses and procedures and prepare drafts without ever publishing automatically.'),
    },
    {
        q: __('How do we pay?'),
        a: __('By the seat (Standard, Pro or Enterprise), in CFA francs with Paystack or by purchase order. Every Creator seat includes monthly unified credits, rechargeable anytime.'),
    },
    {
        q: __('Who helps us get started?'),
        a: __('The founding team, directly: the pilot companies film their first tutorial with us and keep a direct line to the founder.'),
    },
];

/** The questions people ask before they start: one answer open at a time. A product page passes its own `items`. */
export function ConverseFaq({ items = null }) {
    const list = items ?? questions();
    const [open, setOpen] = useState(0);

    return (
        <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]" id="questions" data-testid="landing-faq">
            <div className="mx-auto grid max-w-6xl gap-10 px-4 py-16 sm:px-8 sm:py-24 lg:grid-cols-12 lg:gap-12">
                <div className="flex flex-col gap-5 lg:col-span-5">
                    <BracketBadge>{__('Questions')}</BracketBadge>
                    <h2 className="font-editorial text-3xl font-medium leading-[1.08] tracking-[-0.02em] text-[var(--ds-text-primary)] sm:text-5xl">
                        {__('What people ask us')}{' '}
                        <span className="text-[var(--ds-brand)]">{__('before they start.')}</span>
                    </h2>
                </div>

                <div className="overflow-hidden rounded-2xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] lg:col-span-7 dark:border-white/[0.1] dark:bg-[var(--ds-surface-1)]">
                    {list.map(({ q, a }, i) => {
                        const on = open === i;
                        return (
                            <div key={q} className="border-b border-[var(--ds-border-divider)] last:border-b-0 dark:border-white/[0.08]">
                                <h3>
                                    <button
                                        type="button"
                                        id={`faq-q-${i}`}
                                        aria-expanded={on}
                                        aria-controls={`faq-a-${i}`}
                                        onClick={() => setOpen(on ? -1 : i)}
                                        className="flex w-full items-center justify-between gap-4 whitespace-normal px-5 py-4 text-left text-base font-semibold tracking-tight transition-colors duration-150 hover:bg-[var(--ds-surface-0)] sm:px-6 dark:hover:bg-white/[0.03]"
                                    >
                                        <span>{q}</span>
                                        <Plus className={cn('size-4 shrink-0 transition-transform duration-300', on ? 'rotate-45 text-[var(--ds-brand)]' : 'text-[var(--ds-text-secondary)] dark:text-[var(--ds-text-secondary)]')} aria-hidden />
                                    </button>
                                </h3>
                                <div
                                    id={`faq-a-${i}`}
                                    role="region"
                                    aria-labelledby={`faq-q-${i}`}
                                    className={cn('grid transition-[grid-template-rows] duration-300 ease-out', on ? 'grid-rows-[1fr]' : 'grid-rows-[0fr]')}
                                >
                                    <div className={cn('overflow-hidden', !on && 'invisible')}>
                                        <p className="px-5 pb-5 text-sm leading-7 text-[var(--ds-text-secondary)] sm:px-6 dark:text-[var(--ds-text-secondary)]">{a}</p>
                                    </div>
                                </div>
                            </div>
                        );
                    })}
                </div>
            </div>
        </section>
    );
}
