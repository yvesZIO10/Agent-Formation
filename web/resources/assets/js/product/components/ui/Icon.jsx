import {
    IconAdjustmentsHorizontal,
    IconAlertTriangle,
    IconArchive,
    IconArrowDown,
    IconArrowUp,
    IconBell,
    IconBook,
    IconBrain,
    IconBulb,
    IconCalendar,
    IconCamera,
    IconCheck,
    IconChecklist,
    IconChevronDown,
    IconChevronLeft,
    IconChevronRight,
    IconCircleCheck,
    IconClock,
    IconCode,
    IconCopy,
    IconCornerUpLeft,
    IconCreditCard,
    IconDeviceDesktop,
    IconDeviceLaptop,
    IconDeviceMobile,
    IconDots,
    IconDownload,
    IconExternalLink,
    IconEye,
    IconFileText,
    IconFilter,
    IconFingerprint,
    IconFlag,
    IconHash,
    IconInfoCircle,
    IconLayoutGrid,
    IconLayoutSidebar,
    IconLink,
    IconList,
    IconLock,
    IconMail,
    IconMaximize,
    IconMessageCircle,
    IconMicrophone,
    IconMinimize,
    IconMoodSmile,
    IconMoon,
    IconOctagonMinus,
    IconPaperclip,
    IconPencil,
    IconPin,
    IconPlayerPause,
    IconPlayerPlay,
    IconPlus,
    IconPresentation,
    IconRefresh,
    IconSearch,
    IconSend,
    IconShield,
    IconSparkles,
    IconSpeakerphone,
    IconStack2,
    IconSun,
    IconTable,
    IconTrash,
    IconUpload,
    IconUser,
    IconUsers,
    IconVideo,
    IconWorld,
    IconX,
} from '@tabler/icons-react';

const TABLER_MAP = {
    sidebar: IconLayoutSidebar,
    layers: IconStack2,
    tasks: IconChecklist,
    video: IconVideo,
    search: IconSearch,
    plus: IconPlus,
    filter: IconFilter,
    sort: IconFilter,
    more: IconDots,
    chevDown: IconChevronDown,
    chevRight: IconChevronRight,
    chevLeft: IconChevronLeft,
    x: IconX,
    arrowUp: IconArrowUp,
    arrowDown: IconArrowDown,
    reply: IconCornerUpLeft,
    react: IconMoodSmile,
    check: IconCheck,
    checkCircle: IconCircleCheck,
    clock: IconClock,
    calendar: IconCalendar,
    play: IconPlayerPlay,
    pause: IconPlayerPause,
    stop: IconOctagonMinus,
    shield: IconShield,
    eye: IconEye,
    sparkles: IconSparkles,
    bulb: IconBulb,
    mic: IconMicrophone,
    paperclip: IconPaperclip,
    file: IconFileText,
    table: IconTable,
    presentation: IconPresentation,
    mail: IconMail,
    sliders: IconAdjustmentsHorizontal,
    bell: IconBell,
    user: IconUser,
    users: IconUsers,
    lock: IconLock,
    globe: IconWorld,
    download: IconDownload,
    upload: IconUpload,
    link: IconLink,
    pin: IconPin,
    maximize: IconMaximize,
    minimize: IconMinimize,
    externalLink: IconExternalLink,
    trash: IconTrash,
    archive: IconArchive,
    edit: IconPencil,
    refresh: IconRefresh,
    copy: IconCopy,
    chat: IconMessageCircle,
    smartphone: IconDeviceMobile,
    laptop: IconDeviceLaptop,
    megaphone: IconSpeakerphone,
    camera: IconCamera,
    flag: IconFlag,
    hash: IconHash,
    creditCard: IconCreditCard,
    brain: IconBrain,
    info: IconInfoCircle,
    alert: IconAlertTriangle,
    fingerprint: IconFingerprint,
    sun: IconSun,
    moon: IconMoon,
    monitor: IconDeviceDesktop,
    code: IconCode,
    book: IconBook,
    send: IconSend,
    grid: IconLayoutGrid,
    list: IconList,
};

/**
 * Registre d'icônes unifié de la suite : Tabler Icons (stroke={1.5}) + 5 icônes signature.
 */
