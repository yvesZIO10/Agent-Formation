import { IconCircleCheck as CircleCheck, IconEye as Eye, IconFileText as FileText, IconMovie as Clapperboard, IconMusic as Music, IconPalette as Palette, IconSend as Send, IconWaveSine as AudioLines } from '@tabler/icons-react';
import { DuetProgressCard } from '../ui/chat-primitives';
import { stableLink } from './progress.js';

/** One icon by step of FILM_STEPS, in the same order. */
const ICONS = [FileText, AudioLines, Palette, Eye, Clapperboard, Music, CircleCheck, Send];

/** The picture area of a film, the same from its scenario to its player: the latest picture, whole, whatever its format. */
export function FilmFrame({ pictures, children = null }) {
    const latest = pictures.length > 0 ? stableLink(pictures.at(-1)) : null;
    return (
        <div className="relative aspect-video bg-[var(--ds-surface-0)]" data-testid="film-frame">
            {latest && <img key={latest} src={latest} alt="" className="motion-fade size-full object-contain" />}
            {children}
        </div>
    );
}

/** Where the work on a video is: the same card in the thread and in the canvas, from the same source (progress.js). */
export function VideoProgressCard({ progress, action = null, hint = progress.hint, compact = false, pictures = [], onBrand = false, className, testId }) {
    return (
        <DuetProgressCard
            compact={compact}
            media={pictures.length > 0 ? <FilmFrame pictures={pictures} /> : null}
            eyebrow={[progress.state === 'review' ? 'À valider' : progress.steps.length > 0 ? 'Film' : 'Vidéo', onBrand && 'À vos couleurs'].filter(Boolean).join(' · ')}
            title={progress.title}
            steps={progress.steps.map((label, i) => ({ label, icon: ICONS[i] }))}
            activeIndex={progress.active}
            still={progress.state !== 'working'}
            description={[progress.line, hint].filter(Boolean).join(' ')}
            action={action}
            className={className}
            testId={testId}
        />
    );
}
