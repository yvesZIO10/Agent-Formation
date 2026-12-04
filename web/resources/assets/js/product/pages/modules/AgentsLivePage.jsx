import { useRef } from 'react';
import { __ } from '../../../base/translate';
import { PublicFrame } from '../../ui/public-frame';
import { landingFrame } from '../welcome';
import { HatchDivider } from '../welcome/ConversePrimitives';
import { ConverseFaq } from '../welcome/ConverseFaq';
import { ConverseFinalCta } from '../welcome/ConverseFinalCta';
import { LandingFooter } from '../welcome/LandingFooter';
import { DayDial, ProblemSwitch, SessionStory } from './AgentsLiveScenes';
import { FilmStage, Reveal } from './FilmPage';
import filmLight from '../../../../media/agents-live/agents-live-light.mp4?url';
import filmDark from '../../../../media/agents-live/agents-live-dark.mp4?url';
import loopLight from '../../../../media/agents-live/loop-light.mp4?url';
import loopDark from '../../../../media/agents-live/loop-dark.mp4?url';
import posterLight from '../../../../media/agents-live/poster-light.jpg?url';
import posterDark from '../../../../media/agents-live/poster-dark.jpg?url';
import coverLight from '../../../../media/agents-live/cover-light.jpg?url';
import coverDark from '../../../../media/agents-live/cover-dark.jpg?url';

// The film (agents-live-film/ at the root of the repository, made with Lemo-Opuscar in the landing's art direction),
// its chapters in seconds of the film. The page tells the same story, and every « See this moment » plays it there.
export const FILM_AT = { problem: 0, agent: 10.95, register: 15.4, live: 20.0, hand: 24.6, replay: 31.4, demo: 35.4, day: 39.7 };
const chapters = () => [
    { t: FILM_AT.problem, label: __('The problem') },
    { t: FILM_AT.agent, label: __('The agent') },
    { t: FILM_AT.register, label: __('Registering') },
    { t: FILM_AT.live, label: __('Live') },
    { t: FILM_AT.hand, label: __('A raised hand') },
    { t: FILM_AT.replay, label: __('The replay') },
    { t: FILM_AT.demo, label: __('Demo mode') },
    { t: FILM_AT.day, label: __('Day and night') },
];
/** The Agents Live page: the film first, then the same story, to play with. */
export function AgentsLivePage({ page, cta }) {
    const seek = useRef(() => {});
    const at = (t) => seek.current(t);

    return (
        <PublicFrame fullBleed showBasket={false} signOutRedirect="/" footer={<LandingFooter />} {...landingFrame(cta)}>
            <FilmStage page={page} cta={cta} api={seek} chapters={chapters()} media={{
                label: __('Agents Live, the film'), length: 48.9,
                film: { light: filmLight, dark: filmDark }, loop: { light: loopLight, dark: loopDark },
                poster: { light: posterLight, dark: posterDark }, cover: { light: coverLight, dark: coverDark },
            }} />
            <HatchDivider />
            <ProblemSwitch page={page} onSeek={at} />
            <HatchDivider />
            <SessionStory page={page} onSeek={at} />
            <HatchDivider />
            <DayDial page={page} onSeek={at} />
            <HatchDivider />
            <Reveal><ConverseFaq items={page.faq} /></Reveal>
            <HatchDivider />
            <ConverseFinalCta cta={cta} />
        </PublicFrame>
    );
}
