import { useRef } from 'react';
import { IconAward as Award, IconBellRinging as BellRing, IconInbox as Inbox, IconLayoutGrid as LayoutGrid, IconMessages as MessagesSquare, IconDeviceMobile as Smartphone, IconSparkles as Sparkles, IconUsers as Users } from '@tabler/icons-react';
import { __ } from '../../../base/translate';
import { PublicFrame } from '../../ui/public-frame';
import { landingFrame } from '../welcome';
import { HatchDivider } from '../welcome/ConversePrimitives';
import { ConverseFaq } from '../welcome/ConverseFaq';
import { ConverseFinalCta } from '../welcome/ConverseFinalCta';
import { LandingFooter } from '../welcome/LandingFooter';
import { FilmStage, Reveal } from './FilmPage';
import { FeatureGrid } from './FormationsScenes';
import { AnswerSwitch, LEARNER_AT, LearnerStory, PhoneSpace, TryTheAssistant } from './ApprenantsScenes';
import filmLight from '../../../../media/apprenants/apprenants-light.mp4?url';
import filmDark from '../../../../media/apprenants/apprenants-dark.mp4?url';
import loopLight from '../../../../media/apprenants/loop-light.mp4?url';
import loopDark from '../../../../media/apprenants/loop-dark.mp4?url';
import posterLight from '../../../../media/apprenants/poster-light.jpg?url';
import posterDark from '../../../../media/apprenants/poster-dark.jpg?url';
import coverLight from '../../../../media/apprenants/cover-light.jpg?url';
import coverDark from '../../../../media/apprenants/cover-dark.jpg?url';

// The film: apprenants-film/ at the root of the repository, made with Lemo-Opuscar in the landing's art direction.
const chapters = () => [
    { t: LEARNER_AT.problem, label: __('The problem') },
    { t: LEARNER_AT.ask, label: __('The question') },
    { t: LEARNER_AT.answer, label: __('The answer') },
    { t: LEARNER_AT.unknown, label: __('When it does not know') },
    { t: LEARNER_AT.phone, label: __('On a phone') },
    { t: LEARNER_AT.certificate, label: __('The certificate') },
];
// the features of the page, in the order of content.js
const ICONS = [Sparkles, Inbox, LayoutGrid, BellRing, MessagesSquare, Users, Award, Smartphone];

/** The Learners page: the film first, then the same story, to play with, then everything they find there. */
export function ApprenantsPage({ page, cta }) {
    const seek = useRef(() => {});
    const at = (t) => seek.current(t);
    return (
        <PublicFrame fullBleed showBasket={false} signOutRedirect="/" footer={<LandingFooter />} {...landingFrame(cta)}>
            <FilmStage page={page} cta={cta} api={seek} chapters={chapters()} media={{
                label: __('Learners, the film'), length: 33,
                film: { light: filmLight, dark: filmDark }, loop: { light: loopLight, dark: loopDark },
                poster: { light: posterLight, dark: posterDark }, cover: { light: coverLight, dark: coverDark },
            }} />
            <HatchDivider />
            <AnswerSwitch page={page} onSeek={at} />
            <HatchDivider />
            <TryTheAssistant page={page} onSeek={at} />
            <HatchDivider />
            <LearnerStory page={page} onSeek={at} />
            <HatchDivider />
            <PhoneSpace onSeek={at} />
            <HatchDivider />
            <FeatureGrid page={page} icons={ICONS} />
            <HatchDivider />
            <Reveal><ConverseFaq items={page.faq} /></Reveal>
            <HatchDivider />
            <ConverseFinalCta cta={cta} />
        </PublicFrame>
    );
}
