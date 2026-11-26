import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { Database, FileText, FileVideo, Globe, Lightbulb, MessageCircleQuestion, Presentation, Sheet, Sparkles } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { EmptyState, LoadError, Loading, PageHeader } from '../common';
import { api, cn, dateOf, dateTimeOf, humanError, useResource } from '../lib';
import { Button } from '../ui/button';
import { useConversations, useSession } from '../shell';
import { examples, templates } from '../templates';
import { InspirationMasonry } from './StyleGallery';

const icons = { FileText, Sheet, Presentation, Database, Globe };

/** A tab of the page, in the pills of the reference design. */
function Tabs({ value, onChange, tabs }) {
    return (
        <div className="mb-6 flex flex-wrap gap-2" role="tablist">
            {tabs.map((tab) => (
                <button
                    key={tab.id}
                    type="button"
                    role="tab"
                    aria-selected={value === tab.id}
                    onClick={() => onChange(tab.id)}
                    data-testid={`inspiration-tab-${tab.id}`}
                    className={cn(
                        'h-9 rounded-full border px-4 text-sm transition-colors duration-150',
                        value === tab.id ? 'border-transparent bg-fill-2 font-medium text-label-1' : 'border-stroke text-label-2 hover:bg-fill-1',
                    )}
                >
                    {tab.label}
                </button>
            ))}
        </div>
    );
}

function Tile({ icon: Icon, title, meta, text, onClick, action }) {
    return (
        <button
            type="button"
            onClick={onClick}
            className="flex h-full min-w-0 flex-col gap-2 rounded-lg border border-stroke bg-surface p-4 text-left transition-[box-shadow,border-color] duration-150 hover:border-separator hover:shadow-float"
        >
            <span className="flex items-center gap-2 text-xs text-label-3">
                {Icon && <Icon className="size-4 shrink-0" />}
                <span className="truncate">{meta}</span>
            </span>
            <span className="line-clamp-2 break-words text-sm font-semibold text-label-1">{title}</span>
            {text && <span className="line-clamp-3 break-words text-sm text-label-2">{text}</span>}
            {action && <span className="mt-auto pt-1 text-sm text-primary">{action}</span>}
        </button>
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
            columnsClass="columns-1 gap-4 sm:columns-2 lg:columns-3 xl:columns-4"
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

/** A group of questions alike: what was asked, how often, by whom if the company shows it. */
function AskedCard({ group, busy, actions }) {
    const asked = group.people === 1 ? __('1 person') : __(':count people', { count: group.people });
    return (
        <li className="grid content-start gap-3 rounded-lg border border-stroke bg-surface p-4" data-testid="asked-group">
            <span className="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-label-3">
                <MessageCircleQuestion className="size-4" aria-hidden />
                <span>{asked}</span>
                {group.count > group.people && <span>· {__(':n times', { n: group.count })}</span>}
                <span>· {dateOf(group.last_at)}</span>
            </span>
            <span className="break-words text-sm font-semibold text-label-1">{group.question}</span>
            {group.phrasings.length > 0 && (
                <ul className="grid gap-1 text-sm text-label-2">
                    {group.phrasings.map((p) => <li key={p} className="break-words">« {p} »</li>)}
                </ul>
            )}
            {group.names && group.names.length > 0 && <span className="text-xs text-label-2">{__('Asked by :names', { names: group.names.join(', ') })}</span>}
            {group.buyers > 0 && <span className="text-xs text-label-2">{group.buyers === 1 ? __('Including 1 buyer of the market place') : __('Including :n buyers of the market place', { n: group.buyers })}</span>}
            <span className="flex flex-wrap gap-2">{actions(busy)}</span>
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
                    <ul className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        {lists.open.map((group) => (
                            <AskedCard
                                key={group.id}
                                group={group}
                                actions={() => (
                                    <>
                                        <Button
                                            size="sm"
                                            busy={busy === group.id}
                                            onClick={async () => {
                                                if (await act(group, 'request')) {
                                                    create(askedPrompt(group));
                                                }
                                            }}
                                        >
                                            {__('Make it a tutorial')}
                                        </Button>
                                        <Button size="sm" variant="ghost" disabled={busy === group.id} onClick={async () => (await act(group, 'dismiss')) && toast.success(__('Set aside.'))}>{__('Set it aside')}</Button>
                                    </>
                                )}
                            />
                        ))}
                    </ul>
                )}
            {lists.requested.length > 0 && (
                <section className="grid gap-3">
                    <h2 className="text-sm font-semibold text-label-2">{__('A tutorial asked')}</h2>
                    <ul className="grid gap-3 opacity-80 sm:grid-cols-2 lg:grid-cols-3">
                        {lists.requested.map((group) => (
                            <AskedCard
                                key={group.id}
                                group={group}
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
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            {made.map((r) => (
                <Tile
                    key={r.id}
                    icon={FileVideo}
                    meta={dateTimeOf(r.created_at)}
                    title={tutorialTitle(r)}
                    action={__('Start a request from it')}
                    onClick={() => onUse(r.prompt)}
                />
            ))}
        </div>
    );
}

export function Inspiration() {
    const { workspace } = useSession();
    const { create } = useConversations();
    const [search] = useSearchParams();
    const initialTab = search.get('tab');
    const [tab, setTab] = useState(
        ['styles', 'templates', 'made', 'examples', 'asked'].includes(initialTab) ? initialTab : 'styles',
    );

    return (
        <>
            <PageHeader title={__('Inspiration')} description="Directions artistiques vidéo prêtes à injecter dans vos sujets, modèles logiciels et idées de vos équipes." />
            <Tabs
                value={tab}
                onChange={setTab}
                tabs={[
                    { id: 'styles', label: 'Directions vidéo' },
                    { id: 'templates', label: __('Templates') },
                    { id: 'made', label: __('Your tutorials') },
                    { id: 'examples', label: __('Examples') },
                    // What the employees asked the assistant, left unanswered (lot 7, PR 3).
                    { id: 'asked', label: __('Asked by your employees') },
                ]}
            />
            {tab === 'styles' && <StyleDnaGallery workspace={workspace} create={create} />}
            {tab === 'templates' && (
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    {templates().map((t) => (
                        <Tile
                            key={t.title}
                            icon={icons[t.icon]}
                            meta={t.software}
                            title={t.title}
                            text={t.prompt}
                            action={__('Use this template')}
                            onClick={() => create(t.prompt)}
                        />
                    ))}
                </div>
            )}
            {tab === 'made' && <Made workspace={workspace} onUse={(prompt) => create(prompt)} />}
            {tab === 'asked' && <Asked workspace={workspace} create={create} />}
            {tab === 'examples' && (
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    {examples().map((e) => (
                        <Tile key={e.title} icon={Lightbulb} meta={__('Example')} title={e.title} text={e.text} />
                    ))}
                </div>
            )}
        </>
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
