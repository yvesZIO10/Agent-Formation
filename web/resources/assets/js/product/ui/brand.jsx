import { useEffect, useState } from 'react';
import { Moon, Sun } from 'lucide-react';
import { __ } from '../../base/translate';
import { boot, cn } from '../lib';
import { IconButton } from './icon-button';

/** The logo and the theme switch, on their own so that the public pages draw them without loading the whole app. */
export function Logo({ className }) {
    return (
        <span className={cn('inline-flex items-center gap-1.5 font-serif text-lg font-semibold tracking-tight text-foreground', className)}>
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="4 3 56 59" fill="none" className="size-6 shrink-0" aria-hidden="true">
                <path d="M8.5 9.5 46.5 6.8 56.5 14.5V52.5C56.5 54.4 55.1 55.9 53.2 56.1L17.5 58.6 8.5 46.8V9.5Z" fill="#fa5d19" />
                <path d="M8.5 9.5 46.5 6.8 56.5 14.5V52.5C56.5 54.4 55.1 55.9 53.2 56.1L17.5 58.6 8.5 46.8V9.5Z" stroke="currentColor" strokeWidth="4.6" strokeLinejoin="round" />
                <path d="M8.5 9.5 17.5 17.2 56.5 14.5M17.5 17.2V58.6" stroke="currentColor" strokeWidth="4.2" strokeLinejoin="round" strokeLinecap="round" />
            </svg>
            <span className="truncate">{boot.site_name}</span>
        </span>
    );
}

export function ThemeToggle() {
    const [mode, setMode] = useState(document.documentElement.dataset.mode);
    useEffect(() => {
        document.documentElement.dataset.mode = mode;
    }, [mode]);

    const toggle = () => {
        const next = mode === 'dark' ? 'light' : 'dark';
        const root = document.documentElement;
        root.classList.add('theme-switching');
        root.dataset.mode = next;
        try {
            localStorage.setItem('mode_preference', next);
        } catch {
            // Remembered for this page only.
        }
        setMode(next);
        // Force style recalc before restoring transitions on the next paint frame.
        void root.offsetHeight;
        window.requestAnimationFrame(() => {
            window.requestAnimationFrame(() => root.classList.remove('theme-switching'));
        });
    };

    return (
        <IconButton onClick={toggle} label={mode === 'dark' ? __('Light theme') : __('Dark theme')} tooltip="top">
            {mode === 'dark' ? <Sun /> : <Moon />}
        </IconButton>
    );
}
