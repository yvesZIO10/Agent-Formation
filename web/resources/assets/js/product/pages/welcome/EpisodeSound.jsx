import { useEffect, useState } from 'react';
import { Volume2, VolumeX } from 'lucide-react';
import { __ } from '../../../base/translate';
import { cn } from '../../lib';
import { SOUND_EVENT, pageActivated, soundOn, write as writeSound } from './story/sound';

/**
 * The voice-over switch of an episode, the same choice as the hero's (story/sound.js). Until the voice can speak
 * (no gesture yet on the page, or turned off) it calls for attention with « Turn on sound »; then it is an icon.
 */
export function EpisodeSoundToggle() {
    const [sound, setSound] = useState(soundOn);
    const [active, setActive] = useState(pageActivated);
    useEffect(() => {
        const sync = () => { setSound(soundOn()); setActive(pageActivated()); };
        const events = ['pointerdown', 'keydown', 'touchend'];
        window.addEventListener(SOUND_EVENT, sync);
        events.forEach((e) => window.addEventListener(e, sync, { passive: true }));
        return () => {
            window.removeEventListener(SOUND_EVENT, sync);
            events.forEach((e) => window.removeEventListener(e, sync));
        };
    }, []);
    const speaking = sound && active;

    return (
        <button
            type="button"
            onClick={() => writeSound(speaking ? 'off' : null)}
            aria-pressed={speaking}
            aria-label={speaking ? __('Mute') : __('Turn on sound')}
            title={speaking ? __('Mute') : __('Turn on sound')}
            className={cn(
                'flex shrink-0 items-center justify-center rounded-full transition-colors',
                speaking
                    ? 'size-7 text-[#FA5D19] hover:bg-surface'
                    : 'sound-call h-7 gap-1.5 border border-[#FA5D19]/60 bg-surface px-2.5 text-[11px] font-medium text-label-1',
            )}
        >
            {speaking
                ? <Volume2 className="size-3.5" aria-hidden />
                : <><VolumeX className="size-3.5 text-[#FA5D19]" aria-hidden /><span>{__('Turn on sound')}</span></>}
        </button>
    );
}
