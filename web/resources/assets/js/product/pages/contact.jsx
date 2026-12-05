import { useState } from 'react';
import { CalendarClock, Check, Mail, MessageCircle, Radio } from 'lucide-react';
import { __ } from '../../base/translate';
import { Field } from '../common';
import { api, boot, useSubmit } from '../lib';
import { Button } from '../ui/button';
import { Label, Textarea } from '../ui/input';
import { Alert } from '../ui/misc';
import { PublicFrame } from '../ui/public-frame';
import { Select } from '../ui/select';
import { landingCta, landingFrame } from './welcome';
import { BracketBadge, BracketIcon } from './welcome/ConversePrimitives';
import { LandingFooter } from './welcome/LandingFooter';
import { Reveal, card, wrap } from './modules/FilmPage';

/** ?sujet=… of the links that lead here (the pilot, the quote of the pricing page) chooses the topic. */
const TOPIC_OF = { demo: 'demo', devis: 'quote', pilote: 'pilot' };

const topics = () => [
    { value: 'demo', label: __('A demo') },
    { value: 'quote', label: __('A quote') },
    { value: 'pilot', label: __('The pilot programme') },
    { value: 'other', label: __('Something else') },
];

const teams = () => [
    { value: '1-10', label: __('1 to 10 people') },
    { value: '11-50', label: __('11 to 50 people') },
    { value: '51-200', label: __('51 to 200 people') },
    { value: '200+', label: __('More than 200 people') },
];

/** The ways to reach the team, each shown only once set in Settings › General. */
function ways() {
    const demo = landingCta();
    const whatsapp = boot.contact?.whatsapp?.replace(/[^\d]/g, '');
    return [
        demo.demo && { icon: Radio, title: __('The live demo'), text: __('Our agent presents DemoBox to you, by voice, right now.'), action: __('Open the demo'), href: demo.href, demo: demo.demo },
        whatsapp && { icon: MessageCircle, title: 'WhatsApp', text: boot.contact.whatsapp, action: __('Write on WhatsApp'), href: `https://wa.me/${whatsapp}`, external: true },
        boot.contact?.booking && { icon: CalendarClock, title: __('An appointment'), text: __('With the founder, at the time you choose.'), action: __('Choose a time'), href: boot.contact.booking, external: true },
        boot.contact?.email && { icon: Mail, title: __('E-mail'), text: boot.contact.email, action: __('Write an e-mail'), href: `mailto:${boot.contact.email}` },
    ].filter(Boolean);
}

function ContactForm() {
    const [topic, setTopic] = useState(() => TOPIC_OF[new URLSearchParams(window.location.search).get('sujet')] ?? 'demo');
    const [team, setTeam] = useState('');
    const [sent, setSent] = useState(false);
    const submission = useSubmit(async (values) => {
        await api('POST', '/api/contact', { ...values, topic, team });
        setSent(true);
    });

    if (sent) {
        return (
            <div className={`${card} grid content-center justify-items-start gap-4 p-8`} role="status">
                <BracketIcon><Check className="size-5" /></BracketIcon>
                <h2 className="font-editorial text-3xl font-medium text-label-1">{__('Message received.')}</h2>
                <p className="text-sm leading-6 text-label-2">{__('We answer you by e-mail, at the address you gave.')}</p>
            </div>
        );
    }

    return (
        <form onSubmit={submission.submit} className={`${card} relative grid gap-5 p-6 sm:p-8`}>
            <div className="grid grid-cols-1 gap-5 sm:grid-cols-2">
                <Field label={__('Your name')} name="name" required maxLength={120} autoComplete="name" />
                <Field label={__('Company')} name="company" maxLength={160} autoComplete="organization" />
                <Field label={__('Work e-mail')} name="email" type="email" required maxLength={190} autoComplete="email" />
                <Field label={__('Phone')} name="phone" type="tel" maxLength={40} autoComplete="tel" />
                <div className="grid content-start gap-2">
                    <Label htmlFor="topic">{__('You would like')}</Label>
                    <Select id="topic" options={topics()} value={topic} onValueChange={setTopic} />
                </div>
                <div className="grid content-start gap-2">
                    <Label htmlFor="team">{__('Size of the team to train')}</Label>
                    <Select id="team" options={teams()} value={team} onValueChange={setTeam} placeholder={__('Choose')} />
                </div>
            </div>
            <Field label={__('Software to train on')} name="software" maxLength={160} placeholder={__('Sage, Odoo, an ERP of your own…')} />
            <div className="grid gap-2">
                <Label htmlFor="message">{__('Your message')}</Label>
                <Textarea id="message" name="message" rows={4} maxLength={3000} placeholder={__('What your teams need to learn, and by when.')} />
            </div>
            {/* left empty by people, filled by robots: the server drops those messages */}
            <input type="text" name="website" tabIndex={-1} autoComplete="off" aria-hidden="true" className="absolute -left-[9999px] size-px opacity-0" />
            {submission.message && <Alert variant="destructive">{submission.message}</Alert>}
            <div className="flex flex-wrap items-center justify-between gap-3">
                <p className="text-xs text-label-3">{__('Used only to answer you.')}</p>
                <Button type="submit" variant="brand" busy={submission.busy}>{__('Send')}</Button>
            </div>
        </form>
    );
}

/** « Contact »: the ways to reach the team set by the administration, and a form that writes to it. */
export function ContactPage() {
    const cta = landingCta();
    const list = ways();
    return (
        <PublicFrame fullBleed showBasket={false} signOutRedirect="/" footer={<LandingFooter />} {...landingFrame(cta)}>
            <section className={`${wrap} grid gap-12 lg:grid-cols-12`}>
                <Reveal className="flex flex-col gap-6 lg:col-span-5">
                    <BracketBadge>{__('Contact')}</BracketBadge>
                    <h1 className="text-balance font-editorial text-4xl font-medium leading-[1.05] tracking-[-0.02em] text-label-1 sm:text-6xl">
                        {__('Let\'s talk about')}{' '}
                        <span className="italic text-[#FA5D19]">{__('your software.')}</span>
                    </h1>
                    <p className="max-w-md text-base leading-7 text-label-2">
                        {__('Tell us which software your teams use and who needs to learn it: we come back to you with a demo, a quote or a place in the pilot programme.')}
                    </p>
                    {list.length > 0 && (
                        <div className="grid grid-cols-1 gap-3">
                            {list.map((w) => (
                                <div key={w.title} className={`${card} flex items-center gap-4 p-4`}>
                                    <BracketIcon><w.icon className="size-5" /></BracketIcon>
                                    <div className="grid min-w-0 flex-1 gap-0.5">
                                        <p className="text-sm font-medium text-label-1">{w.title}</p>
                                        <p className="truncate text-sm text-label-2">{w.text}</p>
                                    </div>
                                    <Button asChild variant="outline" size="sm">
                                        <a href={w.href} data-demo-trigger={w.demo} {...(w.external ? { target: '_blank', rel: 'noopener noreferrer' } : {})}>{w.action}</a>
                                    </Button>
                                </div>
                            ))}
                        </div>
                    )}
                </Reveal>
                <Reveal delay={120} className="lg:col-span-7">
                    <ContactForm />
                </Reveal>
            </section>
        </PublicFrame>
    );
}