export function Icon({ name, size = 16, color = 'currentColor', strokeWidth = 1.5, className, ...rest }) {
    if (name === 'menu') {
        return (
            <svg width={size} height={size} viewBox="0 0 24 24" fill="none" className={className} aria-hidden="true" {...rest}>
                <line x1="4" y1="7" x2="20" y2="7" stroke={color} strokeWidth={strokeWidth} strokeLinecap="round" />
                <line x1="4" y1="12" x2="15" y2="12" stroke={color} strokeWidth={strokeWidth} strokeLinecap="round" />
                <line x1="4" y1="17" x2="10" y2="17" stroke={color} strokeWidth={strokeWidth} strokeLinecap="round" />
            </svg>
        );
    }
    if (name === 'plug') {
        return (
            <svg width={size} height={size} viewBox="0 0 24 24" fill="none" className={className} aria-hidden="true" {...rest}>
                <rect x="3.5" y="3.5" width="7" height="7" rx="1.8" stroke={color} strokeWidth={strokeWidth} />
                <rect x="13.5" y="3.5" width="7" height="7" rx="1.8" stroke={color} strokeWidth={strokeWidth} />
                <rect x="3.5" y="13.5" width="7" height="7" rx="1.8" stroke={color} strokeWidth={strokeWidth} />
                <line x1="17" y1="13.5" x2="17" y2="20.5" stroke={color} strokeWidth={strokeWidth} strokeLinecap="round" />
                <line x1="13.5" y1="17" x2="20.5" y2="17" stroke={color} strokeWidth={strokeWidth} strokeLinecap="round" />
            </svg>
        );
    }
    if (name === 'create') {
        return (
            <svg width={size} height={size} viewBox="0 0 24 24" fill="none" className={className} aria-hidden="true" {...rest}>
                <rect x="4" y="4.5" width="11" height="14" rx="2.5" stroke={color} strokeWidth={strokeWidth} />
                <path
                    d="M15 8.5h2.5a2.5 2.5 0 0 1 2.5 2.5v7.5a2.5 2.5 0 0 1-2.5 2.5H10a2 2 0 0 1-2-2v-.5"
                    stroke={color}
                    strokeWidth={strokeWidth}
                    strokeLinecap="round"
                />
            </svg>
        );
    }
    if (name === 'wave') {
        return (
            <svg width={size} height={size} viewBox="0 0 24 24" fill="none" className={className} aria-hidden="true" {...rest}>
                <line x1="5" y1="10.5" x2="5" y2="13.5" stroke={color} strokeWidth={2} strokeLinecap="round" />
                <line x1="8.5" y1="7.5" x2="8.5" y2="16.5" stroke={color} strokeWidth={2} strokeLinecap="round" />
                <line x1="12" y1="4.5" x2="12" y2="19.5" stroke={color} strokeWidth={2} strokeLinecap="round" />
                <line x1="15.5" y1="7.5" x2="15.5" y2="16.5" stroke={color} strokeWidth={2} strokeLinecap="round" />
                <line x1="19" y1="10.5" x2="19" y2="13.5" stroke={color} strokeWidth={2} strokeLinecap="round" />
            </svg>
        );
    }
    if (name === 'chatFilled') {
        return (
            <svg width={size} height={size} viewBox="0 0 24 24" fill="none" className={className} aria-hidden="true" {...rest}>
                <path
                    d="M12 3.5c-4.97 0-9 3.58-9 8 0 2.02.84 3.87 2.23 5.28-.26 1.24-.88 2.4-1.58 3.22 1.66-.1 3.36-.62 4.62-1.42 1.15.4 2.42.62 3.73.62 4.97 0 9-3.58 9-8s-4.03-7.7-9-7.7Z"
                    fill={color}
                />
            </svg>
        );
    }

    const Comp = TABLER_MAP[name] || IconFileText;
    return <Comp size={size} color={color} stroke={strokeWidth} className={className} aria-hidden="true" {...rest} />;
}

export function TaskLinkBubbleIcon({ color = 'var(--ds-accent)', size = 14 }) {
    return (
        <svg width={size} height={size} viewBox="0 0 20 20" fill="none" aria-hidden="true">
            <path
                d="M10 3.2c-3.9 0-7 2.8-7 6.3 0 1.6.66 3.04 1.75 4.14-.18.96-.62 1.84-1.15 2.46 1.3-.08 2.6-.5 3.58-1.12.88.32 1.84.5 2.82.5 3.9 0 7-2.8 7-6.28 0-3.5-3.1-6-7-6Z"
                stroke={color}
                strokeWidth={1.5}
                strokeLinecap="round"
                strokeLinejoin="round"
            />
        </svg>
    );
}

export function BriefingSketchIcon({ color = 'var(--ds-text-primary)' }) {
    return (
        <svg width={36} height={32} viewBox="0 0 36 32" fill="none" aria-hidden="true">
            <rect x="3" y="5" width="26" height="21" rx="2.5" stroke={color} strokeWidth={1.35} />
            <line x1="3" y1="10.5" x2="29" y2="10.5" stroke={color} strokeWidth={1.2} />
            <path d="M10.5 16.5 8 19l2.5 2.5" stroke={color} strokeWidth={1.35} strokeLinecap="round" strokeLinejoin="round" />
            <path d="M21.5 16.5 24 19l-2.5 2.5" stroke={color} strokeWidth={1.35} strokeLinecap="round" strokeLinejoin="round" />
            <line x1="17.2" y1="15.3" x2="14.8" y2="22.5" stroke={color} strokeWidth={1.35} strokeLinecap="round" />
            <circle cx="28" cy="7.5" r="5" fill="var(--ds-surface-0)" stroke={color} strokeWidth={1.25} />
            <polyline points="25.8 7.6 27.3 9.1 30.3 6.1" stroke={color} strokeWidth={1.35} strokeLinecap="round" strokeLinejoin="round" />
        </svg>
    );
}

export function TaskRing({ progress = 0, color = 'var(--ds-brand)', done = false, size = 20 }) {
    const r = 7.25;
    const circ = 2 * Math.PI * r;
    const clamped = Math.max(0.08, Math.min(1, progress));
    const dash = `${clamped * circ} ${circ}`;

    if (done) {
        return (
            <svg width={size} height={size} viewBox="0 0 20 20" fill="none" aria-hidden="true">
                <circle cx="10" cy="10" r="8" fill={color} opacity={0.18} />
                <polyline
                    points="6.6 10.2 9 12.6 13.6 7.8"
                    stroke={color}
                    strokeWidth={1.7}
                    strokeLinecap="round"
                    strokeLinejoin="round"
                />
            </svg>
        );
    }

    return (
        <svg width={size} height={size} viewBox="0 0 20 20" fill="none" style={{ transform: 'rotate(-90deg)' }} aria-hidden="true">
            <circle cx="10" cy="10" r={r} stroke={color} strokeWidth={1.5} opacity={0.22} fill="none" />
            <circle
                cx="10"
                cy="10"
                r={r}
                stroke={color}
                strokeWidth={1.5}
                strokeDasharray={dash}
                strokeLinecap="round"
                fill="none"
            />
        </svg>
    );
}
