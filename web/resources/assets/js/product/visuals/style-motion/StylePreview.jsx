import { useEffect, useRef, useState } from 'react';
import { IconPlayerPause, IconPlayerPlay, IconRefresh } from '@tabler/icons-react';
import { Button } from '../../ui/button';
import { ModalShell } from '../../ui/dialog';
import { drawSample, sampleFor } from './scenes.mjs';
import { samplePoster, themePalette } from './palette.mjs';

const DURATION = 5000;
const reducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)');

function AnimatedStudy({ style }) {
    const sample = sampleFor(style.slug, style.base);
    const frame = useRef(null);
    const [startPaused] = useState(() => reducedMotion().matches);
    const [at, setAt] = useState(startPaused ? DURATION / 2 : 0);
    const [playing, setPlaying] = useState(!startPaused);
    const position = useRef(at);
    const [colors, setColors] = useState(null);

    useEffect(() => {
        let active = true;
        const fallback = themePalette(frame.current);
        samplePoster(style.poster, fallback).then(palette => {
            if (active) setColors(palette);
        });
        const media = reducedMotion();
        const pause = () => {
            if (document.hidden || media.matches) setPlaying(false);
        };
        media.addEventListener('change', pause);
        document.addEventListener('visibilitychange', pause);
        return () => {
            active = false;
            media.removeEventListener('change', pause);
            document.removeEventListener('visibilitychange', pause);
        };
    }, [style.poster]);

    useEffect(() => {
        if (!colors) return;
        const ctx = frame.current.getContext('2d');
        ctx.setTransform(1.5, 0, 0, 1.5, 0, 0);
        drawSample(ctx, sample, at / DURATION, colors);
    }, [sample, colors, at]);

    useEffect(() => {
        if (!colors || !playing) return;
        const start = performance.now() - position.current;
        let handle;
        const tick = now => {
            const elapsed = Math.min(DURATION, Math.round(now - start));
            if (elapsed >= DURATION || elapsed - position.current >= 1000 / 25) {
                position.current = elapsed;
                setAt(elapsed);
            }
            if (elapsed >= DURATION) setPlaying(false);
            else handle = requestAnimationFrame(tick);
        };
        handle = requestAnimationFrame(tick);
        return () => cancelAnimationFrame(handle);
    }, [colors, playing]);

    const seek = value => {
        position.current = value;
        setAt(value);
    };
    const ended = at >= DURATION;
    const Symbol = playing ? IconPlayerPause : ended ? IconRefresh : IconPlayerPlay;
    const seconds = (at / 1000).toLocaleString('fr-FR', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
    return (
        <div className="grid gap-3">
            <canvas ref={frame} width={960} height={540} role="img" aria-label={sample.description}
                className="aspect-video w-full rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-2)]"
                data-testid="film-motion-study" />
            <div className="flex items-center gap-3">
                <Button size="sm" variant="outline" disabled={!colors} onClick={() => {
                    if (ended) seek(0);
                    setPlaying(!playing);
                }}>
                    <Symbol size={16} stroke={1.5} aria-hidden="true" />
                    {playing ? 'Pause' : ended ? 'Rejouer' : 'Lire'}
                </Button>
                <input type="range" min="0" max={DURATION} step="10" value={at} disabled={!colors}
                    className="min-w-0 flex-1 accent-[var(--ds-fill-primary)]"
                    aria-label="Position de l’animation" aria-valuetext={seconds + ' secondes sur 5'}
                    onChange={event => { setPlaying(false); seek(event.currentTarget.valueAsNumber); }} />
                <span className="text-xs tabular-nums text-label-2">{seconds} / 5 s</span>
            </div>
            <p className="text-sm text-label-2">{sample.description}</p>
        </div>
    );
}

export default function StylePreview({ style, excerpt, onClose, onChoose }) {
    const [failed, setFailed] = useState(false);
    const real = Boolean(excerpt) && !failed;
    return (
        <ModalShell open onClose={onClose} title={style.name} width={760}
            description={real ? 'Extrait d’un film de cet espace · jusqu’à 6 s'
                : style.own ? 'Animation indicative inspirée du style de base · 5 s'
                    : 'Exemple animé du mouvement · 5 s · sans génération de film'}>
            {failed && <p role="status" className="mb-3 text-sm text-label-2">L’extrait est indisponible. Voici un exemple animé.</p>}
            {real ? (
                <video controls autoPlay={!reducedMotion().matches} muted playsInline aria-label={'Extrait · ' + style.name}
                    className="aspect-video w-full rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-2)]"
                    src={excerpt + '#t=0,6'} onError={() => setFailed(true)}
                    onPlay={event => {
                        if (event.currentTarget.currentTime >= 6) event.currentTarget.currentTime = 0;
                    }}
                    onTimeUpdate={event => {
                        const video = event.currentTarget;
                        if (video.currentTime >= 6) video.pause();
                        if (video.currentTime > 6.1) video.currentTime = 6;
                    }} />
            ) : <AnimatedStudy style={style} />}
            <div className="mt-4 flex flex-wrap items-center justify-end gap-2">
                <Button autoFocus variant="ghost" onClick={onClose}>{real ? 'Fermer l’extrait' : 'Fermer l’animation'}</Button>
                <Button onClick={onChoose}>Faire un film dans ce style</Button>
            </div>
        </ModalShell>
    );
}
