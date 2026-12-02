import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { ArrowRight, Database, FileText, FileVideo, Globe, Lightbulb, MessageCircleQuestion, Presentation, Sheet, Sparkles } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { EmptyState, LoadError, Loading } from '../common';
import { api, cn, dateOf, dateTimeOf, humanError, useResource } from '../lib';
import { useConversations, useSession } from '../shell';
import { ArtifactCard, ArtifactSubToolbar } from '../ui/artifact-card';
import { Button } from '../ui/button';
import { ARCADE_USE_CASE_CATEGORIES, examples, templates } from '../templates';
import { InspirationMasonry } from './StyleGallery';

const icons = { FileText, Sheet, Presentation, Database, Globe };

const SOFTWARE_WASH = {
    Word: 'bg-sky-100/75 text-sky-700 dark:bg-sky-950/35 dark:text-sky-300',
    Excel: 'bg-emerald-100/70 text-emerald-700 dark:bg-emerald-950/35 dark:text-emerald-300',
    PowerPoint: 'bg-orange-100/70 text-orange-700 dark:bg-orange-950/35 dark:text-orange-300',
    Access: 'bg-rose-100/70 text-rose-700 dark:bg-rose-950/35 dark:text-rose-300',
};

/** Two-sheet paper miniature for prompt templates, examples, and employee questions. */
function PromptPaperArtwork({ icon: Icon, title, text, phrasings = [], wash = 'bg-violet-100/65 text-violet-700 dark:bg-violet-950/30 dark:text-violet-300' }) {
    return (
        <div className={cn('relative size-full overflow-hidden', wash)}>
            <div
                aria-hidden="true"
                className="pointer-events-none absolute inset-x-7 top-4 bottom-[-14px] origin-bottom-left rotate-[-2deg] rounded-t-xl border border-black/[0.05] bg-surface/65 shadow-2xs dark:border-white/[0.06] dark:bg-surface/40"
            />
            <div className="relative mx-5 mt-4 flex h-[calc(100%-8px)] flex-col overflow-hidden rounded-t-xl border border-black/[0.07] bg-surface px-4 pt-3.5 pb-4 text-left shadow-[0_6px_20px_-10px_rgba(15,23,42,0.18)] transition-transform duration-200 group-hover:-translate-y-0.5 dark:border-white/[0.08]">
                <div className="mb-1.5 flex items-center gap-1.5">
                    {Icon && <Icon className="size-3.5 shrink-0 text-label-3" aria-hidden />}
                    <p
                        style={{ fontFamily: 'var(--font-editorial)' }}
                        className="line-clamp-1 text-[12.5px] font-semibold leading-snug text-label-1"
                    >
                        {title}
                    </p>
                </div>
                {text && (
                    <p className="line-clamp-4 text-[10px] leading-[1.45] text-label-2">
                        {text}
                    </p>
                )}
                {phrasings.length > 0 && (
                    <div className="mt-1 grid gap-1 overflow-hidden">
                        {phrasings.slice(0, 3).map((p) => (
                            <p key={p} className="truncate text-[9.5px] italic leading-[1.4] text-label-2/90">
                                « {p} »
                            </p>
                        ))}
                    </div>
                )}
                <div
                    aria-hidden="true"
                    className="pointer-events-none absolute inset-x-0 bottom-0 h-8 bg-gradient-to-t from-surface via-surface/85 to-transparent"
                />
            </div>
        </div>
    );
}

/** Prefer the short generated title over the full raw prompt so cards stay compact and aligned. */
function tutorialTitle(request) {
    const explicit = (request?.title || request?.scenario?.title || '').trim();
    if (explicit) {
        return explicit;
    }
    return String(request?.prompt || '').split(/\r?\n/)[0].trim();
}

function StyleDnaGallery({ workspace, create }) {
    return (
        <InspirationMasonry
            workspace={workspace}
            showHeader={false}
            showSearch
            includeTemplates={false}
            actionLabel="Créer dans ce style"
            onApplyPrompt={(prompt) => create(prompt)}
        />
    );
}

