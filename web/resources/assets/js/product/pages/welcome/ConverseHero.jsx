import { useRef, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { ArrowUp, Clapperboard, Film, GraduationCap, Radio } from 'lucide-react';
import { __ } from '../../../base/translate';
import { boot, cn } from '../../lib';
import { storyText, useScrollStory } from './story/useScrollStory';

const promptModes = () => [
    {
        id: 'course',
        icon: GraduationCap,
        label: __('Full course'),
        placeholder: __('Create a complete course on supplier invoicing in our ERP, with filmed video and quiz...'),
        defaultDraft: __('Create a complete course on supplier invoicing in our ERP: filmed tutorial, PDF checklist, and validation quiz.'),
    },
    {
        id: 'tutorial',
        icon: Clapperboard,
        label: __('Filmed tutorial'),
        placeholder: __('Record a 2-minute tutorial showing how to create a credit note in Odoo with voice-over...'),
        defaultDraft: __('Turn a 2-minute software tutorial into a structured 3-module course with quiz and verifiable certificate.'),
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
 * The section is nine screens tall; its stage stays pinned while the scroll drives the story, with holds
 * on each key moment (story/useScrollStory.js, PLAN):
 * you ask → the agent works on your computer → it records and explains → you get four
 * productions → your teams learn. The title and the prompt form are the real ones, usable
 * before scrolling; the canvas draws the rest.
 */
export function ConverseHero() {
    const navigate = useNavigate();
    const modes = promptModes();
    const [modeId, setModeId] = useState('course');
    const [message, setMessage] = useState('');
    const [focused, setFocused] = useState(false);
    const refs = {
        section: useRef(null), stage: useRef(null), canvas: useRef(null), head: useRef(null), textarea: useRef(null),
        submit: useRef(null), label: useRef(null), rail: useRef(null), end: useRef(null), hint: useRef(null),
    };

    const activeMode = modes.find((m) => m.id === modeId) ?? modes[0];
    const text = storyText();
    useScrollStory(refs, { placeholder: activeMode.placeholder, typing: !message && !focused });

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
        <section ref={refs.section} className="relative h-[900svh] w-full bg-ground text-label-1" data-testid="landing-hero">
          <div ref={refs.stage} className="sticky top-16 flex h-[calc(100svh-4rem)] w-full items-center justify-center overflow-hidden">
            <canvas ref={refs.canvas} role="img" aria-label={text.alt} className="absolute inset-0 size-full" />

            {/* Chapter label and five-stop rail: HTML, so they stay readable on a phone */}
            <div ref={refs.label} aria-hidden="true" className="pointer-events-none absolute left-4 top-4 z-10 flex items-center gap-3 font-mono text-[11px] uppercase tracking-[0.1em] text-label-2 sm:left-8 sm:top-6">
                <span className="text-[#FA5D19]">01</span>
                <span className="h-px w-6 bg-label-4" />
                <span>{text.chapters[0]}</span>
            </div>
            <div ref={refs.rail} aria-hidden="true" className="pointer-events-none absolute right-6 top-1/2 z-10 hidden -translate-y-1/2 flex-col items-center gap-6 sm:flex">
                <span className="absolute inset-y-1 left-1/2 w-px -translate-x-1/2 bg-hairline" />
                {text.chapters.map((c) => <span key={c} className="relative size-2 rounded-full border border-label-4 bg-ground transition-colors" />)}
            </div>
            <p ref={refs.end} aria-hidden="true" className="pointer-events-none absolute inset-x-4 top-[8%] z-10 text-center font-editorial text-2xl leading-tight text-label-1 opacity-0 sm:text-4xl xl:text-5xl">
                {text.end[0]} <span className="italic dark:text-[#FCE5CC]">{text.end[1]}</span>
            </p>
            <div ref={refs.hint} aria-hidden="true" className="pointer-events-none absolute bottom-6 left-1/2 z-10 flex -translate-x-1/2 flex-col items-center gap-2 font-mono text-[10px] uppercase tracking-[0.12em] text-label-3">
                <span>{text.scroll}</span>
                <span className="h-8 w-px bg-label-4" />
            </div>

            {/* Chapter 1 is the real hero: title and prompt form, usable before scrolling */}
            <div ref={refs.head} className="relative z-10 mx-auto flex w-full max-w-4xl flex-col items-center gap-6 px-4 text-center sm:gap-7 sm:px-6">
                <h1 className="max-w-3xl font-editorial text-4xl font-normal tracking-[-0.015em] leading-[1.04] text-label-1 sm:text-5xl lg:text-[62px] dark:text-label-1">
                    <span className="block">{__('Train your teams')}</span>
                    <span className="block italic text-label-1 dark:text-[#FCE5CC]">
                        {__('in one prompt.')}
                    </span>
                </h1>

                <form
                    onSubmit={handleSubmit}
                    data-testid="landing-prompt-composer"
                    className={cn(
                        'relative w-full max-w-2xl overflow-hidden rounded-2xl border bg-surface/85 p-3.5 text-left backdrop-blur-2xl transition-[border-color,box-shadow] duration-200 sm:p-4 dark:bg-surface/80',
                        focused
                            ? 'border-[#FA5D19]/60 shadow-[0_24px_70px_-16px_rgba(17,17,17,0.22),0_0_0_3px_rgba(250,93,25,0.12)] dark:shadow-[0_28px_80px_-14px_rgba(0,0,0,0.85),0_0_40px_-12px_rgba(250,93,25,0.38)]'
                            : 'border-[#111111]/12 shadow-[0_22px_60px_-18px_rgba(17,17,17,0.16)] dark:border-white/15 dark:shadow-[0_28px_80px_-14px_rgba(0,0,0,0.85)]',
                    )}
                >
                    <span
                        aria-hidden="true"
                        className={cn(
                            'pointer-events-none absolute inset-x-8 top-0 h-px bg-gradient-to-r from-transparent via-[#FA5D19]/75 to-transparent transition-opacity duration-300',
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
                        className="subtle-scroll w-full resize-none border-0 bg-transparent px-1.5 py-1 text-[15px] leading-relaxed text-label-1 placeholder:text-label-2 focus:outline-none focus:ring-0 sm:text-base dark:text-label-1 dark:placeholder:text-white/45"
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
                                                ? 'bg-[#111111] text-white shadow-xs dark:bg-white dark:text-[#111111]'
                                                : 'bg-black/[0.05] text-label-2 hover:bg-black/[0.09] hover:text-label-1 dark:bg-white/[0.06] dark:text-white/65 dark:hover:bg-white/[0.11] dark:hover:text-white',
                                        )}
                                    >
                                        <Icon className={cn('size-3.5', active && 'text-[#FA5D19]')} aria-hidden />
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
                            className="inline-flex h-9 items-center gap-1.5 rounded-xl bg-[#FA5D19] px-4 font-mono text-xs font-medium uppercase tracking-[0.06em] text-white shadow-[0_6px_20px_-4px_rgba(250,93,25,0.55)] transition-all hover:bg-[#E54E0D] active:scale-[0.98]"
                        >
                            <span>{__('Produce')}</span>
                            <ArrowUp className="size-4" aria-hidden />
                        </button>
                    </div>
                </form>
            </div>
          </div>
        </section>
    );
}
