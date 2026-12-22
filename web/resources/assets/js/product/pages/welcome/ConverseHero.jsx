import { useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { IconArrowDown as ArrowDown, IconArrowUp as ArrowUp, IconMovie as Clapperboard, IconMovie as Film, IconSchool as GraduationCap, IconPlayerPlay as Play, IconRadio as Radio, IconVolume as Volume2, IconVolumeOff as VolumeX } from '@tabler/icons-react';
import { __ } from '../../../base/translate';
import { boot, cn } from '../../lib';
import { storyText, useScrollStory } from './story/useScrollStory';
import { CtaButton, DOTTED_CARD_INNER, DOTTED_CARD_STAGE } from './ConversePrimitives';

const promptModes = () => [
    {
        id: 'tutorial',
        icon: Clapperboard,
        label: __('Filmed tutorial'),
        placeholder: __('Record a 2-minute tutorial showing how to create a credit note in Odoo with voice-over...'),
        defaultDraft: __('Record a 2-minute tutorial: create a credit note in our ERP, with voice-over.'),
    },
    {
        id: 'course',
        icon: GraduationCap,
        label: __('Full course'),
        placeholder: __('Create a complete course on supplier invoicing in our ERP, with filmed video and quiz...'),
        defaultDraft: __('Create a complete course on supplier invoicing in our ERP: filmed tutorial, PDF checklist, and validation quiz.'),
    },
    {
        id: 'capsule',
        icon: Film,
        label: __('Video capsule'),
        placeholder: __('Make a 45-second animated capsule on warehouse safety for new hires, with voice-over and music...'),
        defaultDraft: __('Create a 45-second animated capsule that welcomes new hires and gives the three safety reflexes of the warehouse.'),
    },
    {
        id: 'webinar',
        icon: Radio,
        label: __('Live 24/7'),
        placeholder: __('Deploy a 24/7 shared live voice agent for our CRM onboarding with raised-hand priority...'),
        defaultDraft: __('Set up a 24/7 shared live agent able to guide learners by voice and handle raised hands in priority order.'),
    },
];

/**
 * Section 1 — the hero tells the product as you scroll (story/hero.js, Dark Tech Keynote grammar).
 * It opens on a short animated scene (a team, a new software, weeks of work), then the title and the form arrive.
 * The section is thirteen screens tall (a line of voice gets as much scroll as it lasts); its stage stays pinned while the scroll drives the story, with holds
 * on each key moment (story/useScrollStory.js, PLAN):
 * you ask → the agent works on your computer → it records and explains → you get four
 * productions → your teams learn. The title and the prompt form are the real ones, usable
 * before scrolling; the canvas draws the rest.
 */
export function ConverseHero({ cta }) {
    const navigate = useNavigate();
    const modes = promptModes();
    const [modeId, setModeId] = useState('tutorial');
    const [message, setMessage] = useState('');
    const [focused, setFocused] = useState(false);
    const refs = {
        section: useRef(null), stage: useRef(null), canvas: useRef(null), head: useRef(null), textarea: useRef(null),
        submit: useRef(null), label: useRef(null), rail: useRef(null), end: useRef(null), hint: useRef(null), welcome: useRef(null), next: useRef(null),
    };

    const activeMode = modes.find((m) => m.id === modeId) ?? modes[0];
    const text = storyText();
    const { soundStatus, toggleSound, startStory } = useScrollStory(refs, { placeholder: activeMode.placeholder, typing: !message && !focused });

    const handleSubmit = (e) => {
        e.preventDefault();
        const draft = message.trim() || activeMode.defaultDraft;
        if (boot.signed_in && !boot.buyer_only) {
            navigate('/app/chat', { state: { draft, creationMode: modeId } });
            return;
        }
        try {
            sessionStorage.setItem('af.pending_prompt', draft);
            sessionStorage.setItem('af.pending_mode', modeId);
        } catch {
            // ignore storage restrictions
        }
        if (boot.signup) {
            window.location.href = '/signup';
        } else {
            navigate('/formations');
        }
    };

    const handleKeyDown = (e) => {
        if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            handleSubmit(e);
        }
    };

    return (
        <section ref={refs.section} className="relative h-[1300svh] w-full bg-[var(--ds-surface-0)] text-[var(--ds-text-primary)]" data-testid="landing-hero">
          <div ref={refs.stage} className="sticky top-16 flex h-[calc(100svh-4rem)] w-full items-center justify-center overflow-hidden">
            <canvas ref={refs.canvas} role="img" aria-label={text.alt} className="absolute inset-0 size-full" />

            {/* Chapter label and five-stop rail: HTML, so they stay readable on a phone */}
            <div ref={refs.label} aria-hidden="true" style={{ opacity: 0 }} className="pointer-events-none absolute left-4 top-4 z-10 flex items-center gap-3 font-mono text-[11px] uppercase tracking-[0.1em] text-[var(--ds-text-secondary)] sm:left-8 sm:top-6">
                <span className="text-[var(--ds-brand)]">01</span>
                <span className="h-px w-6 bg-[var(--ds-text-muted)]/72" />
                <span>{text.chapters[0]}</span>
            </div>
            <div ref={refs.rail} aria-hidden="true" style={{ opacity: 0 }} className="pointer-events-none absolute right-6 top-1/2 z-10 hidden -translate-y-1/2 flex-col items-center gap-6 sm:flex">
                <span className="absolute inset-y-1 left-1/2 w-px -translate-x-1/2 bg-[var(--ds-border-divider)]" />
                {text.chapters.map((c) => <span key={c} className="relative size-2 rounded-full border border-[var(--ds-text-muted)]/72 bg-[var(--ds-surface-0)] transition-colors" />)}
            </div>
            <p ref={refs.end} aria-hidden="true" className="pointer-events-none absolute inset-x-4 top-[8%] z-10 text-center font-editorial text-2xl leading-tight text-[var(--ds-text-primary)] opacity-0 sm:text-4xl xl:text-5xl">
                {text.end[0]} <span className="italic dark:text-[var(--ds-tint-orange-fg)]">{text.end[1]}</span>
            </p>
            {/* Voice-over and foley (story/sound.js): on by default, started by the first click, touch or key. Until then the
                button calls for attention (« Turn on sound »); once the voice can speak it is a plain icon that turns it off */}
            <button
                type="button"
                onClick={toggleSound}
                aria-pressed={soundStatus === 'on'}
                aria-label={soundStatus === 'on' ? __('Mute') : __('Turn on sound')}
                data-testid="landing-hero-sound"
                className={cn(
                    'absolute bottom-5 right-4 z-20 flex items-center justify-center rounded-full border backdrop-blur-md transition-colors sm:bottom-16 sm:right-8',
                    soundStatus === 'on'
                        ? 'size-9 border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]/70 text-[var(--ds-brand)] hover:border-[var(--ds-brand)]/60'
                        : 'sound-call h-9 gap-2 border-[var(--ds-brand)]/60 bg-[var(--ds-surface-1)]/90 px-3.5 text-[13px] font-medium text-[var(--ds-text-primary)]',
                )}
            >
                {soundStatus === 'on'
                    ? <Volume2 className="size-4" aria-hidden />
                    : <><VolumeX className="size-4 text-[var(--ds-brand)]" aria-hidden /><span>{__('Turn on sound')}</span></>}
            </button>
            {/* the story is over: an arrow leads on down the page (useScrollStory shows it at the end) */}
            <button
                ref={refs.next}
                type="button"
                tabIndex={-1}
                onClick={() => {
                    const s = refs.section.current;
                    window.scrollTo({ top: s.offsetTop + s.offsetHeight - 64, behavior: 'smooth' });
                }}
                className="pointer-events-none absolute bottom-8 left-1/2 z-20 flex -translate-x-1/2 flex-col items-center gap-2 opacity-0 transition-opacity duration-500"
            >
                <span className="font-mono text-[10px] uppercase tracking-[0.12em] text-[var(--ds-text-secondary)]">{text.continue}</span>
                <span className="flex size-10 items-center justify-center rounded-full border border-[var(--ds-brand)]/60 bg-[var(--ds-surface-1)]/80 text-[var(--ds-brand)] shadow-sm backdrop-blur-md motion-safe:animate-bounce">
                    <ArrowDown className="size-4" aria-hidden />
                </span>
            </button>
            {/* « scroll slowly », at the top where it cannot be missed: a mouse whose wheel rolls; useScrollStory shows it on
                arrival, while the voice waits for the scroll, and whenever the scroll runs ahead of the story */}
            <style>{'@keyframes hero-wheel{0%{transform:translateY(0);opacity:1}70%{transform:translateY(6px);opacity:0}100%{transform:translateY(0);opacity:0}}'}</style>
            <div ref={refs.hint} aria-hidden="true" className="pointer-events-none absolute left-1/2 top-4 z-20 flex -translate-x-1/2 items-center gap-2 transition-opacity duration-300 sm:top-5">
                <span className="flex h-5 w-3.5 shrink-0 justify-center rounded-full border-[1.25px] border-[var(--ds-text-muted)]">
                    <span className="mt-1 h-1 w-[2px] rounded-full bg-[var(--ds-brand)] motion-safe:animate-[hero-wheel_1.6s_ease-in-out_infinite]" />
                </span>
                <span className="whitespace-nowrap font-mono text-[10px] uppercase tracking-[0.12em] text-[var(--ds-text-muted)] transition-colors">{text.slowly}</span>
            </div>

            {/* The welcome, before the story starts: a short title, the way in, and the four productions around it (hero.js) */}
            <div ref={refs.welcome} className="absolute inset-0 z-10 flex flex-col items-center justify-center gap-4 px-5 pb-14 pt-6 text-center sm:gap-6 sm:px-6 sm:py-0">
                <p className="font-mono text-[11px] uppercase tracking-[0.14em] text-[var(--ds-text-secondary)]">
                    <span className="text-[var(--ds-brand)]">DemoBox</span> · {text.welcome.eyebrow}
                </p>
                <h1 className="max-w-5xl font-editorial text-[34px] font-normal leading-[1.06] tracking-[-0.015em] text-[var(--ds-text-primary)] sm:text-5xl lg:text-[64px]">
                    <span className="sm:whitespace-nowrap">{text.welcome.title[0]}</span>
                    <br />
                    <span className="italic dark:text-[var(--ds-tint-orange-fg)]">{text.welcome.title[1]}</span>
                </h1>
                <p className="max-w-xl text-sm leading-6 text-[var(--ds-text-secondary)] sm:text-base">{text.welcome.sub}</p>
                <div className="flex flex-wrap items-center justify-center gap-3">
                    {cta && <CtaButton cta={cta} small />}
                    <button
                        type="button"
                        data-story-start
                        onClick={startStory}
                        className="inline-flex h-9 items-center gap-2 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]/80 pl-1.5 pr-3.5 text-[13px] font-medium text-[var(--ds-text-primary)] backdrop-blur-md transition-colors hover:border-[var(--ds-brand)]/50"
                    >
                        <span className="flex size-6 items-center justify-center rounded-full bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]"><Play className="size-3 fill-current" aria-hidden /></span>
                        {text.welcome.story}
                    </button>
                </div>
            </div>

            {/* Chapter 1 is the real hero: title and prompt form; hidden until the opening is told (useScrollStory) */}
            <div ref={refs.head} style={{ opacity: 0 }} className="relative z-10 mx-auto flex w-full max-w-4xl flex-col items-center gap-6 px-4 text-center sm:gap-7 sm:px-6">
                <h2 className="max-w-3xl font-editorial text-4xl font-normal tracking-[-0.015em] leading-[1.04] text-[var(--ds-text-primary)] sm:text-5xl lg:text-[62px] dark:text-[var(--ds-text-primary)]">
                    <span className="block">{__('Describe the tutorial.')}</span>
                    <span className="block italic text-[var(--ds-text-primary)] dark:text-[var(--ds-tint-orange-fg)]">
                        {__('The agent films it.')}
                    </span>
                </h2>

                <div className={cn(DOTTED_CARD_STAGE, 'w-full max-w-2xl p-2 sm:p-3')}>
                    <form
                        onSubmit={handleSubmit}
                        data-testid="landing-prompt-composer"
                        className={cn(
                            DOTTED_CARD_INNER,
                            'w-full overflow-hidden p-3.5 text-left transition-colors duration-200 sm:p-4',
                            focused && 'border-[var(--ds-brand)]/60 dark:border-[var(--ds-brand)]/60',
                        )}
                    >
                    <span
                        aria-hidden="true"
                        className={cn(
                            'pointer-events-none absolute inset-x-8 top-0 h-px bg-gradient-to-r from-transparent via-[var(--ds-brand)]/75 to-transparent transition-opacity duration-300',
                            focused ? 'opacity-100' : 'opacity-35',
                        )}
                    />

                    <textarea
                        ref={refs.textarea}
                        rows={2}
                        value={message}
                        onFocus={() => setFocused(true)}
                        onBlur={() => setFocused(false)}
                        onKeyDown={handleKeyDown}
                        onChange={(e) => setMessage(e.target.value)}
                        aria-label={__('Describe a course to create')}
                        placeholder={activeMode.placeholder}
                        className="subtle-scroll w-full resize-none border-0 bg-transparent px-1.5 py-1 text-[15px] leading-relaxed text-[var(--ds-text-primary)] placeholder:text-[var(--ds-text-secondary)] focus:outline-none focus:ring-0 sm:text-base dark:text-[var(--ds-text-primary)] dark:placeholder:text-white/45"
                    />

                    <div className="mt-2 flex flex-wrap items-center justify-between gap-2 border-t border-black/[0.07] pt-3 dark:border-white/[0.08]">
                        <div className="flex flex-wrap items-center gap-1.5">
                            {modes.map(({ id, icon: Icon, label }) => {
                                const active = id === modeId;
                                return (
                                    <button
                                        key={id}
                                        type="button"
                                        onClick={() => setModeId(id)}
                                        className={cn(
                                            'inline-flex items-center gap-1.5 rounded-lg px-2.5 py-1.5 font-mono text-[11px] font-medium transition-colors',
                                            active
                                                ? 'bg-[var(--ds-text-primary)] text-white shadow-xs dark:bg-white dark:text-[var(--ds-text-primary)]'
                                                : 'bg-black/[0.05] text-[var(--ds-text-secondary)] hover:bg-black/[0.09] hover:text-[var(--ds-text-primary)] dark:bg-white/[0.06] dark:text-white/65 dark:hover:bg-white/[0.11] dark:hover:text-white',
                                        )}
                                    >
                                        <Icon className={cn('size-3.5', active && 'text-[var(--ds-brand)]')} aria-hidden />
                                        <span>{label}</span>
                                    </button>
                                );
                            })}
                        </div>

                        <button
                            ref={refs.submit}
                            type="submit"
                            aria-label={__('Launch in studio')}
                            data-testid="landing-prompt-submit"
                            className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-[var(--ds-brand)] px-4 font-mono text-xs font-medium uppercase tracking-[0.06em] text-white transition-colors hover:bg-[var(--ds-brand-emphasized)] active:scale-[0.98]"
                        >
                            <span>{__('Produce')}</span>
                            <ArrowUp className="size-4" aria-hidden />
                        </button>
                    </div>
                    </form>
                </div>
            </div>
          </div>
        </section>
    );
}
