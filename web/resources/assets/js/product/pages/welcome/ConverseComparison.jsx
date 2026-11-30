import { __ } from '../../../base/translate';

const rows = () => [
    {
        label: __('Films directly on your real software'),
        pdf: '—',
        video: __('Manual'),
        trainer: __('Manual'),
        af: true,
    },
    {
        label: __('Updates in minutes when your UI changes'),
        pdf: __('Rewritten'),
        video: __('Re-filmed'),
        trainer: '—',
        af: true,
    },
    {
        label: __('Builds video, PDF guide & validation quiz together'),
        pdf: __('Text only'),
        video: __('Video only'),
        trainer: __('Separate'),
        af: true,
    },
    {
        label: __('Answers learners live by voice 24/7'),
        pdf: '—',
        video: '—',
        trainer: __('Booked slots'),
        af: true,
    },
    {
        label: __('Publicly verifiable certificate on /verifier'),
        pdf: '—',
        video: '—',
        trainer: __('Manual'),
        af: true,
    },
];

/**
 * Section 3 — Signature gethyper.ai Architectural Comparison Matrix:
 * 1px hairline grid on warm off-white stone paper with stark #111111 inverted
 * Agent-Formation focal column and surgical #FA5D19 flame-orange check squares.
 */
export function ConverseComparison() {
    const items = rows();

    return (
        <section
            className="bg-[#F8F7F4] text-[#111111] dark:bg-[#0A0A0B] dark:text-[#F5F5F4]"
            data-testid="landing-comparison"
        >
            <div className="mx-auto max-w-6xl border-x border-[#E5E4DF] dark:border-white/[0.08]">
                <div className="overflow-x-auto no-scrollbar">
                    <table className="w-full min-w-[680px] border-collapse text-left">
                        <thead>
                            <tr className="border-b border-[#E5E4DF] dark:border-white/[0.08]">
                                <th className="w-[40%] px-6 py-5 font-mono text-[11px] font-medium uppercase tracking-[0.1em] text-[#66645E] dark:text-[#A1A1AA]">
                                    {__('Why teams switch')}
                                </th>
                                <th className="w-[15%] border-l border-[#E5E4DF] px-4 py-5 text-center dark:border-white/[0.08]">
                                    <span className="block font-mono text-[10px] uppercase tracking-[0.1em] text-[#66645E] dark:text-[#A1A1AA]">{__('Static')}</span>
                                    <span className="mt-1 block text-sm font-semibold text-[#111111] dark:text-white">{__('PDF / Wiki')}</span>
                                </th>
                                <th className="w-[15%] border-l border-[#E5E4DF] px-4 py-5 text-center dark:border-white/[0.08]">
                                    <span className="block font-mono text-[10px] uppercase tracking-[0.1em] text-[#66645E] dark:text-[#A1A1AA]">{__('Recorded')}</span>
                                    <span className="mt-1 block text-sm font-semibold text-[#111111] dark:text-white">{__('Classic video')}</span>
                                </th>
                                <th className="w-[15%] border-l border-[#E5E4DF] px-4 py-5 text-center dark:border-white/[0.08]">
                                    <span className="block font-mono text-[10px] uppercase tracking-[0.1em] text-[#66645E] dark:text-[#A1A1AA]">{__('Human')}</span>
                                    <span className="mt-1 block text-sm font-semibold text-[#111111] dark:text-white">{__('Live trainer')}</span>
                                </th>
                                <th className="w-[15%] border-l border-[#111111] bg-[#111111] px-4 py-5 text-center text-white dark:border-white/15 dark:bg-[#161618]">
                                    <span className="block font-mono text-[10px] uppercase tracking-[0.1em] text-[#FA5D19]">{__('Unified AI')}</span>
                                    <span className="mt-1 block text-sm font-semibold text-white">DemoBox</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {items.map((row) => (
                                <tr key={row.label} className="border-b border-[#E5E4DF] last:border-b-0 dark:border-white/[0.08]">
                                    <td className="px-6 py-4 text-sm font-medium text-[#111111] dark:text-[#F5F5F4]">
                                        {row.label}
                                    </td>
                                    <td className="border-l border-[#E5E4DF] px-4 py-4 text-center font-mono text-xs text-[#66645E] dark:border-white/[0.08] dark:text-[#A1A1AA]">
                                        {row.pdf === '—' ? (
                                            <span>—</span>
                                        ) : (
                                            <span className="inline-block rounded border border-[#E5E4DF] bg-white px-2 py-0.5 text-[11px] dark:border-white/10 dark:bg-white/[0.04]">
                                                {row.pdf}
                                            </span>
                                        )}
                                    </td>
                                    <td className="border-l border-[#E5E4DF] px-4 py-4 text-center font-mono text-xs text-[#66645E] dark:border-white/[0.08] dark:text-[#A1A1AA]">
                                        {row.video === '—' ? (
                                            <span>—</span>
                                        ) : (
                                            <span className="inline-block rounded border border-[#E5E4DF] bg-white px-2 py-0.5 text-[11px] dark:border-white/10 dark:bg-white/[0.04]">
                                                {row.video}
                                            </span>
                                        )}
                                    </td>
                                    <td className="border-l border-[#E5E4DF] px-4 py-4 text-center font-mono text-xs text-[#66645E] dark:border-white/[0.08] dark:text-[#A1A1AA]">
                                        {row.trainer === '—' ? (
                                            <span>—</span>
                                        ) : (
                                            <span className="inline-block rounded border border-[#E5E4DF] bg-white px-2 py-0.5 text-[11px] dark:border-white/10 dark:bg-white/[0.04]">
                                                {row.trainer}
                                            </span>
                                        )}
                                    </td>
                                    <td className="border-l border-[#222222] bg-[#111111] px-4 py-4 text-center dark:border-white/15 dark:bg-[#161618]">
                                        <span className="inline-block size-2.5 bg-[#FA5D19]" aria-label={__('Included')} />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>

                <div className="flex items-center gap-2 border-t border-[#E5E4DF] px-6 py-3 font-mono text-[11px] uppercase tracking-[0.08em] text-[#66645E] dark:border-white/[0.08] dark:text-[#A1A1AA]">
                    <span className="size-1.5 bg-[#111111] dark:bg-[#FA5D19]" aria-hidden="true" />
                    <span>{__('Same accuracy in every session. Zero scheduling bottleneck.')}</span>
                </div>
            </div>
        </section>
    );
}
