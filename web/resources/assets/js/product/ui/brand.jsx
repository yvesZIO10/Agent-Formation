import { useEffect, useState } from 'react';
import { IconMoon, IconSun } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { boot, cn } from '../lib';
import { IconButton } from './icon-button';

/** The mark of DemoBox alone: a die seen from a corner, filled with --ds-brand (DemoBox orange). */
export function LogoMark({ className }) {
    return (
        <svg xmlns="http://www.w3.org/2000/svg" viewBox="5 2 54 61" fill="none" className={cn('shrink-0', className)} aria-hidden="true">
            <path d="M25.5 10.3Q32 6.5 38.5 10.3L48 15.7Q54.5 19.5 54.5 27V38Q54.5 45.5 48 49.3L38.5 54.7Q32 58.5 25.5 54.7L16 49.3Q9.5 45.5 9.5 38V27Q9.5 19.5 16 15.7Z" fill="var(--ds-brand)" stroke="currentColor" strokeWidth="4.6" strokeLinejoin="round" />
            <path d="M11.1 20.4 28.5 30.5Q32 32.5 35.5 30.5L52.9 20.4M32 56.6V33.7" stroke="currentColor" strokeWidth="4.2" strokeLinejoin="round" strokeLinecap="round" />
        </svg>
    );
}

export function BoxLoader({ className }) {
    return (
        <span className={cn('box-loader', className)} aria-hidden="true">
            <LogoMark />
        </span>
    );
}

export function Logo({ className }) {
    return (
        <span className={cn('inline-flex items-center gap-1.5 font-serif text-lg font-semibold tracking-tight text-[var(--ds-text-primary)]', className)}>
            <LogoMark className="size-6" />
            <span className="truncate">{boot.site_name}</span>
        </span>
    );
}

export function ThemeToggle() {
    const [mode, setMode] = useState(
        () => document.documentElement.dataset.theme || document.documentElement.dataset.mode || 'light',
    );

    useEffect(() => {
        document.documentElement.dataset.theme = mode;
        document.documentElement.dataset.mode = mode;
    }, [mode]);

    const toggle = () => {
        const next = mode === 'dark' ? 'light' : 'dark';
        const root = document.documentElement;
        root.classList.add('theme-switching');
        root.dataset.theme = next;
        root.dataset.mode = next;
        try {
            localStorage.setItem('mode_preference', next);
        } catch {
            // Remembered for this page only.
        }
        setMode(next);
        void root.offsetHeight;
        window.requestAnimationFrame(() => {
            window.requestAnimationFrame(() => root.classList.remove('theme-switching'));
        });
    };

    return (
        <IconButton onClick={toggle} label={mode === 'dark' ? __('Light theme') : __('Dark theme')} tooltip="top">
            {mode === 'dark' ? <IconSun size={16} stroke={1.5} aria-hidden="true" /> : <IconMoon size={16} stroke={1.5} aria-hidden="true" />}
        </IconButton>
    );
}
