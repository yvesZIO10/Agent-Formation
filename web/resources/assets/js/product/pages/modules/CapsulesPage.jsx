import { useRef } from 'react';
import { __ } from '../../../base/translate';
import { PublicFrame } from '../../ui/public-frame';
import { landingFrame } from '../welcome';
import { HatchDivider } from '../welcome/ConversePrimitives';
import { ConverseFaq } from '../welcome/ConverseFaq';
import { ConverseFinalCta } from '../welcome/ConverseFinalCta';
import { LandingFooter } from '../welcome/LandingFooter';
import { FilmStage, Reveal } from './FilmPage';
import { CAPSULE_AT, CapsuleStory, ChainSwitch, StylePicker } from './CapsulesScenes';
import filmLight from '../../../../media/capsules/capsules-light.mp4?url';
import filmDark from '../../../../media/capsules/capsules-dark.mp4?url';
import loopLight from '../../../../media/capsules/loop-light.mp4?url';
import loopDark from '../../../../media/capsules/loop-dark.mp4?url';
import posterLight from '../../../../media/capsules/poster-light.jpg?url';
import posterDark from '../../../../media/capsules/poster-dark.jpg?url';
import coverLight from '../../../../media/capsules/cover-light.jpg?url';
import coverDark from '../../../../media/capsules/cover-dark.jpg?url';

// The film: capsules-film/ at the root of the repository, made with Lemo-Opuscar in the landing's art direction.
const chapters = () => [
    { t: CAPSULE_AT.problem, label: __('The problem') },
    { t: CAPSULE_AT.describe, label: __('Describe') },
    { t: CAPSULE_AT.style, label: __('The style') },
    { t: CAPSULE_AT.script, label: __('The script') },
    { t: CAPSULE_AT.stages, label: __('The making') },
    { t: CAPSULE_AT.hybrid, label: __('Filmed screens') },
    { t: CAPSULE_AT.retouch, label: __('The retouch') },
];

/** The Capsules page: the film first, then the same story, to play with. */
export function CapsulesPage({ page, cta }) {
    const seek = useRef(() => {});
    const at = (t) => seek.current(t);
    return (
        <PublicFrame fullBleed showBasket={false} signOutRedirect="/" footer={<LandingFooter />} {...landingFrame(cta)}>
            <FilmStage page={page} cta={cta} api={seek} chapters={chapters()} media={{
                label: __('Capsules, the film'), length: 36.5,
                film: { light: filmLight, dark: filmDark }, loop: { light: loopLight, dark: loopDark },
                poster: { light: posterLight, dark: posterDark }, cover: { light: coverLight, dark: coverDark },
            }} />
            <HatchDivider />
            <ChainSwitch page={page} onSeek={at} />
            <HatchDivider />
            <StylePicker page={page} onSeek={at} />
            <HatchDivider />
            <CapsuleStory page={page} onSeek={at} />
            <HatchDivider />
            <Reveal><ConverseFaq items={page.faq} /></Reveal>
            <HatchDivider />
            <ConverseFinalCta cta={cta} />
        </PublicFrame>
    );
}
