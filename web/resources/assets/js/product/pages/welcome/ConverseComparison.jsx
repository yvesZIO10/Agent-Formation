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
            className="bg-surface text-label-1"
            data-testid="landing-comparison"
        >
            <div className="mx-auto max-w-6xl px-4 py-16 sm:px-8 sm:py-20">
                <div className="overflow-hidden rounded-2xl border border-hairline bg-surface shadow-[0_1px_3px_rgba(17,17,19,0.03)]">
                <div className="overflow-x-auto no-scrollbar">
                    <table className="w-full min-w-[680px] border-collapse text-left">
                        <thead>
                            <tr className="border-b border-hairline">
                                <th className="w-[40%] px-6 py-5 text-xs font-medium text-label-3">
                                    {__('Why teams switch')}
                                </th>
                                <th className="w-[15%] border-l border-hairline px-4 py-5 text-center">
                                    <span className="block text-[11px] text-label-3">{__('Static')}</span>
                                    <span className="mt-0.5 block text-sm font-semibold text-label-1">{__('PDF / Wiki')}</span>
                                </th>
                                <th className="w-[15%] border-l border-hairline px-4 py-5 text-center">
                                    <span className="block text-[11px] text-label-3">{__('Recorded')}</span>
                                    <span className="mt-0.5 block text-sm font-semibold text-label-1">{__('Classic video')}</span>
                                </th>
                                <th className="w-[15%] border-l border-hairline px-4 py-5 text-center">
                                    <span className="block text-[11px] text-label-3">{__('Human')}</span>
                                    <span className="mt-0.5 block text-sm font-semibold text-label-1">{__('Live trainer')}</span>
                                </th>
                                <th className="w-[15%] border-l border-primary/20 bg-primary/[0.05] px-4 py-5 text-center">
                                    <span className="block text-[11px] font-medium text-primary">{__('Unified AI')}</span>
                                    <span className="mt-0.5 block text-sm font-semibold text-label-1">DemoBox</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {items.map((row) => (
                                <tr key={row.label} className="border-b border-hairline last:border-b-0">
                                    <td className="px-6 py-4 text-sm font-medium text-label-1">
                                        {row.label}
                                    </td>
                                    <td className="border-l border-hairline px-4 py-4 text-center text-xs text-label-2">
                                        {row.pdf === '—' ? (
                                            <span className="text-label-4">—</span>
                                        ) : (
                                            <span className="inline-block rounded-md border border-hairline bg-surface-2/70 px-2 py-0.5 text-[11px]">
                                                {row.pdf}
                                            </span>
                                        )}
                                    </td>
                                    <td className="border-l border-hairline px-4 py-4 text-center text-xs text-label-2">
                                        {row.video === '—' ? (
                                            <span className="text-label-4">—</span>
                                        ) : (
                                            <span className="inline-block rounded-md border border-hairline bg-surface-2/70 px-2 py-0.5 text-[11px]">
                                                {row.video}
                                            </span>
                                        )}
                                    </td>
                                    <td className="border-l border-hairline px-4 py-4 text-center text-xs text-label-2">
                                        {row.trainer === '—' ? (
                                            <span className="text-label-4">—</span>
                                        ) : (
                                            <span className="inline-block rounded-md border border-hairline bg-surface-2/70 px-2 py-0.5 text-[11px]">
                                                {row.trainer}
                                            </span>
                                        )}
                                    </td>
                                    <td className="border-l border-primary/20 bg-primary/[0.04] px-4 py-4 text-center">
                                        <span className="inline-block size-2.5 rounded-full bg-primary" aria-label={__('Included')} />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>

                <div className="flex items-center gap-2 border-t border-hairline bg-surface-2/45 px-6 py-3 text-xs text-label-2">
                    <span className="size-1.5 rounded-full bg-primary" aria-hidden="true" />
                    <span>{__('Same accuracy in every session. Zero scheduling bottleneck.')}</span>
                </div>
                </div>
            </div>
        </section>
    );
}
