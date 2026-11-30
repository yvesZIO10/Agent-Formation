import { ArrowUpRight, Award, Clapperboard, Layers, Radio } from 'lucide-react';
import { __ } from '../../../base/translate';
import { BracketAction, BracketBadge, BracketIcon } from './ConversePrimitives';

/**
 * Section 2 — Converse Split Header + Asymmetric Bento Feature Grid
 * re-architected in Firecrawl/Hyper crisp off-white, 1px hairline rails,
 * stark #111111 dark focal inversion, and surgical #FA5D19 flame-orange punctuation.
 */
export function ConverseFeatures({ primaryCta }) {
    return (
        <section
            className="bg-[#F8F7F4] text-[#111111] dark:bg-[#0A0A0B] dark:text-[#F5F5F4]"
            data-testid="landing-features"
        >
            <div className="mx-auto max-w-6xl border-x border-[#E5E4DF] px-4 py-16 sm:px-8 sm:py-24 dark:border-white/[0.08]">
                {/* Exact Converse 2-column split header */}
                <div className="mb-14 grid gap-8 lg:grid-cols-12 lg:items-end">
                    <div className="flex flex-col gap-5 lg:col-span-7">
                        <BracketBadge>{__('Our capabilities')}</BracketBadge>
                        <h2 className="text-3xl font-semibold tracking-[-0.035em] leading-[1.08] text-[#111111] sm:text-5xl dark:text-[#F5F5F4]">
                            {__('Everything you need to film, train and')}{' '}
                            <span className="text-[#FA5D19]">{__('certify')}</span>
                        </h2>
                    </div>
                    <div className="lg:col-span-5 lg:text-right">
                        <p className="text-sm leading-7 text-[#66645E] sm:text-base dark:text-[#A1A1AA]">
                            {__('From autonomous desktop capture to 24/7 shared live voice rooms and public verification, every step lives inside one unified space.')}
                        </p>
                    </div>
                </div>

                {/* Asymmetric Converse Bento Grid: Row 1 (2+1) & Row 2 (1+2) */}
                <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
                    {/* Card 1 (span 2): Autonomous software capture + crisp live ERP module preview */}
                    <article className="flex flex-col justify-between gap-8 rounded-2xl border border-[#E5E4DF] bg-white p-6 sm:p-8 lg:col-span-2 lg:flex-row lg:items-center dark:border-white/[0.1] dark:bg-[#121214]">
                        <div className="flex flex-1 flex-col items-start gap-5">
                            <BracketIcon>
                                <Clapperboard className="size-5" aria-hidden />
                            </BracketIcon>
                            <div className="space-y-2.5">
                                <h3 className="text-xl font-semibold tracking-tight text-[#111111] sm:text-2xl dark:text-[#F5F5F4]">
                                    {__('Autonomous capture on your real software.')}
                                </h3>
                                <p className="text-sm leading-6 text-[#66645E] dark:text-[#A1A1AA]">
                                    {__('Describe a procedure in the chat. The desktop agent opens your real ERP, CRM, or SaaS, records every click, syncs studio voice-over, writes the PDF guide, and builds the validation quiz automatically.')}
                                </p>
                            </div>
                            <BracketAction
                                to={primaryCta.spa ? primaryCta.href : undefined}
                                href={!primaryCta.spa ? primaryCta.href : undefined}
                            >
                                <span>{__('Launch a capture')}</span>
                                <ArrowUpRight className="size-3.5" aria-hidden />
                            </BracketAction>
                        </div>

                        {/* Crisp vector ERP output card (zero overlaps) */}
                        <div className="w-full shrink-0 rounded-xl border border-[#E5E4DF] bg-[#F8F7F4] p-4 lg:w-[270px] dark:border-white/[0.1] dark:bg-[#0B0B0C]">
                            <div className="mb-3 flex items-center justify-between border-b border-[#E5E4DF] pb-2.5 font-mono text-[10px] text-[#66645E] dark:border-white/[0.08] dark:text-[#A1A1AA]">
                                <span className="inline-flex items-center gap-1.5">
                                    <span className="size-1.5 rounded-full bg-[#FA5D19]" aria-hidden="true" />
                                    ERP · #FAC-2048
                                </span>
                                <span>02:14 HD</span>
                            </div>
                            <div className="grid gap-2 text-xs">
                                <div className="flex items-center justify-between rounded-lg border border-[#E5E4DF] bg-white px-3 py-2 font-medium text-[#111111] dark:border-white/[0.08] dark:bg-[#141416] dark:text-white">
                                    <span className="truncate">1. {__('Enter & validate an invoice')}</span>
                                    <span className="ml-2 shrink-0 font-mono text-[10px] text-[#FA5D19]">✓</span>
                                </div>
                                <div className="flex items-center justify-between rounded-lg border border-[#E5E4DF] bg-white px-3 py-2 font-medium text-[#111111] dark:border-white/[0.08] dark:bg-[#141416] dark:text-white">
                                    <span className="truncate">2. {__('VAT verification checklist')}</span>
                                    <span className="ml-2 shrink-0 font-mono text-[10px] text-[#66645E] dark:text-[#A1A1AA]">PDF</span>
                                </div>
                                <div className="flex items-center justify-between rounded-lg border border-[#E5E4DF] bg-white px-3 py-2 font-medium text-[#111111] dark:border-white/[0.08] dark:bg-[#141416] dark:text-white">
                                    <span className="truncate">3. {__('Final validation quiz')}</span>
                                    <span className="ml-2 shrink-0 font-mono text-[10px] text-[#FA5D19]">Quiz IA</span>
                                </div>
                            </div>
                        </div>
                    </article>

                    {/* Card 2 (span 1): Stark #111111 obsidian inversion (Hyper signature dark focal block!) */}
                    <article className="flex flex-col justify-between gap-6 rounded-2xl border border-[#111111] bg-[#111111] p-6 text-white sm:p-8 dark:border-white/15 dark:bg-[#161618]">
                        <div className="flex flex-col items-start gap-5">
                            <BracketIcon dark>
                                <Radio className="size-5" aria-hidden />
                            </BracketIcon>
                            <div className="space-y-2.5">
                                <span className="inline-flex items-center gap-1.5 font-mono text-[10px] uppercase tracking-[0.12em] text-[#FA5D19]">
                                    <span className="size-1.5 rounded-full bg-[#FA5D19]" aria-hidden="true" />
                                    {__('1 shared live · N learners')}
                                </span>
                                <h3 className="text-xl font-semibold tracking-tight text-white sm:text-2xl">
                                    {__('One live agent 24/7, raised-hand priority.')}
                                </h3>
                                <p className="text-sm leading-6 text-white/65">
                                    {__('All learners hear the same live agent with priority raised-hand queue and strict guardrails.')}
                                </p>
                            </div>
                        </div>

                        <div className="space-y-4">
                            <div className="flex items-center justify-between rounded-lg border border-white/12 bg-white/[0.05] px-3 py-2 font-mono text-[11px] text-white/80">
                                <span>✋ {__('Hand raised · Queue #1')}</span>
                                <span className="text-[#FA5D19]">LIVE</span>
                            </div>
                            <BracketAction
                                dark
                                to={primaryCta.spa ? primaryCta.href : undefined}
                                href={!primaryCta.spa ? primaryCta.href : undefined}
                            >
                                <span>{__('Explore live mode')}</span>
                                <ArrowUpRight className="size-3.5" aria-hidden />
                            </BracketAction>
                        </div>
                    </article>

                    {/* Card 3 (span 1): Verifiable certificates */}
                    <article className="flex flex-col justify-between gap-6 rounded-2xl border border-[#E5E4DF] bg-white p-6 sm:p-8 dark:border-white/[0.1] dark:bg-[#121214]">
                        <div className="flex flex-col items-start gap-5">
                            <BracketIcon>
                                <Award className="size-5" aria-hidden />
                            </BracketIcon>
                            <div className="space-y-2.5">
                                <h3 className="text-xl font-semibold tracking-tight text-[#111111] sm:text-2xl dark:text-[#F5F5F4]">
                                    {__('Publicly verifiable certificates.')}
                                </h3>
                                <p className="text-sm leading-6 text-[#66645E] dark:text-[#A1A1AA]">
                                    {__('Every completion generates a verifiable certificate that anyone can validate immediately on /verifier.')}
                                </p>
                            </div>
                        </div>

                        <div className="space-y-4">
                            <div className="flex items-center justify-between rounded-lg border border-[#E5E4DF] bg-[#F8F7F4] px-3 py-2 font-mono text-[11px] dark:border-white/[0.08] dark:bg-[#0B0B0C]">
                                <span className="text-[#111111] dark:text-white">#AF-9482</span>
                                <span className="text-[#FA5D19]">{__('Verified')} ✓</span>
                            </div>
                            <BracketAction href="/verifier">
                                <span>{__('Verify a certificate')}</span>
                                <ArrowUpRight className="size-3.5" aria-hidden />
                            </BracketAction>
                        </div>
                    </article>

                    {/* Card 4 (span 2): Internal Academy + Open /formations Catalog + Hyper Telemetry Strip */}
                    <article className="flex flex-col justify-between gap-8 rounded-2xl border border-[#E5E4DF] bg-white p-6 sm:p-8 lg:col-span-2 dark:border-white/[0.1] dark:bg-[#121214]">
                        <div className="flex flex-col items-start gap-5">
                            <BracketIcon>
                                <Layers className="size-5" aria-hidden />
                            </BracketIcon>
                            <div className="max-w-xl space-y-2.5">
                                <h3 className="text-xl font-semibold tracking-tight text-[#111111] sm:text-2xl dark:text-[#F5F5F4]">
                                    {__('Internal academy & public /formations catalog.')}
                                </h3>
                                <p className="text-sm leading-6 text-[#66645E] dark:text-[#A1A1AA]">
                                    {__('Assign mandatory paths by team inside your workspace or publish directly on the open storefront with free previews, built-in checkout, and completion tracking.')}
                                </p>
                            </div>
                        </div>

                        {/* Hyper-inspired stark architectural metric strip */}
                        <div className="grid grid-cols-3 gap-4 border-y border-[#E5E4DF] py-5 dark:border-white/[0.08]">
                            <div>
                                <div className="text-2xl font-semibold tracking-tight text-[#111111] sm:text-3xl dark:text-white">&lt; 5 min</div>
                                <div className="mt-1 font-mono text-[10px] uppercase tracking-[0.08em] text-[#66645E] dark:text-[#A1A1AA]">
                                    {__('First filmed course')}
                                </div>
                            </div>
                            <div>
                                <div className="text-2xl font-semibold tracking-tight text-[#FA5D19] sm:text-3xl">0 min</div>
                                <div className="mt-1 font-mono text-[10px] uppercase tracking-[0.08em] text-[#66645E] dark:text-[#A1A1AA]">
                                    {__('Manual video editing')}
                                </div>
                            </div>
                            <div>
                                <div className="text-2xl font-semibold tracking-tight text-[#111111] sm:text-3xl dark:text-white">24/7</div>
                                <div className="mt-1 font-mono text-[10px] uppercase tracking-[0.08em] text-[#66645E] dark:text-[#A1A1AA]">
                                    {__('Live voice guidance')}
                                </div>
                            </div>
                        </div>

                        <div>
                            <BracketAction to="/formations">
                                <span>{__('Explore open courses')}</span>
                                <ArrowUpRight className="size-3.5" aria-hidden />
                            </BracketAction>
                        </div>
                    </article>
                </div>
            </div>
        </section>
    );
}
