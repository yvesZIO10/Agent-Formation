import { Link } from 'react-router-dom';
import { Award, BookOpen, Clapperboard, GraduationCap, MessageSquareText, MonitorSmartphone, ShieldCheck, Sparkles, Users } from 'lucide-react';
import { __ } from '../../base/translate';
import { boot } from '../lib';
import { Logo, ThemeToggle } from '../shell';
import { Button } from '../ui/button';

const steps = () => [
    { icon: MessageSquareText, title: __('Ask in the chat'), text: __('« Show how to enter an invoice in our software. » Claude writes the scenario with you.') },
    { icon: Clapperboard, title: __('The agent films it'), text: __('On your PC, the agent does the steps itself and records them, with the voice and the subtitles.') },
    { icon: GraduationCap, title: __('Your team learns'), text: __('The video becomes a lesson: courses, quizzes, paths and certificates, followed by everyone.') },
];

const features = () => [
    { icon: MonitorSmartphone, title: __('Your own software'), text: __('Any software installed on your PCs, the web ones as the others.') },
    { icon: BookOpen, title: __('A complete e-learning'), text: __('Catalogue, lessons, quizzes written by the AI, mandatory courses and reminders.') },
    { icon: Award, title: __('Certificates'), text: __('A PDF in the colours of your company, checked by anyone with its code.') },
    { icon: Sparkles, title: __('An assistant'), text: __('Your people ask their questions: it answers from your own courses.') },
    { icon: Users, title: __('By the seat'), text: __('Creator seats for who makes the courses, learner seats at a small price.') },
    { icon: ShieldCheck, title: __('Each company apart'), text: __('Your videos and documents are seen by your company only.') },
];

/** The public page of the platform (before the mise en ligne): what it does, in three steps, and the way in. */
export function Welcome() {
    return (
        <div className="min-h-dvh bg-background text-label-1">
            <header className="border-b border-hairline">
                <div className="mx-auto flex max-w-6xl items-center justify-between gap-3 px-4 py-3">
                    <Logo className="min-w-0" />
                    <nav className="flex shrink-0 items-center gap-2" aria-label={__('Main menu')}>
                        <ThemeToggle />
                        <Button asChild variant="ghost" size="sm" className="hidden sm:inline-flex"><Link to="/formations">{__('Courses on sale')}</Link></Button>
                        <Button asChild variant="outline" size="sm"><a href="/login">{__('Sign in')}</a></Button>
                    </nav>
                </div>
            </header>
            <main>
                <section className="mx-auto grid max-w-6xl gap-6 px-4 py-14 sm:py-20" data-testid="welcome">
                    <p className="text-sm font-medium text-primary">{__('Training on your own software')}</p>
                    <h1 className="max-w-3xl text-balance text-4xl font-semibold tracking-tight sm:text-5xl">{__('Your tutorials filmed for you, your team trained without waiting.')}</h1>
                    <p className="max-w-2xl text-lg text-label-2">{__('Ask for a tutorial in the chat: an agent films it on your PC, then your people follow it as a course, with quizzes and certificates.')}</p>
                    <div className="flex flex-wrap gap-3">
                        {boot.signup && <Button asChild className="h-11 px-6"><a href="/signup">{__('Register your company')}</a></Button>}
                        <Button asChild variant="outline" className="h-11 px-6"><Link to="/formations">{__('See the courses on sale')}</Link></Button>
                    </div>
                </section>
                <section className="border-y border-hairline bg-fill-1/40">
                    <div className="mx-auto grid max-w-6xl gap-6 px-4 py-12">
                        <h2 className="text-2xl font-semibold tracking-tight">{__('How it works')}</h2>
                        <ol className="grid gap-4 md:grid-cols-3">
                            {steps().map(({ icon: Icon, title, text }, i) => (
                                <li key={title} className="grid content-start gap-2 rounded-xl border border-stroke bg-surface p-5">
                                    <span className="flex items-center gap-2 text-sm font-medium text-label-3"><Icon className="size-5 text-primary" aria-hidden />{__('Step :n', { n: i + 1 })}</span>
                                    <h3 className="font-sans text-base font-semibold">{title}</h3>
                                    <p className="text-sm text-label-2">{text}</p>
                                </li>
                            ))}
                        </ol>
                    </div>
                </section>
                <section className="mx-auto grid max-w-6xl gap-6 px-4 py-12">
                    <h2 className="text-2xl font-semibold tracking-tight">{__('Everything to train your team')}</h2>
                    <ul className="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
                        {features().map(({ icon: Icon, title, text }) => (
                            <li key={title} className="flex gap-3">
                                <Icon className="mt-0.5 size-5 shrink-0 text-primary" aria-hidden />
                                <div className="grid gap-1">
                                    <h3 className="font-sans text-sm font-semibold">{title}</h3>
                                    <p className="text-sm text-label-2">{text}</p>
                                </div>
                            </li>
                        ))}
                    </ul>
                </section>
                {boot.signup && (
                    <section className="mx-auto max-w-6xl px-4 pb-16">
                        <div className="grid gap-4 rounded-2xl bg-primary p-8 text-primary-foreground sm:flex sm:items-center sm:justify-between">
                            <div className="grid gap-1">
                                <h2 className="text-xl font-semibold">{__('Ready for your first tutorial?')}</h2>
                                <p className="text-sm opacity-85">{__('Register your company, choose your seats, then ask in the chat.')}</p>
                            </div>
                            <Button asChild variant="outline" className="h-11 shrink-0 border-transparent bg-surface px-6 text-label-1 hover:bg-surface/90"><a href="/signup">{__('Register your company')}</a></Button>
                        </div>
                    </section>
                )}
            </main>
            <footer className="border-t border-hairline">
                <div className="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-3 px-4 py-6 text-sm text-label-3">
                    <span>{boot.site_name}</span>
                    <nav className="flex flex-wrap gap-4" aria-label={__('Policies')}>
                        {boot.policies?.tos && <a href="/policies/terms" className="hover:text-label-1">{__('Terms of service')}</a>}
                        {boot.policies?.privacy && <a href="/policies/privacy" className="hover:text-label-1">{__('Privacy policy')}</a>}
                    </nav>
                </div>
            </footer>
        </div>
    );
}
