import { Ban, HardDrive, Lock, MousePointerClick } from 'lucide-react';
import { __ } from '../../../base/translate';
import { BracketBadge, BracketIcon } from './ConversePrimitives';

const guarantees = () => [
    {
        icon: HardDrive,
        title: __('The recordings stay on the PC'),
        text: __('The raw recordings never leave the workstation. Only the video you validated goes up to the platform.'),
        proof: [__('Raw recording'), __('On the PC')],
    },
    {
        icon: MousePointerClick,
        title: __('Nothing irreversible without your click'),
        text: __('Publishing, assigning or sending to your teams asks for your click on a confirmation card. A written « yes » is not enough.'),
        proof: [__('Publish the course'), __('Click required')],
    },
    {
        icon: Ban,
        title: __('Forbidden actions, software by software'),
        text: __('You list what the agent must never do: validate a payment, delete, send. Every action it takes is written in a signed log.'),
        proof: [__('Validate a payment'), __('Forbidden')],
    },
    {
        icon: Lock,
        title: __('Each company apart'),
        text: __('The videos are streamed encrypted, by signed links. A company only ever sees its own courses and its own people.'),
        proof: [__('Encrypted streaming'), 'AES-128'],
    },
];

/** Section 8 — Security: what keeps an agent that drives your software under control, in four guarantees. */
export function ConverseSecurity() {
    return (
        <section className="bg-[#F8F7F4] text-[#111111] dark:bg-[#0A0A0B] dark:text-[#F5F5F4]" id="securite" data-testid="landing-security">
            <div className="mx-auto max-w-6xl border-x border-[#E5E4DF] px-4 py-16 sm:px-8 sm:py-24 dark:border-white/[0.08]">
                <div className="mb-14 grid gap-8 lg:grid-cols-12 lg:items-end">
                    <div className="flex flex-col gap-5 lg:col-span-7">
                        <BracketBadge>{__('Security')}</BracketBadge>
                        <h2 className="text-3xl font-semibold leading-[1.08] tracking-[-0.035em] text-[#111111] sm:text-5xl dark:text-[#F5F5F4]">
                            {__('An agent that drives your software,')}{' '}
                            <span className="text-[#FA5D19]">{__('under control.')}</span>
                        </h2>
                    </div>
                    <div className="lg:col-span-5 lg:text-right">
                        <p className="text-sm leading-7 text-[#66645E] sm:text-base dark:text-[#A1A1AA]">
                            {__('It works where you tell it to, stops when a screen is not the expected one, and leaves the decisions to you.')}
                        </p>
                    </div>
                </div>

                <div className="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-4">
                    {guarantees().map(({ icon: Icon, title, text, proof }) => (
                        <article key={title} className="flex flex-col justify-between gap-6 rounded-2xl border border-[#E5E4DF] bg-white p-6 dark:border-white/[0.1] dark:bg-[#121214]">
                            <div className="flex flex-col items-start gap-5">
                                <BracketIcon><Icon className="size-5" aria-hidden /></BracketIcon>
                                <div className="space-y-2.5">
                                    <h3 className="text-lg font-semibold tracking-tight text-[#111111] dark:text-[#F5F5F4]">{title}</h3>
                                    <p className="text-sm leading-6 text-[#66645E] dark:text-[#A1A1AA]">{text}</p>
                                </div>
                            </div>
                            <div className="flex items-center justify-between gap-3 rounded-lg border border-[#E5E4DF] bg-[#F8F7F4] px-3 py-2 font-mono text-[11px] dark:border-white/[0.08] dark:bg-[#0B0B0C]">
                                <span className="truncate text-[#111111] dark:text-white">{proof[0]}</span>
                                <span className="shrink-0 text-[#FA5D19]">{proof[1]}</span>
                            </div>
                        </article>
                    ))}
                </div>
            </div>
        </section>
    );
}
