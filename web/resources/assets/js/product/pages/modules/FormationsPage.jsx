import { useRef } from 'react';
import { __ } from '../../../base/translate';
import { PublicFrame } from '../../ui/public-frame';
import { landingFrame } from '../welcome';
import { HatchDivider } from '../welcome/ConversePrimitives';
import { ConverseFaq } from '../welcome/ConverseFaq';
import { ConverseFinalCta } from '../welcome/ConverseFinalCta';
import { LandingFooter } from '../welcome/LandingFooter';
import { FilmStage, Reveal } from './FilmPage';
import { COURSE_AT, CheckCertificate, CourseStory, FeatureGrid, ScatterSwitch, UpdateByChapter } from './FormationsScenes';
import filmLight from '../../../../media/formations/formations-light.mp4?url';
import filmDark from '../../../../media/formations/formations-dark.mp4?url';
import loopLight from '../../../../media/formations/loop-light.mp4?url';
import loopDark from '../../../../media/formations/loop-dark.mp4?url';
import posterLight from '../../../../media/formations/poster-light.jpg?url';
import posterDark from '../../../../media/formations/poster-dark.jpg?url';
import coverLight from '../../../../media/formations/cover-light.jpg?url';
import coverDark from '../../../../media/formations/cover-dark.jpg?url';

// The film: formations-film/ at the root of the repository, made with Lemo-Opuscar in the landing's art direction.
const chapters = () => [
    { t: COURSE_AT.problem, label: __('The problem') },
    { t: COURSE_AT.course, label: __('The course') },
    { t: COURSE_AT.assign, label: __('Assign') },
    { t: COURSE_AT.tracking, label: __('Follow') },
    { t: COURSE_AT.certificate, label: __('The certificate') },
    { t: COURSE_AT.update, label: __('The update') },
];

/** The Courses page (the trainer's side): the film first, then the same story, to play with, then every feature. */
export function FormationsPage({ page, cta }) {
    const seek = useRef(() => {});
    const at = (t) => seek.current(t);
    return (
        <PublicFrame fullBleed showBasket={false} signOutRedirect="/" footer={<LandingFooter />} {...landingFrame(cta)}>
            <FilmStage page={page} cta={cta} api={seek} chapters={chapters()} media={{
                label: __('Courses, the film'), length: 37,
                film: { light: filmLight, dark: filmDark }, loop: { light: loopLight, dark: loopDark },
                poster: { light: posterLight, dark: posterDark }, cover: { light: coverLight, dark: coverDark },
            }} />
            <HatchDivider />
            <ScatterSwitch page={page} onSeek={at} />
            <HatchDivider />
            <CourseStory page={page} onSeek={at} />
            <HatchDivider />
            <UpdateByChapter page={page} onSeek={at} />
            <HatchDivider />
            <CheckCertificate onSeek={at} />
            <HatchDivider />
            <FeatureGrid page={page} />
            <HatchDivider />
            <Reveal><ConverseFaq items={page.faq} /></Reveal>
            <HatchDivider />
            <ConverseFinalCta cta={cta} />
        </PublicFrame>
    );
}
