import { useEffect, useMemo, useRef, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { IconSchool as GraduationCap, IconLayoutGrid as LayoutGrid, IconList as List, IconPlayerPlay as Play, IconPresentation as Presentation, IconRadio as Radio, IconSearch as Search, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { LoadError, Loading } from '../common';
import { api, cn, humanError, useResource } from '../lib';
import { useSession } from '../shell';
import { ArtifactCard, ArtifactSubToolbar } from '../ui/artifact-card';
import { Button } from '../ui/button';
import { IconButton } from '../ui/icon-button';
import { Input } from '../ui/input';

const MODE_META = () => ({
    onboarding: {
        id: 'onboarding',
        label: __('Onboarding'),
        icon: GraduationCap,
        wash: 'bg-[var(--ds-tint-aqua-tile)] text-[var(--ds-tint-aqua-fg)]',
    },
    sales: {
        id: 'sales',
        label: __('Live demo'),
        icon: Radio,
        wash: 'bg-[var(--ds-tint-orange-tile)] text-[var(--ds-tint-orange-fg)]',
    },
    webinar: {
        id: 'webinar',
        label: __('Webinar'),
        icon: Presentation,
        wash: 'bg-[var(--ds-tint-violet-tile)] text-[var(--ds-tint-violet-fg)]',
    },
});

/**
 * Dedicated Learner Live Agents page (`/app/live-agents`):
 * Lists every active Live Agent (Onboarding, Live demo, Webinar) shared with the
 * member's organization, @role, team, or account, with 1-click authenticated launch.
 */
export function LearnerLiveAgentsPage() {
    const { workspace, view } = useSession();
    const [params] = useSearchParams();
    const highlightedId = params.get('agent') || '';

    const [modeFilter, setModeFilter] = useState('all'); // 'all' | 'onboarding' | 'sales' | 'webinar'
    const [viewMode, setViewMode] = useState('grid'); // 'grid' | 'list'
    const [searchOpen, setSearchOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [launchingId, setLaunchingId] = useState(null);
    const searchRef = useRef(null);

    const { data, error, loading, reload } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/catalogue/onboarding-agents`),
        `learner-live-agents-${workspace.id}-${view || 'learner'}`,
    );

    const agents = data?.data ?? [];

    useEffect(() => {
        if (searchOpen) searchRef.current?.focus();
    }, [searchOpen]);

    useEffect(() => {
        if (!highlightedId || agents.length === 0) return;
        const el = document.querySelector(`[data-testid="launch-onboarding-${highlightedId}"]`);
        el?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }, [highlightedId, agents.length]);

    const launchAgent = async (ag) => {
        if (launchingId) return;
        setLaunchingId(ag.id);
        try {
            const res = await api('POST', `/api/workspaces/${workspace.id}/catalogue/onboarding-agents/${ag.id}/launch`);
            const path = res?.data?.live_path;
            if (path) {
                window.open(path, '_blank', 'noopener,noreferrer');
            }
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setLaunchingId(null);
        }
    };

    const modes = MODE_META();
    const filtered = useMemo(() => {
        const q = query.trim().toLowerCase();
        return agents.filter((ag) => {
            const mode = ag.agent_mode || 'onboarding';
            if (modeFilter !== 'all' && mode !== modeFilter) return false;
            if (q) {
                const hay = `${ag.title || ''} ${ag.subtitle || ''} ${ag.agent_name || ''}`.toLowerCase();
                if (!hay.includes(q)) return false;
            }
            return true;
        });
    }, [agents, modeFilter, query]);

    const tabs = [
        { key: 'all', label: __('All'), count: agents.length, testId: 'learner-agents-tab-all' },
        { key: 'onboarding', label: __('Onboarding'), count: agents.filter((a) => (a.agent_mode || 'onboarding') === 'onboarding').length, testId: 'learner-agents-tab-onboarding' },
        { key: 'sales', label: __('Live demo'), count: agents.filter((a) => a.agent_mode === 'sales').length, testId: 'learner-agents-tab-sales' },
        { key: 'webinar', label: __('Webinar'), count: agents.filter((a) => a.agent_mode === 'webinar').length, testId: 'learner-agents-tab-webinar' },
    ];

    return (
        <div className="mx-auto grid w-full max-w-[1000px] min-w-0 grid-cols-1 gap-6 pb-10" data-testid="learner-live-agents-page">
            <div className="grid gap-3">
                <h1
                    style={{ fontFamily: 'var(--font-editorial)' }}
                    className="text-[26px] font-medium leading-tight tracking-[-0.02em] text-[var(--ds-text-primary)]"
                >
                    {__('Live agents')}
                </h1>

                <ArtifactSubToolbar
                    tabs={tabs}
                    value={modeFilter}
                    onChange={setModeFilter}
                    ariaLabel={__('Filter by mode')}
                    right={(
                        <div className="flex items-center gap-1">
                            {searchOpen && (
                                <div className="relative flex items-center">
                                    <Input
                                        ref={searchRef}
                                        value={query}
                                        onChange={(e) => setQuery(e.target.value)}
                                        onKeyDown={(e) => {
                                            if (e.key === 'Escape') {
                                                setQuery('');
                                                setSearchOpen(false);
                                            }
                                        }}
                                        placeholder={__('Search live agents…')}
                                        aria-label={__('Search live agents…')}
                                        data-testid="learner-agents-search-input"
                                        className="h-7 w-48 pr-7 text-xs sm:w-64"
                                    />
                                    {query && (
                                        <button
                                            type="button"
                                            aria-label={__('Clear')}
                                            onClick={() => setQuery('')}
                                            className="absolute right-1.5 grid hit size-5 place-items-center rounded text-[var(--ds-text-muted)] hover:text-[var(--ds-text-primary)]"
                                        >
                                            <X className="size-3.5" />
                                        </button>
                                    )}
                                </div>
                            )}

                            <IconButton
                                size="xs"
                                label={__('Search')}
                                tooltip="bottom"
                                data-testid="learner-agents-search-toggle"
                                className={cn(searchOpen && 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-primary)]')}
                                onClick={() => {
                                    if (searchOpen) {
                                        setQuery('');
                                        setSearchOpen(false);
                                    } else {
                                        setSearchOpen(true);
                                    }
                                }}
                            >
                                <Search />
                            </IconButton>

                            <IconButton
                                size="xs"
                                label={viewMode === 'grid' ? __('List view') : __('Grid view')}
                                tooltip="bottom"
                                data-testid="learner-agents-view-toggle"
                                onClick={() => setViewMode((v) => (v === 'grid' ? 'list' : 'grid'))}
                            >
                                {viewMode === 'grid' ? <List /> : <LayoutGrid />}
                            </IconButton>
                        </div>
                    )}
                />
            </div>

            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}

            {data && filtered.length === 0 && (
                <div className="rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] p-12 text-center">
                    <Radio className="mx-auto mb-3 size-7 text-[var(--ds-text-muted)]" />
                    <p className="text-sm font-medium text-[var(--ds-text-primary)]">
                        {query || modeFilter !== 'all'
                            ? __('No live agent matches your filters')
                            : __('No shared live agents yet')}
                    </p>
                    <p className="mt-1 text-xs text-[var(--ds-text-muted)]">
                        {query || modeFilter !== 'all'
                            ? __('Try clearing your search or switching tabs.')
                            : __('Onboarding, live demo, and webinar agents shared with your team will appear here for 1-click launch.')}
                    </p>
                    {(query || modeFilter !== 'all') && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            className="mt-4"
                            onClick={() => {
                                setQuery('');
                                setModeFilter('all');
                            }}
                        >
                            {__('Reset filters')}
                        </Button>
                    )}
                </div>
            )}

            {data && filtered.length > 0 && viewMode === 'grid' && (
                <ul className="grid grid-cols-1 gap-x-5 gap-y-7 sm:grid-cols-2 lg:grid-cols-3" data-testid="learner-agents-grid">
                    {filtered.map((ag) => {
                        const mode = modes[ag.agent_mode || 'onboarding'] || modes.onboarding;
                        const ModeIcon = mode.icon;
                        const isHighlighted = highlightedId && highlightedId === ag.id;
                        return (
                            <li
                                key={ag.id}
                                className={cn('min-w-0', isHighlighted && 'rounded-2xl ring-2 ring-[var(--ds-brand)] ring-offset-2 ring-offset-[var(--ds-surface-1)]')}
                            >
                                <ArtifactCard
                                    variant="live"
                                    title={ag.title}
                                    onClick={() => launchAgent(ag)}
                                    bottomRightPill={__(':min min', { min: ag.duration_min })}
                                    hoverBadge={(
                                        <>
                                            <Play className="size-3 fill-current" aria-hidden />
                                            {ag.completed ? __('Restart guided session') : (ag.attended ? __('Resume guided session') : __('Start live session'))}
                                        </>
                                    )}
                                    progress={ag.attended && !ag.completed && ag.steps_count > 0 ? { done: ag.steps_done, total: ag.steps_count } : null}
                                    statusDot={ag.completed ? 'success' : ag.attended ? 'warning' : 'primary'}
                                    metaParts={[
                                        mode.label,
                                        ag.agent_name,
                                        ag.completed ? __('Completed') : (ag.attended ? __('In progress') : __('Live AI guide')),
                                        ag.steps_count > 0 ? __(':done/:total steps', { done: ag.steps_done, total: ag.steps_count }) : null,
                                    ]}
                                    titleClamp={2}
                                    testId={`launch-onboarding-${ag.id}`}
                                    muted={launchingId === ag.id}
                                    artwork={(
                                        <div className={cn('relative flex size-full flex-col items-center justify-center gap-2.5 overflow-hidden p-5 text-center', mode.wash)}>
                                            <span
                                                aria-hidden="true"
                                                className="pointer-events-none absolute inset-0 opacity-[0.08]"
                                                style={{
                                                    backgroundImage: 'radial-gradient(circle at 22% 28%, currentColor 1px, transparent 1px), radial-gradient(circle at 78% 74%, currentColor 1px, transparent 1px)',
                                                    backgroundSize: '18px 18px',
                                                }}
                                            />
                                            <div
                                                className="relative flex items-center gap-2 rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-2)] px-3.5 py-2"
                                                style={{ boxShadow: 'var(--ds-shadow-card-flat)' }}
                                            >
                                                <ModeIcon className="size-4 shrink-0" aria-hidden />
                                                <span className="text-xs font-medium text-[var(--ds-text-primary)]">{ag.agent_name}</span>
                                                <span className="flex items-end gap-[2px] pl-1" aria-hidden>
                                                    {[8, 14, 10, 16, 7].map((h, idx) => (
                                                        <span
                                                            key={idx}
                                                            className="w-[2px] rounded-full bg-current opacity-65"
                                                            style={{ height: `${h}px` }}
                                                        />
                                                    ))}
                                                </span>
                                            </div>
                                            {ag.subtitle && (
                                                <p className="relative line-clamp-1 max-w-[85%] text-[12px] text-[var(--ds-text-secondary)]">
                                                    {ag.subtitle}
                                                </p>
                                            )}
                                        </div>
                                    )}
                                />
                            </li>
                        );
                    })}
                </ul>
            )}

            {data && filtered.length > 0 && viewMode === 'list' && (
                <div className="overflow-hidden rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)]" data-testid="learner-agents-list">
                    <ul className="divide-y divide-[var(--ds-border-divider)]">
                        {filtered.map((ag) => {
                            const mode = modes[ag.agent_mode || 'onboarding'] || modes.onboarding;
                            const ModeIcon = mode.icon;
                            const isHighlighted = highlightedId && highlightedId === ag.id;
                            return (
                                <li
                                    key={ag.id}
                                    data-testid={`launch-onboarding-${ag.id}`}
                                    className={cn(
                                        'flex items-center justify-between gap-3 px-4 py-3 transition-colors hover:bg-[var(--ds-fill-ghost-hover)]/60',
                                        isHighlighted && 'bg-[var(--ds-brand)]/[0.05]',
                                    )}
                                >
                                    <div className="flex min-w-0 flex-1 items-center gap-3">
                                        <span className={cn('grid size-9 shrink-0 place-items-center rounded-lg', mode.wash)}>
                                            <ModeIcon className="size-4" aria-hidden />
                                        </span>
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate text-sm font-medium text-[var(--ds-text-primary)]">{ag.title}</p>
                                            <div className="flex items-center gap-1.5 text-xs text-[var(--ds-text-muted)]">
                                                <span>{mode.label}</span>
                                                <span className="size-[3px] rounded-full bg-[var(--ds-text-muted)]/60" />
                                                <span>{ag.agent_name}</span>
                                                <span className="size-[3px] rounded-full bg-[var(--ds-text-muted)]/60" />
                                                <span>{__(':min min', { min: ag.duration_min })}</span>
                                            </div>
                                        </div>
                                    </div>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        busy={launchingId === ag.id}
                                        onClick={() => launchAgent(ag)}
                                        className="shrink-0 whitespace-nowrap"
                                    >
                                        <Play className="size-3.5 fill-current" />
                                        <span>{ag.completed ? __('Restart guided session') : (ag.attended ? __('Resume guided session') : __('Start live session'))}</span>
                                    </Button>
                                </li>
                            );
                        })}
                    </ul>
                </div>
            )}
        </div>
    );
}
