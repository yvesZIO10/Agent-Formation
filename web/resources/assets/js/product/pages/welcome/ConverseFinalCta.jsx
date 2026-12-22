import { __ } from '../../../base/translate';
import { BracketBadge, CtaButton, DottedFrameCard } from './ConversePrimitives';

/** One last call, the page's single button: on the landing page and at the end of each product page. */
export function ConverseFinalCta({ cta, title = null, text = null }) {
    return (
        <section className="bg-[var(--ds-surface-2)]/45 text-[var(--ds-text-primary)]">
            <div className="mx-auto max-w-6xl px-4 py-16 sm:px-8 sm:py-24">
                <DottedFrameCard
                    padding="md"
                    innerClassName="flex flex-col gap-8 p-7 sm:flex-row sm:items-center sm:justify-between sm:p-11"
                >
                    <div className="grid max-w-xl gap-3">
                        <BracketBadge>{__('Pilot programme')}</BracketBadge>
                        <h2 className="font-editorial text-3xl font-medium leading-[1.12] tracking-[-0.02em] text-[var(--ds-text-primary)] sm:text-4xl">
                            {title ?? __('Your first tutorial, filmed with you.')}
                        </h2>
                        <p className="text-sm leading-6 text-[var(--ds-text-secondary)] sm:text-base">
                            {text ?? __('See the agent at work in a live demo, then we film your first tutorial together, on your software.')}
                        </p>
                    </div>
                    <div className="flex shrink-0">
                        <CtaButton cta={cta} />
                    </div>
                </DottedFrameCard>
            </div>
        </section>
    );
}