/** What the creator asks the agent, written for them: they read it, then send it. */
function askedPrompt(group) {
    const others = group.phrasings.length > 0 ? ` (${group.phrasings.map((p) => `« ${p} »`).join(', ')})` : '';
    return group.people > 1
        ? __(':people employees asked the assistant « :question »:others. None of our courses answers it. Prepare a tutorial that does.', { people: group.people, question: group.question, others })
        : __('An employee asked the assistant « :question »:others. None of our courses answers it. Prepare a tutorial that does.', { question: group.question, others });
}

/** A group of questions alike, styled as a Claude Artifact card. */
function AskedCard({ group, busy, onPrimary, actions }) {
    const asked = group.people === 1 ? __('1 person') : __(':count people', { count: group.people });
    const countPill = group.count > group.people ? `${asked} · ${__(':n times', { n: group.count })}` : asked;
    const extraMeta = [
        dateOf(group.last_at),
        group.names && group.names.length > 0 ? __('Asked by :names', { names: group.names.join(', ') }) : null,
        group.buyers > 0 ? (group.buyers === 1 ? __('Including 1 buyer of the market place') : __('Including :n buyers of the market place', { n: group.buyers })) : null,
    ].filter(Boolean);

    return (
        <li data-testid="asked-group">
            <ArtifactCard
                variant="course"
                title={group.question}
                onClick={onPrimary}
                bottomRightPill={countPill}
                statusDot="warning"
                metaParts={extraMeta}
                titleClamp={2}
                artwork={(
                    <PromptPaperArtwork
                        icon={MessageCircleQuestion}
                        title={group.question}
                        phrasings={group.phrasings}
                        text={group.phrasings.length === 0 ? __('When the assistant does not find the answer in your courses, the question comes here: an idea of tutorial.') : null}
                        wash="bg-amber-100/65 text-amber-800 dark:bg-amber-950/30 dark:text-amber-200"
                    />
                )}
                notice={<div className="flex flex-wrap gap-1.5 pt-1">{actions(busy)}</div>}
            />
        </li>
    );
}

/**
 * The questions the assistant could not answer (lot 7, PR 3), gathered when alike: each group an idea of tutorial.
 * « Make it a tutorial » writes the request in a new conversation; the group waits there as « in progress ».
 */
function Asked({ workspace, create }) {
    const base = `/api/workspaces/${workspace.id}/assistant/unanswered`;
    const { data, error, loading, reload } = useResource(() => api('GET', base), `asked-${workspace.id}`);
    const [fresh, setFresh] = useState(null);
    const [busy, setBusy] = useState(null);
    const lists = fresh ?? data?.data;
    const act = async (group, action) => {
        setBusy(group.id);
        try {
            setFresh((await api('POST', `${base}/${action}`, { ids: group.ids })).data);
            return true;
        } catch (e) {
            toast.error(humanError(e));
            return false;
        } finally {
            setBusy(null);
        }
    };

    if (loading && !data) {
        return <Loading />;
    }
    if (error && !data) {
        return <LoadError error={error} retry={reload} />;
    }
    return (
        <div className="grid gap-8">
            {lists.open.length === 0
                ? (
                    <EmptyState icon={Sparkles} title={__('No question left unanswered')}>
                        {__('When the assistant does not find the answer in your courses, the question comes here: an idea of tutorial.')}
                    </EmptyState>
                )
                : (
                    <ul className="grid grid-cols-1 gap-x-5 gap-y-7 sm:grid-cols-2 lg:grid-cols-3">
                        {lists.open.map((group) => {
                            const startTutorial = async () => {
                                if (await act(group, 'request')) {
                                    create(askedPrompt(group));
                                }
                            };
                            return (
                                <AskedCard
                                    key={group.id}
                                    group={group}
                                    busy={busy === group.id}
                                    onPrimary={startTutorial}
                                    actions={() => (
                                        <>
                                            <Button size="sm" busy={busy === group.id} onClick={startTutorial}>
                                                {__('Make it a tutorial')}
                                            </Button>
                                            <Button size="sm" variant="ghost" disabled={busy === group.id} onClick={async () => (await act(group, 'dismiss')) && toast.success(__('Set aside.'))}>
                                                {__('Set it aside')}
                                            </Button>
                                        </>
                                    )}
                                />
                            );
                        })}
                    </ul>
                )}
            {lists.requested.length > 0 && (
                <section className="grid gap-3">
                    <h2 className="text-xs font-medium uppercase tracking-[0.06em] text-label-3">{__('A tutorial asked')}</h2>
                    <ul className="grid grid-cols-1 gap-x-5 gap-y-7 opacity-75 sm:grid-cols-2 lg:grid-cols-3">
                        {lists.requested.map((group) => (
                            <AskedCard
                                key={group.id}
                                group={group}
                                busy={busy === group.id}
                                onPrimary={() => act(group, 'reopen')}
                                actions={() => <Button size="sm" variant="ghost" busy={busy === group.id} onClick={() => act(group, 'reopen')}>{__('Open again')}</Button>}
                            />
                        ))}
                    </ul>
                </section>
            )}
        </div>
    );
}

