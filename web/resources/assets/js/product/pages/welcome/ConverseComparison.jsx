import { __ } from '../../../base/translate';
import { BracketBadge, DottedFrameCard } from './ConversePrimitives';

// What a team does today to teach a software, column by column, and what DemoBox does instead.
// No figure we cannot prove: each cell says who does the work, not how many days it takes.
const rows = () => [
    {
        label: __('Who does the task on screen?'),
        pdf: __('An expert, screenshot by screenshot'),
        video: __('An expert, in front of a camera'),
        trainer: __('The trainer, at every session'),
        af: __('The agent'),
    },
    {
        label: __('After a software update'),
        pdf: __('Everything to rewrite'),
        video: __('Everything to film again'),
        trainer: __('Materials to redo'),
        af: __('Only the chapters it touched, filmed again'),
    },
    {
        label: __('Video, guide, simulation & roleplay'),
        pdf: __('The guide only'),
        video: __('The video only'),
        trainer: __('Prepared separately'),
        af: __('Video, guide, clickable simulation, quiz & oral roleplay together'),
    },
    {
        label: __('When your teams are stuck in the tool'),
        pdf: __('They search'),
        video: __('They watch it again'),
        trainer: __('At the next session'),
        af: __('The In-The-Flow Copilot & assistant guide them live'),
    },
    {
        label: __('Proof that they were trained'),
        pdf: '—',
        video: '—',
        trainer: __('An attendance sheet'),
        af: __('Verifiable certificate, delta recertification & 1-click audit dossier'),
    },
];

const cell = (v) => (v === '—'
    ? <span className="text-label-4">—</span>
    : <span className="text-xs leading-5 text-label-2">{v}</span>);

/**
 * What you do today, and what it costs: the alternatives a company already pays for (a written guide, a video
 * made in-house or by an agency, a trainer), set against DemoBox row by row. The trainer is not the enemy:
 * they keep the content, the agent takes the filming, the editing and the updates.
 */
export function ConverseComparison() {
    const items = rows();

    return (
        <section className="bg-surface text-label-1" data-testid="landing-comparison">
            <div className="mx-auto max-w-6xl px-4 py-16 sm:px-8 sm:py-20">
                <div className="mb-8 flex max-w-2xl flex-col gap-4">
                    <BracketBadge>{__('Today')}</BracketBadge>
                    <h2 className="font-editorial text-3xl font-medium leading-[1.08] tracking-[-0.02em] text-label-1 sm:text-5xl">
                        {__('What you do today,')}{' '}
                        <span className="text-[var(--ds-brand)]">{__('and what it costs.')}</span>
                    </h2>
                </div>
                <DottedFrameCard padding="sm" innerClassName="overflow-hidden">
                    <div className="flex items-center justify-end gap-1.5 border-b border-hairline bg-surface-2/40 px-4 py-2 font-mono text-[10px] uppercase tracking-[0.08em] text-label-3 lg:hidden">
                        <span aria-hidden="true">←</span>
                        <span>{__('Swipe to compare')}</span>
                        <span aria-hidden="true">→</span>
                    </div>
                    <div className="subtle-scroll overflow-x-auto">
                        <table className="w-full min-w-[740px] border-collapse text-left">
                            <thead>
                                <tr className="border-b border-hairline">
                                    <th className="sticky left-0 z-10 w-[26%] bg-surface px-4 py-4 shadow-[6px_0_12px_-8px_rgba(0,0,0,0.14)] sm:px-6 sm:py-5 lg:static lg:w-[24%] lg:shadow-none" />
                                    {[__('Written guide'), __('Video, in-house or by an agency'), __('Trainer')].map((h) => (
                                        <th key={h} className="w-[18%] border-l border-hairline px-3.5 py-4 text-xs font-semibold text-label-1 sm:px-4 sm:py-5 sm:text-sm lg:w-[19%]">{h}</th>
                                    ))}
                                    <th className="w-[20%] border-l border-primary/20 bg-primary/[0.05] px-3.5 py-4 text-xs font-semibold text-label-1 sm:px-4 sm:py-5 sm:text-sm lg:w-[19%]">DemoBox</th>
                                </tr>
                            </thead>
                            <tbody>
                                {items.map((row) => (
                                    <tr key={row.label} className="border-b border-hairline last:border-b-0">
                                        <td className="sticky left-0 z-10 bg-surface px-4 py-3.5 text-xs font-medium text-label-1 shadow-[6px_0_12px_-8px_rgba(0,0,0,0.14)] sm:px-6 sm:py-4 sm:text-sm lg:static lg:shadow-none">{row.label}</td>
                                        <td className="border-l border-hairline px-3.5 py-3.5 sm:px-4 sm:py-4">{cell(row.pdf)}</td>
                                        <td className="border-l border-hairline px-3.5 py-3.5 sm:px-4 sm:py-4">{cell(row.video)}</td>
                                        <td className="border-l border-hairline px-3.5 py-3.5 sm:px-4 sm:py-4">{cell(row.trainer)}</td>
                                        <td className="border-l border-primary/20 bg-primary/[0.04] px-3.5 py-3.5 sm:px-4 sm:py-4">
                                            <span className="inline-flex items-start gap-2 text-xs font-medium leading-5 text-label-1">
                                                <span className="mt-1.5 size-2 shrink-0 rounded-full bg-primary" aria-hidden="true" />
                                                {row.af}
                                            </span>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <div className="flex items-start gap-2 border-t border-hairline bg-surface-2/45 px-4 py-3 text-xs text-label-2 sm:items-center sm:px-6">
                        <span className="mt-1 size-1.5 shrink-0 rounded-full bg-primary sm:mt-0" aria-hidden="true" />
                        <span>{__('Your trainers keep the content: the agent takes the filming, the editing and the updates.')}</span>
                    </div>
                </DottedFrameCard>
            </div>
        </section>
    );
}
