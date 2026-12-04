import { useRef } from 'react';
import { __ } from '../../../base/translate';
import { PublicFrame } from '../../ui/public-frame';
import { landingFrame } from '../welcome';
import { HatchDivider } from '../welcome/ConversePrimitives';
import { ConverseFaq } from '../welcome/ConverseFaq';
import { ConverseFinalCta } from '../welcome/ConverseFinalCta';
import { LandingFooter } from '../welcome/LandingFooter';
import { FilmStage, Reveal } from './FilmPage';
import { AskTheProcedure, SOP_AT, SopStory, VersionsSwitch } from './SopStudioScenes';
import filmLight from '../../../../media/sop-studio/sop-studio-light.mp4?url';
import filmDark from '../../../../media/sop-studio/sop-studio-dark.mp4?url';
import loopLight from '../../../../media/sop-studio/loop-light.mp4?url';
import loopDark from '../../../../media/sop-studio/loop-dark.mp4?url';
import posterLight from '../../../../media/sop-studio/poster-light.jpg?url';
import posterDark from '../../../../media/sop-studio/poster-dark.jpg?url';
import coverLight from '../../../../media/sop-studio/cover-light.jpg?url';
import coverDark from '../../../../media/sop-studio/cover-dark.jpg?url';

// The film: sop-studio-film/ at the root of the repository, made with Lemo-Opuscar in the landing's art direction.
const chapters = () => [
    { t: SOP_AT.problem, label: __('The problem') },
    { t: SOP_AT.drop, label: __('The document') },
    { t: SOP_AT.steps, label: __('Steps and roles') },
    { t: SOP_AT.together, label: __('Together') },
    { t: SOP_AT.publish, label: __('Publish') },
    { t: SOP_AT.produce, label: __('Produce') },
    { t: SOP_AT.assistant, label: __('The assistant') },
];

/** The SOP Studio page: the film first, then the same story, to play with. */
export function SopStudioPage({ page, cta }) {
    const seek = useRef(() => {});
    const at = (t) => seek.current(t);
    return (
        <PublicFrame fullBleed showBasket={false} signOutRedirect="/" footer={<LandingFooter />} {...landingFrame(cta)}>
            <FilmStage page={page} cta={cta} api={seek} chapters={chapters()} media={{
                label: __('SOP Studio, the film'), length: 38.5,
                film: { light: filmLight, dark: filmDark }, loop: { light: loopLight, dark: loopDark },
                poster: { light: posterLight, dark: posterDark }, cover: { light: coverLight, dark: coverDark },
            }} />
            <HatchDivider />
            <VersionsSwitch page={page} onSeek={at} />
            <HatchDivider />
            <SopStory page={page} onSeek={at} />
            <HatchDivider />
            <AskTheProcedure page={page} onSeek={at} />
            <HatchDivider />
            <Reveal><ConverseFaq items={page.faq} /></Reveal>
            <HatchDivider />
            <ConverseFinalCta cta={cta} />
        </PublicFrame>
    );
}