/** The tutorials of the company already made: one click asks for a new one from the same request. */
function Made({ workspace, onUse }) {
    const { data, error, loading, reload } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/training-requests`),
        workspace.id,
    );
    if (loading && !data) {
        return <Loading />;
    }
    if (error) {
        return <LoadError error={error} retry={reload} />;
    }
    const made = data.data.filter((r) => r.status === 'completed');
    if (made.length === 0) {
        return (
            <EmptyState icon={FileVideo} title={__('No tutorial yet')}>
                {__('Your finished tutorials will show here, to watch again or to start a new request from them.')}
            </EmptyState>
        );
    }
    return (
        <ul className="grid grid-cols-1 gap-x-5 gap-y-7 sm:grid-cols-2 lg:grid-cols-3">
            {made.map((r) => (
                <li key={r.id}>
                    <ArtifactCard
                        variant="media"
                        title={tutorialTitle(r)}
                        posterUrl={r.poster_url || null}
                        fallbackIcon={FileVideo}
                        onClick={() => onUse(r.prompt)}
                        hoverBadge={(
                            <>
                                {__('Start a request from it')}
                                <ArrowRight className="size-3" aria-hidden />
                            </>
                        )}
                        metaParts={[dateTimeOf(r.created_at)]}
                        titleClamp={2}
                    />
                </li>
            ))}
        </ul>
    );
}

export function Inspiration() {
    const { workspace } = useSession();
    const { create } = useConversations();
    const [search] = useSearchParams();
    const initialTab = search.get('tab');
    const [tab, setTab] = useState(
        ['styles', 'templates', 'made', 'examples', 'asked'].includes(initialTab) ? initialTab : 'templates',
    );
    const [useCase, setUseCase] = useState('all');

    const tabs = [
        { key: 'templates', label: __('Templates'), testId: 'inspiration-tab-templates' },
        { key: 'styles', label: 'Directions vidéo', testId: 'inspiration-tab-styles' },
        { key: 'made', label: __('Your tutorials'), testId: 'inspiration-tab-made' },
        { key: 'examples', label: __('Examples'), testId: 'inspiration-tab-examples' },
        { key: 'asked', label: __('Asked by your employees'), testId: 'inspiration-tab-asked' },
    ];

    const allTemplates = templates();
    const visibleTemplates = useCase === 'all' ? allTemplates : allTemplates.filter((t) => t.category === useCase);

    return (
        <div className="mx-auto grid w-full max-w-[1000px] min-w-0 gap-6 pb-10">
            <div className="grid gap-3">
                <h1
                    style={{ fontFamily: 'var(--font-editorial)' }}
                    className="text-[26px] font-medium leading-tight tracking-[-0.02em] text-label-1"
                >
                    {__('Inspiration')}
                </h1>
                <ArtifactSubToolbar
                    tabs={tabs}
                    value={tab}
                    onChange={setTab}
                    ariaLabel={__('Inspiration')}
                />
            </div>

            {tab === 'styles' && <StyleDnaGallery workspace={workspace} create={create} />}

            {tab === 'templates' && (
                <div className="grid gap-5">
                    <div className="flex flex-wrap items-center gap-1.5" data-testid="inspiration-use-case-filters">
                        <button
                            type="button"
                            onClick={() => setUseCase('all')}
                            className={cn(
                                'h-7 rounded-full border px-3 text-xs font-medium transition-colors',
                                useCase === 'all'
                                    ? 'border-label-1 bg-label-1 text-surface'
                                    : 'border-hairline bg-surface text-label-2 hover:border-stroke hover:text-label-1',
                            )}
                        >
                            Tous les usages ({allTemplates.length})
                        </button>
                        {ARCADE_USE_CASE_CATEGORIES().map((uc) => (
                            <button
                                key={uc.key}
                                type="button"
                                onClick={() => setUseCase(uc.key)}
                                className={cn(
                                    'h-7 rounded-full border px-3 text-xs font-medium transition-colors',
                                    useCase === uc.key
                                        ? 'border-label-1 bg-label-1 text-surface'
                                        : 'border-hairline bg-surface text-label-2 hover:border-stroke hover:text-label-1',
                                )}
                            >
                                {uc.label}
                            </button>
                        ))}
                    </div>
                    <ul className="grid grid-cols-1 gap-x-5 gap-y-7 sm:grid-cols-2 lg:grid-cols-3">
                        {visibleTemplates.map((t) => (
                            <li key={t.id || t.title}>
                                <ArtifactCard
                                    variant="course"
                                    title={t.title}
                                    onClick={() => create(t.prompt)}
                                    bottomRightPill={`${t.aspectRatio} · ${t.durationS >= 60 ? `${Math.round(t.durationS / 60)}m` : `${t.durationS}s`}`}
                                    hoverBadge={(
                                        <>
                                            {__('Use this template')}
                                            <ArrowRight className="size-3" aria-hidden />
                                        </>
                                    )}
                                    metaParts={[t.software, t.tagline]}
                                    titleClamp={2}
                                    artwork={(
                                        <PromptPaperArtwork
                                            icon={icons[t.icon] || FileVideo}
                                            title={t.title}
                                            text={t.tagline || t.prompt}
                                            wash="bg-surface-2/80 text-label-1"
                                        />
                                    )}
                                />
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            {tab === 'made' && <Made workspace={workspace} onUse={(prompt) => create(prompt)} />}
            {tab === 'asked' && <Asked workspace={workspace} create={create} />}

            {tab === 'examples' && (
                <ul className="grid grid-cols-1 gap-x-5 gap-y-7 sm:grid-cols-2 lg:grid-cols-3">
                    {examples().map((e) => (
                        <li key={e.title}>
                            <ArtifactCard
                                variant="course"
                                title={e.title}
                                onClick={() => create(e.text)}
                                hoverBadge={(
                                    <>
                                        {__('Start a request from it')}
                                        <ArrowRight className="size-3" aria-hidden />
                                    </>
                                )}
                                metaParts={[__('Example')]}
                                titleClamp={2}
                                artwork={(
                                    <PromptPaperArtwork
                                        icon={Lightbulb}
                                        title={e.title}
                                        text={e.text}
                                        wash="bg-sky-100/65 text-sky-700 dark:bg-sky-950/30 dark:text-sky-300"
                                    />
                                )}
                            />
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

/** The entry to the page, under the empty composer, as in the reference design. */
export function InspirationButton({ onClick }) {
    return (
        <button
            type="button"
            onClick={onClick}
            className="mx-auto flex h-9 items-center gap-1.5 rounded-full bg-warning/10 px-4 text-sm text-warning transition-colors duration-150 hover:bg-warning/15 [&_svg]:size-4"
        >
            <Lightbulb />
            {__('Explore inspiration')}
        </button>
    );
}
