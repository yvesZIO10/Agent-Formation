import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { IconArrowRight as ArrowRight, IconDatabase as Database, IconFileText as FileText, IconVideo as FileVideo, IconWorld as Globe, IconBulb as Lightbulb, IconMessageQuestion as MessageCircleQuestion, IconPresentation as Presentation, IconTable as Sheet, IconSparkles as Sparkles } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { EmptyState, Forbidden, LoadError, Loading, PageHeader, NextStep } from '../common';
import { api, canSeeTeams, cn, dateOf, dateTimeOf, humanError, useResource } from '../lib';
import { useConversations, useSession } from '../shell';
import { ArtifactCard, ArtifactSubToolbar } from '../ui/artifact-card';
import { Button } from '../ui/button';
import { examples } from '../templates';
import { FilmStyleGallery } from './StyleGallery';

const icons = { FileText, Sheet, Presentation, Database, Globe };

const SOFTWARE_WASH = {
    Word: 'bg-[var(--ds-tint-blue-tile)] text-[var(--ds-tint-blue-fg)]',
    Excel: 'bg-[var(--ds-tint-aqua-tile)] text-[var(--ds-tint-aqua-fg)]',
    PowerPoint: 'bg-[var(--ds-tint-orange-tile)] text-[var(--ds-tint-orange-fg)]',
    Access: 'bg-[var(--ds-danger-bg)] text-[var(--ds-danger)]',
};

/** Two-sheet paper miniature for prompt templates, examples, and employee questions. */
function PromptPaperArtwork({ icon: Icon, title, text, phrasings = [], wash = 'bg-[var(--ds-tint-violet-tile)] text-[var(--ds-tint-violet-fg)]' }) {
    return (
        <div className={cn('relative size-full overflow-hidden', wash)}>
            <div
                aria-hidden="true"
                className="pointer-events-none absolute inset-x-7 top-4 bottom-[-14px] origin-bottom-left rotate-[-2deg] rounded-t-xl border border-[var(--ds-border-tile)] bg-[var(--ds-surface-2)] opacity-65"
            />
            <div
                className="relative mx-5 mt-4 flex h-[calc(100%-8px)] flex-col overflow-hidden rounded-t-xl border border-[var(--ds-border-tile)] bg-[var(--ds-surface-2)] px-4 pt-3.5 pb-4 text-left"
                style={{ boxShadow: 'var(--ds-shadow-tile)' }}
            >
                <div className="mb-1.5 flex items-center gap-1.5">
                    {Icon && <Icon className="size-3.5 shrink-0 text-[var(--ds-text-muted)]" stroke={1.5} aria-hidden />}
                    <p
                        style={{ fontFamily: 'var(--font-editorial)' }}
                        className="line-clamp-1 text-[12.5px] font-semibold leading-snug text-[var(--ds-text-primary)]"
                    >
                        {title}
                    </p>
                </div>
                {text && (
                    <p className="line-clamp-4 text-[12px] leading-[1.45] text-[var(--ds-text-secondary)]">
                        {text}
                    </p>
                )}
                {phrasings.length > 0 && (
                    <div className="mt-1 grid gap-1 overflow-hidden">
                        {phrasings.slice(0, 3).map((p) => (
                            <p key={p} className="truncate text-[12px] italic leading-[1.4] text-[var(--ds-text-secondary)]">
                                « {p} »
                            </p>
                        ))}
                    </div>
                )}
                <div
                    aria-hidden="true"
                    className="pointer-events-none absolute inset-x-0 bottom-0 h-8 bg-gradient-to-t from-[var(--ds-surface-2)] via-[var(--ds-surface-2)]/85 to-transparent"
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
        <li className="min-w-0" data-testid="asked-group">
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
                        wash="bg-[var(--ds-tint-yellow-tile)] text-[var(--ds-tint-yellow-fg)]"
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
                    <EmptyState icon={Sparkles} title={__('No question left unanswered')} action={<NextStep mode="tutorial" draft="Fais un tuto vidéo pour montrer comment " variant="outline">Demander un tuto à l’agent</NextStep>}>
                        {__('When the assistant does not find the answer in your courses, the question comes here: an idea of tutorial.')}
                    </EmptyState>
                )
                : (
                    <ul className="grid grid-cols-1 gap-x-5 gap-y-7 sm:grid-cols-2 lg:grid-cols-3">
                        {lists.open.map((group) => {
                            const startTutorial = async () => {
                                if (await create(askedPrompt(group))) {
                                    await act(group, 'request');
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
                    <h2 className="text-xs font-medium uppercase tracking-[0.06em] text-[var(--ds-text-muted)]">{__('A tutorial asked')}</h2>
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
export function Inspiration() {
    const { workspace, role } = useSession();
    const { create } = useConversations();
    const [search] = useSearchParams();
    const initialTab = search.get('tab');
    const [tab, setTab] = useState(
        // Where a creation starts: the styles of film, examples, what the employees asked. What was made lives in the Library.
        ['films', 'examples', 'asked'].includes(initialTab) ? initialTab : 'films',
    );

    const tabs = [
        { key: 'films', label: 'Styles de film', testId: 'inspiration-tab-films' },
        { key: 'examples', label: __('Examples'), testId: 'inspiration-tab-examples' },
        { key: 'asked', label: __('Asked by your employees'), testId: 'inspiration-tab-asked' },
    ];

    if (!canSeeTeams(role)) {
        return <><PageHeader title={__('Inspiration')} /><Forbidden /></>;
    }

    return (
        <div className="mx-auto grid w-full max-w-[1000px] min-w-0 grid-cols-1 gap-6 pb-10">
            <div className="grid min-w-0 grid-cols-1 gap-3">
                <h1
                    style={{ fontFamily: 'var(--font-editorial)' }}
                    className="text-[26px] font-medium leading-tight tracking-[-0.02em] text-[var(--ds-text-primary)]"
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

            {tab === 'films' && <FilmStyleGallery workspace={workspace} onApplyPrompt={(prompt) => create(prompt, { creationMode: 'capsule' })} />}

            {tab === 'asked' && <Asked workspace={workspace} create={create} />}

            {tab === 'examples' && (
                <ul className="grid grid-cols-1 gap-x-5 gap-y-7 sm:grid-cols-2 lg:grid-cols-3">
                    {examples().map((e) => (
                        <li key={e.title} className="min-w-0">
                            <ArtifactCard
                                variant="course"
                                title={e.title}
                                onClick={() => create(e.text)}
                                hoverBadge={(
                                    <>
                                        {__('Start a request from it')}
                                        <ArrowRight className="size-3" stroke={1.5} aria-hidden />
                                    </>
                                )}
                                metaParts={[__('Example')]}
                                titleClamp={2}
                                artwork={(
                                    <PromptPaperArtwork
                                        icon={Lightbulb}
                                        title={e.title}
                                        text={e.text}
                                        wash="bg-[var(--ds-tint-blue-tile)] text-[var(--ds-tint-blue-fg)]"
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
            className="mx-auto flex hit h-9 items-center gap-1.5 rounded-full bg-[var(--ds-yellow-bg)] px-4 text-sm text-[var(--ds-yellow)] transition-opacity duration-[var(--ds-dur-hover)] hover:opacity-85 [&_svg]:size-4"
        >
            <Lightbulb stroke={1.5} />
            {__('Explore inspiration')}
        </button>
    );
}
